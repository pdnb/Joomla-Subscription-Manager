<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Jsm\Component\Jsm\Administrator\Service\ListQueries;
use Jsm\Component\Jsm\Administrator\Service\MemberService;

final class MemberServiceTest extends DatabaseTestCase
{
    private static MemberService $members;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $clock          = new FrozenClock('2026-12-10 08:00:00');
        self::$members  = new MemberService(self::$db, $clock, new AuditLogService(self::$db, $clock));
    }

    private static function user(string $name): int
    {
        return self::insert('#__users', ['name' => $name, 'username' => strtolower($name), 'email' => strtolower($name) . '@example.test']);
    }

    public function testEnsureMemberIsIdempotentAndRequiresJoomlaUser(): void
    {
        $u  = self::user('Anan');
        $id = self::$members->ensureMember($u);
        self::assertSame($id, self::$members->ensureMember($u));
        self::assertSame(1, (int) self::$db->setQuery('SELECT COUNT(*) FROM jt_jsm_members WHERE user_id = ' . $u)->loadResult());
        self::assertSame('active', self::$members->get($id)->status);

        $this->expectException(NotFoundException::class);
        self::$members->ensureMember(987654);
    }

    public function testOwnProfileUpdateCannotTouchPrivilegedColumns(): void
    {
        $u  = self::user('Busaba');
        $id = self::$members->ensureMember($u);
        self::$db->setQuery("UPDATE jt_jsm_members SET status = 'suspended', notes = 'internal' WHERE id = " . $id)->execute();

        self::$members->updateOwnProfile($u, ['phone' => '0812345678', 'company' => 'Busaba Co', 'status' => 'active', 'user_id' => 1, 'notes' => 'hacked', 'suspend_reason' => null]);

        $m = self::$members->get($id);
        self::assertSame(['0812345678', 'Busaba Co', 'suspended', (string) $u, 'internal'], [$m->phone, $m->company, $m->status, (string) $m->user_id, $m->notes]);

        $log = self::$db->setQuery("SELECT actor_type, actor_id, new_values FROM jt_jsm_audit_logs WHERE action = 'member.profile.update' AND entity_id = " . $id)->loadObject();
        self::assertSame(['user', (string) $u], [$log->actor_type, (string) $log->actor_id]);
        self::assertSame(['phone' => '0812345678', 'company' => 'Busaba Co'], json_decode($log->new_values, true));
    }

    public function testProfileValidationErrorsWriteNothing(): void
    {
        $u = self::user('Chai');

        try {
            self::$members->updateOwnProfile($u, ['phone' => 'not a phone']);
            self::fail('expected validation error');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('phone', $e->errors);
        }

        self::assertNull(self::$members->memberIdForUser($u), 'no member row created by an invalid submission');
    }

    public function testSuspendAndReactivateLifecycle(): void
    {
        $id = self::$members->ensureMember(self::user('Dao'));

        try {
            self::$members->suspend($id, '   ', 5);
            self::fail('reason required');
        } catch (ValidationException) {
        }

        self::$members->suspend($id, 'Chargeback dispute', 5);
        $m = self::$members->get($id);
        self::assertSame(['suspended', 'Chargeback dispute', '5', '2026-12-10 08:00:00'], [$m->status, $m->suspend_reason, (string) $m->suspended_by, $m->suspended_at]);

        try {
            self::$members->suspend($id, 'again', 5);
            self::fail('double suspend must fail');
        } catch (StateConflictException) {
        }

        self::$members->reactivate($id, 6);
        $m = self::$members->get($id);
        self::assertSame(['active', null, null], [$m->status, $m->suspend_reason, $m->suspended_at]);

        $actions = self::$db->setQuery("SELECT action FROM jt_jsm_audit_logs WHERE entity_type = 'member' AND entity_id = " . $id . ' ORDER BY id')->loadColumn();
        self::assertSame(['member.create', 'member.suspend', 'member.reactivate'], $actions);

        $this->expectException(StateConflictException::class);
        self::$members->reactivate($id, 6);
    }

    public function testUserDeletionKeepsRowAndIsFinal(): void
    {
        $u  = self::user('Ekk');
        $id = self::$members->ensureMember($u);
        self::$members->markUserDeleted($u);
        self::$members->markUserDeleted($u); // idempotent
        self::$members->markUserDeleted(123456789); // unknown user: no-op

        self::assertSame('user_deleted', self::$members->get($id)->status);

        $this->expectException(StateConflictException::class);
        self::$members->reactivate($id, 1);
    }

    public function testAdminCreateRejectsDuplicateAndStoresNotes(): void
    {
        $u  = self::user('Fah');
        $id = self::$members->adminCreate($u, ['notes' => 'VIP', 'country' => 'th'], 2);
        self::assertSame(['VIP', 'TH'], [self::$members->get($id)->notes, self::$members->get($id)->country]);

        $this->expectException(ValidationException::class);
        self::$members->adminCreate($u, [], 2);
    }

    public function testDetailIsScopedToTheMember(): void
    {
        $ts    = '2026-12-01 00:00:00';
        $plan  = self::insert('#__jsm_plans', ['title' => 'P', 'alias' => 'p-detail', 'created' => $ts, 'modified' => $ts]);
        $mA    = self::$members->ensureMember(self::user('Gun'));
        $mB    = self::$members->ensureMember(self::user('Hom'));
        $uA    = (int) self::$members->get($mA)->user_id;
        $uB    = (int) self::$members->get($mB)->user_id;
        self::insert('#__jsm_subscriptions', ['user_id' => $uA, 'member_id' => $mA, 'plan_id' => $plan, 'status' => 'active', 'created' => $ts, 'modified' => $ts]);
        self::insert('#__jsm_subscriptions', ['user_id' => $uB, 'member_id' => $mB, 'plan_id' => $plan, 'status' => 'expired', 'created' => $ts, 'modified' => $ts]);

        $d = self::$members->getDetail($mA);
        self::assertSame('Gun', $d['user']->name);
        self::assertSame(['active'], array_column($d['subscriptions'], 'status'));
    }

    public function testMemberListSearchStatusAndSubscriptionFilters(): void
    {
        $ts   = '2026-12-01 00:00:00';
        $plan = self::insert('#__jsm_plans', ['title' => 'Q', 'alias' => 'q-list', 'created' => $ts, 'modified' => $ts]);
        $m    = self::$members->ensureMember($uid = self::user('Ingkarat'));
        self::$members->updateOwnProfile($uid, ['company' => 'Zebra Widgets']);
        self::insert('#__jsm_subscriptions', ['user_id' => $uid, 'member_id' => $m, 'plan_id' => $plan, 'status' => 'grace', 'created' => $ts, 'modified' => $ts]);

        $byCompany = self::$db->setQuery(ListQueries::members(self::$db, ['search' => 'zebra']))->loadObjectList();
        self::assertSame(['Ingkarat'], array_column($byCompany, 'name'));
        self::assertSame('1', (string) $byCompany[0]->active_count);

        $byEmail = self::$db->setQuery(ListQueries::members(self::$db, ['search' => 'ingkarat@example']))->loadObjectList();
        self::assertCount(1, $byEmail);

        $active = array_column(self::$db->setQuery(ListQueries::members(self::$db, ['subscription' => 'active']))->loadObjectList(), 'name');
        $none   = array_column(self::$db->setQuery(ListQueries::members(self::$db, ['subscription' => 'none']))->loadObjectList(), 'name');
        self::assertContains('Ingkarat', $active);
        self::assertNotContains('Ingkarat', $none);

        $injected = self::$db->setQuery(ListQueries::members(self::$db, ['search' => "x' OR '1'='1", 'status' => "active' OR '1'='1", 'ordering' => 'u.name DESC, (SELECT 1)']))->loadObjectList();
        self::assertSame([], $injected);
    }
}
