<?php

/**
 * One-time migration: Joomla 3 com_membership data -> JSM (Joomla Subscription Manager) on a Joomla 6 site.
 *
 * Not part of the JSM package (build/build.php only zips src/). See README.md in this folder.
 *
 *   php migrate.php --site=<J6 path> --src-host=localhost --src-db=<db> --src-user=<user> --src-prefix=v4um0_
 *                   [--src-pass=<pw> | env MIGRATE_SRC_PASS] [--dry-run] [--today=YYYY-MM-DD] [--only-verify]
 *
 * The source database is only ever read (the connection is switched to READ ONLY transactions). The script
 * writes JSM tables directly and never calls services that queue mail (checkout, fulfilment, notifications).
 *
 * @license GNU General Public License version 2 or later
 */

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseFactory;
use Joomla\Database\DatabaseInterface;
use Jsm\Component\Jsm\Administrator\Domain\PlanDefinition;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\TransactionRunner;
use Jsm\Component\Jsm\Administrator\Service\UserGroupSync;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

/** Thrown at the end of a dry run to roll the outer transaction back. */
final class DryRunAbort extends \RuntimeException
{
}

/** Boots the J6 site in CLI mode (same sequence as cli/joomla.php, without executing a command). */
function bootJoomla(string $site): void
{
    $site = rtrim(str_replace('\\', '/', $site), '/');

    if (!is_file($site . '/includes/defines.php') || !is_file($site . '/configuration.php')) {
        fwrite(STDERR, "--site is not a Joomla site: $site\n");
        exit(1);
    }

    define('_JEXEC', 1);
    define('JPATH_BASE', $site);
    require_once JPATH_BASE . '/includes/defines.php';
    require_once JPATH_BASE . '/includes/framework.php';

    $container = Factory::getContainer();
    $container->alias('session', 'session.cli')
        ->alias('JSession', 'session.cli')
        ->alias(\Joomla\CMS\Session\Session::class, 'session.cli')
        ->alias(\Joomla\Session\Session::class, 'session.cli')
        ->alias(\Joomla\Session\SessionInterface::class, 'session.cli');

    Factory::$application = $container->get(\Joomla\Console\Application::class);

    // Register the PSR-4 namespaces of installed extensions (what ConsoleApplication::execute() does first).
    Factory::$application->createExtensionNamespaceMap();
}

final class Migration
{
    private const PAID_FAIL = ['Fail', 'Cancel', 'Reject'];

    private \DateTimeZone $siteTz;
    private \DateTimeZone $utc;
    private \DateTimeZone $bangkok;
    private string $nowUtc;
    private string $today;

    private TransactionRunner $tx;
    private UserGroupSync $groups;

    /** @var array<int, object> J3 plans by id */
    private array $srcPlans = [];
    /** @var list<object> */
    private array $srcSubs = [];
    /** @var array<int, array<int, object>> subscription id => approved transfer items (id order) */
    private array $transfers = [];
    /** @var array<int, array<string, array<string, mixed>>> subscription id => tranRef => successful 2C2P evidence */
    private array $evidence = [];
    /** @var array<string, int> tranRef => subscription id that claimed it */
    private array $claimed = [];
    /** @var array<int, true> existing target user ids */
    private array $users = [];
    /** @var list<object> J3 receipts (#__membership_invoices) in receipt_ref, id order */
    private array $srcInvoices = [];
    /** @var array<int, object> J3 subscriptions by id */
    private array $srcSubById = [];

    /** @var array<int, int> J3 plan id => JSM plan id */
    private array $planMap = [];
    /** @var array<int, array{id: int, title: string, price: string, interval_unit: ?string, interval_count: int}> */
    private array $planRows = [];
    /** @var array<int, int> user id => member id */
    private array $memberMap = [];
    /** @var array<string, int> plugin => payment method id */
    private array $methodMap = [];

    /** @var array<string, int|float|array<string, int|float>> */
    private array $stats = [];
    /** @var list<string> */
    private array $errors = [];
    /** @var list<string> */
    private array $notes = [];

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly DatabaseInterface $src,
        ServiceFactory $services,
        private readonly bool $dry,
        string $siteTz,
        ?string $today
    ) {
        $this->tx      = $services->transactions();
        $this->groups  = $services->userGroups();
        $this->siteTz  = new \DateTimeZone($siteTz);
        $this->utc     = new \DateTimeZone('UTC');
        $this->bangkok = new \DateTimeZone('Asia/Bangkok');
        $this->nowUtc  = (new \DateTimeImmutable('now', $this->utc))->format('Y-m-d H:i:s');
        $this->today   = $today ?? (new \DateTimeImmutable('now', $this->siteTz))->format('Y-m-d');
    }

    public function today(): string
    {
        return $this->today;
    }

    // ------------------------------------------------------------------ main flows

    /** @return int process exit code */
    public function run(bool $onlyVerify): int
    {
        $this->out('JSM migration from com_membership (' . ($onlyVerify ? 'VERIFY ONLY' : ($this->dry ? 'DRY RUN - nothing is kept' : 'REAL RUN')) . ')');
        $this->out('Site time zone: ' . $this->siteTz->getName() . '   today: ' . $this->today);

        $notifBefore = $this->notificationCount();
        $this->loadSource();
        $verified = false;

        if ($onlyVerify) {
            $verified = $this->verify();
        } elseif ($this->dry) {
            try {
                $this->tx->run(function () use (&$verified): void {
                    $this->importAll();
                    $this->report();
                    $verified = $this->verify('(simulated inside the dry-run transaction)');

                    throw new DryRunAbort('rollback');
                });
            } catch (DryRunAbort) {
                $this->out('');
                $this->out('Dry run finished: transaction rolled back, the target database is unchanged.');
            }
        } else {
            $this->importAll();
            $this->report();
            $verified = $this->verify();
        }

        $notifAfter = $this->notificationCount();
        $this->out('');
        $this->out("MAIL GUARD: #__jsm_notifications before=$notifBefore after=$notifAfter");

        if ($notifAfter > $notifBefore) {
            $this->out('ABORT: notifications were created. This must never happen.');

            return 2;
        }

        return $verified && ($onlyVerify || $this->errors === []) ? 0 : 1;
    }

    private function importAll(): void
    {
        $this->importPlans();
        $this->importMembers();
        $this->ensureMethods();

        foreach ($this->srcSubs as $sub) {
            $this->importSubscription($sub);
        }

        $this->importReceipts();
        $this->syncGroups();
    }

    // ------------------------------------------------------------------ source loading

    private function loadSource(): void
    {
        $this->srcPlans = $this->src->setQuery('SELECT * FROM #__membership_plans ORDER BY id')->loadObjectList('id');
        $this->srcSubs  = $this->src->setQuery('SELECT * FROM #__membership_subscriptions ORDER BY id')->loadObjectList();

        foreach ($this->src->setQuery("SELECT * FROM #__membership_transfer_items WHERE status = 'approved' ORDER BY id")->loadObjectList() as $t) {
            $this->transfers[(int) $t->subscription_id][] = $t;
        }

        foreach ($this->db->setQuery('SELECT id FROM #__users')->loadColumn() as $id) {
            $this->users[(int) $id] = true;
        }

        foreach ($this->srcSubs as $sub) {
            $this->srcSubById[(int) $sub->id] = $sub;
        }

        $this->srcInvoices = $this->src->setQuery('SELECT * FROM #__membership_invoices ORDER BY receipt_ref, id')->loadObjectList();

        $this->stats['src_subs']  = \count($this->srcSubs);
        $this->stats['src_plans'] = \count($this->srcPlans);
        $this->load2c2p();
    }

    private function load2c2p(): void
    {
        $conflicts = $legacyUnusable = $v4Rows = $legacyRows = 0;

        // The 2C2P table's inquiry JSON is huge-ish but only 2.5k rows; one pass in id order, first row of a tranRef wins.
        foreach ($this->src->setQuery('SELECT * FROM #__membership_2c2p_items ORDER BY id')->loadObjectList() as $row) {
            $raw = $row->v4_inquiry;

            if ($raw !== null && trim((string) $raw) !== '') {
                $j = json_decode((string) $raw, true);

                if (!\is_array($j) || (string) ($j['respCode'] ?? '') !== '0000' || !preg_match('/^APA-(\d+)$/', (string) ($j['invoiceNo'] ?? ''), $m)) {
                    continue;
                }

                $v4Rows++;
                $subId = (int) $m[1];
                $tran  = trim((string) ($j['tranRef'] ?? ''));
                $when  = \DateTimeImmutable::createFromFormat('YmdHis', (string) ($j['transactionDateTime'] ?? ''), $this->bangkok);
                $fx    = isset($j['fxAmount']) && is_numeric($j['fxAmount']) && (float) $j['fxAmount'] > 0 ? round((float) $j['fxAmount'], 2) : null;

                if ($tran === '' || $when === false) {
                    $legacyUnusable++;

                    continue;
                }

                $ev = [
                    'tran'    => $tran,
                    'usd'     => $fx,
                    'paid_at' => $when->setTimezone($this->utc)->format('Y-m-d H:i:s'),
                    // Only these fields are ever stored (no hashes, tokens or full card numbers).
                    'response' => [
                        'thb_amount'   => $j['amount'] ?? null,
                        'fx_rate'      => $j['fxRate'] ?? null,
                        'channelCode'  => $j['channelCode'] ?? null,
                        'agentCode'    => $j['agentCode'] ?? null,
                        'cardType'     => $j['cardType'] ?? null,
                        'cardNo'       => $j['cardNo'] ?? null,
                        'issuerBank'   => $j['issuerBank'] ?? null,
                        'approvalCode' => $j['approvalCode'] ?? null,
                        'referenceNo'  => $j['referenceNo'] ?? null,
                        'respCode'     => $j['respCode'] ?? null,
                    ],
                ];
            } else {
                // Legacy v3 gateway rows: payment_status '000' = success, currency 840 = USD, amount in cents.
                if ((string) $row->payment_status !== '000') {
                    continue;
                }

                if (preg_match('/^APA-(\d+)$/', (string) $row->invoice_no, $m)) {
                    $subId = (int) $m[1];
                } elseif (ctype_digit((string) $row->order_id) && (int) $row->order_id > 0) {
                    $subId = (int) $row->order_id;
                } else {
                    $legacyUnusable++;

                    continue;
                }

                $tran = trim((string) $row->transaction_ref);
                $when = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $row->transaction_datetime, $this->bangkok);

                if ($tran === '' || $when === false) {
                    $legacyUnusable++;

                    continue;
                }

                $legacyRows++;
                $usd = (string) $row->currency === '840' && ctype_digit((string) $row->amount) ? round(((int) $row->amount) / 100, 2) : null;
                $ev  = [
                    'tran'     => $tran,
                    'usd'      => $usd !== null && $usd > 0 ? $usd : null,
                    'paid_at'  => $when->setTimezone($this->utc)->format('Y-m-d H:i:s'),
                    'response' => [
                        'thb_amount'   => null,
                        'fx_rate'      => null,
                        'channelCode'  => $row->payment_channel,
                        'agentCode'    => $row->paid_agent,
                        'cardType'     => $row->payment_scheme,
                        'cardNo'       => $row->masked_pan,
                        'issuerBank'   => null,
                        'approvalCode' => $row->approval_code,
                        'referenceNo'  => $row->backend_invoice,
                        'respCode'     => $row->channel_response_code,
                    ],
                ];
            }

            if (isset($this->claimed[$tran]) && $this->claimed[$tran] !== $subId) {
                $conflicts++;
                $this->notes[] = "2C2P tranRef $tran appears for subscriptions {$this->claimed[$tran]} and $subId; kept for {$this->claimed[$tran]}";

                continue;
            }

            $this->claimed[$tran] = $subId;
            $this->evidence[$subId][$tran] ??= $ev;
        }

        $this->stats['2c2p_success_rows_v4']    = $v4Rows;
        $this->stats['2c2p_success_rows_v3']    = $legacyRows;
        $this->stats['2c2p_distinct_tranref']   = \count($this->claimed);
        $this->stats['2c2p_unusable_rows']      = $legacyUnusable;
        $this->stats['2c2p_tranref_conflicts']  = $conflicts;
    }

    // ------------------------------------------------------------------ classification

    /**
     * @return array{sub: string, order: string, paid: bool, passed: bool}
     */
    private function classify(object $s): array
    {
        $ps     = (string) ($s->payment_status ?? '');
        $status = (string) $s->status;

        if (\in_array($ps, self::PAID_FAIL, true)) {
            return ['sub' => 'failed', 'order' => 'failed', 'paid' => false, 'passed' => false];
        }

        if ($status === 'pending') {
            return ['sub' => 'pending', 'order' => 'cancelled', 'paid' => false, 'passed' => false];
        }

        if ($status === 'active' && (string) $s->plan_end >= $this->today) {
            return ['sub' => 'active', 'order' => 'paid', 'paid' => true, 'passed' => false];
        }

        return ['sub' => 'expired', 'order' => 'paid', 'paid' => true, 'passed' => $status === 'active'];
    }

    private function endUtc(object $s): string
    {
        return (new \DateTimeImmutable((string) $s->plan_end . ' 23:59:59', $this->siteTz))->setTimezone($this->utc)->format('Y-m-d H:i:s');
    }

    private function money(mixed $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    /**
     * Payments to create for a paid J3 subscription.
     *
     * @return list<array<string, mixed>>
     */
    private function paymentsFor(object $s): array
    {
        $id      = (int) $s->id;
        $price   = $this->money($s->price);
        $created = (string) $s->create_date;
        $method  = (string) ($s->payment ?? '');
        $out     = [];

        if ($method === '2C2P' && !empty($this->evidence[$id])) {
            $seq = 0;

            foreach ($this->evidence[$id] as $tran => $ev) {
                $seq++;
                $out[] = [
                    'kind'      => '2c2p',
                    'plugin'    => 'twoctwop',
                    'provider'  => 'twoctwop',
                    'reference' => (string) $tran,
                    'key'       => 'j3-2c2p-' . $tran,
                    'number'    => "J3P-$id-$seq",
                    'amount'    => $ev['usd'] !== null ? $this->money($ev['usd']) : $price,
                    'paid_at'   => $ev['paid_at'],
                    'verified'  => null,
                    'response'  => $ev['response'],
                ];
            }

            return $out;
        }

        if ($method === 'Transfer' && !empty($this->transfers[$id])) {
            $t = $this->transfers[$id][0];

            return [[
                'kind'      => 'transfer',
                'plugin'    => 'bank',
                'provider'  => 'bank',
                'reference' => null,
                'key'       => 'j3-transfer-' . $t->id,
                'number'    => "J3P-$id-1",
                'amount'    => $price,
                'paid_at'   => (new \DateTimeImmutable($t->transfer_date . ' ' . ($t->transfer_time ?: '00:00:00'), $this->siteTz))->setTimezone($this->utc)->format('Y-m-d H:i:s'),
                'verified'  => $created,
                'response'  => ['source' => 'com_membership transfer #' . $t->id, 'transfer_amount' => $t->transfer_amount],
            ]];
        }

        $paypal = $method === 'Paypal';

        return [[
            'kind'      => $paypal ? 'paypal' : 'legacy',
            'plugin'    => $paypal ? 'legacy_paypal' : 'legacy',
            'provider'  => $paypal ? 'legacy_paypal' : 'legacy',
            'reference' => null,
            'key'       => 'j3-sub-' . $id,
            'number'    => "J3P-$id-1",
            'amount'    => $price,
            'paid_at'   => $created,
            'verified'  => null,
            'response'  => ['source' => 'com_membership subscription #' . $id, 'j3_payment' => $method],
        ]];
    }

    // ------------------------------------------------------------------ plans, members, methods

    private function importPlans(): void
    {
        $existing = [];

        foreach ($this->db->setQuery('SELECT id, title, price, interval_unit, interval_count, alias, params, fixed_end_month FROM #__jsm_plans')->loadObjectList() as $p) {
            $existing['alias'][(string) $p->alias] = true;
            $params = json_decode((string) $p->params, true);

            if (\is_array($params) && isset($params['j3_plan_id'])) {
                $existing['j3'][(int) $params['j3_plan_id']] = $p;
            }
        }

        [$fixedDay, $fixedMonth] = $this->j3FixedEnd();
        $created = $skipped = $fixedSet = 0;
        $now     = new \DateTimeImmutable($this->nowUtc, $this->utc);

        foreach ($this->srcPlans as $pid => $p) {
            $pid = (int) $pid;

            if (isset($existing['j3'][$pid])) {
                $row                  = $existing['j3'][$pid];
                $this->planMap[$pid]  = (int) $row->id;
                $this->planRows[$pid] = ['id' => (int) $row->id, 'title' => (string) $row->title, 'price' => (string) $row->price, 'interval_unit' => $row->interval_unit, 'interval_count' => (int) $row->interval_count];
                $skipped++;

                if ($row->fixed_end_month === null) {
                    $this->db->setQuery(
                        $this->db->createQuery()->update('#__jsm_plans')
                            ->set($this->db->quoteName('fixed_end_month') . ' = ' . $fixedMonth)
                            ->set($this->db->quoteName('fixed_end_day') . ' = ' . $fixedDay)
                            ->where($this->db->quoteName('id') . ' = ' . (int) $row->id)
                    )->execute();
                    $fixedSet++;
                }

                continue;
            }

            $slug = trim((string) $p->alias) !== '' ? (string) $p->alias : (string) $p->title;
            $slug = PlanDefinition::slug($slug) ?: 'plan-' . $pid;
            $n    = PlanDefinition::normalise([
                'title'          => (string) $p->title,
                'alias'          => $slug,
                'description'    => (string) ($p->description ?? ''),
                'plan_type'      => 'custom',
                'price'          => $this->money($p->price),
                'currency'       => 'USD',
                'interval_unit'  => 'year',
                'interval_count' => (int) $p->period_year,
                'allow_auto_renew' => 0,
                'fixed_end_month' => $fixedMonth,
                'fixed_end_day'   => $fixedDay,
                'state'          => (int) $p->published === 1 ? 1 : 0,
                'ordering'       => (int) $p->ordering,
            ], 'USD', $now);

            if (isset($existing['alias'][$n['alias']])) {
                $n['alias'] = mb_substr($n['alias'], 0, 240) . '-' . $pid;
            }

            $existing['alias'][$n['alias']] = true;
            unset($n['features']);

            $n['allow_auto_renew'] = 0;
            $n['params']           = json_encode(['j3_plan_id' => $pid, 'price_baht' => (float) $p->price_baht], JSON_THROW_ON_ERROR);
            $n['created']          = $this->nowUtc;
            $n['modified']         = $this->nowUtc;

            $this->tx->run(function () use (&$n, $p, $pid): void {
                $planId = $this->insert('#__jsm_plans', $n);
                $this->planMap[$pid] = $planId;
                $this->groups->setPlanGroups($planId, [(int) $p->group_id]);
            });

            $this->planRows[$pid] = ['id' => $this->planMap[$pid], 'title' => $n['title'], 'price' => $n['price'], 'interval_unit' => 'year', 'interval_count' => (int) $n['interval_count']];
            $created++;
        }

        $this->stats['plans_created'] = $created;
        $this->stats['plans_skipped'] = $skipped;
        $this->stats['plans_fixed_end_set'] = $fixedSet;
    }

    /** J3 fixed expiry (expired_fix_day / expired_fix_month); 31 December when missing or invalid. @return array{0:int,1:int} */
    private function j3FixedEnd(): array
    {
        $day = $month = 0;

        try {
            $cfg   = $this->src->setQuery('SELECT * FROM #__membership_configuration LIMIT 1')->loadObject();
            $day   = (int) ($cfg->expired_fix_day ?? 0);
            $month = (int) ($cfg->expired_fix_month ?? 0);
        } catch (\Throwable) {
        }

        if ($day < 1 || $day > 31 || $month < 1 || $month > 12 || !checkdate($month, $day, 2024)) {
            return [31, 12];
        }

        return [$day, $month];
    }

    private function importMembers(): void
    {
        foreach ($this->db->setQuery('SELECT id, user_id FROM #__jsm_members')->loadObjectList() as $m) {
            $this->memberMap[(int) $m->user_id] = (int) $m->id;
        }

        $created = $skipped = 0;
        $seen    = [];

        foreach ($this->srcSubs as $s) {
            $uid = (int) $s->user_id;

            if (isset($seen[$uid]) || !isset($this->users[$uid])) {
                continue;
            }

            $seen[$uid] = true;

            if (isset($this->memberMap[$uid])) {
                $skipped++;

                continue;
            }

            $obj = (object) ['user_id' => $uid, 'status' => 'active', 'created' => $this->nowUtc, 'modified' => $this->nowUtc];
            $this->tx->run(fn () => $this->db->insertObject('#__jsm_members', $obj, 'id'));
            $this->memberMap[$uid] = (int) $obj->id;
            $created++;
        }

        $this->stats['members_created'] = $created;
        $this->stats['members_skipped'] = $skipped;
    }

    /** Creates the payment method rows the import needs (legacy ones are unpublished, never offered at checkout). */
    private function ensureMethods(): void
    {
        foreach ($this->db->setQuery('SELECT id, plugin FROM #__jsm_payment_methods')->loadObjectList() as $m) {
            $this->methodMap[(string) $m->plugin] = (int) $m->id;
        }

        $legacy = [
            'legacy_paypal' => ['PayPal (legacy, imported)', 90],
            'legacy'        => ['Legacy payment (imported)', 91],
        ];
        $need = [];

        foreach ($this->srcSubs as $s) {
            if (isset($this->users[(int) $s->user_id]) && $this->classify($s)['paid']) {
                foreach ($this->paymentsFor($s) as $p) {
                    $need[$p['plugin']] = true;
                }
            }
        }

        $made = 0;

        foreach ($need as $plugin => $_) {
            if (isset($this->methodMap[$plugin])) {
                continue;
            }

            if (!isset($legacy[$plugin])) {
                throw new \RuntimeException("Payment method '$plugin' is not installed on the target site");
            }

            $obj = (object) [
                'plugin' => $plugin, 'title' => $legacy[$plugin][0], 'description' => 'Created by the com_membership import. Not selectable at checkout.',
                'supports_recurring' => 0, 'supports_refund' => 0, 'state' => 0, 'ordering' => $legacy[$plugin][1], 'params' => '{}',
                'created' => $this->nowUtc, 'modified' => $this->nowUtc,
            ];
            $this->tx->run(fn () => $this->db->insertObject('#__jsm_payment_methods', $obj, 'id'));
            $this->methodMap[$plugin] = (int) $obj->id;
            $made++;
        }

        $this->stats['methods_created'] = $made;
    }

    // ------------------------------------------------------------------ subscriptions

    private function bump(string $group, string $key, int|float $by = 1): void
    {
        $this->stats[$group][$key] = ($this->stats[$group][$key] ?? 0) + $by;
    }

    private function atomic(callable $fn): mixed
    {
        if (!$this->dry) {
            return $this->tx->run($fn);
        }

        // Dry run: the outer TransactionRunner transaction is open, so isolate each row with a savepoint.
        $this->db->transactionStart(true);

        try {
            $result = $fn();
            $this->db->transactionCommit(true);

            return $result;
        } catch (\Throwable $e) {
            $this->db->transactionRollback(true);

            throw $e;
        }
    }

    private function importSubscription(object $s): void
    {
        $id  = (int) $s->id;
        $uid = (int) $s->user_id;
        $c   = $this->classify($s);

        if (!isset($this->users[$uid])) {
            $this->stats['skipped_missing_user'][] = $id;

            return;
        }

        $number = 'J3-' . $id;

        if ((int) $this->db->setQuery($this->db->createQuery()->select('COUNT(*)')->from('#__jsm_orders')->where($this->db->quoteName('order_number') . ' = ' . $this->db->quote($number)))->loadResult() > 0) {
            $this->bump('skipped', 'already_imported');

            return;
        }

        if (!isset($this->planMap[(int) $s->plan_id])) {
            $this->fail($id, 'J3 plan ' . $s->plan_id . ' not found');

            return;
        }

        try {
            $delta = $this->atomic(fn (): array => $this->writeSubscription($s, $c, $number));
        } catch (\Throwable $e) {
            $this->fail($id, $e->getMessage());

            return;
        }

        $this->bump('created', 'subscriptions');
        $this->bump('sub_map', $s->status . ' -> ' . $c['sub']);
        $this->bump('created_orders', $c['order']);

        if ($c['passed']) {
            $this->bump('created', 'active_to_expired_plan_end_passed');
        }

        foreach ($delta['payments'] as $p) {
            $this->bump('created_payments', $p['provider']);
            $this->bump('created_payments_usd', $p['provider'], (float) $p['amount']);
        }

        if (\count($delta['payments']) > 1 && $delta['payments'][0]['kind'] === '2c2p') {
            $this->notes[] = "Subscription $id has " . \count($delta['payments']) . ' distinct successful 2C2P tranRefs; all imported (amounts sum to ' . $this->money(array_sum(array_map(fn ($p) => (float) $p['amount'], $delta['payments']))) . ' vs price ' . $this->money($s->price) . ')';
        }

        foreach ($delta['payments'] as $p) {
            if ($p['kind'] === 'legacy') {
                $this->bump('created', 'payments_without_evidence');
            }

            if ($p['kind'] === '2c2p' && $p['amount'] !== $this->money($s->price)) {
                $this->bump('created', '2c2p_amount_differs_from_price');
            }
        }

        if ($s->payment === 'Transfer' && \count($this->transfers[$id] ?? []) > 1) {
            $this->notes[] = "Subscription $id has " . \count($this->transfers[$id]) . ' approved transfers; only the first (#' . $this->transfers[$id][0]->id . ') was imported';
        }

        if (!$c['paid'] && !empty($this->evidence[$id])) {
            $this->bump('created', 'unpaid_with_2c2p_success_evidence_ignored');
        }

        if ($c['sub'] === 'failed' && $s->status !== 'pending') {
            $this->notes[] = "Subscription $id (J3 status {$s->status}, payment_status {$s->payment_status}) treated as unpaid: subscription failed, order failed";
        }
    }

    /**
     * @param array{sub: string, order: string, paid: bool, passed: bool} $c
     * @return array{payments: list<array<string, mixed>>}
     */
    private function writeSubscription(object $s, array $c, string $number): array
    {
        $id       = (int) $s->id;
        $uid      = (int) $s->user_id;
        $plan     = $this->planRows[(int) $s->plan_id];
        $price    = $this->money($s->price);
        $created  = (string) $s->create_date;
        $payments = $c['paid'] ? $this->paymentsFor($s) : [];
        $methodId = $payments !== [] ? $this->methodMap[$payments[0]['plugin']] : null;
        $paidAt   = $payments !== [] ? min(array_column($payments, 'paid_at')) : null;
        $note     = 'Imported from com_membership #' . $id;

        $sub = (object) [
            'user_id' => $uid, 'member_id' => $this->memberMap[$uid], 'plan_id' => $plan['id'], 'status' => $c['sub'],
            'auto_renew_status' => 'off', 'payment_method_id' => $methodId, 'start_date' => $created, 'end_date' => $this->endUtc($s),
            'renewal_count' => 0, 'renewal_attempts' => 0, 'version' => 1, 'created' => $created, 'modified' => $this->nowUtc,
        ];
        $this->db->insertObject('#__jsm_subscriptions', $sub, 'id');

        $order = (object) [
            'order_number' => $number, 'user_id' => $uid, 'member_id' => $this->memberMap[$uid], 'subscription_id' => (int) $sub->id,
            'order_type' => 'new', 'status' => $c['order'], 'subtotal' => $price, 'discount_total' => '0.00', 'tax_total' => '0.00', 'total' => $price,
            'currency' => 'USD', 'payment_method_id' => $methodId, 'paid_at' => $paidAt,
            'cancelled_at' => $c['order'] === 'cancelled' ? $created : null, 'notes' => $note, 'created' => $created, 'modified' => $this->nowUtc,
        ];
        $this->db->insertObject('#__jsm_orders', $order, 'id');

        $this->insert('#__jsm_order_items', [
            'order_id' => (int) $order->id, 'plan_id' => $plan['id'], 'plan_title' => $plan['title'], 'plan_type' => 'custom',
            'interval_unit' => $plan['interval_unit'], 'interval_count' => $plan['interval_count'], 'trial_days' => 0, 'is_lifetime' => 0,
            'unit_price' => $price, 'quantity' => 1, 'discount' => '0.00', 'total' => $price, 'currency' => 'USD',
        ]);

        foreach ($payments as $p) {
            $pay = (object) [
                'payment_number' => $p['number'], 'order_id' => (int) $order->id, 'user_id' => $uid, 'payment_method_id' => $this->methodMap[$p['plugin']],
                'provider' => $p['provider'], 'provider_reference' => $p['reference'], 'idempotency_key' => $p['key'], 'amount' => $p['amount'],
                'refunded_amount' => '0.00', 'currency' => 'USD', 'status' => 'succeeded', 'verified_at' => $p['verified'], 'paid_at' => $p['paid_at'],
                'created' => min($p['paid_at'], $created), 'modified' => $this->nowUtc,
            ];
            $this->db->insertObject('#__jsm_payments', $pay, 'id');

            $this->insert('#__jsm_transactions', [
                'payment_id' => (int) $pay->id, 'order_id' => (int) $order->id, 'type' => 'charge', 'status' => 'succeeded', 'amount' => $p['amount'],
                'currency' => 'USD', 'provider' => $p['provider'], 'provider_reference' => $p['reference'] ?? $p['number'],
                'provider_response' => json_encode($p['response'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'note' => $note, 'created' => $p['paid_at'],
            ]);
        }

        $this->insert('#__jsm_subscription_history', [
            'subscription_id' => (int) $sub->id, 'action' => 'create', 'to_status' => $c['sub'], 'to_plan_id' => $plan['id'],
            'end_date_after' => $sub->end_date, 'order_id' => (int) $order->id, 'reason' => $note, 'actor_type' => 'system', 'created' => $created,
        ]);

        return ['payments' => $payments];
    }

    /** @param array<string, mixed> $row @return int the new auto-increment id */
    private function insert(string $table, array $row): int
    {
        $obj = (object) $row;
        $this->db->insertObject($table, $obj, 'id');

        return (int) ($obj->id ?? 0);
    }

    private function fail(int $id, string $message): void
    {
        $this->errors[] = "subscription #$id: $message";
    }

    // ------------------------------------------------------------------ receipts

    /** Collapses runs of whitespace and trims (J3 stored names such as "Abhijit  Visaria"). */
    private function squash(mixed $v, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $v)), 0, $max);
    }

    /** J3 receipt line: "Membership fee for N year(s) (Y1 - Y2)", "(Y2)" alone for one year. */
    private function receiptDescription(object $s): string
    {
        $years = max(1, (int) ($this->srcPlans[(int) $s->plan_id]->period_year ?? 1));
        $last  = (int) substr((string) $s->plan_end, 0, 4);

        return 'Membership fee for ' . $years . ' ' . ($years > 1 ? 'years' : 'year')
            . ' (' . ($years > 1 ? ($last - $years + 1) . ' - ' : '') . $last . ')';
    }

    private function importReceipts(): void
    {
        foreach (['receipts_imported', 'receipts_created_missing', 'receipts_skipped_existing', 'receipts_skipped_no_order', 'receipts_duplicates', 'receipts_without_payment'] as $k) {
            $this->stats[$k] = 0;
        }

        try {
            $this->atomic(function (): void {
                $this->importJ3Receipts();
                $this->createMissingReceipts();
                $this->syncReceiptSequence();
            });
        } catch (\Throwable $e) {
            $this->errors[] = 'receipts: ' . $e->getMessage();
        }
    }

    /** @return array<string, object> J3 order number => order row with first_payment_id */
    private function j3Orders(): array
    {
        $rows = [];

        foreach ($this->db->setQuery(
            'SELECT o.id, o.order_number, o.user_id, o.status, o.paid_at,'
            . ' (SELECT p.id FROM #__jsm_payments p WHERE p.order_id = o.id ORDER BY p.paid_at, p.id LIMIT 1) first_payment_id'
            . " FROM #__jsm_orders o WHERE o.order_number LIKE 'J3-%'"
        )->loadObjectList() as $r) {
            $rows[(string) $r->order_number] = $r;
        }

        return $rows;
    }

    private function importJ3Receipts(): void
    {
        $noPayment = [];
        $orders   = $this->j3Orders();
        $numbers  = array_flip($this->db->setQuery('SELECT receipt_number FROM #__jsm_receipts')->loadColumn());
        $orderHas = array_flip($this->db->setQuery("SELECT order_id FROM #__jsm_receipts WHERE source = 'j3'")->loadColumn());
        $payTaken = array_flip($this->db->setQuery('SELECT payment_id FROM #__jsm_receipts WHERE payment_id IS NOT NULL')->loadColumn());
        $seenRef  = [];

        foreach ($this->srcInvoices as $inv) {
            $ref   = trim((string) $inv->receipt_ref);
            $subId = (int) $inv->subscription_id;
            $order = $orders['J3-' . $subId] ?? null;
            $sub   = $this->srcSubById[$subId] ?? null;

            if ($order === null || $sub === null) {
                $this->stats['receipts_skipped_no_order']++;
                $this->notes[] = "J3 receipt $ref (subscription $subId) skipped: no JSM order J3-$subId";

                continue;
            }

            if (isset($seenRef[$ref])) {
                $this->stats['receipts_duplicates']++;
                $this->notes[] = "J3 receipt $ref appears more than once (invoice ids {$seenRef[$ref]} and {$inv->id}, subscription $subId); imported once";

                continue;
            }

            $seenRef[$ref] = (int) $inv->id;
            $orderId       = (int) $order->id;

            if (isset($numbers[$ref]) || isset($orderHas[$orderId])) {
                $this->stats['receipts_skipped_existing']++;

                continue;
            }

            $seq = (int) $ref;

            if ($seq <= 0) {
                $this->errors[] = "J3 receipt '$ref' (subscription $subId) has no numeric value";

                continue;
            }

            $paymentId = $order->first_payment_id !== null ? (int) $order->first_payment_id : null;

            if ($paymentId !== null && isset($payTaken[$paymentId])) {
                $this->notes[] = "J3 receipt $ref: payment #$paymentId already has another receipt; imported without a payment link";
                $paymentId     = null;
            }

            if ($paymentId === null) {
                $this->stats['receipts_without_payment']++;
                $noPayment[] = $ref;
            }

            $this->insert('#__jsm_receipts', [
                'receipt_number'    => $ref,
                'seq'               => $seq,
                'payment_id'        => $paymentId,
                'order_id'          => $orderId,
                'user_id'           => (int) $sub->user_id,
                'issued_on'         => (string) $inv->receipt_date,
                'source'            => 'j3',
                'payer_name'        => $this->squash($inv->receipt_name, 255),
                'payer_affiliation' => $this->squash($inv->receipt_affliation, 500),
                'payer_email'       => $this->squash($inv->receipt_email, 255),
                'payer_country'     => $this->squash($inv->receipt_country, 255),
                'description'       => $this->receiptDescription($sub),
                'amount'            => $this->money($sub->price),
                'currency'          => 'USD',
                'emailed_at'        => null,
                'created'           => $inv->create_date ?: $this->nowUtc,
            ]);

            $numbers[$ref]      = true;
            $orderHas[$orderId] = true;

            if ($paymentId !== null) {
                $payTaken[$paymentId] = true;
            }

            $this->stats['receipts_imported']++;
        }

        if ($noPayment !== []) {
            $this->notes[] = \count($noPayment) . ' J3 receipts were imported without a payment link (their J3 subscription has no payment in JSM, e.g. a failed or rejected one): ' . implode(', ', $noPayment);
        }
    }

    /** Paid J3 orders without any receipt get a new number, in J3 subscription id order (J3's createInvoice data). */
    private function createMissingReceipts(): void
    {
        $missing = $this->db->setQuery(
            'SELECT o.id, o.order_number, o.user_id, o.paid_at,'
            . ' (SELECT p.id FROM #__jsm_payments p WHERE p.order_id = o.id ORDER BY p.paid_at, p.id LIMIT 1) first_payment_id'
            . " FROM #__jsm_orders o WHERE o.order_number LIKE 'J3-%' AND o.status = 'paid'"
            . ' AND NOT EXISTS (SELECT 1 FROM #__jsm_receipts r WHERE r.order_id = o.id)'
        )->loadObjectList();

        usort($missing, static fn (object $a, object $b): int => (int) substr((string) $a->order_number, 3) <=> (int) substr((string) $b->order_number, 3));

        if ($missing === []) {
            return;
        }

        $created = [];
        $taken   = array_flip($this->db->setQuery('SELECT payment_id FROM #__jsm_receipts WHERE payment_id IS NOT NULL')->loadColumn());

        foreach ($missing as $o) {
            $subId = (int) substr((string) $o->order_number, 3);
            $sub   = $this->srcSubById[$subId] ?? null;

            if ($sub === null) {
                continue;
            }

            [$seq, $number] = $this->nextReceiptNumber();
            $uid     = (int) $o->user_id;
            $profile = $this->src->setQuery('SELECT firstname, secondname, lastname, institution_affiliate_2, country_of_citizenship_2 FROM #__jsn_users WHERE id = ' . $uid)->loadObject();
            $user    = $this->db->setQuery('SELECT name, email FROM #__users WHERE id = ' . $uid)->loadObject();
            $name    = $profile ? $this->squash($profile->firstname . ' ' . $profile->secondname . ' ' . $profile->lastname, 255) : '';
            $paidAt  = $o->paid_at !== null ? new \DateTimeImmutable((string) $o->paid_at, $this->utc) : new \DateTimeImmutable($this->nowUtc, $this->utc);
            $payId   = $o->first_payment_id !== null && !isset($taken[(int) $o->first_payment_id]) ? (int) $o->first_payment_id : null;

            $this->insert('#__jsm_receipts', [
                'receipt_number'    => $number,
                'seq'               => $seq,
                'payment_id'        => $payId,
                'order_id'          => (int) $o->id,
                'user_id'           => $uid,
                'issued_on'         => $paidAt->setTimezone($this->siteTz)->format('Y-m-d'),
                'source'            => 'j3',
                'payer_name'        => $name !== '' ? $name : $this->squash($user->name ?? '', 255),
                'payer_affiliation' => $profile ? $this->squash($profile->institution_affiliate_2, 500) : '',
                'payer_email'       => $this->squash($user->email ?? '', 255),
                'payer_country'     => $profile ? $this->squash($profile->country_of_citizenship_2, 255) : '',
                'description'       => $this->receiptDescription($sub),
                'amount'            => $this->money($sub->price),
                'currency'          => 'USD',
                'emailed_at'        => null,
                'created'           => $this->nowUtc,
            ]);

            if ($payId !== null) {
                $taken[$payId] = true;
            }

            $created[] = "$subId=$number";
            $this->stats['receipts_created_missing']++;
        }

        $this->notes[] = 'Paid J3 subscriptions without a J3 receipt got new receipt numbers (J3 subscription id=receipt number): ' . implode(', ', $created);
    }

    /** Next number from the 'receipt' counter (row locked FOR UPDATE, never below the highest existing seq). @return array{0:int,1:string} */
    private function nextReceiptNumber(): array
    {
        $this->db->setQuery("INSERT IGNORE INTO #__jsm_sequences (name, value) VALUES ('receipt', 0)")->execute();
        $last = (int) $this->db->setQuery("SELECT value FROM #__jsm_sequences WHERE name = 'receipt' FOR UPDATE")->loadResult();
        $max  = (int) $this->db->setQuery('SELECT COALESCE(MAX(seq), 0) FROM #__jsm_receipts WHERE series = \'membership\'')->loadResult();
        $next = max($last, $max) + 1;
        $this->db->setQuery("UPDATE #__jsm_sequences SET value = $next WHERE name = 'receipt'")->execute();

        return [$next, sprintf('%06d', $next)];
    }

    private function syncReceiptSequence(): void
    {
        $max = (int) $this->db->setQuery('SELECT COALESCE(MAX(seq), 0) FROM #__jsm_receipts WHERE series = \'membership\'')->loadResult();
        $this->db->setQuery(
            "INSERT INTO #__jsm_sequences (name, value) VALUES ('receipt', $max) ON DUPLICATE KEY UPDATE value = GREATEST(value, $max)"
        )->execute();
    }

    // ------------------------------------------------------------------ group sync

    private function syncGroups(): void
    {
        $users = [];

        foreach ($this->srcSubs as $s) {
            if (isset($this->users[(int) $s->user_id])) {
                $users[(int) $s->user_id] = true;
            }
        }

        ksort($users);
        $changed = 0;

        foreach (array_keys($users) as $uid) {
            try {
                $r = $this->tx->run(fn (): array => $this->groups->syncUser($uid, 'system', null));
            } catch (\Throwable $e) {
                $this->errors[] = "group sync user #$uid: " . $e->getMessage();

                continue;
            }

            foreach ($r['added'] as $g) {
                $this->bump('groups_added', (string) $g);
            }

            foreach ($r['removed'] as $g) {
                $this->bump('groups_removed', (string) $g);
            }

            $changed += $r['added'] !== [] || $r['removed'] !== [] ? 1 : 0;
        }

        $this->stats['group_users_synced']  = \count($users);
        $this->stats['group_users_changed'] = $changed;
    }

    // ------------------------------------------------------------------ reporting

    private function out(string $line): void
    {
        echo $line, PHP_EOL;
    }

    private function kv(string $group, string $title): void
    {
        $this->out($title);
        $data = $this->stats[$group] ?? [];

        if ($data === []) {
            $this->out('  (none)');
        }

        ksort($data);

        foreach ($data as $k => $v) {
            $this->out(sprintf('  %-48s %s', $k, \is_float($v) ? number_format($v, 2, '.', ',') : (string) $v));
        }
    }

    private function report(): void
    {
        $st = $this->stats;
        $this->out('');
        $this->out('=== REPORT ===');
        $this->out("Source: {$st['src_plans']} plans, {$st['src_subs']} subscriptions");
        $this->out("Plans:    created {$st['plans_created']}, skipped (already imported) {$st['plans_skipped']}, fixed expiry set on existing {$st['plans_fixed_end_set']}");
        $this->out("Members:  created {$st['members_created']}, skipped (already existed) {$st['members_skipped']}");
        $this->out("Payment methods created: {$st['methods_created']}");
        $this->out(sprintf(
            '2C2P evidence: %d v4 success rows + %d v3 success rows -> %d distinct tranRef; unusable %d, conflicts %d',
            $st['2c2p_success_rows_v4'],
            $st['2c2p_success_rows_v3'],
            $st['2c2p_distinct_tranref'],
            $st['2c2p_unusable_rows'],
            $st['2c2p_tranref_conflicts']
        ));

        $this->kv('sub_map', 'Subscriptions created, J3 status -> JSM status:');
        $this->kv('created_orders', 'Orders created by status:');
        $this->kv('created_payments', 'Payments created by provider:');
        $this->kv('created_payments_usd', 'Payments created, total USD by provider:');
        $this->out('  total USD: ' . number_format(array_sum($this->stats['created_payments_usd'] ?? []), 2, '.', ','));

        $missing = $this->stats['skipped_missing_user'] ?? [];
        $this->out('Skipped:');
        $this->out('  user missing in #__users: ' . \count($missing) . ($missing === [] ? '' : ' (subscription ids: ' . implode(', ', $missing) . ')'));
        $this->out('  already imported (order J3-<id> exists): ' . ($this->stats['skipped']['already_imported'] ?? 0));

        $this->kv('created', 'Other counters:');

        $this->out(sprintf(
            'Receipts: %d imported from J3, %d created for paid subscriptions without one, %d skipped (already there), %d skipped (no JSM order), %d duplicate J3 numbers, %d without payment link',
            $st['receipts_imported'] ?? 0,
            $st['receipts_created_missing'] ?? 0,
            $st['receipts_skipped_existing'] ?? 0,
            $st['receipts_skipped_no_order'] ?? 0,
            $st['receipts_duplicates'] ?? 0,
            $st['receipts_without_payment'] ?? 0
        ));

        $multi = $this->db->setQuery(
            "SELECT s.user_id, COUNT(*) c FROM #__jsm_subscriptions s JOIN #__jsm_orders o ON o.subscription_id = s.id AND o.order_number LIKE 'J3-%'"
            . " WHERE s.status = 'active' GROUP BY s.user_id HAVING c > 1 ORDER BY s.user_id"
        )->loadObjectList();
        $this->out('Users with more than one active JSM subscription (imported): ' . \count($multi)
            . ($multi === [] ? '' : ' (user ids: ' . implode(', ', array_slice(array_map(fn ($r) => $r->user_id, $multi), 0, 40)) . (\count($multi) > 40 ? ', ...' : '') . ')'));

        $this->out('State of imported data in the target (including earlier runs):');

        foreach ($this->db->setQuery("SELECT s.status ss, o.status os, COUNT(*) c FROM #__jsm_orders o JOIN #__jsm_subscriptions s ON s.id = o.subscription_id WHERE o.order_number LIKE 'J3-%' GROUP BY 1, 2 ORDER BY 1, 2")->loadObjectList() as $r) {
            $this->out("  subscription {$r->ss} / order {$r->os}: {$r->c}");
        }

        foreach ($this->db->setQuery("SELECT p.provider, COUNT(*) c, SUM(p.amount) a FROM #__jsm_payments p JOIN #__jsm_orders o ON o.id = p.order_id WHERE o.order_number LIKE 'J3-%' GROUP BY 1 ORDER BY 1")->loadObjectList() as $r) {
            $this->out(sprintf('  payments %-14s %5d  USD %s', $r->provider, $r->c, number_format((float) $r->a, 2, '.', ',')));
        }

        $this->out('Group sync (' . $this->stats['group_users_synced'] . ' members synced, ' . $this->stats['group_users_changed'] . ' changed):');

        foreach (['groups_added' => 'added to', 'groups_removed' => 'removed from'] as $key => $label) {
            $data = $this->stats[$key] ?? [];

            if ($data === []) {
                $this->out("  users $label any group: 0");
            }

            ksort($data);

            foreach ($data as $gid => $n) {
                $this->out("  users $label group $gid: $n");
            }
        }

        if ($this->notes !== []) {
            $this->out('Notes (' . \count($this->notes) . '):');

            foreach (\array_slice($this->notes, 0, 60) as $n) {
                $this->out('  - ' . $n);
            }

            if (\count($this->notes) > 60) {
                $this->out('  ... ' . (\count($this->notes) - 60) . ' more');
            }
        }

        $this->out('Errors: ' . \count($this->errors));

        foreach ($this->errors as $e) {
            $this->out('  ! ' . $e);
        }
    }

    // ------------------------------------------------------------------ verify

    public function verify(string $suffix = ''): bool
    {
        $this->out('');
        $this->out('=== VERIFY ' . $suffix . ' ===');

        $rows = [];

        foreach ($this->db->setQuery(
            "SELECT o.order_number, o.status ostatus, s.status sstatus, s.end_date, o.user_id FROM #__jsm_orders o JOIN #__jsm_subscriptions s ON s.id = o.subscription_id WHERE o.order_number LIKE 'J3-%'"
        )->loadObjectList() as $r) {
            $rows[(string) $r->order_number] = $r;
        }

        $problems  = [];
        $accounted = $missing = $activeChecked = 0;
        $users     = [];

        foreach ($this->srcSubs as $s) {
            $id = (int) $s->id;

            if (!isset($this->users[(int) $s->user_id])) {
                $missing++;

                continue;
            }

            $r = $rows['J3-' . $id] ?? null;

            if ($r === null) {
                $problems[] = "J3 subscription #$id has no JSM order J3-$id";

                continue;
            }

            $accounted++;
            $users[(int) $s->user_id] = true;
            $c = $this->classify($s);

            if ($r->sstatus !== $c['sub'] || $r->ostatus !== $c['order']) {
                $problems[] = "J3-$id: expected subscription {$c['sub']} / order {$c['order']}, found {$r->sstatus} / {$r->ostatus}";
            }

            if ((string) $s->status === 'active' && (string) $s->plan_end >= $this->today) {
                $activeChecked++;
                $expected = $this->endUtc($s);

                if ($r->sstatus !== 'active' || (string) $r->end_date !== $expected) {
                    $problems[] = "J3-$id: active J3 subscription expected active ending $expected UTC, found {$r->sstatus} ending {$r->end_date}";
                }
            }
        }

        $total = \count($this->srcSubs);
        $this->out("[" . ($accounted + $missing === $total ? 'ok' : 'FAIL') . "] J3 rows accounted for: $accounted imported + $missing skipped (user missing) = " . ($accounted + $missing) . " of $total");

        if ($accounted + $missing !== $total) {
            $problems[] = 'not every J3 row is accounted for';
        }

        $this->out("[info] active J3 rows with plan_end >= {$this->today} checked: $activeChecked");

        $unpaid = $this->db->setQuery(
            "SELECT o.order_number FROM #__jsm_orders o WHERE o.order_number LIKE 'J3-%' AND o.status = 'paid'"
            . " AND NOT EXISTS (SELECT 1 FROM #__jsm_payments p WHERE p.order_id = o.id AND p.status = 'succeeded')"
        )->loadColumn();
        $this->out('[' . ($unpaid === [] ? 'ok' : 'FAIL') . '] every paid imported order has a succeeded payment' . ($unpaid === [] ? '' : ': ' . implode(', ', \array_slice($unpaid, 0, 10))));

        foreach ($unpaid as $n) {
            $problems[] = "paid order $n has no succeeded payment";
        }

        $have      = array_flip($this->db->setQuery('SELECT receipt_number FROM #__jsm_receipts')->loadColumn());
        $noReceipt = [];

        foreach ($this->srcInvoices as $inv) {
            if (isset($rows['J3-' . (int) $inv->subscription_id]) && !isset($have[trim((string) $inv->receipt_ref)])) {
                $noReceipt[] = trim((string) $inv->receipt_ref);
            }
        }

        $this->out('[' . ($noReceipt === [] ? 'ok' : 'FAIL') . '] every J3 receipt number exists in #__jsm_receipts (' . \count($this->srcInvoices) . ' J3 rows, duplicates count once)'
            . ($noReceipt === [] ? '' : ': ' . implode(', ', \array_slice($noReceipt, 0, 10))));

        foreach ($noReceipt as $n) {
            $problems[] = "J3 receipt $n is missing in JSM";
        }

        $paidNoReceipt = $this->db->setQuery(
            "SELECT o.order_number FROM #__jsm_orders o WHERE o.order_number LIKE 'J3-%' AND o.status = 'paid'"
            . ' AND NOT EXISTS (SELECT 1 FROM #__jsm_receipts r WHERE r.order_id = o.id)'
        )->loadColumn();
        $this->out('[' . ($paidNoReceipt === [] ? 'ok' : 'FAIL') . '] every paid J3 order has a receipt' . ($paidNoReceipt === [] ? '' : ': ' . implode(', ', \array_slice($paidNoReceipt, 0, 10))));

        foreach ($paidNoReceipt as $n) {
            $problems[] = "paid order $n has no receipt";
        }

        $drift = 0;

        foreach (array_keys($users) as $uid) {
            $p = $this->groups->preview($uid);

            if ($p['added'] !== [] || $p['removed'] !== []) {
                $drift++;

                if ($drift <= 10) {
                    $problems[] = "user #$uid groups out of sync: would add [" . implode(',', $p['added']) . '] remove [' . implode(',', $p['removed']) . ']';
                }
            }
        }

        $this->out('[' . ($drift === 0 ? 'ok' : 'FAIL') . '] imported members are exactly in their plan groups (' . \count($users) . " members checked, $drift drifted)");

        if ($drift > 10) {
            $problems[] = "$drift users with group drift in total";
        }

        $unmanaged = (int) $this->db->setQuery(
            'SELECT COUNT(DISTINCT m.user_id) FROM #__user_usergroup_map m WHERE m.group_id IN (SELECT group_id FROM #__jsm_plan_usergroups)'
            . ' AND m.user_id NOT IN (SELECT user_id FROM #__jsm_members)'
        )->loadResult();
        $this->out("[info] users in plan groups without a JSM member row (not touched): $unmanaged");

        foreach ($problems as $p) {
            $this->out('  ! ' . $p);
        }

        $ok = $problems === [] && $this->errors === [];
        $this->out('VERIFY RESULT: ' . ($ok ? 'PASS' : 'FAIL'));

        return $ok;
    }

    private function notificationCount(): int
    {
        return (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jsm_notifications')->loadResult();
    }
}

// ---------------------------------------------------------------------- entry point

$opt = getopt('', ['site:', 'src-host:', 'src-db:', 'src-user:', 'src-pass:', 'src-prefix:', 'today:', 'dry-run', 'only-verify', 'help']);

if (isset($opt['help']) || !isset($opt['site'], $opt['src-db'], $opt['src-user'])) {
    fwrite(STDERR, "Usage: php migrate.php --site=<J6 path> --src-host=localhost --src-db=<db> --src-user=<user> [--src-pass=<pw> | env MIGRATE_SRC_PASS]\n"
        . "                      --src-prefix=v4um0_ [--dry-run] [--today=YYYY-MM-DD] [--only-verify]\n");
    exit(isset($opt['help']) ? 0 : 1);
}

$site = (string) $opt['site'];

if (stripos(str_replace('\\', '/', $site), 'asianpa-j6') !== false) {
    fwrite(STDERR, "Refusing to run against asianpa-j6\n");
    exit(1);
}

$today = isset($opt['today']) ? (string) $opt['today'] : null;

if ($today !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) {
    fwrite(STDERR, "--today must be YYYY-MM-DD\n");
    exit(1);
}

bootJoomla($site);

$app    = Factory::getApplication();
$target = Factory::getContainer()->get(DatabaseInterface::class);

/** @var DatabaseDriver $target */
$srcPass = isset($opt['src-pass']) ? (string) $opt['src-pass'] : (string) (getenv('MIGRATE_SRC_PASS') ?: '');
$srcDb   = (string) $opt['src-db'];

if (strcasecmp($srcDb, (string) $app->get('db')) === 0 || strcasecmp($srcDb, 'asianpa_j6') === 0) {
    fwrite(STDERR, "Refusing: source database must not be the target site's database or asianpa_j6\n");
    exit(1);
}

$source = (new DatabaseFactory())->getDriver('mysqli', [
    'host'     => (string) ($opt['src-host'] ?? 'localhost'),
    'user'     => (string) $opt['src-user'],
    'password' => $srcPass,
    'database' => $srcDb,
    'prefix'   => (string) ($opt['src-prefix'] ?? 'jos_'),
]);
$source->connect();
// Belt and braces: every transaction on the source connection is read-only, so a bug cannot write to it.
$source->setQuery('SET SESSION TRANSACTION READ ONLY')->execute();

/** @var \Jsm\Component\Jsm\Administrator\Extension\JsmComponent $component */
$component = $app->bootComponent('com_jsm');
$services  = $component->getServices();

$migration = new Migration($target, $source, $services, isset($opt['dry-run']), (string) $app->get('offset', 'UTC'), $today);

try {
    $code = $migration->run(isset($opt['only-verify']));
} catch (\Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $code = 3;
}

exit($code);
