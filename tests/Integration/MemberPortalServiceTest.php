<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Service\MemberPortalService;

/** Member data isolation: a user only ever sees their own rows. */
final class MemberPortalServiceTest extends DatabaseTestCase
{
    private static int $alice;
    private static int $bob;
    private static int $carol;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $ts = '2026-12-01 00:00:00';
        self::$alice = self::insert('#__users', ['name' => 'Alice', 'email' => 'a@example.test']);
        self::$bob   = self::insert('#__users', ['name' => 'Bob', 'email' => 'b@example.test']);
        self::$carol = self::insert('#__users', ['name' => 'Carol', 'email' => 'c@example.test']);

        $plan = self::insert('#__jsm_plans', ['title' => 'Gold', 'alias' => 'gold-mp', 'created' => $ts, 'modified' => $ts]);
        $silv = self::insert('#__jsm_plans', ['title' => 'Silver', 'alias' => 'silver-mp', 'created' => $ts, 'modified' => $ts]);

        $ma = self::insert('#__jsm_members', ['user_id' => self::$alice, 'status' => 'active', 'created' => $ts, 'modified' => $ts]);
        $mb = self::insert('#__jsm_members', ['user_id' => self::$bob, 'status' => 'suspended', 'created' => $ts, 'modified' => $ts]);

        self::insert('#__jsm_subscriptions', ['user_id' => self::$alice, 'member_id' => $ma, 'plan_id' => $plan, 'status' => 'expired', 'end_date' => '2026-01-01 00:00:00', 'created' => '2026-01-01 00:00:00', 'modified' => $ts]);
        self::insert('#__jsm_subscriptions', ['user_id' => self::$alice, 'member_id' => $ma, 'plan_id' => $silv, 'status' => 'grace', 'end_date' => '2026-12-05 00:00:00', 'created' => '2026-11-01 00:00:00', 'modified' => $ts]);
        self::insert('#__jsm_subscriptions', ['user_id' => self::$bob, 'member_id' => $mb, 'plan_id' => $plan, 'status' => 'active', 'end_date' => '2027-01-01 00:00:00', 'created' => $ts, 'modified' => $ts]);
    }

    public function testReturnsOnlyOwnSubscriptionsNewestFirst(): void
    {
        $o = (new MemberPortalService(self::$db))->getOverview(self::$alice);

        self::assertCount(2, $o['subscriptions']);
        self::assertSame(['Silver', 'Gold'], array_map(static fn ($s) => $s->plan_title, $o['subscriptions']));
        self::assertTrue($o['entitled'], 'grace is entitled');
        self::assertSame('active', $o['member']->status);
    }

    public function testOtherUsersDataNeverLeaks(): void
    {
        $service = new MemberPortalService(self::$db);

        foreach ([self::$alice, self::$bob, self::$carol] as $uid) {
            $rows = $service->getOverview($uid)['subscriptions'];
            $ids  = array_map(static fn ($s) => (int) $s->id, $rows);

            $owned = self::$db->setQuery('SELECT id FROM jt_jsm_subscriptions WHERE user_id = ' . (int) $uid)->loadColumn();
            self::assertEqualsCanonicalizing(array_map('intval', $owned), $ids);
        }
    }

    public function testSuspendedMemberIsNotEntitledEvenWithActiveSubscription(): void
    {
        $o = (new MemberPortalService(self::$db))->getOverview(self::$bob);
        self::assertCount(1, $o['subscriptions']);
        self::assertFalse($o['entitled']);
    }

    public function testUserWithoutMembershipGetsEmptyOverview(): void
    {
        $o = (new MemberPortalService(self::$db))->getOverview(self::$carol);
        self::assertNull($o['member']);
        self::assertSame([], $o['subscriptions']);
        self::assertFalse($o['entitled']);
    }

    public function testGuestIdRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new MemberPortalService(self::$db))->getOverview(0);
    }
}
