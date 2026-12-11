<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use Jsm\Component\Jsm\Administrator\Service\UserGroupSync;

/**
 * Plan to Joomla user group sync on a real database: groups follow entitlement through every status change,
 * only JSM-managed groups are touched, and everything happens inside the transaction of the change.
 */
final class UserGroupSyncTest extends BillingTestCase
{
    private int $adminGroup;

    protected function setUp(): void
    {
        parent::setUp();
        // Members and groups of earlier tests would otherwise be reconciled too (the clock differs per test).
        self::$db->setQuery('DELETE FROM jt_jsm_plan_usergroups')->execute();
        self::$db->setQuery('DELETE FROM jt_user_usergroup_map')->execute();
        $this->adminGroup = self::group('Administrator');
        // Joomla's permission check needs a booted CMS: the stand-in flags the one admin group of this test.
        $this->services = new ServiceFactory(
            self::$db,
            $this->clock,
            new Settings('THB', 3, 72, 'JSM', 7, 3),
            null,
            null,
            null,
            fn (int $groupId): bool => $groupId === $this->adminGroup
        );
    }

    private static function group(string $title = 'Group'): int
    {
        return self::insert('#__usergroups', ['title' => $title]);
    }

    private function sync(): UserGroupSync
    {
        return $this->services->userGroups();
    }

    /** @return list<int> */
    private static function userGroups(int $userId): array
    {
        $ids = array_map('intval', self::$db->setQuery('SELECT group_id FROM jt_user_usergroup_map WHERE user_id = ' . $userId)->loadColumn());
        sort($ids);

        return $ids;
    }

    private static function addToGroup(int $userId, int $groupId): void
    {
        self::$db->setQuery('INSERT INTO jt_user_usergroup_map (user_id, group_id) VALUES (' . $userId . ', ' . $groupId . ')')->execute();
    }

    /** @return array{int, int} [user id, subscription id] of a paid, active subscription */
    private function subscribed(int $planId): array
    {
        $uid     = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $planId, '', false);
        $this->pay($orderId);

        return [$uid, (int) $this->order($orderId)->subscription_id];
    }

    private function auditCount(int $userId): int
    {
        return (int) self::value("SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = 'member.groups_sync' AND entity_id = (SELECT id FROM jt_jsm_members WHERE user_id = " . $userId . ')');
    }

    public function testActivationAddsTheGroupAndAuditsIt(): void
    {
        $g    = self::group();
        $plan = self::plan();
        $this->sync()->setPlanGroups($plan, [$g]);

        [$uid] = $this->subscribed($plan);

        self::assertSame([$g], self::userGroups($uid));
        self::assertSame(1, $this->auditCount($uid));

        $row = self::$db->setQuery("SELECT old_values, new_values FROM jt_jsm_audit_logs WHERE action = 'member.groups_sync' ORDER BY id DESC")->loadObject();
        self::assertSame(['groups' => []], json_decode((string) $row->old_values, true));
        self::assertSame(['groups' => [$g], 'added' => [$g], 'removed' => []], json_decode((string) $row->new_values, true));
    }

    public function testNothingChangedMeansNoAuditEntry(): void
    {
        $g    = self::group();
        $plan = self::plan();
        $this->sync()->setPlanGroups($plan, [$g]);
        [$uid] = $this->subscribed($plan);

        self::assertSame(['added' => [], 'removed' => []], $this->sync()->syncUser($uid, 'system', null));
        self::assertSame(1, $this->auditCount($uid));
    }

    public function testExpiryRemovesTheGroup(): void
    {
        $g    = self::group();
        $plan = self::plan(['grace_days' => 0]);
        $this->sync()->setPlanGroups($plan, [$g]);
        [$uid, $subId] = $this->subscribed($plan);
        self::assertSame([$g], self::userGroups($uid));

        $this->clock->advance('+32 days');
        $this->services->subscriptions()->processLifecycle(3);

        self::assertSame('expired', $this->sub($subId)->status);
        self::assertSame([], self::userGroups($uid));
    }

    public function testGraceKeepsTheGroupUntilItExpires(): void
    {
        $g    = self::group();
        $plan = self::plan();
        $this->sync()->setPlanGroups($plan, [$g]);
        [$uid, $subId] = $this->subscribed($plan);

        $this->clock->advance('+32 days');
        $this->services->subscriptions()->processLifecycle(3);
        self::assertSame('grace', $this->sub($subId)->status);
        self::assertSame([$g], self::userGroups($uid));

        $this->clock->advance('+3 days');
        $this->services->subscriptions()->processLifecycle(3);
        self::assertSame('expired', $this->sub($subId)->status);
        self::assertSame([], self::userGroups($uid));
    }

    public function testCancelRemovesTheGroup(): void
    {
        $g    = self::group();
        $plan = self::plan();
        $this->sync()->setPlanGroups($plan, [$g]);
        [$uid, $subId] = $this->subscribed($plan);

        $this->services->subscriptions()->cancelNow($subId, 'test', 1, null);

        self::assertSame([], self::userGroups($uid));
    }

    public function testSharedGroupSurvivesCancellingOnlyOneOfTwoPlans(): void
    {
        $shared = self::group('Shared');
        $onlyA  = self::group('Only A');
        $planA  = self::plan();
        $planB  = self::plan();
        $this->sync()->setPlanGroups($planA, [$shared, $onlyA]);
        $this->sync()->setPlanGroups($planB, [$shared]);

        [$uid, $subA] = $this->subscribed($planA);
        $orderB       = $this->services->checkout()->placeOrder(self::buyer($uid), $planB, '', false);
        $this->pay($orderB);
        $subB = (int) $this->order($orderB)->subscription_id;
        self::assertSame([$shared, $onlyA], self::userGroups($uid));

        $this->services->subscriptions()->cancelNow($subA, 'test', 1, null);
        self::assertSame([$shared], self::userGroups($uid), 'still entitled to plan B');

        $this->services->subscriptions()->cancelNow($subB, 'test', 1, null);
        self::assertSame([], self::userGroups($uid));
    }

    public function testGroupsOutsideTheMappingAreNeverTouched(): void
    {
        $managed = self::group('Managed');
        $manual  = self::group('Assigned by hand');
        $plan    = self::plan();
        $this->sync()->setPlanGroups($plan, [$managed]);

        $uid     = self::user();
        self::addToGroup($uid, $manual);
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false);
        $this->pay($orderId);
        self::assertSame([$managed, $manual], self::userGroups($uid));

        $this->services->subscriptions()->cancelNow((int) $this->order($orderId)->subscription_id, 'test', 1, null);
        self::assertSame([$manual], self::userGroups($uid));
    }

    public function testUsersWithoutAMemberRecordAreNotSynced(): void
    {
        $g    = self::group();
        $plan = self::plan();
        $this->sync()->setPlanGroups($plan, [$g]);
        $uid = self::user();
        self::addToGroup($uid, $g);

        self::assertSame(['added' => [], 'removed' => []], $this->sync()->syncUser($uid, 'system', null));
        self::assertSame([$g], self::userGroups($uid));
    }

    public function testSubscriptionSuspendAndResume(): void
    {
        $g    = self::group();
        $plan = self::plan();
        $this->sync()->setPlanGroups($plan, [$g]);
        [$uid, $subId] = $this->subscribed($plan);

        $this->services->subscriptions()->suspend($subId, 'test', 1, null);
        self::assertSame([], self::userGroups($uid));

        $this->services->subscriptions()->resume($subId, 1, null);
        self::assertSame([$g], self::userGroups($uid));
    }

    public function testMemberSuspendRemovesAndReactivateRestores(): void
    {
        $g    = self::group();
        $plan = self::plan();
        $this->sync()->setPlanGroups($plan, [$g]);
        [$uid] = $this->subscribed($plan);
        $memberId = (int) $this->services->members()->memberIdForUser($uid);

        $this->services->members()->suspend($memberId, 'abuse', 1);
        self::assertSame([], self::userGroups($uid));

        $this->services->members()->reactivate($memberId, 1);
        self::assertSame([$g], self::userGroups($uid));
    }

    public function testUpgradeSwapsTheGroupsOfThePlans(): void
    {
        $gSmall = self::group('Small');
        $gBig   = self::group('Big');
        $small  = self::plan(['price' => '100.00']);
        $big    = self::plan(['price' => '300.00']);
        $this->sync()->setPlanGroups($small, [$gSmall]);
        $this->sync()->setPlanGroups($big, [$gBig]);

        [$uid, $subId] = $this->subscribed($small);
        self::assertSame([$gSmall], self::userGroups($uid));

        $this->clock->advance('+5 days');
        $change  = $this->services->checkout()->changePlan(self::buyer($uid), $subId, $big);
        $orderId = (int) $change['order_id'];
        $this->pay($orderId);

        self::assertSame('upgrade', $this->order($orderId)->order_type);
        self::assertSame([$gBig], self::userGroups($uid));
    }

    public function testRollbackRevertsGroupChanges(): void
    {
        $g    = self::group();
        $plan = self::plan();
        $this->sync()->setPlanGroups($plan, [$g]);
        [$uid, $subId] = $this->subscribed($plan);

        try {
            $this->services->transactions()->run(function () use ($subId, $uid): void {
                $this->services->subscriptions()->cancelNow($subId, 'test', 1, null);
                self::assertSame([], self::userGroups($uid), 'removed inside the transaction');
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage()); // a missing exception would skip this and fail on the checks below
        }

        self::assertSame('active', $this->sub($subId)->status);
        self::assertSame([$g], self::userGroups($uid));
        self::assertSame(1, $this->auditCount($uid), 'the rolled back sync left no audit entry');
    }

    public function testAdministratorGroupsCannotBeMapped(): void
    {
        $ok   = self::group();
        $plan = self::plan();

        try {
            $this->sync()->setPlanGroups($plan, [$ok, $this->adminGroup]);
            self::fail('expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(['usergroups' => 'COM_JSM_ERROR_PLAN_GROUP_PRIVILEGED'], $e->errors);
        }

        self::assertSame([], $this->sync()->planGroups($plan), 'nothing was saved');
    }

    public function testUnknownGroupsAreRefusedAndMappingIsReplaceable(): void
    {
        $a    = self::group();
        $b    = self::group();
        $plan = self::plan();

        try {
            $this->sync()->setPlanGroups($plan, [999999]);
            self::fail('expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(['usergroups' => 'COM_JSM_ERROR_PLAN_GROUP_INVALID'], $e->errors);
        }

        $this->sync()->setPlanGroups($plan, [$a, $b, $a]);
        self::assertSame([$a, $b], $this->sync()->planGroups($plan));
        self::assertContains($a, $this->sync()->managedGroups());

        $this->sync()->setPlanGroups($plan, [$b]);
        self::assertSame([$b], $this->sync()->planGroups($plan));
    }

    public function testReconcileAllFixesDriftAndPreviewDoesNotWrite(): void
    {
        $g    = self::group();
        $plan = self::plan();

        // A member entitled to the plan before it was mapped to the group...
        [$entitled] = $this->subscribed($plan);
        $this->sync()->setPlanGroups($plan, [$g]);
        // ...and a member holding the group without any entitlement.
        $stale = self::user();
        $this->services->members()->ensureMember($stale);
        self::addToGroup($stale, $g);

        self::assertSame(['added' => [$g], 'removed' => []], $this->sync()->preview($entitled));
        self::assertSame(['added' => [], 'removed' => [$g]], $this->sync()->preview($stale));
        self::assertSame([], self::userGroups($entitled), 'preview writes nothing');

        $perUser = self::actionCount('member.groups_sync');
        $sweeps  = self::actionCount('member.groups_reconcile');
        $result  = $this->sync()->reconcileAll(2);

        self::assertSame(['users' => 2, 'added' => 1, 'removed' => 1], $result);
        self::assertSame([$g], self::userGroups($entitled));
        self::assertSame([], self::userGroups($stale));
        self::assertSame(['users' => 0, 'added' => 0, 'removed' => 0], $this->sync()->reconcileAll(), 'idempotent');

        self::assertSame($perUser, self::actionCount('member.groups_sync'), 'no per-member rows for the sweep');
        self::assertSame($sweeps + 1, self::actionCount('member.groups_reconcile'), 'one summary row; the idempotent run writes none');
        $row = self::$db->setQuery("SELECT actor_type, entity_id, new_values FROM jt_jsm_audit_logs WHERE action = 'member.groups_reconcile' ORDER BY id DESC")->loadObject();
        self::assertSame('system', $row->actor_type);
        self::assertNull($row->entity_id);
        self::assertSame(['users' => 2, 'added' => 1, 'removed' => 1], json_decode((string) $row->new_values, true));
    }

    private static function actionCount(string $action, ?int $entityId = null): int
    {
        return (int) self::value(
            'SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = ' . self::$db->quote($action)
            . ($entityId === null ? '' : ' AND entity_id = ' . $entityId)
        );
    }

    public function testPlanMappingChangeResyncsOnlyTheAffectedMembers(): void
    {
        $g     = self::group('Plan A');
        $gB    = self::group('Plan B');
        $planA = self::plan();
        $planB = self::plan();
        $this->sync()->setPlanGroups($planB, [$gB]);

        [$onA] = $this->subscribed($planA);
        [$onB] = $this->subscribed($planB);
        self::assertSame([$gB], self::userGroups($onB));
        // Drift on another plan: the mapping change of plan A must leave this member alone.
        self::$db->setQuery('DELETE FROM jt_user_usergroup_map WHERE user_id = ' . $onB)->execute();
        // A member holding plan A's new group without any entitlement.
        $stale = self::user();
        $this->services->members()->ensureMember($stale);
        self::addToGroup($stale, $g);

        $perUser = self::actionCount('member.groups_sync');
        $totals  = $this->sync()->changePlanGroups($planA, [$g], 'admin', 42);

        self::assertSame(['users' => 2, 'added' => 1, 'removed' => 1], $totals);
        self::assertSame([$g], self::userGroups($onA));
        self::assertSame([], self::userGroups($stale));
        self::assertSame([], self::userGroups($onB), 'a member of another plan is not touched');
        self::assertSame($perUser, self::actionCount('member.groups_sync'), 'no per-member rows for a mapping change');
        self::assertSame(1, self::actionCount('plan.groups_change', $planA));

        $row = self::$db->setQuery("SELECT actor_type, actor_id, old_values, new_values FROM jt_jsm_audit_logs WHERE action = 'plan.groups_change' ORDER BY id DESC")->loadObject();
        self::assertSame(['admin', 42], [$row->actor_type, (int) $row->actor_id]);
        self::assertSame(['groups' => []], json_decode((string) $row->old_values, true));
        self::assertSame(['groups' => [$g], 'users' => 2, 'added' => 1, 'removed' => 1], json_decode((string) $row->new_values, true));

        // Removing the group again takes it away from the entitled member only.
        self::assertSame(['users' => 1, 'added' => 0, 'removed' => 1], $this->sync()->changePlanGroups($planA, [], 'admin', 42));
        self::assertSame([], self::userGroups($onA));
        self::assertSame([], self::userGroups($onB));
        self::assertSame(2, self::actionCount('plan.groups_change', $planA));

        // An unchanged set is a no-op and is not audited.
        self::assertNull($this->sync()->changePlanGroups($planA, [], 'admin', 42));
        self::assertSame(2, self::actionCount('plan.groups_change', $planA));
        self::assertSame($perUser, self::actionCount('member.groups_sync'));
    }

    public function testSavePlanWithGroupsCreatesTheMappingAndSyncs(): void
    {
        $g  = self::group();
        $id = $this->sync()->savePlan($this->services->plans(), ['title' => 'Grouped', 'plan_type' => 'monthly', 'price' => '100', 'state' => 1], [$g], 9);

        self::assertSame([$g], $this->sync()->planGroups($id));
        self::assertSame(1, self::actionCount('plan.create', $id));
        self::assertSame(1, self::actionCount('plan.groups_change', $id));
    }

    public function testRefusedGroupLeavesThePlanUnchanged(): void
    {
        $ok   = self::group();
        $plan = self::plan(['title' => 'Before']);
        $this->sync()->setPlanGroups($plan, [$ok]);

        try {
            $this->sync()->savePlan($this->services->plans(), ['id' => $plan, 'title' => 'After', 'plan_type' => 'monthly', 'price' => '300', 'state' => 1], [$ok, $this->adminGroup], 9);
            self::fail('expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(['usergroups' => 'COM_JSM_ERROR_PLAN_GROUP_PRIVILEGED'], $e->errors);
        }

        self::assertSame('Before', self::value('SELECT title FROM jt_jsm_plans WHERE id = ' . $plan));
        self::assertSame([$ok], $this->sync()->planGroups($plan));
        self::assertSame(0, self::actionCount('plan.update', $plan));
    }

    public function testPlanSaveAndMappingRollBackTogether(): void
    {
        $g    = self::group();
        $plan = self::plan(['title' => 'Before']);
        [$uid] = $this->subscribed($plan);

        try {
            $this->services->transactions()->run(function () use ($plan, $g): void {
                $this->sync()->savePlan($this->services->plans(), ['id' => $plan, 'title' => 'After', 'plan_type' => 'monthly', 'price' => '300', 'state' => 1], [$g], 9);
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        // PlanService::save() joined the transaction instead of committing on its own.
        self::assertSame('Before', self::value('SELECT title FROM jt_jsm_plans WHERE id = ' . $plan));
        self::assertSame([], $this->sync()->planGroups($plan));
        self::assertSame([], self::userGroups($uid));
        self::assertSame(0, self::actionCount('plan.groups_change', $plan));
    }
}
