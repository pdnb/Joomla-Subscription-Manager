<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\MemberProfile;
use Jsm\Component\Jsm\Administrator\Domain\MemberStatus;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Member records linked 1:1 to Joomla users (#__users stays the identity table).
 */
final class MemberService
{
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly ?UserGroupSync $groups = null,
        private readonly ?PlanCatalogService $catalog = null
    ) {
    }

    /**
     * Returns the member id for a Joomla user, creating the row on first use. Safe under concurrency:
     * the UNIQUE(user_id) key makes a racing insert a no-op.
     *
     * @throws NotFoundException when the Joomla user does not exist
     */
    public function ensureMember(int $userId): int
    {
        if (!$this->userExists($userId)) {
            throw new NotFoundException('COM_JSM_ERROR_USER_NOT_FOUND');
        }

        if ($id = $this->memberIdForUser($userId)) {
            return $id;
        }

        $now    = $this->clock->now()->format(DateRange::DB_FORMAT);
        $active = MemberStatus::Active->value;

        // ON DUPLICATE KEY cannot be expressed with the query builder; every value here is an int cast
        // or a quote()d server-generated string, never request input.
        $sql ='INSERT INTO ' . $this->db->quoteName('#__jsm_members')
            . ' (' . implode(', ', $this->db->quoteName(['user_id', 'status', 'created', 'modified'])) . ')'
            . ' VALUES (' . (int) $userId . ', ' . $this->db->quote($active) . ', ' . $this->db->quote($now) . ', ' . $this->db->quote($now) . ')'
            . ' ON DUPLICATE KEY UPDATE ' . $this->db->quoteName('id') . ' = ' . $this->db->quoteName('id');
        $this->db->setQuery($sql)->execute();

        $id = (int) $this->memberIdForUser($userId);
        $this->audit->record('member.create', 'member', $id, AuditLogService::ACTOR_SYSTEM, null, null, ['user_id' => $userId]);

        return $id;
    }

    /**
     * Member updates their own billing profile. The user id must come from the session.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException|NotFoundException|StateConflictException
     */
    public function updateOwnProfile(int $userId, array $input): void
    {
        $data     = MemberProfile::normalise($input);
        $memberId = $this->ensureMember($userId);
        $member   = $this->get($memberId);

        if ($member->status === MemberStatus::UserDeleted->value) {
            throw new StateConflictException('COM_JSM_ERROR_MEMBER_NOT_EDITABLE');
        }

        $this->writeProfile($memberId, $data, (array) $member, 'member.profile.update', AuditLogService::ACTOR_USER, $userId);
    }

    /**
     * Administrator edits billing fields and notes.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException|NotFoundException
     */
    public function adminUpdate(int $memberId, array $input, int $actorId): void
    {
        $member = $this->get($memberId);
        $data   = MemberProfile::normalise($input, true);
        $this->writeProfile($memberId, $data, (array) $member, 'member.admin.update', AuditLogService::ACTOR_ADMIN, $actorId);
    }

    /**
     * Administrator links an existing Joomla user as a member.
     *
     * @param array<string, mixed> $input
     */
    public function adminCreate(int $userId, array $input, int $actorId): int
    {
        if ($this->memberIdForUser($userId)) {
            throw new ValidationException(['user_id' => 'COM_JSM_ERROR_MEMBER_EXISTS']);
        }

        $data     = MemberProfile::normalise($input, true);
        $memberId = $this->ensureMember($userId);
        $this->writeProfile($memberId, $data, (array) $this->get($memberId), 'member.admin.create', AuditLogService::ACTOR_ADMIN, $actorId);

        return $memberId;
    }

    /** @throws StateConflictException|ValidationException|NotFoundException */
    public function suspend(int $memberId, string $reason, int $actorId): void
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new ValidationException(['suspend_reason' => 'COM_JSM_ERROR_SUSPEND_REASON_REQUIRED']);
        }

        $this->transition($memberId, MemberStatus::Suspended, $actorId, AuditLogService::ACTOR_ADMIN, $reason);
    }

    /** @throws StateConflictException|NotFoundException */
    public function reactivate(int $memberId, int $actorId): void
    {
        $this->transition($memberId, MemberStatus::Active, $actorId, AuditLogService::ACTOR_ADMIN, null);
    }

    /** Called when Joomla deletes the user. Keeps the row (financial history) and flags it. */
    public function markUserDeleted(int $userId): void
    {
        $memberId = $this->memberIdForUser($userId);

        if (!$memberId) {
            return;
        }

        $member = $this->get($memberId);

        if ($member->status === MemberStatus::UserDeleted->value) {
            return;
        }

        $this->transition($memberId, MemberStatus::UserDeleted, null, AuditLogService::ACTOR_SYSTEM, null);
    }

    /** @throws NotFoundException */
    public function get(int $memberId): object
    {
        $row = $this->db->setQuery(
            $this->db->createQuery()
                ->select('*')
                ->from($this->db->quoteName('#__jsm_members'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $memberId, ParameterType::INTEGER)
        )->loadObject();

        if (!$row) {
            throw new NotFoundException('COM_JSM_ERROR_MEMBER_NOT_FOUND');
        }

        return $row;
    }

    /**
     * Read-only detail for the admin member page.
     *
     * @return array{member: object, user: ?object, subscriptions: list<object>, history: list<object>, payments: list<object>}
     */
    public function getDetail(int $memberId): array
    {
        $member = $this->get($memberId);
        $uid    = (int) $member->user_id;

        $user = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'name', 'username', 'email', 'block', 'registerDate', 'lastvisitDate']))
                ->from($this->db->quoteName('#__users'))
                ->where($this->db->quoteName('id') . ' = :uid')
                ->bind(':uid', $uid, ParameterType::INTEGER)
        )->loadObject() ?: null;

        $subscriptions = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(
                    ['s.id', 's.status', 's.auto_renew_status', 's.start_date', 's.end_date', 's.grace_end', 's.created', 'p.title'],
                    ['id', 'status', 'auto_renew_status', 'start_date', 'end_date', 'grace_end', 'created', 'plan_title']
                ))
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->join('INNER', $this->db->quoteName('#__jsm_plans', 'p'), $this->db->quoteName('p.id') . ' = ' . $this->db->quoteName('s.plan_id'))
                ->where($this->db->quoteName('s.member_id') . ' = :mid')
                ->order($this->db->quoteName('s.created') . ' DESC')
                ->bind(':mid', $memberId, ParameterType::INTEGER)
        )->loadObjectList();

        $history = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['h.subscription_id', 'h.action', 'h.from_status', 'h.to_status', 'h.reason', 'h.actor_type', 'h.created']))
                ->from($this->db->quoteName('#__jsm_subscription_history', 'h'))
                ->join('INNER', $this->db->quoteName('#__jsm_subscriptions', 's'), $this->db->quoteName('s.id') . ' = ' . $this->db->quoteName('h.subscription_id'))
                ->where($this->db->quoteName('s.member_id') . ' = :mid')
                ->order($this->db->quoteName('h.created') . ' DESC, ' . $this->db->quoteName('h.id') . ' DESC')
                ->bind(':mid', $memberId, ParameterType::INTEGER)
                ->setLimit(200)
        )->loadObjectList();

        $payments = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(
                    ['pay.id', 'pay.payment_number', 'pay.provider', 'pay.amount', 'pay.refunded_amount', 'pay.currency', 'pay.status', 'pay.paid_at', 'pay.created', 'o.order_number', 'm.title'],
                    ['id', 'payment_number', 'provider', 'amount', 'refunded_amount', 'currency', 'status', 'paid_at', 'created', 'order_number', 'method_title']
                ))
                ->from($this->db->quoteName('#__jsm_payments', 'pay'))
                ->join('INNER', $this->db->quoteName('#__jsm_orders', 'o'), $this->db->quoteName('o.id') . ' = ' . $this->db->quoteName('pay.order_id'))
                ->join('LEFT', $this->db->quoteName('#__jsm_payment_methods', 'm'), $this->db->quoteName('m.id') . ' = ' . $this->db->quoteName('pay.payment_method_id'))
                ->where($this->db->quoteName('o.member_id') . ' = :mid')
                ->order($this->db->quoteName('pay.created') . ' DESC')
                ->bind(':mid', $memberId, ParameterType::INTEGER)
                ->setLimit(200)
        )->loadObjectList();

        return ['member' => $member, 'user' => $user, 'subscriptions' => $subscriptions, 'history' => $history, 'payments' => $payments];
    }

    /** @return array<string, ?string> profile fields of the user's member row (empty when none yet) */
    public function getOwnProfile(int $userId): array
    {
        $memberId = $this->memberIdForUser($userId);

        if (!$memberId) {
            return array_fill_keys(MemberProfile::FIELDS, null);
        }

        $row = (array) $this->get($memberId);

        return array_intersect_key($row, array_flip(MemberProfile::FIELDS));
    }

    /**
     * Remembers the plan a visitor picked on the registration form, to be offered at their first login. Only a
     * plan the public could see right now (published, guest/public view levels, current language) is accepted;
     * anything else is ignored. Never throws for a bad plan id: registration must not depend on it.
     *
     * @param list<int> $viewLevels view levels of a guest
     * @return bool true when the plan was remembered
     */
    public function rememberSignupPlan(int $userId, int $planId, array $viewLevels, ?string $language): bool
    {
        if ($planId <= 0 || $this->catalog === null) {
            return false;
        }

        try {
            $this->catalog->getPublished($planId, $viewLevels, $language);
        } catch (NotFoundException) {
            return false;
        }

        $memberId = $this->ensureMember($userId);
        $now      = $this->clock->now()->format(DateRange::DB_FORMAT);

        $this->db->setQuery(
            $this->db->createQuery()
                ->update($this->db->quoteName('#__jsm_members'))
                ->set($this->db->quoteName('signup_plan_id') . ' = :plan')
                ->set($this->db->quoteName('signup_plan_at') . ' = :at')
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':plan', $planId, ParameterType::INTEGER)
                ->bind(':at', $now)
                ->bind(':id', $memberId, ParameterType::INTEGER)
        )->execute();

        $this->audit->record('member.signup_plan', 'member', $memberId, AuditLogService::ACTOR_USER, $userId, null, ['plan_id' => $planId]);

        return true;
    }

    /**
     * Returns the remembered registration plan and forgets it in the same transaction, so it is used at most once.
     * Null when there is none, or it was remembered before $notBefore (it then expires and is cleared too).
     */
    public function takeSignupPlan(int $userId, \DateTimeImmutable $notBefore): ?int
    {
        $this->db->transactionStart();

        try {
            $row = $this->db->setQuery(
                'SELECT id, signup_plan_id, signup_plan_at FROM ' . $this->db->quoteName('#__jsm_members')
                . ' WHERE ' . $this->db->quoteName('user_id') . ' = ' . (int) $userId . ' AND ' . $this->db->quoteName('signup_plan_id') . ' IS NOT NULL FOR UPDATE'
            )->loadObject();

            if (!$row) {
                $this->db->transactionCommit();

                return null;
            }

            $this->db->setQuery(
                'UPDATE ' . $this->db->quoteName('#__jsm_members') . ' SET ' . $this->db->quoteName('signup_plan_id') . ' = NULL, '
                . $this->db->quoteName('signup_plan_at') . ' = NULL WHERE ' . $this->db->quoteName('id') . ' = ' . (int) $row->id
            )->execute();
            $this->db->transactionCommit();
        } catch (\Throwable $e) {
            $this->db->transactionRollback();
            throw $e;
        }

        $at = $row->signup_plan_at === null ? null : new \DateTimeImmutable((string) $row->signup_plan_at, new \DateTimeZone('UTC'));

        return $at !== null && $at >= $notBefore ? (int) $row->signup_plan_id : null;
    }

    /** True when the user already holds the plan: an active, grace or suspended subscription. */
    public function holdsPlan(int $userId, int $planId): bool
    {
        $statuses = [SubscriptionStatus::Active->value, SubscriptionStatus::Grace->value, SubscriptionStatus::Suspended->value];

        return (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->join('INNER', $this->db->quoteName('#__jsm_members', 'm'), $this->db->quoteName('m.id') . ' = ' . $this->db->quoteName('s.member_id'))
                ->where($this->db->quoteName('m.user_id') . ' = :uid')
                ->where($this->db->quoteName('s.plan_id') . ' = :plan')
                ->whereIn($this->db->quoteName('s.status'), $statuses, ParameterType::STRING)
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->bind(':plan', $planId, ParameterType::INTEGER)
        )->loadResult() > 0;
    }

    /** True when the user has no member row yet, or an active one (a suspended or deleted member is not sent to checkout). */
    public function isActiveOrNew(int $userId): bool
    {
        $memberId = $this->memberIdForUser($userId);

        return $memberId === null || $this->get($memberId)->status === MemberStatus::Active->value;
    }

    public function memberIdForUser(int $userId): ?int
    {
        $id = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__jsm_members'))
                ->where($this->db->quoteName('user_id') . ' = :uid')
                ->bind(':uid', $userId, ParameterType::INTEGER)
        )->loadResult();

        return $id ? (int) $id : null;
    }

    private function userExists(int $userId): bool
    {
        return $userId > 0 && (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__users'))
                ->where($this->db->quoteName('id') . ' = :uid')
                ->bind(':uid', $userId, ParameterType::INTEGER)
        )->loadResult() === 1;
    }

    /**
     * @param array<string, ?string> $data
     * @param array<string, mixed>   $before
     */
    private function writeProfile(int $memberId, array $data, array $before, string $action, string $actorType, int $actorId): void
    {
        $row           = (object) $data;
        $row->id       = $memberId;
        $row->modified = $this->clock->now()->format(DateRange::DB_FORMAT);
        $this->db->updateObject('#__jsm_members', $row, 'id', true);

        $changedOld = [];
        $changedNew = [];

        foreach ($data as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $changedOld[$key] = $before[$key] ?? null;
                $changedNew[$key] = $value;
            }
        }

        if ($changedNew !== []) {
            $this->audit->record($action, 'member', $memberId, $actorType, $actorId, $changedOld, $changedNew);
        }
    }

    private function transition(int $memberId, MemberStatus $target, ?int $actorId, string $actorType, ?string $reason): void
    {
        $this->db->transactionStart();

        try {
            $member  = $this->db->setQuery(
                'SELECT * FROM ' . $this->db->quoteName('#__jsm_members') . ' WHERE ' . $this->db->quoteName('id') . ' = ' . (int) $memberId . ' FOR UPDATE'
            )->loadObject();

            if (!$member) {
                throw new NotFoundException('COM_JSM_ERROR_MEMBER_NOT_FOUND');
            }

            $current = MemberStatus::tryFrom((string) $member->status) ?? MemberStatus::Active;

            if (!$current->canTransitionTo($target)) {
                throw new StateConflictException('COM_JSM_ERROR_MEMBER_TRANSITION_NOT_ALLOWED');
            }

            $now = $this->clock->now()->format(DateRange::DB_FORMAT);
            $row = (object) ['id' => $memberId, 'status' => $target->value, 'modified' => $now];

            if ($target === MemberStatus::Suspended) {
                $row->suspended_at   = $now;
                $row->suspended_by   = $actorId;
                $row->suspend_reason = $reason;
            } elseif ($target === MemberStatus::Active) {
                $row->suspended_at   = null;
                $row->suspended_by   = null;
                $row->suspend_reason = null;
            }

            $this->db->updateObject('#__jsm_members', $row, 'id', true);

            $this->audit->record(
                match ($target) {
                    MemberStatus::Suspended   => 'member.suspend',
                    MemberStatus::Active      => 'member.reactivate',
                    MemberStatus::UserDeleted => 'member.user_deleted',
                },
                'member',
                $memberId,
                $actorType,
                $actorId,
                ['status' => $current->value],
                array_filter(['status' => $target->value, 'reason' => $reason], static fn ($v) => $v !== null)
            );

            // A suspended or deleted member is not entitled, a reactivated one is again: groups follow, atomically.
            $this->groups?->syncUser((int) $member->user_id, $actorType, $actorId);

            $this->db->transactionCommit();
        } catch (\Throwable $e) {
            $this->db->transactionRollback();
            throw $e;
        }
    }
}
