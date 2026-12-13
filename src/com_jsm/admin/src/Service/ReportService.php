<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Countries;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\MemberStatus;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Joomla\Database\DatabaseInterface;

/**
 * Administrator reports and CSV exports, read-only, computed from live tables.
 *
 * Revenue follows the one definition used everywhere in JSM: SUM(amount - refunded_amount) of payments that
 * were paid (succeeded, partially refunded or refunded), in their own currency, dated by `paid_at`. Gross is the
 * amount paid, refunds are the refunded part of those same payments, net = gross - refunds. Currencies are never
 * added together. Periods are calendar days or months in the site time zone; the range is inclusive of both
 * dates the administrator picked.
 *
 * That revenue is membership revenue: donations are not in it (nor in the refund and payment-status figures) and
 * have totals and exports of their own. The raw ledger exports (payments, refunds, orders) list everything.
 */
final class ReportService
{
    public const MAX_DAYS = 3660;

    public const GRANULARITIES = ['day', 'month'];

    /** Export type => file name part. */
    public const EXPORTS = [
        'revenue'       => 'revenue',
        'plans'         => 'revenue-by-plan',
        'methods'       => 'revenue-by-method',
        'payments'      => 'payments',
        'refunds'       => 'refunds',
        'orders'        => 'orders',
        'subscriptions' => 'subscriptions',
        'donations'     => 'donations',
        'donations-by-period' => 'donations-by-period',
        'members-by-country' => 'members-by-country',
        'member-list'   => 'member-list',
    ];

    /** Exports that show the members as they are now: they take a scope and ignore the date range. */
    public const SNAPSHOT_EXPORTS = ['members-by-country', 'member-list'];

    /** Which members the snapshot covers; the first is the default. */
    public const SCOPES = ['current', 'all'];

    private const PAGE = 1000;

    /** @param string $countryField name of the user custom field holding the member's country */
    public function __construct(private readonly DatabaseInterface $db, private readonly string $countryField = 'country_of_citizenship')
    {
    }

    /** The requested scope, or "current" for anything unknown. */
    public static function scope(string $scope): string
    {
        return \in_array($scope, self::SCOPES, true) ? $scope : self::SCOPES[0];
    }

    /**
     * Inclusive local-date range ("2026-12-01" … "2026-12-31") converted to a UTC half-open range.
     *
     * @throws ValidationException
     */
    public static function range(string $from, string $to, \DateTimeZone $zone): DateRange
    {
        $start = self::localDate($from, $zone);
        $end   = self::localDate($to, $zone);

        if ($start === null || $end === null) {
            throw new ValidationException(['date' => 'COM_JSM_ERROR_REPORT_DATE']);
        }

        if ($end < $start) {
            throw new ValidationException(['date' => 'COM_JSM_ERROR_REPORT_RANGE']);
        }

        if ($start->diff($end)->days >= self::MAX_DAYS) {
            throw new ValidationException(['date' => 'COM_JSM_ERROR_REPORT_TOO_LONG']);
        }

        $utc = new \DateTimeZone('UTC');

        return new DateRange($start->setTimezone($utc), $end->modify('+1 day')->setTimezone($utc));
    }

    /** @return array{0: string, 1: string} first day of the current month and today, local dates */
    public static function defaultDates(\DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        $local = $now->setTimezone($zone);

        return [$local->format('Y-m-01'), $local->format('Y-m-d')];
    }

    // ------------------------------------------------------------------ revenue

    /** @return list<array{currency: string, payments: int, gross: string, refunded: string, net: string}> */
    public function revenue(DateRange $range): array
    {
        $rows = $this->db->setQuery(
            'SELECT p.currency, COUNT(*) AS payments, SUM(p.amount) AS gross, SUM(p.refunded_amount) AS refunded'
            . ' FROM #__jsm_payments p WHERE ' . $this->paidIn($range)
            . ' GROUP BY p.currency ORDER BY p.currency'
        )->loadObjectList();

        return array_map(fn (object $r): array => ['currency' => (string) $r->currency, 'payments' => (int) $r->payments] + self::money($r), $rows);
    }

    /**
     * Revenue per day or month in the site time zone, every period of the range present for each currency.
     *
     * @return list<array{period: string, currency: string, payments: int, gross: string, refunded: string, net: string}>
     */
    public function revenueByPeriod(DateRange $range, \DateTimeZone $zone, string $granularity): array
    {
        return $this->byPeriod(
            'SELECT p.paid_at, p.currency, p.amount, p.refunded_amount FROM #__jsm_payments p WHERE ' . $this->paidIn($range),
            $range,
            $zone,
            $granularity
        );
    }

    /**
     * Donations paid in the range. Gross, refunds and net follow the revenue definition above; the average is per
     * donation, before refunds.
     *
     * @return array{currency: string, count: int, donors: int, gross: string, refunded: string, net: string, average: string}
     */
    public function donationTotals(DateRange $range): array
    {
        $row = $this->db->setQuery(
            'SELECT COUNT(*) AS n, COUNT(DISTINCT dn.user_id) AS donors, COALESCE(SUM(p.amount), 0) AS gross,'
            . ' COALESCE(SUM(p.refunded_amount), 0) AS refunded'
            . ' FROM #__jsm_donations dn JOIN #__jsm_payments p ON p.id = dn.payment_id WHERE ' . $this->paid($range)
        )->loadObject();
        $count = (int) $row->n;
        $money = self::money($row);

        return ['currency' => DonationService::CURRENCY, 'count' => $count, 'donors' => (int) $row->donors] + $money
            + ['average' => self::decimal($count === 0 ? 0 : (int) round(self::minor($money['gross']) / $count))];
    }

    /** @return list<array{period: string, currency: string, payments: int, gross: string, refunded: string, net: string}> */
    public function donationsByPeriod(DateRange $range, \DateTimeZone $zone, string $granularity): array
    {
        return $this->byPeriod(
            'SELECT p.paid_at, p.currency, p.amount, p.refunded_amount FROM #__jsm_donations dn'
            . ' JOIN #__jsm_payments p ON p.id = dn.payment_id WHERE ' . $this->paid($range),
            $range,
            $zone,
            $granularity
        );
    }

    /**
     * Sums rows of (paid_at, currency, amount, refunded_amount) per period.
     *
     * @return list<array{period: string, currency: string, payments: int, gross: string, refunded: string, net: string}>
     */
    private function byPeriod(string $sql, DateRange $range, \DateTimeZone $zone, string $granularity): array
    {
        if (!\in_array($granularity, self::GRANULARITIES, true)) {
            throw new ValidationException(['granularity' => 'COM_JSM_ERROR_REPORT_GRANULARITY']);
        }

        $format  = $granularity === 'day' ? 'Y-m-d' : 'Y-m';
        $periods = [];

        for ($at = $range->start->setTimezone($zone); $at < $range->end; $at = $at->modify($granularity === 'day' ? '+1 day' : 'first day of next month')->setTime(0, 0)) {
            $periods[$at->format($format)] = true;
        }

        /** @var array<string, array<string, array{int, int, int}>> $buckets currency => period => [payments, gross, refunded] (minor units) */
        $buckets = [];
        $utc     = new \DateTimeZone('UTC');
        $rows    = $this->db->setQuery($sql)->loadRowList();

        foreach ($rows as [$paidAt, $currency, $amount, $refunded]) {
            $period = (new \DateTimeImmutable((string) $paidAt, $utc))->setTimezone($zone)->format($format);
            [$count, $gross, $back] = $buckets[(string) $currency][$period] ?? [0, 0, 0];
            $buckets[(string) $currency][$period] = [$count + 1, $gross + self::minor((string) $amount), $back + self::minor((string) $refunded)];
        }

        ksort($buckets);
        $out = [];

        foreach ($buckets as $currency => $byPeriod) {
            foreach (array_keys($periods) as $period) {
                [$count, $gross, $refunded] = $byPeriod[$period] ?? [0, 0, 0];
                $out[] = [
                    'period'   => (string) $period,
                    'currency' => (string) $currency,
                    'payments' => $count,
                    'gross'    => self::decimal($gross),
                    'refunded' => self::decimal($refunded),
                    'net'      => self::decimal($gross - $refunded),
                ];
            }
        }

        return $out;
    }

    /**
     * Revenue per plan (the plan of the order's item at the time of sale; one item per order).
     *
     * @return list<array{plan_id: int, plan: string, currency: string, payments: int, gross: string, refunded: string, net: string}>
     */
    public function revenueByPlan(DateRange $range): array
    {
        $rows = $this->db->setQuery(
            'SELECT i.plan_id, MAX(COALESCE(pl.title, i.plan_title)) AS plan, p.currency, COUNT(*) AS payments,'
            . ' SUM(p.amount) AS gross, SUM(p.refunded_amount) AS refunded'
            . ' FROM #__jsm_payments p'
            . ' JOIN (SELECT order_id, MIN(id) AS item_id FROM #__jsm_order_items GROUP BY order_id) fi ON fi.order_id = p.order_id'
            . ' JOIN #__jsm_order_items i ON i.id = fi.item_id'
            . ' LEFT JOIN #__jsm_plans pl ON pl.id = i.plan_id'
            . ' WHERE ' . $this->paidIn($range)
            . ' GROUP BY i.plan_id, p.currency ORDER BY SUM(p.amount - p.refunded_amount) DESC, i.plan_id'
        )->loadObjectList();

        return array_map(fn (object $r): array => ['plan_id' => (int) $r->plan_id, 'plan' => (string) $r->plan, 'currency' => (string) $r->currency, 'payments' => (int) $r->payments] + self::money($r), $rows);
    }

    /** @return list<array{provider: string, method: string, currency: string, payments: int, gross: string, refunded: string, net: string}> */
    public function revenueByMethod(DateRange $range): array
    {
        $rows = $this->db->setQuery(
            'SELECT p.provider, MAX(COALESCE(m.title, p.provider)) AS method, p.currency, COUNT(*) AS payments,'
            . ' SUM(p.amount) AS gross, SUM(p.refunded_amount) AS refunded'
            . ' FROM #__jsm_payments p LEFT JOIN #__jsm_payment_methods m ON m.id = p.payment_method_id'
            . ' WHERE ' . $this->paidIn($range)
            . ' GROUP BY p.provider, p.currency ORDER BY p.provider, p.currency'
        )->loadObjectList();

        return array_map(fn (object $r): array => ['provider' => (string) $r->provider, 'method' => (string) $r->method, 'currency' => (string) $r->currency, 'payments' => (int) $r->payments] + self::money($r), $rows);
    }

    /**
     * Refunds actually made in the range (cash view: dated by the refund, not by the original payment).
     *
     * @return list<array{currency: string, refunds: int, amount: string}>
     */
    public function refundsMade(DateRange $range): array
    {
        $rows = $this->db->setQuery(
            "SELECT t.currency, COUNT(*) AS refunds, SUM(t.amount) AS amount FROM #__jsm_transactions t WHERE t.type = 'refund' AND t.status = 'succeeded'"
            . ' AND ' . $this->between('t.created', $range) . ' AND ' . self::notDonation('t.order_id') . ' GROUP BY t.currency ORDER BY t.currency'
        )->loadObjectList();

        return array_map(static fn (object $r): array => ['currency' => (string) $r->currency, 'refunds' => (int) $r->refunds, 'amount' => self::decimal(self::minor((string) $r->amount))], $rows);
    }

    // ------------------------------------------------------------------ payments, subscriptions, members

    /**
     * Payments created in the range by status (every status, not only paid ones).
     *
     * @return list<array{status: string, currency: string, payments: int, amount: string}>
     */
    public function paymentsByStatus(DateRange $range): array
    {
        $rows = $this->db->setQuery(
            'SELECT p.status, p.currency, COUNT(*) AS payments, SUM(p.amount) AS amount FROM #__jsm_payments p WHERE '
            . $this->between('p.created', $range) . ' AND ' . self::notDonation('p.order_id') . ' GROUP BY p.status, p.currency ORDER BY p.status, p.currency'
        )->loadObjectList();

        return array_map(static fn (object $r): array => ['status' => (string) $r->status, 'currency' => (string) $r->currency, 'payments' => (int) $r->payments, 'amount' => self::decimal(self::minor((string) $r->amount))], $rows);
    }

    /**
     * Lifecycle events recorded in the range.
     *
     * @return array{activated: int, renewed: int, upgraded: int, downgraded: int, cancelled: int, grace: int, expired: int, suspended: int}
     */
    public function subscriptionMovement(DateRange $range): array
    {
        $map = [
            SubscriptionHistory::ACTIVATE  => 'activated',
            SubscriptionHistory::RENEW     => 'renewed',
            SubscriptionHistory::UPGRADE   => 'upgraded',
            SubscriptionHistory::DOWNGRADE => 'downgraded',
            SubscriptionHistory::CANCEL    => 'cancelled',
            SubscriptionHistory::GRACE     => 'grace',
            SubscriptionHistory::EXPIRE    => 'expired',
            SubscriptionHistory::SUSPEND   => 'suspended',
        ];
        $out  = array_fill_keys(array_values($map), 0);
        $rows = $this->db->setQuery(
            'SELECT h.action, COUNT(*) AS n FROM #__jsm_subscription_history h WHERE ' . $this->between('h.created', $range)
            . ' AND h.action IN (' . implode(',', array_map([$this->db, 'quote'], array_keys($map))) . ') GROUP BY h.action'
        )->loadObjectList();

        foreach ($rows as $r) {
            $out[$map[(string) $r->action]] = (int) $r->n;
        }

        return $out;
    }

    /**
     * Current subscriptions per plan (a snapshot, not limited to the range).
     *
     * @return list<array{plan_id: int, plan: string, active: int, grace: int, automatic: int, auto_renew: int, pending: int}>
     */
    public function subscriptionsByPlan(): array
    {
        $rows = $this->db->setQuery(
            "SELECT s.plan_id, MAX(COALESCE(pl.title, CONCAT('#', s.plan_id))) AS plan,"
            . " SUM(s.status = 'active') AS active, SUM(s.status = 'grace') AS grace,"
            . " SUM(s.status IN ('active', 'grace') AND s.auto_renew_status = 'active') AS auto_renew,"
            . " SUM(s.status IN ('active', 'grace') AND s.auto_renew_status = 'active' AND s.provider_token_ref IS NOT NULL) AS automatic,"
            . " SUM(s.status = 'pending') AS pending"
            . ' FROM #__jsm_subscriptions s LEFT JOIN #__jsm_plans pl ON pl.id = s.plan_id'
            . " WHERE s.status IN ('active', 'grace', 'pending') GROUP BY s.plan_id ORDER BY SUM(s.status IN ('active', 'grace')) DESC, s.plan_id"
        )->loadObjectList();

        return array_map(static fn (object $r): array => [
            'plan_id' => (int) $r->plan_id, 'plan' => (string) $r->plan, 'active' => (int) $r->active, 'grace' => (int) $r->grace,
            'automatic' => (int) $r->automatic, 'auto_renew' => (int) $r->auto_renew, 'pending' => (int) $r->pending,
        ], $rows);
    }

    /** @return array{total: int, suspended: int, entitled: int, new: int, paying: int} */
    public function members(DateRange $range): array
    {
        $entitled = implode(',', array_map([$this->db, 'quote'], SubscriptionStatus::entitledValues()));
        $paid     = implode(',', array_map([$this->db, 'quote'], self::paidStatuses()));
        $row      = $this->db->setQuery(
            'SELECT COUNT(*) AS total, SUM(m.status = ' . $this->db->quote('suspended') . ') AS suspended,'
            . ' SUM(' . $this->between('m.created', $range) . ') AS new_members,'
            . ' SUM(EXISTS (SELECT 1 FROM #__jsm_subscriptions s WHERE s.member_id = m.id AND s.status IN (' . $entitled . '))) AS entitled,'
            . ' SUM(EXISTS (SELECT 1 FROM #__jsm_payments p JOIN #__jsm_orders o ON o.id = p.order_id WHERE o.member_id = m.id AND p.status IN (' . $paid . ') AND '
            . $this->between('p.paid_at', $range) . ')) AS paying'
            . ' FROM #__jsm_members m'
        )->loadObject();

        return [
            'total'     => (int) ($row->total ?? 0),
            'suspended' => (int) ($row->suspended ?? 0),
            'entitled'  => (int) ($row->entitled ?? 0),
            'new'       => (int) ($row->new_members ?? 0),
            'paying'    => (int) ($row->paying ?? 0),
        ];
    }

    // ------------------------------------------------------------------ members by country and type

    /**
     * One row per member as things are now. "current": active accounts with an active or in-grace subscription.
     * "all": everyone with a subscription of any status, except deleted accounts.
     *
     * Each member appears once, under one subscription: of the entitled ones the lifetime one, else the one that
     * ends last; with none entitled ("all" only), the newest. The member type is the category of that
     * subscription's plan (0 and '' for none). The country is the custom field's value: the English name when
     * recognised (`country_code` set), else the text as typed, or '' when there is none.
     *
     * Sorted by country (recognised by name, then unrecognised, then none), type title (none last), member id.
     *
     * @return list<array{member_id: int, user_id: int, name: string, username: string, email: string, country_code: string, country: string, type_id: int, type: string, plan: string, status: string, member_status: string, end_date: ?string, created: string}>
     */
    public function memberList(string $scope = 'current'): array
    {
        $entitled = implode(',', array_map([$this->db, 'quote'], SubscriptionStatus::entitledValues()));
        $isLive   = 's.status IN (' . $entitled . ')';
        $where    = self::scope($scope) === 'all'
            ? 'm.status <> ' . $this->db->quote(MemberStatus::UserDeleted->value)
            : $isLive . ' AND m.status = ' . $this->db->quote(MemberStatus::Active->value);

        $rows = $this->db->setQuery(
            'SELECT s.member_id, m.user_id, s.status, s.end_date, COALESCE(pl.title, CONCAT(\'#\', s.plan_id)) AS plan,'
            . ' COALESCE(c.id, 0) AS type_id, c.title AS type, m.status AS member_status, m.created, u.name, u.username, u.email'
            . ' FROM #__jsm_subscriptions s JOIN #__jsm_members m ON m.id = s.member_id'
            . ' LEFT JOIN #__jsm_plans pl ON pl.id = s.plan_id'
            . ' LEFT JOIN #__categories c ON c.id = pl.catid AND c.extension = ' . $this->db->quote('com_jsm')
            . ' LEFT JOIN #__users u ON u.id = m.user_id'
            . ' WHERE ' . $where
            // The first row of each member is the one that counts.
            . ' ORDER BY s.member_id, (' . $isLive . ') DESC,'
            . ' CASE WHEN ' . $isLive . ' THEN s.end_date IS NULL ELSE 0 END DESC,'
            . ' CASE WHEN ' . $isLive . ' THEN s.end_date END DESC, s.id DESC'
        )->loadObjectList();

        $values    = $this->fieldValues();
        $codes     = [];
        $countryAt = array_flip(array_keys(Countries::NAMES));
        $members   = [];
        $order     = [];

        foreach ($rows as $r) {
            $memberId = (int) $r->member_id;

            if (isset($members[$memberId])) {
                continue;
            }

            $raw  = trim(preg_replace('/\s+/u', ' ', $values[(int) $r->user_id] ?? '') ?? '');
            $code = $codes[$raw] ??= Countries::codeFor($raw) ?? '';

            $members[$memberId] = [
                'member_id'     => $memberId,
                'user_id'       => (int) $r->user_id,
                'name'          => (string) $r->name,
                'username'      => (string) $r->username,
                'email'         => (string) $r->email,
                'country_code'  => $code,
                'country'       => $code !== '' ? Countries::name($code) : $raw,
                'type_id'       => (int) $r->type_id,
                'type'          => (string) $r->type,
                'plan'          => (string) $r->plan,
                'status'        => (string) $r->status,
                'member_status' => (string) $r->member_status,
                'end_date'      => $r->end_date === null ? null : (string) $r->end_date,
                'created'       => (string) $r->created,
            ];
            $order[$memberId]   = [
                $code !== '' ? 0 : ($raw !== '' ? 1 : 2),
                $code !== '' ? $countryAt[$code] : 0, // Countries::NAMES is in name order
                $code !== '' ? '' : mb_strtolower($raw),
                (int) $r->type_id === 0 ? 1 : 0,
                mb_strtolower((string) $r->type),
                (int) $r->type_id,
                $memberId,
            ];
        }

        uksort($members, static fn (int $a, int $b): int => $order[$a] <=> $order[$b]);

        return array_values($members);
    }

    /**
     * memberList() counted by country and type. Countries are ordered by total (ties by name), "not given" (empty
     * `country`) last; unrecognised spellings that differ only in case are one country. `field_found` is false when
     * no published user field has the configured name.
     *
     * @return array{field_found: bool, total: int, types: list<array{id: int, title: string}>, countries: list<array{code: string, country: string, recognised: bool, total: int, by_type: array<int, int>}>}
     */
    public function membersByCountryAndType(string $scope = 'current'): array
    {
        $members   = $this->memberList($scope);
        $countries = [];
        $types     = [];

        foreach ($members as $m) {
            $key = $m['country_code'] !== '' ? $m['country_code'] : 'raw:' . mb_strtolower($m['country']);
            $countries[$key] ??= ['code' => $m['country_code'], 'country' => $m['country'], 'recognised' => $m['country_code'] !== '', 'total' => 0, 'by_type' => []];
            $countries[$key]['total']++;
            $countries[$key]['by_type'][$m['type_id']] = ($countries[$key]['by_type'][$m['type_id']] ?? 0) + 1;
            $types[$m['type_id']] = ['id' => $m['type_id'], 'title' => $m['type']];
        }

        // Stable: equal totals keep the name order of the member list.
        usort($countries, static fn (array $a, array $b): int => [$a['country'] === '', -$a['total']] <=> [$b['country'] === '', -$b['total']]);
        usort($types, static fn (array $a, array $b): int => [$a['id'] === 0, mb_strtolower($a['title']), $a['id']] <=> [$b['id'] === 0, mb_strtolower($b['title']), $b['id']]);

        return ['field_found' => $this->countryFieldExists(), 'total' => \count($members), 'types' => $types, 'countries' => $countries];
    }

    /** @return array<int, string> the country field's value by user id */
    private function fieldValues(): array
    {
        $name = $this->countryField;
        $rows = $this->db->setQuery(
            $this->db->createQuery()->select(['v.item_id', 'MIN(v.value)'])
                ->from($this->db->quoteName('#__fields_values', 'v'))
                ->join('INNER', $this->db->quoteName('#__fields', 'f'), $this->db->quoteName('f.id') . ' = ' . $this->db->quoteName('v.field_id'))
                ->where(["f.context = 'com_users.user'", 'f.name = :name', 'f.state = 1'])
                ->bind(':name', $name)
                ->group($this->db->quoteName('v.item_id'))
        )->loadRowList();

        $values = [];

        foreach ($rows as [$userId, $value]) {
            $values[(int) $userId] = (string) $value;
        }

        return $values;
    }

    private function countryFieldExists(): bool
    {
        $name = $this->countryField;

        return (int) $this->db->setQuery(
            $this->db->createQuery()->select('COUNT(*)')
                ->from($this->db->quoteName('#__fields', 'f'))
                ->where(["f.context = 'com_users.user'", 'f.name = :name', 'f.state = 1'])
                ->bind(':name', $name)
        )->loadResult() > 0;
    }

    // ------------------------------------------------------------------ CSV exports

    /**
     * Rows of an export, header first. Dates are UTC (columns ending in _utc); money is a decimal string in the
     * row's own currency. Large tables are read in pages of 1000 rows. SNAPSHOT_EXPORTS use $scope and not the
     * range.
     *
     * @return \Generator<int, list<scalar|null>>
     */
    public function export(string $type, DateRange $range, \DateTimeZone $zone, string $granularity = 'month', string $scope = 'current'): \Generator
    {
        switch ($type) {
            case 'revenue':
                yield ['period', 'currency', 'payments', 'gross', 'refunded', 'net'];

                foreach ($this->revenueByPeriod($range, $zone, $granularity) as $r) {
                    yield array_values($r);
                }

                return;

            case 'plans':
                yield ['plan_id', 'plan', 'currency', 'payments', 'gross', 'refunded', 'net'];

                foreach ($this->revenueByPlan($range) as $r) {
                    yield array_values($r);
                }

                return;

            case 'methods':
                yield ['provider', 'method', 'currency', 'payments', 'gross', 'refunded', 'net'];

                foreach ($this->revenueByMethod($range) as $r) {
                    yield array_values($r);
                }

                return;

            case 'payments':
                yield ['payment_number', 'created_utc', 'paid_at_utc', 'status', 'provider', 'method', 'amount', 'refunded', 'currency', 'order_number', 'order_type', 'plan', 'user_id', 'username', 'name', 'email', 'provider_reference'];

                yield from $this->paged(
                    'SELECT p.id, p.payment_number, p.created, p.paid_at, p.status, p.provider, COALESCE(m.title, p.provider) AS method, p.amount, p.refunded_amount, p.currency,'
                    . ' o.order_number, o.order_type, (SELECT i.plan_title FROM #__jsm_order_items i WHERE i.order_id = o.id ORDER BY i.id LIMIT 1) AS plan,'
                    . ' p.user_id, u.username, u.name, u.email, p.provider_reference'
                    . ' FROM #__jsm_payments p JOIN #__jsm_orders o ON o.id = p.order_id'
                    . ' LEFT JOIN #__jsm_payment_methods m ON m.id = p.payment_method_id LEFT JOIN #__users u ON u.id = p.user_id'
                    . ' WHERE ' . $this->between('p.created', $range),
                    'p.id'
                );

                return;

            case 'refunds':
                yield ['created_utc', 'payment_number', 'order_number', 'status', 'amount', 'currency', 'provider', 'provider_reference', 'note', 'created_by'];

                yield from $this->paged(
                    'SELECT t.id, t.created, p.payment_number, o.order_number, t.status, t.amount, t.currency, t.provider, t.provider_reference, t.note, t.created_by'
                    . ' FROM #__jsm_transactions t JOIN #__jsm_payments p ON p.id = t.payment_id JOIN #__jsm_orders o ON o.id = t.order_id'
                    . " WHERE t.type = 'refund' AND " . $this->between('t.created', $range),
                    't.id'
                );

                return;

            case 'orders':
                yield ['order_number', 'created_utc', 'paid_at_utc', 'status', 'order_type', 'plan', 'subtotal', 'discount', 'tax', 'total', 'currency', 'coupon_code', 'subscription_id', 'user_id', 'username', 'name', 'email'];

                yield from $this->paged(
                    'SELECT o.id, o.order_number, o.created, o.paid_at, o.status, o.order_type,'
                    . ' (SELECT i.plan_title FROM #__jsm_order_items i WHERE i.order_id = o.id ORDER BY i.id LIMIT 1) AS plan,'
                    . ' o.subtotal, o.discount_total, o.tax_total, o.total, o.currency, o.coupon_code, o.subscription_id, o.user_id, u.username, u.name, u.email'
                    . ' FROM #__jsm_orders o LEFT JOIN #__users u ON u.id = o.user_id WHERE ' . $this->between('o.created', $range),
                    'o.id'
                );

                return;

            case 'subscriptions':
                // A snapshot of every subscription that overlapped the range (or is open-ended / lifetime).
                yield ['subscription_id', 'plan', 'status', 'auto_renew_status', 'renewal_mode_saved_method', 'start_utc', 'end_utc', 'grace_end_utc', 'next_billing_utc', 'cancel_at_period_end', 'renewal_count', 'user_id', 'username', 'name', 'email', 'created_utc'];

                yield from $this->paged(
                    "SELECT s.id, s.id AS subscription_id, COALESCE(pl.title, CONCAT('#', s.plan_id)) AS plan, s.status, s.auto_renew_status,"
                    . " CASE WHEN s.provider_token_ref IS NULL THEN 'no' ELSE 'yes' END AS saved_method,"
                    . ' s.start_date, s.end_date, s.grace_end, s.next_billing_at, s.cancel_at_period_end, s.renewal_count, s.user_id, u.username, u.name, u.email, s.created'
                    . ' FROM #__jsm_subscriptions s LEFT JOIN #__jsm_plans pl ON pl.id = s.plan_id LEFT JOIN #__users u ON u.id = s.user_id'
                    . ' WHERE s.created < ' . $this->db->quote($range->endDb())
                    . ' AND (s.end_date IS NULL OR COALESCE(s.grace_end, s.end_date) >= ' . $this->db->quote($range->startDb()) . ')',
                    's.id'
                );

                return;

            case 'donations':
                // Paid donations, one row each, dated by the payment.
                yield ['receipt_number', 'paid_at_utc', 'status', 'amount', 'refunded', 'currency', 'donor_name', 'email', 'country', 'tax_id', 'address', 'order_number', 'payment_number', 'provider', 'user_id', 'username'];

                yield from $this->paged(
                    'SELECT dn.id, r.receipt_number, p.paid_at, p.status, p.amount, p.refunded_amount, p.currency, dn.donor_name, u.email,'
                    . ' dn.donor_country, dn.tax_id, dn.address, o.order_number, p.payment_number, p.provider, dn.user_id, u.username'
                    . ' FROM #__jsm_donations dn JOIN #__jsm_payments p ON p.id = dn.payment_id JOIN #__jsm_orders o ON o.id = dn.order_id'
                    . ' LEFT JOIN #__jsm_receipts r ON r.payment_id = p.id LEFT JOIN #__users u ON u.id = dn.user_id'
                    . ' WHERE ' . $this->paid($range),
                    'dn.id'
                );

                return;

            case 'donations-by-period':
                yield ['period', 'currency', 'donations', 'gross', 'refunded', 'net'];

                foreach ($this->donationsByPeriod($range, $zone, $granularity) as $r) {
                    yield array_values($r);
                }

                return;

            case 'members-by-country':
                yield ['country_code', 'country', 'type', 'members'];

                $counts = $this->membersByCountryAndType($scope);

                foreach ($counts['countries'] as $country) {
                    foreach ($counts['types'] as $memberType) {
                        $members = $country['by_type'][$memberType['id']] ?? 0;

                        if ($members > 0) {
                            yield [$country['code'], $country['country'], $memberType['title'], $members];
                        }
                    }
                }

                return;

            case 'member-list':
                yield ['member_id', 'user_id', 'name', 'username', 'email', 'country_code', 'country', 'type', 'plan', 'subscription_status', 'member_status', 'end_utc', 'member_since_utc'];

                foreach ($this->memberList($scope) as $m) {
                    yield [$m['member_id'], $m['user_id'], $m['name'], $m['username'], $m['email'], $m['country_code'], $m['country'], $m['type'], $m['plan'], $m['status'], $m['member_status'], $m['end_date'] ?? '', $m['created']];
                }

                return;
        }

        throw new ValidationException(['type' => 'COM_JSM_ERROR_REPORT_TYPE']);
    }

    /** @return list<string> */
    public static function paidStatuses(): array
    {
        return [PaymentStatus::Succeeded->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value];
    }

    /**
     * Keyset pagination over $key (the first selected column), which is dropped from the output rows.
     *
     * @return \Generator<int, list<scalar|null>>
     */
    private function paged(string $sql, string $key): \Generator
    {
        $after = 0;

        do {
            $rows = $this->db->setQuery($sql . ' AND ' . $key . ' > ' . $after . ' ORDER BY ' . $key . ' LIMIT ' . self::PAGE)->loadRowList();

            foreach ($rows as $row) {
                $after = (int) $row[0];

                yield array_slice($row, 1);
            }
        } while (\count($rows) === self::PAGE);
    }

    /** Membership payments paid in the range (alias p). */
    private function paidIn(DateRange $range): string
    {
        return $this->paid($range) . ' AND ' . self::notDonation('p.order_id');
    }

    /** Any payment paid in the range (alias p). */
    private function paid(DateRange $range): string
    {
        return 'p.status IN (' . implode(',', array_map([$this->db, 'quote'], self::paidStatuses())) . ') AND ' . $this->between('p.paid_at', $range);
    }

    private static function notDonation(string $orderId): string
    {
        return 'NOT EXISTS (SELECT 1 FROM #__jsm_donations nd WHERE nd.order_id = ' . $orderId . ')';
    }

    private function between(string $column, DateRange $range): string
    {
        return '(' . $column . ' >= ' . $this->db->quote($range->startDb()) . ' AND ' . $column . ' < ' . $this->db->quote($range->endDb()) . ')';
    }

    /** @return array{gross: string, refunded: string, net: string} */
    private static function money(object $row): array
    {
        $gross    = self::minor((string) $row->gross);
        $refunded = self::minor((string) $row->refunded);

        return ['gross' => self::decimal($gross), 'refunded' => self::decimal($refunded), 'net' => self::decimal($gross - $refunded)];
    }

    /** "1250.50" (DECIMAL(…,2) text) -> 125050 without floating point. */
    public static function minor(string $decimal): int
    {
        if ($decimal === '') {
            return 0;
        }

        if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $decimal, $m)) {
            throw new \UnexpectedValueException('Not a decimal amount: ' . $decimal);
        }

        $minor = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');

        return $m[1] === '-' ? -$minor : $minor;
    }

    public static function decimal(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs  = abs($minor);

        return $sign . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function localDate(string $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
