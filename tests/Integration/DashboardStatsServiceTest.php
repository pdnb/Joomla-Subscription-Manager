<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Service\DashboardStatsService;

/**
 * Seeds real rows and checks every dashboard figure, including revenue exclusions
 * and site-timezone month boundaries.
 */
final class DashboardStatsServiceTest extends DatabaseTestCase
{
    private const NOW = '2026-12-10 10:00:00';

    private static DashboardStatsService $service;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $ts = '2026-11-01 00:00:00';

        $u1 = self::insert('#__users', ['name' => 'Alice', 'email' => 'a@example.test']);
        $u2 = self::insert('#__users', ['name' => 'Bob', 'email' => 'b@example.test']);
        $u3 = self::insert('#__users', ['name' => 'Chai', 'email' => 'c@example.test']);
        $u4 = self::insert('#__users', ['name' => 'Dao', 'email' => 'd@example.test']);

        $m = [];
        foreach ([$u1, $u2, $u3, $u4] as $u) {
            $m[$u] = self::insert('#__jsm_members', ['user_id' => $u, 'status' => 'active', 'created' => $ts, 'modified' => $ts]);
        }

        $plan   = self::insert('#__jsm_plans', ['title' => 'Gold', 'alias' => 'gold', 'plan_type' => 'monthly', 'price' => '300.00', 'currency' => 'THB', 'interval_unit' => 'month', 'state' => 1, 'created' => $ts, 'modified' => $ts]);
        $method = self::insert('#__jsm_payment_methods', ['plugin' => 'bank', 'title' => 'Bank', 'state' => 1, 'created' => $ts, 'modified' => $ts]);

        $sub = static fn (int $u, string $status, ?string $start, ?string $end) => self::insert('#__jsm_subscriptions', [
            'user_id' => $u, 'member_id' => $m[$u], 'plan_id' => $plan, 'status' => $status,
            'start_date' => $start, 'end_date' => $end, 'created' => $ts, 'modified' => $ts,
        ]);

        // u1: active, ends in 5 days -> upcoming; started 2026-12-02 local -> new this month
        $s1 = $sub($u1, 'active', '2026-12-02 03:00:00', '2026-12-15 00:00:00');
        // u2: grace (entitled) + an old expired one -> active, not "expired member"
        $sub($u2, 'grace', '2026-10-01 00:00:00', '2026-12-08 00:00:00');
        $sub($u2, 'expired', '2026-01-01 00:00:00', '2026-02-01 00:00:00');
        // u3: only expired -> expired member
        $sub($u3, 'expired', '2026-01-01 00:00:00', '2026-03-01 00:00:00');
        // u4: pending (not entitled, not new)
        $sub($u4, 'pending', null, null);
        // u1 also has an active sub ending far away (not upcoming)
        $sub($u1, 'active', '2026-06-01 00:00:00', '2027-06-01 00:00:00');

        $order = static fn (int $u, string $type, string $status, string $created) => self::insert('#__jsm_orders', [
            'order_number' => uniqid('O', true), 'user_id' => $u, 'member_id' => $m[$u], 'subscription_id' => $s1,
            'order_type' => $type, 'status' => $status, 'subtotal' => '300.00', 'total' => '300.00',
            'currency' => 'THB', 'created' => $created, 'modified' => $created,
        ]);

        $o1 = $order($u1, 'new', 'paid', '2026-12-02 03:00:00');
        $order($u1, 'renewal', 'paid', '2026-12-05 00:00:00');
        $order($u2, 'renewal', 'pending', '2026-12-06 00:00:00');
        $order($u2, 'renewal', 'paid', '2026-11-20 00:00:00'); // previous month

        $pay = static fn (string $status, string $amount, string $refunded, ?string $paidAt, string $currency = 'THB') => self::insert('#__jsm_payments', [
            'payment_number' => uniqid('P', true), 'order_id' => $o1, 'user_id' => $u1, 'payment_method_id' => $method,
            'provider' => 'bank', 'idempotency_key' => bin2hex(random_bytes(16)), 'amount' => $amount,
            'refunded_amount' => $refunded, 'currency' => $currency, 'status' => $status, 'paid_at' => $paidAt,
            'created' => $ts, 'modified' => $ts,
        ]);

        $p1 = $pay('succeeded', '300.00', '0.00', '2026-11-30 18:00:00');          // 1 Dec in Bangkok -> this month
        $pay('succeeded', '100.00', '0.00', '2026-11-30 16:00:00');                // 30 Nov in Bangkok -> last month
        $pay('partially_refunded', '200.00', '50.00', '2026-12-03 00:00:00');      // counts 150
        $pay('refunded', '999.00', '999.00', '2026-12-03 00:00:00');               // excluded
        $pay('pending', '300.00', '0.00', null);                                   // excluded, pending
        $pay('pending_verification', '300.00', '0.00', null);                      // excluded, pending
        $pay('failed', '300.00', '0.00', null);                                    // excluded
        $pay('rejected', '300.00', '0.00', null);                                  // excluded
        $pay('succeeded', '10.00', '0.00', '2026-12-04 00:00:00', 'USD');          // other currency

        self::insert('#__jsm_transactions', [
            'payment_id' => $p1, 'order_id' => $o1, 'type' => 'charge', 'status' => 'succeeded',
            'amount' => '300.00', 'currency' => 'THB', 'provider' => 'bank', 'provider_reference' => 'REF1',
            'created' => '2026-11-30 18:00:00',
        ]);

        self::$service = new DashboardStatsService(self::$db, new FrozenClock(self::NOW), new \DateTimeZone('Asia/Bangkok'));
    }

    public function testMemberCounts(): void
    {
        self::assertSame(4, self::$service->countMembers());
        self::assertSame(2, self::$service->countActiveMembers(), 'u1 active + u2 grace');
        self::assertSame(1, self::$service->countExpiredMembers(), 'only u3; u2 still in grace');
    }

    public function testPendingPaymentsIncludeAwaitingVerification(): void
    {
        self::assertSame(2, self::$service->countPendingPayments());
    }

    public function testTotalRevenueExcludesNonRecognisedAndNetsRefunds(): void
    {
        // THB: 300 + 100 + (200-50) = 550; refunded/pending/failed/rejected excluded
        self::assertSame(['THB' => '550.00', 'USD' => '10.00'], self::$service->revenueByCurrency(null));
    }

    public function testMonthlyRevenueUsesSiteTimezone(): void
    {
        $summary = self::$service->getSummary();
        // this month (Bangkok): 300 (paid 1 Dec local) + 150 = 450; the 100 was 30 Nov local
        self::assertSame(['THB' => '450.00', 'USD' => '10.00'], $summary['monthlyRevenue']);
    }

    public function testNewSubscriptionsAndRenewals(): void
    {
        $summary = self::$service->getSummary();
        self::assertSame(1, $summary['newSubscriptions']);
        self::assertSame(['created' => 2, 'paid' => 1], $summary['renewals']);
    }

    public function testListsComeFromRealRows(): void
    {
        $summary = self::$service->getSummary(14, 10);

        self::assertCount(1, $summary['recentTransactions']);
        self::assertSame('Alice', $summary['recentTransactions'][0]->user_name);

        self::assertCount(1, $summary['upcomingExpirations'], 'grace and far-future excluded');
        self::assertSame('Gold', $summary['upcomingExpirations'][0]->plan_title);
        self::assertSame('2026-12-15 00:00:00', $summary['upcomingExpirations'][0]->end_date);
    }
}
