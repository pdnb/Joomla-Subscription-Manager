<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Service\ReportService;

/**
 * Phase 7 reports against the real schema. The database is fresh for this class; the fixture is built once:
 *
 *  - A: Gold 300.00 THB paid 2026-12-10 08:00 UTC (15:00 Bangkok), 50.00 refunded on 2027-01-02.
 *  - C: Dollar 10.00 USD paid 2026-12-15.
 *  - D: a failed payment of 300.00 THB created 2026-12-20 (no revenue).
 *  - B: Silver 100.00 THB paid 2026-12-31 18:00 UTC, which is 2027-01-01 01:00 in Bangkok.
 */
final class ReportServiceTest extends BillingTestCase
{
    private \DateTimeZone $bangkok;

    /** @var array<string, int> */
    private static array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bangkok = new \DateTimeZone('Asia/Bangkok');

        if (self::$ids === []) {
            $this->fixture();
        }
    }

    private function fixture(): void
    {
        $gold   = self::plan(['title' => 'Gold', 'price' => '300.00']);
        $silver = self::plan(['title' => 'Silver', 'price' => '100.00']);
        $dollar = self::plan(['title' => 'Dollar', 'price' => '10.00', 'currency' => 'USD']);

        $a        = self::user('Alice');
        $orderA   = $this->services->checkout()->placeOrder(self::buyer($a), $gold, '', false);
        $paymentA = $this->pay($orderA);

        $this->clock->advance('+5 days');
        $c = self::user('Chai');
        $this->pay($this->services->checkout()->placeOrder(self::buyer($c), $dollar, '', false));

        $this->clock->advance('+5 days');
        $d = self::user('=HYPERLINK("http://evil.test")');
        $this->payment($this->services->checkout()->placeOrder(self::buyer($d), $gold, '', false), 'failed');

        $this->clock->advance('+11 days 10 hours'); // 2026-12-31 18:00 UTC
        $b = self::user('Bee');
        $this->pay($this->services->checkout()->placeOrder(self::buyer($b), $silver, '', false));

        // Partial refund of A, made in January.
        self::$db->setQuery("UPDATE jt_jsm_payments SET refunded_amount = 50.00, status = 'partially_refunded' WHERE id = " . $paymentA)->execute();
        self::insert('#__jsm_transactions', [
            'payment_id' => $paymentA, 'order_id' => $orderA, 'type' => 'refund', 'status' => 'succeeded', 'amount' => '50.00', 'currency' => 'THB',
            'provider' => 'test', 'provider_reference' => 're_1', 'idempotency_key' => bin2hex(random_bytes(8)), 'created' => '2027-01-02 03:00:00', 'modified' => '2027-01-02 03:00:00',
        ]);

        self::$ids = ['gold' => $gold, 'silver' => $silver, 'dollar' => $dollar, 'a' => $a, 'b' => $b, 'c' => $c, 'd' => $d, 'paymentA' => $paymentA, 'orderA' => $orderA];
    }

    private function range(string $from, string $to): \Jsm\Component\Jsm\Administrator\Domain\DateRange
    {
        return ReportService::range($from, $to, $this->bangkok);
    }

    public function testRangeIsInclusiveLocalDaysInUtc(): void
    {
        $range = $this->range('2026-12-01', '2026-12-31');
        self::assertSame(['2026-11-30 17:00:00', '2026-12-31 17:00:00'], [$range->startDb(), $range->endDb()]);

        foreach ([['2026-02-30', '2026-03-01'], ['2026-12-31', '2026-12-01'], ['2026-1-01', '2026-01-02'], ["2026-01-01' OR 1=1", '2026-01-02'], ['2016-01-01', '2026-12-31']] as [$from, $to]) {
            try {
                $this->range($from, $to);
                self::fail($from . ' … ' . $to . ' must be refused');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame(['2026-12-01', '2026-12-10'], ReportService::defaultDates(new \DateTimeImmutable('2026-12-09 20:00:00', new \DateTimeZone('UTC')), $this->bangkok));
    }

    public function testRevenueIsNetOfRefundsPerCurrencyAndDatedInTheSiteZone(): void
    {
        $december = $this->services->reports()->revenue($this->range('2026-12-01', '2026-12-31'));
        self::assertSame([
            ['currency' => 'THB', 'payments' => 1, 'gross' => '300.00', 'refunded' => '50.00', 'net' => '250.00'],
            ['currency' => 'USD', 'payments' => 1, 'gross' => '10.00', 'refunded' => '0.00', 'net' => '10.00'],
        ], $december, 'Silver paid on 31 Dec UTC belongs to January in Bangkok; the failed payment is no revenue');

        $january = $this->services->reports()->revenue($this->range('2027-01-01', '2027-01-31'));
        self::assertSame([['currency' => 'THB', 'payments' => 1, 'gross' => '100.00', 'refunded' => '0.00', 'net' => '100.00']], $january);

        // The dashboard uses the same definition.
        $dashboard = $this->services->dashboardStats($this->bangkok)->revenueByCurrency($this->range('2026-12-01', '2027-01-31'));
        self::assertSame(['THB' => '350.00', 'USD' => '10.00'], $dashboard);
    }

    public function testRevenueByPeriodFillsEveryPeriod(): void
    {
        $months = $this->services->reports()->revenueByPeriod($this->range('2026-12-01', '2027-01-31'), $this->bangkok, 'month');
        self::assertSame([
            ['period' => '2026-12', 'currency' => 'THB', 'payments' => 1, 'gross' => '300.00', 'refunded' => '50.00', 'net' => '250.00'],
            ['period' => '2027-01', 'currency' => 'THB', 'payments' => 1, 'gross' => '100.00', 'refunded' => '0.00', 'net' => '100.00'],
            ['period' => '2026-12', 'currency' => 'USD', 'payments' => 1, 'gross' => '10.00', 'refunded' => '0.00', 'net' => '10.00'],
            ['period' => '2027-01', 'currency' => 'USD', 'payments' => 0, 'gross' => '0.00', 'refunded' => '0.00', 'net' => '0.00'],
        ], $months);

        $days = $this->services->reports()->revenueByPeriod($this->range('2026-12-30', '2027-01-02'), $this->bangkok, 'day');
        self::assertSame(['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02'], array_column($days, 'period'));
        self::assertSame('100.00', $days[2]['net']);

        $this->expectException(ValidationException::class);
        $this->services->reports()->revenueByPeriod($this->range('2026-12-01', '2026-12-31'), $this->bangkok, 'week');
    }

    public function testRevenueByPlanMethodRefundsAndPaymentStatus(): void
    {
        $range = $this->range('2026-12-01', '2027-01-31');
        $plans = $this->services->reports()->revenueByPlan($range);
        self::assertSame([['Gold', 'THB', '250.00'], ['Silver', 'THB', '100.00'], ['Dollar', 'USD', '10.00']], array_map(static fn (array $r): array => [$r['plan'], $r['currency'], $r['net']], $plans));

        $methods = $this->services->reports()->revenueByMethod($range);
        self::assertSame([['test', 'Test', 'THB', 2, '350.00'], ['test', 'Test', 'USD', 1, '10.00']], array_map(static fn (array $r): array => [$r['provider'], $r['method'], $r['currency'], $r['payments'], $r['net']], $methods));

        self::assertSame([], $this->services->reports()->refundsMade($this->range('2026-12-01', '2026-12-31')), 'refunds are dated when made');
        self::assertSame([['currency' => 'THB', 'refunds' => 1, 'amount' => '50.00']], $this->services->reports()->refundsMade($this->range('2027-01-01', '2027-01-31')));

        $status = $this->services->reports()->paymentsByStatus($range);
        self::assertContains(['status' => 'failed', 'currency' => 'THB', 'payments' => 1, 'amount' => '300.00'], $status);
        self::assertContains(['status' => 'partially_refunded', 'currency' => 'THB', 'payments' => 1, 'amount' => '300.00'], $status);
    }

    public function testSubscriptionAndMemberFigures(): void
    {
        $december = $this->services->reports()->subscriptionMovement($this->range('2026-12-01', '2026-12-31'));
        self::assertSame(2, $december['activated']);
        self::assertSame(1, $this->services->reports()->subscriptionMovement($this->range('2027-01-01', '2027-01-31'))['activated']);

        $byPlan = $this->services->reports()->subscriptionsByPlan();
        self::assertSame([1, 1, 1], array_column($byPlan, 'active'));
        self::assertSame(1, array_sum(array_column($byPlan, 'pending')), 'the failed order left a pending subscription');

        $members = $this->services->reports()->members($this->range('2026-12-01', '2026-12-31'));
        self::assertSame(['total' => 4, 'suspended' => 0, 'entitled' => 3, 'new' => 3, 'paying' => 2], $members);
    }

    public function testExportsHaveAHeaderAndOnlyRowsOfTheRange(): void
    {
        $range = $this->range('2026-12-01', '2026-12-31');
        $rows  = iterator_to_array($this->services->reports()->export('payments', $range, $this->bangkok), false);
        self::assertSame('payment_number', $rows[0][0]);
        self::assertCount(4, $rows, 'header + A, C and the failed payment; B is in January');
        self::assertSame(\count($rows[0]), \count($rows[1]));
        self::assertNotContains('provider_token_ref', $rows[0]);

        $orders = iterator_to_array($this->services->reports()->export('orders', $range, $this->bangkok), false);
        self::assertSame(['order_number', 'created_utc'], \array_slice($orders[0], 0, 2));
        self::assertCount(4, $orders);

        $revenue = iterator_to_array($this->services->reports()->export('revenue', $this->range('2026-12-01', '2027-01-31'), $this->bangkok, 'month'), false);
        self::assertSame(['2026-12', 'THB', 1, '300.00', '50.00', '250.00'], $revenue[1]);

        $subs = iterator_to_array($this->services->reports()->export('subscriptions', $range, $this->bangkok), false);
        self::assertSame('saved_method', substr($subs[0][4], -12));
        self::assertNotContains('provider_token_ref', $subs[0]);

        foreach (array_keys(ReportService::EXPORTS) as $type) {
            $all = iterator_to_array($this->services->reports()->export($type, $range, $this->bangkok), false);
            self::assertNotEmpty($all, $type);

            foreach ($all as $row) {
                self::assertCount(\count($all[0]), $row, $type . ': every row has the header width');
            }
        }

        $this->expectException(ValidationException::class);
        iterator_to_array($this->services->reports()->export('users', $range, $this->bangkok));
    }

    public function testExportedCellsCannotRunAsFormulas(): void
    {
        $rows = iterator_to_array($this->services->reports()->export('payments', $this->range('2026-12-01', '2026-12-31'), $this->bangkok), false);
        $csv  = implode('', array_map([\Jsm\Component\Jsm\Administrator\Domain\CsvCell::class, 'line'], $rows));

        self::assertStringContainsString('"\'=HYPERLINK(""http://evil.test"")', $csv, 'the hostile name is exported as text');
        self::assertDoesNotMatchRegularExpression('/(^|,)"?[=+@]/m', $csv, 'no cell starts with a formula character');
    }

    /** Exports are a fixed list, and the controller checks the token, both permissions and audits before any data is sent. */
    public function testExportTypesAreAFixedList(): void
    {
        self::assertSame(['revenue', 'plans', 'methods', 'payments', 'refunds', 'orders', 'subscriptions', 'donations', 'donations-by-period', 'members-by-country', 'member-list'], array_keys(ReportService::EXPORTS));
        self::assertSame(['members-by-country', 'member-list'], ReportService::SNAPSHOT_EXPORTS);
        $controller = (string) file_get_contents(__DIR__ . '/../../src/com_jsm/admin/src/Controller/ReportsController.php');
        self::assertStringContainsString('$this->checkToken();', $controller);
        self::assertStringContainsString("authorise('jsm.reports.view'", $controller);
        self::assertStringContainsString("Acl::actionFor('reports.export')", $controller);
        self::assertStringContainsString("record('report.export'", $controller);
    }

    public function testLargeExportsArePagedWithoutLosingRows(): void
    {
        $method = (int) self::value("SELECT id FROM jt_jsm_payment_methods WHERE plugin = 'test'");
        $values = [];

        for ($i = 1; $i <= 2105; $i++) {
            $values[] = sprintf("('BULK-%05d', %d, %d, %d, 'test', '%s', 1.00, 'THB', 'failed', '2026-11-20 00:00:00', '2026-11-20 00:00:00')", $i, self::$ids['orderA'], self::$ids['a'], $method, bin2hex(random_bytes(8)));
        }

        self::$db->setQuery('INSERT INTO jt_jsm_payments (payment_number, order_id, user_id, payment_method_id, provider, idempotency_key, amount, currency, status, created, modified) VALUES ' . implode(',', $values))->execute();

        $rows = iterator_to_array($this->services->reports()->export('payments', $this->range('2026-11-20', '2026-11-20'), $this->bangkok), false);
        self::assertCount(2106, $rows);
        self::assertSame(2105, \count(array_unique(array_column(\array_slice($rows, 1), 0))));
    }

    public function testMoneyHelpersAreExact(): void
    {
        self::assertSame([125050, -5, 0, 100], [ReportService::minor('1250.50'), ReportService::minor('-0.05'), ReportService::minor(''), ReportService::minor('1')]);
        self::assertSame(['1250.50', '-0.05', '0.00', '0.10'], [ReportService::decimal(125050), ReportService::decimal(-5), ReportService::decimal(0), ReportService::decimal(10)]);

        $this->expectException(\UnexpectedValueException::class);
        ReportService::minor('1e3');
    }
}
