<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Joomla\CMS\Access\Access;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Keeps members in the Joomla user groups of the plans they are entitled to (#__jsm_plan_usergroups).
 *
 * Entitlement is whatever SubscriptionAccessService::getUserPlans() says, so access control and groups never
 * disagree. "JSM-managed" groups are the groups mapped to at least one plan: the sync adds the missing groups of
 * the entitled plans and removes only managed groups the user is no longer entitled to. Every other group a user
 * holds is never touched, and only users with a #__jsm_members row are synced.
 *
 * Writes go straight to #__user_usergroup_map (idempotent) rather than through User::save(), which would fire
 * user events and mail. syncUser() never opens a transaction itself: callers invoke it inside the transaction of
 * the status change, so a rollback reverts the groups with it. Groups with admin permissions can't be mapped.
 *
 * Audit: a single-user sync (status change) writes one `member.groups_sync` row per user whose groups changed.
 * Bulk operations write one summary row instead: `plan.groups_change` when a plan's mapping is saved,
 * `member.groups_reconcile` for the reconcile sweep.
 */
final class UserGroupSync
{
    /** @var array<int, bool> */
    private array $privileged = [];

    /**
     * Mapping snapshot shared by the users of one bulk operation (null outside it): managed groups and, per plan,
     * the groups it grants that exist and are not privileged.
     *
     * @var array{managed: list<int>, grants: array<int, list<int>>}|null
     */
    private ?array $bulk = null;

    /**
     * @param (\Closure(int): bool)|null $privilegedCheck true when a group may administer the site; defaults to
     *                                                    Joomla's core.admin / core.login.admin permission check
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly SubscriptionAccessService $access,
        private readonly TransactionRunner $tx,
        private readonly ?\Closure $privilegedCheck = null
    ) {
    }

    /** @return list<int> */
    public function planGroups(int $planId): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('group_id'))
            ->from($this->db->quoteName('#__jsm_plan_usergroups'))
            ->where($this->db->quoteName('plan_id') . ' = :pid')
            ->order($this->db->quoteName('group_id'))
            ->bind(':pid', $planId, ParameterType::INTEGER);

        return array_values(array_map('intval', $this->db->setQuery($query)->loadColumn()));
    }

    /**
     * Checks that every id is an existing, non-privileged Joomla user group.
     *
     * @param list<int> $groupIds
     * @return list<int> the ids, unique and sorted
     * @throws ValidationException
     */
    public function validateGroups(array $groupIds): array
    {
        $ids = [];

        foreach ($groupIds as $id) {
            if ((int) $id <= 0) {
                throw new ValidationException(['usergroups' => 'COM_JSM_ERROR_PLAN_GROUP_INVALID']);
            }

            $ids[(int) $id] = (int) $id;
        }

        $ids = array_values($ids);
        sort($ids);

        if ($ids !== [] && \count(array_intersect($ids, $this->existingGroups($ids))) !== \count($ids)) {
            throw new ValidationException(['usergroups' => 'COM_JSM_ERROR_PLAN_GROUP_INVALID']);
        }

        foreach ($ids as $id) {
            if ($this->isPrivileged($id)) {
                throw new ValidationException(['usergroups' => 'COM_JSM_ERROR_PLAN_GROUP_PRIVILEGED']);
            }
        }

        return $ids;
    }

    /**
     * Saves a plan and its group mapping as one unit: the groups are validated first, then the plan row, the
     * mapping and the resync of the affected members commit or roll back together. $plans must share this
     * request's TransactionRunner (ServiceFactory::plans() does), so its save joins the transaction.
     *
     * @param array<string, mixed> $input    plan form data for PlanService::save()
     * @param list<int>            $groupIds the complete group set of the plan
     * @throws ValidationException|NotFoundException
     */
    public function savePlan(PlanService $plans, array $input, array $groupIds, int $actorId): int
    {
        $groups = $this->validateGroups($groupIds);

        return $this->tx->run(function () use ($plans, $input, $groups, $actorId): int {
            $id = $plans->save($input, $actorId);
            $this->changePlanGroups($id, $groups, AuditLogService::ACTOR_ADMIN, $actorId);

            return $id;
        });
    }

    /**
     * Replaces a plan's groups, resyncs only the members it affects and writes one `plan.groups_change` audit
     * row (old and new groups, member totals). Nothing happens when the set is unchanged.
     *
     * @param list<int> $groupIds
     * @return array{users: int, added: int, removed: int}|null null when the mapping was already $groupIds
     * @throws ValidationException|NotFoundException
     */
    public function changePlanGroups(int $planId, array $groupIds, string $actorType, ?int $actorId): ?array
    {
        $groups = $this->validateGroups($groupIds);

        return $this->tx->run(function () use ($planId, $groups, $actorType, $actorId): ?array {
            $old = $this->planGroups($planId);

            if ($old === $groups) {
                return null;
            }

            $this->setPlanGroups($planId, $groups);
            $totals = $this->syncPlanChange($planId, $old, $groups);

            $this->audit->record(
                'plan.groups_change',
                'plan',
                $planId,
                $actorType,
                $actorId,
                ['groups' => $old],
                ['groups' => $groups] + $totals
            );

            return $totals;
        });
    }

    /**
     * Resyncs the members a plan's mapping change can affect: users with an active or grace subscription on the
     * plan, plus members currently holding a group that was added or removed. Everyone else keeps their groups
     * as they are (a later status change or the reconcile sweep fixes unrelated drift). Runs in one transaction
     * (or joins the open one) and writes no per-user audit rows: the caller records the summary.
     *
     * @param list<int> $oldGroups
     * @param list<int> $newGroups
     * @return array{users: int, added: int, removed: int} users = members whose groups changed
     */
    public function syncPlanChange(int $planId, array $oldGroups, array $newGroups): array
    {
        $changed = array_values(array_unique(array_merge(array_diff($oldGroups, $newGroups), array_diff($newGroups, $oldGroups))));
        $totals  = ['users' => 0, 'added' => 0, 'removed' => 0];

        if ($changed === []) {
            return $totals;
        }

        $statuses = [SubscriptionStatus::Active->value, SubscriptionStatus::Grace->value];
        $entitled = $this->db->setQuery(
            $this->db->createQuery()
                ->select('DISTINCT ' . $this->db->quoteName('m.user_id'))
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->join('INNER', $this->db->quoteName('#__jsm_members', 'm'), $this->db->quoteName('m.id') . ' = ' . $this->db->quoteName('s.member_id'))
                ->where($this->db->quoteName('s.plan_id') . ' = :pid')
                ->whereIn($this->db->quoteName('s.status'), $statuses, ParameterType::STRING)
                ->bind(':pid', $planId, ParameterType::INTEGER)
        )->loadColumn();

        $holders = $this->db->setQuery(
            $this->db->createQuery()
                ->select('DISTINCT ' . $this->db->quoteName('m.user_id'))
                ->from($this->db->quoteName('#__user_usergroup_map', 'g'))
                ->join('INNER', $this->db->quoteName('#__jsm_members', 'm'), $this->db->quoteName('m.user_id') . ' = ' . $this->db->quoteName('g.user_id'))
                ->whereIn($this->db->quoteName('g.group_id'), $changed)
        )->loadColumn();

        $users = array_values(array_unique(array_map('intval', array_merge($entitled, $holders))));
        sort($users);

        if ($users === []) {
            return $totals;
        }

        // A group just taken off the plan may be mapped to no plan any more; it was JSM-managed until now, so it
        // stays managed for this resync and is removed from the members no longer entitled to it.
        return $this->tx->run(function () use ($users, $totals, $oldGroups): array {
            $this->beginBulk($oldGroups);

            try {
                foreach ($users as $userId) {
                    $totals = self::tally($totals, $this->syncUser($userId, AuditLogService::ACTOR_SYSTEM, null, false));
                }
            } finally {
                $this->bulk = null;
            }

            return $totals;
        });
    }

    /**
     * Replaces the groups of a plan, without touching members or the audit log: changePlanGroups() is the
     * audited operation that also resyncs the affected members.
     *
     * @param list<int> $groupIds
     * @throws ValidationException|NotFoundException
     */
    public function setPlanGroups(int $planId, array $groupIds): void
    {
        $ids = $this->validateGroups($groupIds);

        $this->tx->run(function () use ($planId, $ids): void {
            $exists = (int) $this->db->setQuery(
                $this->db->createQuery()
                    ->select('COUNT(*)')
                    ->from($this->db->quoteName('#__jsm_plans'))
                    ->where($this->db->quoteName('id') . ' = :pid')
                    ->bind(':pid', $planId, ParameterType::INTEGER)
            )->loadResult();

            if ($exists === 0) {
                throw new NotFoundException('COM_JSM_ERROR_PLAN_NOT_FOUND');
            }

            $current = $this->planGroups($planId);

            foreach (array_diff($current, $ids) as $gone) {
                $this->db->setQuery(
                    $this->db->createQuery()
                        ->delete($this->db->quoteName('#__jsm_plan_usergroups'))
                        ->where($this->db->quoteName('plan_id') . ' = :pid')
                        ->where($this->db->quoteName('group_id') . ' = :gid')
                        ->bind(':pid', $planId, ParameterType::INTEGER)
                        ->bind(':gid', $gone, ParameterType::INTEGER)
                )->execute();
            }

            $now = $this->clock->now()->format(DateRange::DB_FORMAT);

            foreach (array_diff($ids, $current) as $added) {
                $row = (object) ['plan_id' => $planId, 'group_id' => $added, 'created' => $now];
                $this->db->insertObject('#__jsm_plan_usergroups', $row);
            }
        });
    }

    /** @return list<int> every group mapped to at least one plan */
    public function managedGroups(): array
    {
        $query = $this->db->createQuery()
            ->select('DISTINCT ' . $this->db->quoteName('group_id'))
            ->from($this->db->quoteName('#__jsm_plan_usergroups'));

        $groups = array_values(array_map('intval', $this->db->setQuery($query)->loadColumn()));
        sort($groups);

        return $groups;
    }

    /**
     * What a sync would change for the user, without writing.
     *
     * @return array{added: list<int>, removed: list<int>}
     */
    public function preview(int $userId): array
    {
        $plan = $this->plan($userId);

        return ['added' => $plan['added'], 'removed' => $plan['removed']];
    }

    /**
     * Brings the user's managed groups in line with the plans they are entitled to right now. Call it inside the
     * transaction of the change that may have altered the entitlement.
     *
     * @param bool $audit false inside a bulk operation, which records one summary row instead
     * @return array{added: list<int>, removed: list<int>}
     */
    public function syncUser(int $userId, string $actorType, ?int $actorId, bool $audit = true): array
    {
        $plan = $this->plan($userId);

        if ($plan['added'] === [] && $plan['removed'] === []) {
            return ['added' => [], 'removed' => []];
        }

        foreach ($plan['added'] as $groupId) {
            // INSERT only when missing: safe if another request added it meanwhile (the map has no unique key
            // on some Joomla versions, so this is a guarded insert, not INSERT IGNORE).
            $this->db->setQuery(
                'INSERT INTO ' . $this->db->quoteName('#__user_usergroup_map') . ' (' . $this->db->quoteName('user_id') . ', ' . $this->db->quoteName('group_id') . ')'
                . ' SELECT ' . $userId . ', ' . $groupId
                . ' FROM (SELECT 1) AS dummy WHERE NOT EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__user_usergroup_map')
                . ' WHERE ' . $this->db->quoteName('user_id') . ' = ' . $userId . ' AND ' . $this->db->quoteName('group_id') . ' = ' . $groupId . ')'
            )->execute();
        }

        if ($plan['removed'] !== []) {
            $this->db->setQuery(
                $this->db->createQuery()
                    ->delete($this->db->quoteName('#__user_usergroup_map'))
                    ->where($this->db->quoteName('user_id') . ' = :uid')
                    ->whereIn($this->db->quoteName('group_id'), $plan['removed'])
                    ->bind(':uid', $userId, ParameterType::INTEGER)
            )->execute();
        }

        if ($audit) {
            $after = array_values(array_diff(array_merge($plan['current'], $plan['added']), $plan['removed']));
            sort($after);

            $this->audit->record(
                'member.groups_sync',
                'member',
                $plan['memberId'],
                $actorType,
                $actorId,
                ['groups' => $plan['current']],
                ['groups' => $after, 'added' => $plan['added'], 'removed' => $plan['removed']]
            );
        }

        return ['added' => $plan['added'], 'removed' => $plan['removed']];
    }

    /**
     * Fixes drift for every member (imports, manual edits, missed syncs). Members are walked in id order in
     * batches of $limit, one transaction per member. When anything changed, one `member.groups_reconcile`
     * summary row is audited instead of a row per member.
     *
     * @return array{users: int, added: int, removed: int} users = members whose groups changed
     */
    public function reconcileAll(int $limit = 500): array
    {
        $limit  = max(1, $limit);
        $lastId = 0;
        $totals = ['users' => 0, 'added' => 0, 'removed' => 0];

        $this->beginBulk();

        try {
            do {
                $rows = $this->db->setQuery(
                    $this->db->createQuery()
                        ->select($this->db->quoteName(['id', 'user_id']))
                        ->from($this->db->quoteName('#__jsm_members'))
                        ->where($this->db->quoteName('id') . ' > :last')
                        ->order($this->db->quoteName('id'))
                        ->bind(':last', $lastId, ParameterType::INTEGER)
                        ->setLimit($limit)
                )->loadObjectList();

                foreach ($rows as $row) {
                    $lastId = (int) $row->id;
                    $totals = self::tally(
                        $totals,
                        $this->tx->run(fn (): array => $this->syncUser((int) $row->user_id, AuditLogService::ACTOR_SYSTEM, null, false))
                    );
                }
            } while (\count($rows) === $limit);
        } finally {
            $this->bulk = null;
        }

        if ($totals['users'] > 0) {
            $this->audit->record('member.groups_reconcile', 'member', null, AuditLogService::ACTOR_SYSTEM, null, null, $totals);
        }

        return $totals;
    }

    /** Whether a Joomla user group may administer the site or log in to the administrator. */
    public static function isAdminGroup(int $groupId): bool
    {
        return Access::checkGroup($groupId, 'core.admin') === true || Access::checkGroup($groupId, 'core.login.admin') === true;
    }

    /**
     * @param array{users: int, added: int, removed: int} $totals
     * @param array{added: list<int>, removed: list<int>} $result
     * @return array{users: int, added: int, removed: int}
     */
    private static function tally(array $totals, array $result): array
    {
        if ($result['added'] !== [] || $result['removed'] !== []) {
            $totals['users']++;
            $totals['added']   += \count($result['added']);
            $totals['removed'] += \count($result['removed']);
        }

        return $totals;
    }

    /**
     * Loads the mapping once for the users of a bulk operation (the caller clears $this->bulk when done).
     *
     * @param list<int> $alsoManaged groups treated as managed even if no plan maps them any more
     */
    private function beginBulk(array $alsoManaged = []): void
    {
        $rows = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['plan_id', 'group_id']))
                ->from($this->db->quoteName('#__jsm_plan_usergroups'))
        )->loadObjectList();

        $managed = [];

        foreach ($rows as $row) {
            $managed[(int) $row->group_id] = (int) $row->group_id;
        }

        $grantable = array_flip(array_filter(
            $this->existingGroups(array_values($managed)),
            fn (int $g): bool => !$this->isPrivileged($g)
        ));
        $grants = [];

        foreach ($rows as $row) {
            if (isset($grantable[(int) $row->group_id])) {
                $grants[(int) $row->plan_id][] = (int) $row->group_id;
            }
        }

        foreach ($alsoManaged as $groupId) {
            $managed[$groupId] = $groupId;
        }

        $managed = array_values($managed);
        sort($managed);
        $this->bulk = ['managed' => $managed, 'grants' => $grants];
    }

    /**
     * @return array{memberId: int, current: list<int>, added: list<int>, removed: list<int>}
     */
    private function plan(int $userId): array
    {
        $none     = ['memberId' => 0, 'current' => [], 'added' => [], 'removed' => []];
        $memberId = (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__jsm_members'))
                ->where($this->db->quoteName('user_id') . ' = :uid')
                ->bind(':uid', $userId, ParameterType::INTEGER)
        )->loadResult();

        if ($memberId === 0 || $userId <= 0) {
            return $none;
        }

        $managed = $this->bulk['managed'] ?? $this->managedGroups();

        if ($managed === []) {
            return ['memberId' => $memberId] + $none;
        }

        // The entitlement is memoised per request: forget it so the status change just written is seen.
        $this->access->reset();
        $plans = $this->access->getUserPlans($userId);

        $desired = [];

        if ($this->bulk !== null) {
            foreach ($plans as $planId) {
                array_push($desired, ...($this->bulk['grants'][$planId] ?? []));
            }

            $desired = array_values(array_unique($desired));
        } elseif ($plans !== []) {
            $query = $this->db->createQuery()
                ->select('DISTINCT ' . $this->db->quoteName('group_id'))
                ->from($this->db->quoteName('#__jsm_plan_usergroups'))
                ->whereIn($this->db->quoteName('plan_id'), $plans);
            $wanted = array_values(array_map('intval', $this->db->setQuery($query)->loadColumn()));

            // Stale ids (group deleted) and groups that gained admin permissions since mapping are never granted.
            foreach ($this->existingGroups($wanted) as $groupId) {
                if (!$this->isPrivileged($groupId)) {
                    $desired[] = $groupId;
                }
            }
        }

        $currentQuery = $this->db->createQuery()
            ->select($this->db->quoteName('group_id'))
            ->from($this->db->quoteName('#__user_usergroup_map'))
            ->where($this->db->quoteName('user_id') . ' = :uid')
            ->bind(':uid', $userId, ParameterType::INTEGER);
        $current = array_values(array_unique(array_map('intval', $this->db->setQuery($currentQuery)->loadColumn())));
        sort($current);

        $added   = array_values(array_diff($desired, $current));
        $removed = array_values(array_diff(array_intersect($current, $managed), $desired));
        sort($added);
        sort($removed);

        return ['memberId' => $memberId, 'current' => $current, 'added' => $added, 'removed' => $removed];
    }

    /**
     * @param list<int> $ids
     * @return list<int> the ids that are real Joomla user groups
     */
    private function existingGroups(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName('#__usergroups'))
            ->whereIn($this->db->quoteName('id'), $ids);

        return array_values(array_map('intval', $this->db->setQuery($query)->loadColumn()));
    }

    private function isPrivileged(int $groupId): bool
    {
        return $this->privileged[$groupId] ??= $this->privilegedCheck !== null
            ? ($this->privilegedCheck)($groupId)
            : self::isAdminGroup($groupId);
    }
}
