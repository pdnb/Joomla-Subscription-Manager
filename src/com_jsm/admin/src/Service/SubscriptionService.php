<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\AutoRenewStatus;
use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\NotificationEvent;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Domain\PlanTerms;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Subscription lifecycle. Every change runs in a transaction on a row locked FOR UPDATE, checks the transition
 * against SubscriptionStatus, increments `version` and writes a history row.
 *
 * Only OrderFulfilmentService calls applyPaidOrder(), which is the one path from 'pending' to 'active' and the
 * one path that extends or changes a paid period. Nothing here activates a subscription on request input.
 */
final class SubscriptionService
{
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx,
        private readonly OrderService $orders,
        private readonly SubscriptionHistory $history,
        private readonly ?NotificationService $notifications = null,
        private readonly \DateTimeZone $siteZone = new \DateTimeZone('UTC')
    ) {
    }

    /** New subscription awaiting its first order's payment. Inside a transaction only. */
    public function createPending(int $userId, int $memberId, int $planId, bool $autoRenew, string $actorType, ?int $actorId): int
    {
        if (!$this->tx->active()) {
            throw new \LogicException('Subscriptions are created inside a transaction');
        }

        $now = $this->clock->now()->format(DateRange::DB_FORMAT);
        $row = (object) [
            'user_id'           => $userId,
            'member_id'         => $memberId,
            'plan_id'           => $planId,
            'status'            => SubscriptionStatus::Pending->value,
            'auto_renew_status' => ($autoRenew ? AutoRenewStatus::Active : AutoRenewStatus::Off)->value,
            'version'           => 1,
            'created'           => $now,
            'modified'          => $now,
        ];
        $this->db->insertObject('#__jsm_subscriptions', $row, 'id');

        $this->history->record((int) $row->id, SubscriptionHistory::CREATE, null, SubscriptionStatus::Pending->value, $actorType, $actorId, ['to_plan_id' => $planId]);

        return (int) $row->id;
    }

    /**
     * Applies a paid order to its subscription. Called only by OrderFulfilmentService, inside its transaction,
     * after the order has been verified as paid (or as a zero-total order).
     *
     * @param object $item       the order's snapshot line (#__jsm_order_items)
     * @param bool   $autoRenewAllowed whether the (new) plan permits auto-renewal right now
     */
    public function applyPaidOrder(object $order, object $item, ?int $paymentId, bool $autoRenewAllowed, string $actorType, ?int $actorId): void
    {
        $sub   = $this->lockOrFail((int) $order->subscription_id);
        $terms = PlanTerms::fromOrderItem($item);
        $now   = $this->clock->now();
        $from  = SubscriptionStatus::from((string) $sub->status);
        $type  = OrderType::from((string) $order->order_type);
        $ctx   = ['order_id' => (int) $order->id, 'payment_id' => $paymentId, 'end_date_before' => $sub->end_date];

        $row = ['grace_end' => null, 'renewal_attempts' => 0, 'cancel_at_period_end' => 0, 'pending_plan_id' => null];

        switch ($type) {
            case OrderType::New:
                if ($from !== SubscriptionStatus::Pending) {
                    throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NOT_PENDING');
                }

                $trialDays = (int) $item->trial_days;
                $end       = $trialDays > 0 ? $now->modify('+' . $trialDays . ' days') : $terms->periodEnd($now, null, $this->siteZone);

                $row += [
                    'status'     => SubscriptionStatus::Active->value,
                    'start_date' => self::db($now),
                    'end_date'   => self::db($end),
                    'trial_end'  => $trialDays > 0 ? self::db($end) : null,
                ];
                $action = SubscriptionHistory::ACTIVATE;
                break;

            case OrderType::Renewal:
            case OrderType::Downgrade:
                if (!\in_array($from, [SubscriptionStatus::Active, SubscriptionStatus::Grace, SubscriptionStatus::Expired], true)) {
                    throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NOT_RENEWABLE');
                }

                // Paying during the period or the grace period continues from the old end date (no gap, no lost
                // days); paying after expiry starts a fresh period now.
                $oldEnd    = $sub->end_date ? self::utc((string) $sub->end_date) : $now;
                $continues = $from === SubscriptionStatus::Grace || ($from === SubscriptionStatus::Active && $oldEnd >= $now);
                $start     = $continues ? $oldEnd : $now;
                $anchor    = null;

                if ($continues && $type === OrderType::Renewal && !$terms->hasFixedEnd()) {
                    // Keep the billing day. An end date clamped to a short month's last day (31 Jan -> 28 Feb)
                    // gets its day back from the term start (-> 31 Mar).
                    $anchor = (int) $oldEnd->format('j');

                    if ($sub->start_date && $oldEnd->format('j') === $oldEnd->format('t')) {
                        $anchor = max($anchor, (int) self::utc((string) $sub->start_date)->format('j'));
                    }
                }

                $end = $terms->periodEnd($start, $anchor, $this->siteZone);

                $row += [
                    'status'        => SubscriptionStatus::Active->value,
                    'end_date'      => self::db($end),
                    'renewal_count' => (int) $sub->renewal_count + 1,
                ];

                if (!$continues) {
                    $row['start_date'] = self::db($start); // a fresh term after expiry
                }

                if ($type === OrderType::Downgrade || (int) $sub->plan_id !== $terms->planId) {
                    $row['plan_id']    = $terms->planId;
                    $row['start_date'] = self::db($start);
                    $ctx += ['from_plan_id' => (int) $sub->plan_id, 'to_plan_id' => $terms->planId];
                }

                $action = $type === OrderType::Downgrade ? SubscriptionHistory::DOWNGRADE : SubscriptionHistory::RENEW;
                break;

            case OrderType::Upgrade:
                if (!\in_array($from, [SubscriptionStatus::Active, SubscriptionStatus::Grace], true)) {
                    throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NOT_CHANGEABLE');
                }

                $row += [
                    'status'     => SubscriptionStatus::Active->value,
                    'plan_id'    => $terms->planId,
                    'start_date' => self::db($now),
                    'end_date'   => self::db($terms->periodEnd($now, null, $this->siteZone)),
                    'trial_end'  => null,
                ];
                $ctx   += ['from_plan_id' => (int) $sub->plan_id, 'to_plan_id' => $terms->planId];
                $action = SubscriptionHistory::UPGRADE;
                break;

            default:
                throw new StateConflictException('COM_JSM_ERROR_ORDER_TYPE_UNSUPPORTED');
        }

        $to = SubscriptionStatus::from($row['status']);

        if ($from !== $to && !$from->canTransitionTo($to)) {
            throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_TRANSITION_NOT_ALLOWED');
        }

        // Auto-renewal follows the plan actually held after this order.
        $autoRenew = AutoRenewStatus::from((string) $sub->auto_renew_status);

        if (!$terms->isRecurring() || !$autoRenewAllowed) {
            $autoRenew = AutoRenewStatus::Off;
        } elseif ($autoRenew === AutoRenewStatus::Cancelled || $autoRenew === AutoRenewStatus::Failed) {
            // An explicit payment to continue re-enables nothing silently: the member turns it back on if wanted.
            $autoRenew = AutoRenewStatus::Off;
        }

        $row['auto_renew_status'] = $autoRenew->value;
        $row['next_billing_at']   = $autoRenew === AutoRenewStatus::Active ? $row['end_date'] : null;

        $this->update($sub, $row);
        $this->history->record((int) $sub->id, $action, $from->value, $to->value, $actorType, $actorId, $ctx + ['end_date_after' => $row['end_date']]);

        $renewed = $action === SubscriptionHistory::RENEW || $action === SubscriptionHistory::DOWNGRADE;
        $this->notifications?->subscriptionEvent(
            $renewed ? NotificationEvent::SubscriptionRenewed : NotificationEvent::SubscriptionActivated,
            (int) $sub->id,
            ($renewed ? 'subscription_renewed:' : 'subscription_activated:') . (int) $sub->id . ':' . (int) $order->id
        );
    }

    /**
     * The member stops their subscription at the end of the paid period: access continues until end_date, no
     * renewal order is issued and auto-renewal is cancelled. During grace there is no paid time left, so the
     * subscription ends immediately.
     */
    public function cancelAtPeriodEnd(int $subscriptionId, int $userId): void
    {
        $this->tx->run(function () use ($subscriptionId, $userId): void {
            $sub    = $this->lockOwned($subscriptionId, $userId);
            $status = SubscriptionStatus::from((string) $sub->status);

            if ($status === SubscriptionStatus::Grace) {
                $this->cancelLocked($sub, AuditLogService::ACTOR_USER, $userId, 'cancelled by member during grace');

                return;
            }

            if ($status !== SubscriptionStatus::Active || $sub->end_date === null || (int) $sub->cancel_at_period_end === 1) {
                throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NOT_CANCELLABLE');
            }

            $this->update($sub, [
                'cancel_at_period_end' => 1,
                'auto_renew_status'    => $sub->auto_renew_status === AutoRenewStatus::Off->value ? AutoRenewStatus::Off->value : AutoRenewStatus::Cancelled->value,
                'next_billing_at'      => null,
                'pending_plan_id'      => null,
            ]);
            $this->history->record($subscriptionId, SubscriptionHistory::CANCEL_SCHEDULED, $status->value, $status->value, AuditLogService::ACTOR_USER, $userId, [
                'end_date_before' => $sub->end_date,
                'reason'          => 'access ends at period end',
            ]);
        });
    }

    /** The member changes their mind before the period ends. */
    public function undoCancel(int $subscriptionId, int $userId): void
    {
        $this->tx->run(function () use ($subscriptionId, $userId): void {
            $sub = $this->lockOwned($subscriptionId, $userId);

            if ($sub->status !== SubscriptionStatus::Active->value || (int) $sub->cancel_at_period_end !== 1) {
                throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NOT_CANCELLED');
            }

            $this->update($sub, ['cancel_at_period_end' => 0]);
            $this->history->record($subscriptionId, SubscriptionHistory::CANCEL_UNDONE, $sub->status, $sub->status, AuditLogService::ACTOR_USER, $userId);
        });
    }

    /**
     * Turns automatic renewal on or off. On means JSM issues the renewal order before the period ends (and, with a
     * tokenised gateway from Phase 4, charges it); it never extends access without a paid order.
     */
    public function setAutoRenew(int $subscriptionId, int $userId, bool $on): void
    {
        $this->tx->run(function () use ($subscriptionId, $userId, $on): void {
            $sub  = $this->lockOwned($subscriptionId, $userId);
            $plan = $this->plan((int) $sub->plan_id);

            if (!\in_array($sub->status, SubscriptionStatus::entitledValues(), true) || (int) $sub->cancel_at_period_end === 1) {
                throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_AUTORENEW_UNAVAILABLE');
            }

            if ($on && (!PlanTerms::fromPlan($plan)->isRecurring() || !(int) $plan->allow_auto_renew)) {
                throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_AUTORENEW_UNAVAILABLE');
            }

            $target = $on ? AutoRenewStatus::Active : AutoRenewStatus::Off;

            if ($sub->auto_renew_status === $target->value) {
                return;
            }

            $this->update($sub, [
                'auto_renew_status' => $target->value,
                'next_billing_at'   => $on ? $sub->end_date : null,
                'renewal_attempts'  => 0,
            ]);
            $this->history->record($subscriptionId, SubscriptionHistory::AUTO_RENEW, $sub->status, $sub->status, AuditLogService::ACTOR_USER, $userId, [
                'reason' => 'auto-renew ' . $target->value,
            ]);
        });
    }

    /**
     * Schedules a move to a cheaper plan at the next renewal (no refund, no immediate change). Inside a
     * transaction, on a subscription already locked by the caller.
     */
    public function scheduleChange(object $sub, int $planId, string $actorType, ?int $actorId): void
    {
        $this->update($sub, ['pending_plan_id' => $planId]);
        $this->history->record((int) $sub->id, SubscriptionHistory::CHANGE_SCHEDULED, $sub->status, $sub->status, $actorType, $actorId, [
            'from_plan_id'    => (int) $sub->plan_id,
            'to_plan_id'      => $planId,
            'end_date_before' => $sub->end_date,
            'reason'          => 'takes effect at the next renewal',
        ]);
    }

    /** The member withdraws a scheduled plan change. Open renewal orders for the scheduled plan are cancelled. */
    public function clearScheduledChange(int $subscriptionId, int $userId): void
    {
        $this->tx->run(function () use ($subscriptionId, $userId): void {
            $sub = $this->lockOwned($subscriptionId, $userId);

            if ($sub->pending_plan_id === null) {
                throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NO_CHANGE');
            }

            foreach ($this->orders->openForSubscription($subscriptionId, [OrderType::Downgrade]) as $open) {
                if (!$this->orders->hasPaymentInFlight((int) $open->id)) {
                    $this->orders->close((int) $open->id, OrderStatus::Cancelled, AuditLogService::ACTOR_USER, $userId, 'plan change withdrawn');
                }
            }

            $this->update($sub, ['pending_plan_id' => null]);
            $this->history->record($subscriptionId, SubscriptionHistory::CHANGE_CLEARED, $sub->status, $sub->status, AuditLogService::ACTOR_USER, $userId, [
                'to_plan_id' => (int) $sub->pending_plan_id,
            ]);
        });
    }

    /**
     * Administrator ends a subscription now. Open orders without a payment in flight are cancelled so a late
     * payment cannot revive it. $expectedVersion guards against acting on a stale screen.
     */
    public function cancelNow(int $subscriptionId, string $reason, int $adminId, ?int $expectedVersion): void
    {
        $reason = self::reason($reason);

        $this->tx->run(function () use ($subscriptionId, $reason, $adminId, $expectedVersion): void {
            $sub = $this->lockOrFail($subscriptionId, $expectedVersion);
            $this->cancelLocked($sub, AuditLogService::ACTOR_ADMIN, $adminId, $reason);
        });
    }

    public function suspend(int $subscriptionId, string $reason, int $adminId, ?int $expectedVersion): void
    {
        $reason = self::reason($reason);

        $this->tx->run(function () use ($subscriptionId, $reason, $adminId, $expectedVersion): void {
            $sub  = $this->lockOrFail($subscriptionId, $expectedVersion);
            $from = SubscriptionStatus::from((string) $sub->status);

            if (!$from->canTransitionTo(SubscriptionStatus::Suspended)) {
                throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_TRANSITION_NOT_ALLOWED');
            }

            $this->update($sub, ['status' => SubscriptionStatus::Suspended->value, 'suspended_at' => self::db($this->clock->now())]);
            $this->history->record($subscriptionId, SubscriptionHistory::SUSPEND, $from->value, SubscriptionStatus::Suspended->value, AuditLogService::ACTOR_ADMIN, $adminId, ['reason' => $reason]);
            $this->audit->record('subscription.suspend', 'subscription', $subscriptionId, AuditLogService::ACTOR_ADMIN, $adminId, ['status' => $from->value], ['status' => 'suspended', 'reason' => $reason]);
        });
    }

    /** Lifts a suspension: back to active if paid time remains, otherwise expired. Suspended time is not refunded. */
    public function resume(int $subscriptionId, int $adminId, ?int $expectedVersion): void
    {
        $this->tx->run(function () use ($subscriptionId, $adminId, $expectedVersion): void {
            $sub = $this->lockOrFail($subscriptionId, $expectedVersion);

            if ($sub->status !== SubscriptionStatus::Suspended->value) {
                throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_TRANSITION_NOT_ALLOWED');
            }

            $paidTimeLeft = $sub->end_date === null || self::utc((string) $sub->end_date) > $this->clock->now();
            $to           = $paidTimeLeft ? SubscriptionStatus::Active : SubscriptionStatus::Expired;

            $this->update($sub, ['status' => $to->value, 'suspended_at' => null]);
            $this->history->record($subscriptionId, SubscriptionHistory::RESUME, SubscriptionStatus::Suspended->value, $to->value, AuditLogService::ACTOR_ADMIN, $adminId);
            $this->audit->record('subscription.resume', 'subscription', $subscriptionId, AuditLogService::ACTOR_ADMIN, $adminId, ['status' => 'suspended'], ['status' => $to->value]);
        });
    }

    /**
     * Time-driven transitions, idempotent and safe to run repeatedly (the scheduler in Phase 6 calls it; the admin
     * can run it from Subscriptions):
     *  - active past end_date with cancel_at_period_end -> cancelled
     *  - active past end_date -> grace until end_date + grace days (plan override or global), or expired if 0
     *  - grace past grace_end -> expired
     *
     * @return array{grace: int, expired: int, cancelled: int}
     */
    public const LIFECYCLE_ALL   = 'all';
    public const LIFECYCLE_ENDED = 'ended';
    public const LIFECYCLE_GRACE = 'grace';

    /**
     * Moves subscriptions whose time is up. $scope limits the work to one scheduled task: 'ended' handles active
     * subscriptions past end_date (grace, expiry or the scheduled cancellation), 'grace' expires those whose grace
     * period is over. Each row is re-checked under its lock, so concurrent or repeated runs change nothing twice.
     *
     * @return array{grace: int, expired: int, cancelled: int}
     */
    public function processLifecycle(int $defaultGraceDays, int $limit = 500, string $scope = self::LIFECYCLE_ALL): array
    {
        $now    = $this->clock->now();
        $nowDb  = (string) self::db($now);
        $counts = ['grace' => 0, 'expired' => 0, 'cancelled' => 0];
        $ended  = '(' . $this->db->quoteName('status') . " = 'active' AND " . $this->db->quoteName('end_date') . ' IS NOT NULL AND ' . $this->db->quoteName('end_date') . ' <= :now1)';
        $grace  = '(' . $this->db->quoteName('status') . " = 'grace' AND " . $this->db->quoteName('grace_end') . ' <= :now2)';
        $where  = match ($scope) {
            self::LIFECYCLE_ENDED => $ended . ' AND :now2 IS NOT NULL',
            self::LIFECYCLE_GRACE => $grace . ' AND :now1 IS NOT NULL',
            default               => '(' . $ended . ' OR ' . $grace . ')',
        };
        $due = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__jsm_subscriptions'))
                ->where($where)

                ->bind(':now1', $nowDb)
                ->bind(':now2', $nowDb)
                ->order($this->db->quoteName('id'))
                ->setLimit($limit)
        )->loadColumn();

        foreach ($due as $id) {
            $result = $this->tx->run(function () use ($id, $now, $defaultGraceDays, $scope): ?string {
                $sub = $this->tx->lock('#__jsm_subscriptions', (int) $id);

                if (!$sub) {
                    return null;
                }

                $status = SubscriptionStatus::from((string) $sub->status);

                if ($scope !== self::LIFECYCLE_GRACE && $status === SubscriptionStatus::Active && $sub->end_date !== null && self::utc((string) $sub->end_date) <= $now) {
                    if ((int) $sub->cancel_at_period_end === 1) {
                        $this->cancelLocked($sub, AuditLogService::ACTOR_SYSTEM, null, 'period ended after cancellation');

                        return 'cancelled';
                    }

                    $plan      = $this->plan((int) $sub->plan_id);
                    $graceDays = $plan->grace_days === null ? $defaultGraceDays : (int) $plan->grace_days;
                    $graceEnd  = self::utc((string) $sub->end_date)->modify('+' . $graceDays . ' days');

                    if ($graceDays > 0 && $graceEnd > $now) {
                        $this->update($sub, ['status' => SubscriptionStatus::Grace->value, 'grace_end' => self::db($graceEnd)]);
                        $this->history->record((int) $sub->id, SubscriptionHistory::GRACE, $status->value, SubscriptionStatus::Grace->value, AuditLogService::ACTOR_SYSTEM, null, [
                            'end_date_before' => $sub->end_date,
                            'reason'          => 'grace until ' . self::db($graceEnd),
                        ]);
                        $this->notifications?->subscriptionEvent(NotificationEvent::GraceStarted, (int) $sub->id, 'grace_started:' . (int) $sub->id . ':' . $sub->end_date);

                        return 'grace';
                    }

                    $this->expireLocked($sub);

                    return 'expired';
                }

                if ($scope !== self::LIFECYCLE_ENDED && $status === SubscriptionStatus::Grace && $sub->grace_end !== null && self::utc((string) $sub->grace_end) <= $now) {
                    $this->expireLocked($sub);

                    return 'expired';
                }

                return null; // renewed or changed in the meantime
            });

            if ($result !== null) {
                $counts[$result]++;
            }
        }

        return $counts;
    }

    /**
     * A renewal charge attempt failed (Phase 4 gateways report this). After $maxAttempts consecutive failures
     * automatic renewal is marked failed; access still follows end_date and the grace period.
     */
    public function recordRenewalFailure(int $subscriptionId, int $maxAttempts, string $reason): void
    {
        $this->tx->run(function () use ($subscriptionId, $maxAttempts, $reason): void {
            $sub      = $this->lockOrFail($subscriptionId);
            $attempts = (int) $sub->renewal_attempts + 1;
            $row      = ['renewal_attempts' => $attempts];

            if ($attempts >= $maxAttempts && $sub->auto_renew_status === AutoRenewStatus::Active->value) {
                $row['auto_renew_status'] = AutoRenewStatus::Failed->value;
                $row['next_billing_at']   = null;
            }

            $this->update($sub, $row);
            $this->history->record($subscriptionId, SubscriptionHistory::RENEWAL_FAILED, $sub->status, $sub->status, AuditLogService::ACTOR_SYSTEM, null, [
                'reason' => mb_substr(trim($reason), 0, 400) . ' (attempt ' . $attempts . ')',
            ]);
        });
    }

    /**
     * Keeps the provider reference of a payment method the member agreed to save, for automatic renewal. Only while
     * auto-renewal is on; called by PaymentService inside the verified payment's transaction.
     */
    public function storeSavedMethod(int $subscriptionId, int $paymentMethodId, string $reference): void
    {
        $this->tx->run(function () use ($subscriptionId, $paymentMethodId, $reference): void {
            $sub = $this->lockOrFail($subscriptionId);

            if ($sub->auto_renew_status !== AutoRenewStatus::Active->value || $reference === '' || mb_strlen($reference) > 191) {
                return;
            }

            if ($sub->provider_token_ref === $reference && (int) $sub->payment_method_id === $paymentMethodId) {
                return;
            }

            $this->update($sub, ['provider_token_ref' => $reference, 'payment_method_id' => $paymentMethodId]);
            $this->history->record($subscriptionId, SubscriptionHistory::AUTO_RENEW, $sub->status, $sub->status, AuditLogService::ACTOR_SYSTEM, null, [
                'reason' => 'payment method saved for automatic renewal',
            ]);
        });
    }

    /**
     * An automatic charge failed and will be tried again at $retryAt. Inside or outside a transaction.
     */
    public function scheduleRenewalRetry(int $subscriptionId, \DateTimeImmutable $retryAt, string $reason): void
    {
        $this->tx->run(function () use ($subscriptionId, $retryAt, $reason): void {
            $sub = $this->lockOrFail($subscriptionId);

            if ($sub->auto_renew_status !== AutoRenewStatus::Active->value) {
                return;
            }

            $attempts = (int) $sub->renewal_attempts + 1;
            $this->update($sub, ['renewal_attempts' => $attempts, 'next_billing_at' => self::db($retryAt)]);
            $this->history->record($subscriptionId, SubscriptionHistory::RENEWAL_FAILED, $sub->status, $sub->status, AuditLogService::ACTOR_SYSTEM, null, [
                'reason' => mb_substr(trim($reason), 0, 300) . ' (attempt ' . $attempts . ', retry ' . self::db($retryAt) . ' UTC)',
            ]);
        });
    }

    /**
     * Automatic charging stopped for good (non-retryable decline, authentication required or the last retry
     * failed): auto-renew becomes 'failed', the saved method reference is dropped and the member renews manually
     * with the open renewal order. Access still follows end_date and the grace period.
     *
     * @return bool false when auto-renew had already stopped
     */
    public function stopAutoRenew(int $subscriptionId, string $reason): bool
    {
        return $this->tx->run(function () use ($subscriptionId, $reason): bool {
            $sub = $this->lockOrFail($subscriptionId);

            if ($sub->auto_renew_status !== AutoRenewStatus::Active->value) {
                return false;
            }

            $this->update($sub, [
                'renewal_attempts'  => (int) $sub->renewal_attempts + 1,
                'auto_renew_status' => AutoRenewStatus::Failed->value,
                'next_billing_at'   => null,
            ]);
            $this->history->record($subscriptionId, SubscriptionHistory::RENEWAL_FAILED, $sub->status, $sub->status, AuditLogService::ACTOR_SYSTEM, null, [
                'reason' => mb_substr(trim($reason), 0, 400) . ' (automatic renewal stopped)',
            ]);

            return true;
        });
    }

    /** @throws NotFoundException */
    public function get(int $subscriptionId): object
    {
        $row = $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_subscriptions'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $subscriptionId, ParameterType::INTEGER)
        )->loadObject();

        return $row ?: throw new NotFoundException('COM_JSM_ERROR_SUBSCRIPTION_NOT_FOUND');
    }

    /** The subscription only if it belongs to $userId (same NotFound otherwise). */
    public function getForUser(int $subscriptionId, int $userId): object
    {
        $sub = $this->get($subscriptionId);

        if ($userId <= 0 || (int) $sub->user_id !== $userId) {
            throw new NotFoundException('COM_JSM_ERROR_SUBSCRIPTION_NOT_FOUND');
        }

        return $sub;
    }

    /**
     * Admin detail: subscription, plan titles, member, history and orders.
     *
     * @return array{subscription: object, plan: ?object, pending_plan: ?object, user: ?object, history: list<object>, orders: list<object>}
     */
    public function getDetail(int $subscriptionId): array
    {
        $sub = $this->get($subscriptionId);
        $uid = (int) $sub->user_id;

        $user = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName(['id', 'name', 'username', 'email']))
                ->from($this->db->quoteName('#__users'))->where($this->db->quoteName('id') . ' = :uid')->bind(':uid', $uid, ParameterType::INTEGER)
        )->loadObject() ?: null;

        $history = $this->db->setQuery(
            $this->db->createQuery()
                ->select('h.*, ' . $this->db->quoteName('fp.title', 'from_plan_title') . ', ' . $this->db->quoteName('tp.title', 'to_plan_title'))
                ->from($this->db->quoteName('#__jsm_subscription_history', 'h'))
                ->join('LEFT', $this->db->quoteName('#__jsm_plans', 'fp'), $this->db->quoteName('fp.id') . ' = ' . $this->db->quoteName('h.from_plan_id'))
                ->join('LEFT', $this->db->quoteName('#__jsm_plans', 'tp'), $this->db->quoteName('tp.id') . ' = ' . $this->db->quoteName('h.to_plan_id'))
                ->where($this->db->quoteName('h.subscription_id') . ' = :sid')
                ->bind(':sid', $subscriptionId, ParameterType::INTEGER)
                ->order($this->db->quoteName('h.id') . ' DESC')
        )->loadObjectList();

        $orders = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'order_number', 'order_type', 'status', 'total', 'currency', 'paid_at', 'expires_at', 'created']))
                ->from($this->db->quoteName('#__jsm_orders'))
                ->where($this->db->quoteName('subscription_id') . ' = :sid')
                ->bind(':sid', $subscriptionId, ParameterType::INTEGER)
                ->order($this->db->quoteName('id') . ' DESC')
        )->loadObjectList();

        return [
            'subscription' => $sub,
            'plan'         => $this->planOrNull((int) $sub->plan_id),
            'pending_plan' => $sub->pending_plan_id ? $this->planOrNull((int) $sub->pending_plan_id) : null,
            'user'         => $user,
            'history'      => $history,
            'orders'       => $orders,
        ];
    }

    /** Locks a subscription owned by $userId (inside a transaction). */
    public function lockOwned(int $subscriptionId, int $userId): object
    {
        $sub = $this->tx->lock('#__jsm_subscriptions', $subscriptionId);

        if (!$sub || $userId <= 0 || (int) $sub->user_id !== $userId) {
            throw new NotFoundException('COM_JSM_ERROR_SUBSCRIPTION_NOT_FOUND');
        }

        return $sub;
    }

    /** Locks a subscription; with $expectedVersion, refuses if it changed since the caller read it. */
    public function lockOrFail(int $subscriptionId, ?int $expectedVersion = null): object
    {
        $sub = $this->tx->lock('#__jsm_subscriptions', $subscriptionId) ?? throw new NotFoundException('COM_JSM_ERROR_SUBSCRIPTION_NOT_FOUND');

        if ($expectedVersion !== null && (int) $sub->version !== $expectedVersion) {
            throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_STALE');
        }

        return $sub;
    }

    private function cancelLocked(object $sub, string $actorType, ?int $actorId, string $reason): void
    {
        $from = SubscriptionStatus::from((string) $sub->status);

        if (!$from->canTransitionTo(SubscriptionStatus::Cancelled)) {
            throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_TRANSITION_NOT_ALLOWED');
        }

        foreach ($this->orders->openForSubscription((int) $sub->id) as $open) {
            if (!$this->orders->hasPaymentInFlight((int) $open->id)) {
                $this->orders->close((int) $open->id, OrderStatus::Cancelled, $actorType, $actorId, 'subscription cancelled');
            }
        }

        // Closing a 'new' order may already have cancelled a pending subscription.
        $sub = $this->tx->lock('#__jsm_subscriptions', (int) $sub->id) ?? $sub;

        if ($sub->status === SubscriptionStatus::Cancelled->value) {
            return;
        }

        $this->update($sub, [
            'status'            => SubscriptionStatus::Cancelled->value,
            'cancelled_at'      => self::db($this->clock->now()),
            'auto_renew_status' => $sub->auto_renew_status === AutoRenewStatus::Off->value ? AutoRenewStatus::Off->value : AutoRenewStatus::Cancelled->value,
            'next_billing_at'   => null,
            'pending_plan_id'   => null,
        ]);
        $this->history->record((int) $sub->id, SubscriptionHistory::CANCEL, $from->value, SubscriptionStatus::Cancelled->value, $actorType, $actorId, [
            'end_date_before' => $sub->end_date,
            'reason'          => $reason,
        ]);
        $this->audit->record('subscription.cancel', 'subscription', (int) $sub->id, $actorType, $actorId, ['status' => $from->value], ['status' => 'cancelled', 'reason' => $reason]);

        // A pending subscription never started: its member hears about the unpaid order, not a cancellation.
        if ($from !== SubscriptionStatus::Pending) {
            $this->notifications?->subscriptionEvent(NotificationEvent::SubscriptionCancelled, (int) $sub->id, 'subscription_cancelled:' . (int) $sub->id . ':' . $sub->cancelled_at);
        }
    }

    private function expireLocked(object $sub): void
    {
        $from = SubscriptionStatus::from((string) $sub->status);

        $this->update($sub, ['status' => SubscriptionStatus::Expired->value, 'next_billing_at' => null]);
        $this->history->record((int) $sub->id, SubscriptionHistory::EXPIRE, $from->value, SubscriptionStatus::Expired->value, AuditLogService::ACTOR_SYSTEM, null, [
            'end_date_before' => $sub->end_date,
        ]);
        $this->notifications?->subscriptionEvent(NotificationEvent::SubscriptionExpired, (int) $sub->id, 'subscription_expired:' . (int) $sub->id . ':' . $sub->end_date);
    }

    /** @param array<string, scalar|null> $changes */
    private function update(object $sub, array $changes): void
    {
        if (isset($changes['auto_renew_status']) && $changes['auto_renew_status'] !== AutoRenewStatus::Active->value) {
            // No automatic charge can happen without auto-renew: forget the provider's saved method reference.
            $changes['provider_token_ref'] = null;
            $changes['payment_method_id']  = null;
        }

        $row           = (object) $changes;
        $row->id       = (int) $sub->id;
        $row->version  = (int) $sub->version + 1;
        $row->modified = self::db($this->clock->now());

        $this->db->updateObject('#__jsm_subscriptions', $row, 'id', true);

        foreach ((array) $row as $key => $value) {
            $sub->{$key} = $value;
        }
    }

    private function plan(int $planId): object
    {
        return $this->planOrNull($planId) ?? throw new NotFoundException('COM_JSM_ERROR_PLAN_NOT_FOUND');
    }

    private function planOrNull(int $planId): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_plans'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $planId, ParameterType::INTEGER)
        )->loadObject() ?: null;
    }

    private static function reason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new ValidationException(['reason' => 'COM_JSM_ERROR_REASON_REQUIRED']);
        }

        return $reason;
    }

    private static function utc(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    private static function db(?\DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new \DateTimeZone('UTC'))->format(DateRange::DB_FORMAT);
    }
}
