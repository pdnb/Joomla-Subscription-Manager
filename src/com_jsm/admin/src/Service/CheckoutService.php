<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\CouponDefinition;
use Jsm\Component\Jsm\Administrator\Domain\MemberStatus;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Domain\PlanTerms;
use Jsm\Component\Jsm\Administrator\Domain\Proration;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Turns a member's choice into an order. Prices, discounts, trials and proration credits are computed here from
 * database rows; the request only names a plan, a subscription, a coupon code and the auto-renew preference.
 *
 * Placing an order never grants access: a paid order waits for OrderFulfilmentService. Only an order whose
 * server-computed total is exactly zero is fulfilled immediately.
 */
final class CheckoutService
{
    public const UPGRADE   = 'upgrade';
    public const DOWNGRADE = 'downgrade';

    /** Ways staff can grant a membership by hand (see adminGrant()). */
    public const GRANT_OFFLINE       = 'offline';
    public const GRANT_COMPLIMENTARY = 'complimentary';

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly TransactionRunner $tx,
        private readonly MemberService $members,
        private readonly PlanCatalogService $catalog,
        private readonly CouponService $coupons,
        private readonly OrderService $orders,
        private readonly SubscriptionService $subscriptions,
        private readonly OrderFulfilmentService $fulfilment,
        private readonly PaymentService $payments,
        private readonly AuditLogService $audit,
        private readonly int $defaultGraceDays = 3,
        private readonly \DateTimeZone $siteZone = new \DateTimeZone('UTC')
    ) {
    }

    /**
     * Price preview for the checkout page.
     *
     * @return array{plan: object, terms: PlanTerms, subtotal: Money, discount: Money, total: Money, trial_days: int, ends_on: ?\DateTimeImmutable}
     * @throws NotFoundException|ValidationException
     */
    public function quote(Buyer $buyer, int $planId, string $couponCode = ''): array
    {
        $plan     = $this->catalog->getPublished($planId, $buyer->accessLevels, $buyer->language);
        $terms    = PlanTerms::fromPlan($plan);
        $trial    = $this->trialDays($buyer->userId, $terms);
        $discount = Money::zero($terms->price->currency);

        if (trim($couponCode) !== '') {
            if ($trial > 0) {
                throw new ValidationException(['coupon_code' => 'COM_JSM_COUPON_NOT_WITH_TRIAL']);
            }

            $discount = $this->coupons->preview($couponCode, $terms->price, $planId, $buyer->userId);
        }

        $total = $trial > 0 ? Money::zero($terms->price->currency) : $terms->price->subtract($discount);

        $endsOn = null;

        if ($terms->hasFixedEnd()) {
            $now    = $this->clock->now();
            $endsOn = $trial > 0 ? $now->modify('+' . $trial . ' days') : $terms->periodEnd($now, null, $this->siteZone);
        }

        return ['plan' => $plan, 'terms' => $terms, 'subtotal' => $terms->price, 'discount' => $trial > 0 ? $terms->price : $discount, 'total' => $total, 'trial_days' => $trial, 'ends_on' => $endsOn];
    }

    /**
     * Places a 'new' order for a plan the buyer may see. Re-submitting the same choice returns the open order
     * instead of creating another; a different choice replaces an unpaid order that has no payment in flight.
     *
     * @return int order id
     * @throws NotFoundException|ValidationException|StateConflictException
     */
    public function placeOrder(Buyer $buyer, int $planId, string $couponCode, bool $autoRenew): int
    {
        return $this->tx->run(function () use ($buyer, $planId, $couponCode, $autoRenew): int {
            $memberId = $this->lockActiveMember($buyer->userId);
            $plan     = $this->catalog->getPublished($planId, $buyer->accessLevels, $buyer->language);
            $terms    = PlanTerms::fromPlan($plan);
            $code     = CouponDefinition::normaliseCode($couponCode);

            if ($this->holdsPlan($buyer->userId, $planId)) {
                throw new StateConflictException('COM_JSM_ERROR_ALREADY_SUBSCRIBED');
            }

            foreach ($this->openNewOrders($buyer->userId, $planId) as $open) {
                if ((string) $open->coupon_code === $code) {
                    return (int) $open->id;
                }

                if ($this->orders->hasPaymentInFlight((int) $open->id)) {
                    throw new StateConflictException('COM_JSM_ERROR_ORDER_AWAITING_PAYMENT');
                }

                $this->orders->close((int) $open->id, OrderStatus::Cancelled, AuditLogService::ACTOR_USER, $buyer->userId, 'replaced by a new order');
            }

            $trial    = $this->trialDays($buyer->userId, $terms);
            $coupon   = null;
            $discount = Money::zero($terms->price->currency);

            if ($code !== '') {
                if ($trial > 0) {
                    throw new ValidationException(['coupon_code' => 'COM_JSM_COUPON_NOT_WITH_TRIAL']);
                }

                [$coupon, $discount] = $this->coupons->lockAndPrice($code, $terms->price, $planId, $buyer->userId);
            }

            $autoRenew = $autoRenew && $terms->isRecurring() && (int) $plan->allow_auto_renew === 1;
            $subId     = $this->subscriptions->createPending($buyer->userId, $memberId, $planId, $autoRenew, AuditLogService::ACTOR_USER, $buyer->userId);
            $orderId   = $this->orders->create(
                [
                    'user_id'         => $buyer->userId,
                    'member_id'       => $memberId,
                    'subscription_id' => $subId,
                    'ip_address'      => $buyer->ipAddress,
                    'notes'           => $trial > 0 ? 'Free trial: ' . $trial . ' days' : null,
                ],
                OrderType::New,
                $terms,
                $trial,
                $trial > 0 ? $terms->price : $discount,
                $coupon
            );

            $this->fulfilIfFree($orderId);

            return $orderId;
        });
    }

    /**
     * The member renews a subscription by hand (early, during grace, or after expiry). Returns the open renewal
     * order (existing or new); the period is extended only when that order is paid.
     */
    public function renew(Buyer $buyer, int $subscriptionId): int
    {
        return $this->tx->run(function () use ($buyer, $subscriptionId): int {
            $this->lockActiveMember($buyer->userId);
            $sub = $this->subscriptions->lockOwned($subscriptionId, $buyer->userId);

            return $this->renewalOrderLocked($sub, AuditLogService::ACTOR_USER, $buyer->userId, $buyer->ipAddress);
        });
    }

    /**
     * Automatic renewal: issues the renewal order for a subscription with auto-renew on. Skips (StateConflict)
     * subscriptions that are cancelled at period end or whose member is suspended.
     */
    public function issueRenewalOrder(int $subscriptionId): int
    {
        return $this->tx->run(function () use ($subscriptionId): int {
            $sub = $this->subscriptions->get($subscriptionId);
            $this->lockActiveMember((int) $sub->user_id);
            $sub = $this->subscriptions->lockOrFail($subscriptionId);

            if ((int) $sub->cancel_at_period_end === 1 || $sub->auto_renew_status !== 'active') {
                throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NOT_RENEWABLE');
            }

            return $this->renewalOrderLocked($sub, AuditLogService::ACTOR_SYSTEM, null, null);
        });
    }

    /**
     * Staff grant a membership by hand to an existing Joomla user, through the normal order -> fulfilment path, so
     * the end date follows the plan's rules (fixed expiry date, whole years on an early renewal, ...) and groups,
     * history, audit, notifications and the receipt behave as for a member's own purchase.
     *
     * - GRANT_OFFLINE: the member paid outside the system. A succeeded payment with provider "offline" is recorded
     *   for the full plan price; $amountReceived (what staff counted) must equal it. A receipt is issued and mailed.
     * - GRANT_COMPLIMENTARY: no payment. The order is discounted to zero with $note as the required reason.
     *
     * One transaction: any refusal or failure leaves no member, subscription, order or payment behind.
     *
     * @return array{order_id: int, payment_id: ?int, subscription_id: int}
     * @throws NotFoundException|ValidationException|StateConflictException
     */
    public function adminGrant(int $userId, int $planId, string $mode, int $adminId, string $amountReceived, string $reference, string $note): array
    {
        if (!\in_array($mode, [self::GRANT_OFFLINE, self::GRANT_COMPLIMENTARY], true)) {
            throw new ValidationException(['mode' => 'COM_JSM_ERROR_GRANT_MODE']);
        }

        $note      = mb_substr(trim($note), 0, 500);
        $reference = mb_substr(trim($reference), 0, 191);

        if ($mode === self::GRANT_COMPLIMENTARY && $note === '') {
            throw new ValidationException(['note' => 'COM_JSM_ERROR_GRANT_REASON_REQUIRED']);
        }

        return $this->tx->run(function () use ($userId, $planId, $mode, $adminId, $amountReceived, $reference, $note): array {
            try {
                $memberId = $this->lockActiveMember($userId);
            } catch (StateConflictException) {
                throw new StateConflictException('COM_JSM_ERROR_GRANT_MEMBER_SUSPENDED');
            }

            $plan  = $this->plan($planId);
            $terms = PlanTerms::fromPlan($plan);

            // Existing subscribers may be renewed on an unpublished plan; archived or trashed plans are retired.
            if (!\in_array((int) $plan->state, [0, 1], true)) {
                throw new StateConflictException('COM_JSM_ERROR_PLAN_RETIRED');
            }

            $complimentary = $mode === self::GRANT_COMPLIMENTARY;
            $currency      = $terms->price->currency;

            if (!$complimentary && ($terms->price->isZero() || $terms->price->isNegative())) {
                throw new ValidationException(['mode' => 'COM_JSM_ERROR_GRANT_FREE_PLAN']);
            }

            // Free grants discount the whole price; paid ones keep the full price (a staff grant is never partial).
            $discount = $complimentary ? $terms->price : Money::zero($currency);
            $notes    = $complimentary ? 'Complimentary (staff): ' . $note : null;
            $renewable = null;

            foreach ($this->plansSubscriptions($userId, $planId) as $held) {
                if ($held->status === SubscriptionStatus::Suspended->value) {
                    throw new StateConflictException('COM_JSM_ERROR_GRANT_SUBSCRIPTION_SUSPENDED');
                }

                if ($renewable === null && \in_array($held->status, [SubscriptionStatus::Active->value, SubscriptionStatus::Grace->value, SubscriptionStatus::Expired->value], true)) {
                    $renewable = (int) $held->id;
                }
            }

            if ($renewable !== null) {
                $sub = $this->subscriptions->lockOrFail($renewable);

                if ($sub->pending_plan_id) {
                    throw new StateConflictException('COM_JSM_ERROR_GRANT_PLAN_CHANGE_SCHEDULED');
                }

                foreach ($this->orders->openForSubscription($renewable) as $open) {
                    if ($this->orders->hasPaymentInFlight((int) $open->id)) {
                        throw new StateConflictException('COM_JSM_ERROR_ORDER_AWAITING_PAYMENT');
                    }
                }

                $orderId = $this->renewalOrderLocked($sub, AuditLogService::ACTOR_ADMIN, $adminId, null, $discount, $notes);
            } else {
                foreach ($this->openNewOrders($userId, $planId) as $open) {
                    if ($this->orders->hasPaymentInFlight((int) $open->id)) {
                        throw new StateConflictException('COM_JSM_ERROR_ORDER_AWAITING_PAYMENT');
                    }

                    $this->orders->close((int) $open->id, OrderStatus::Cancelled, AuditLogService::ACTOR_ADMIN, $adminId, 'replaced by staff grant');
                }

                $subId   = $this->subscriptions->createPending($userId, $memberId, $planId, false, AuditLogService::ACTOR_ADMIN, $adminId);
                $orderId = $this->orders->create(
                    [
                        'user_id'         => $userId,
                        'member_id'       => $memberId,
                        'subscription_id' => $subId,
                        'ip_address'      => null,
                        'notes'           => $notes,
                        'announce'        => false,
                    ],
                    OrderType::New,
                    $terms,
                    0,
                    $discount,
                    null
                );
            }

            $order     = $this->orders->get($orderId);
            $paymentId = null;

            if ($complimentary) {
                $this->fulfilment->fulfilZeroTotal($orderId, AuditLogService::ACTOR_ADMIN, $adminId);
            } else {
                try {
                    $received = Money::of(trim($amountReceived), (string) $order->currency);
                } catch (\InvalidArgumentException) {
                    throw new ValidationException(['amount_received' => 'COM_JSM_ERROR_PAYMENT_AMOUNT_INVALID']);
                }

                if (!$received->equals(Money::of((string) $order->total, (string) $order->currency))) {
                    throw new ValidationException(['amount_received' => 'COM_JSM_ERROR_PAYMENT_AMOUNT_MISMATCH']);
                }

                $paymentId = $this->payments->recordOffline($orderId, $adminId, $reference, $note);
            }

            $subscriptionId = (int) $this->orders->get($orderId)->subscription_id;

            $this->audit->record('subscription.admin_grant', 'subscription', $subscriptionId, AuditLogService::ACTOR_ADMIN, $adminId, null, [
                'mode'       => $mode,
                'user_id'    => $userId,
                'plan_id'    => $planId,
                'order_id'   => $orderId,
                'payment_id' => $paymentId,
                'reference'  => $reference === '' ? null : $reference,
                'note'       => $note === '' ? null : $note,
            ]);

            return ['order_id' => $orderId, 'payment_id' => $paymentId, 'subscription_id' => $subscriptionId];
        });
    }

    /** @return list<object> the user's subscriptions of one plan, newest first */
    private function plansSubscriptions(int $userId, int $planId): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName(['id', 'status']))->from($this->db->quoteName('#__jsm_subscriptions'))
                ->where([$this->db->quoteName('user_id') . ' = :uid', $this->db->quoteName('plan_id') . ' = :pid'])
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->bind(':pid', $planId, ParameterType::INTEGER)
                ->order($this->db->quoteName('id') . ' DESC')
        )->loadObjectList();
    }

    /**
     * What moving to another plan would cost now.
     *
     * Rule: the unused part of the current paid period is credited (Proration). If the new plan's price exceeds
     * the credit, it is an upgrade: the member pays the difference and the new plan starts when that order is
     * paid. Otherwise it is a downgrade: nothing is refunded and the new plan takes over at the next renewal.
     *
     * @return array{direction: string, current: object, plan: object, terms: PlanTerms, credit: Money, total: Money}
     */
    public function previewPlanChange(Buyer $buyer, int $subscriptionId, int $newPlanId): array
    {
        $sub = $this->subscriptions->getForUser($subscriptionId, $buyer->userId);

        return $this->planChangeTerms($buyer, $sub, $newPlanId);
    }

    /**
     * @return array{direction: string, order_id: ?int}
     * @throws NotFoundException|ValidationException|StateConflictException
     */
    public function changePlan(Buyer $buyer, int $subscriptionId, int $newPlanId): array
    {
        return $this->tx->run(function () use ($buyer, $subscriptionId, $newPlanId): array {
            $memberId = $this->lockActiveMember($buyer->userId);
            $sub      = $this->subscriptions->lockOwned($subscriptionId, $buyer->userId);
            $change   = $this->planChangeTerms($buyer, $sub, $newPlanId);

            // Any other open order for this subscription would conflict with the change.
            foreach ($this->orders->openForSubscription($subscriptionId) as $open) {
                if ($this->orders->hasPaymentInFlight((int) $open->id)) {
                    throw new StateConflictException('COM_JSM_ERROR_ORDER_AWAITING_PAYMENT');
                }

                $this->orders->close((int) $open->id, OrderStatus::Cancelled, AuditLogService::ACTOR_USER, $buyer->userId, 'replaced by a plan change');
            }

            if ($change['direction'] === self::DOWNGRADE) {
                $this->subscriptions->scheduleChange($sub, $newPlanId, AuditLogService::ACTOR_USER, $buyer->userId);

                return ['direction' => self::DOWNGRADE, 'order_id' => null];
            }

            $orderId = $this->orders->create(
                [
                    'user_id'         => $buyer->userId,
                    'member_id'       => $memberId,
                    'subscription_id' => $subscriptionId,
                    'ip_address'      => $buyer->ipAddress,
                    'notes'           => 'Credit for unused time: ' . $change['credit']->toDecimal() . ' ' . $change['credit']->currency,
                ],
                OrderType::Upgrade,
                $change['terms'],
                0,
                $change['credit'],
                null
            );

            return ['direction' => self::UPGRADE, 'order_id' => $orderId];
        });
    }

    /** @return array{direction: string, current: object, plan: object, terms: PlanTerms, credit: Money, total: Money} */
    private function planChangeTerms(Buyer $buyer, object $sub, int $newPlanId): array
    {
        if ($sub->status !== SubscriptionStatus::Active->value || (int) $sub->cancel_at_period_end === 1 || $sub->end_date === null) {
            throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NOT_CHANGEABLE');
        }

        if ($newPlanId === (int) $sub->plan_id) {
            throw new ValidationException(['plan_id' => 'COM_JSM_ERROR_PLAN_CHANGE_SAME']);
        }

        $current = $this->plan((int) $sub->plan_id);
        $plan    = $this->catalog->getPublished($newPlanId, $buyer->accessLevels, $buyer->language);
        $terms   = PlanTerms::fromPlan($plan);

        if (strtoupper((string) $current->currency) !== $terms->price->currency) {
            throw new ValidationException(['plan_id' => 'COM_JSM_ERROR_PLAN_CHANGE_CURRENCY']);
        }

        $credit = $this->creditFor($sub, $terms->price->currency);

        if ($terms->price->compare($credit) > 0) {
            return ['direction' => self::UPGRADE, 'current' => $current, 'plan' => $plan, 'terms' => $terms, 'credit' => $credit, 'total' => $terms->price->subtract($credit)];
        }

        if (!$terms->isRenewable()) {
            // A cheaper lifetime or unlimited plan cannot be "renewed into" at period end.
            throw new ValidationException(['plan_id' => 'COM_JSM_ERROR_PLAN_CHANGE_NOT_SUPPORTED']);
        }

        return ['direction' => self::DOWNGRADE, 'current' => $current, 'plan' => $plan, 'terms' => $terms, 'credit' => $credit, 'total' => Money::zero($terms->price->currency)];
    }

    /**
     * Credit for the unused paid time, from the last paid order of the subscription over the time between its
     * payment and the current end date. Measuring from the payment (not the period start) can only under-credit,
     * never over-credit, when a member renewed early. Free and trial periods earn no credit.
     */
    private function creditFor(object $sub, string $currency): Money
    {
        $subId = (int) $sub->id;
        $last  = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['total', 'currency', 'paid_at']))
                ->from($this->db->quoteName('#__jsm_orders'))
                ->where([
                    $this->db->quoteName('subscription_id') . ' = :sid',
                    $this->db->quoteName('status') . ' = ' . $this->db->quote(OrderStatus::Paid->value),
                ])
                ->bind(':sid', $subId, ParameterType::INTEGER)
                ->order($this->db->quoteName('paid_at') . ' DESC, ' . $this->db->quoteName('id') . ' DESC')
                ->setLimit(1)
        )->loadObject();

        if (!$last || $last->paid_at === null || strtoupper((string) $last->currency) !== $currency || $sub->end_date === null) {
            return Money::zero($currency);
        }

        $utc   = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable((string) $last->paid_at, $utc);

        if ($sub->start_date !== null) {
            $start = max($start, new \DateTimeImmutable((string) $sub->start_date, $utc));
        }

        return Proration::credit(
            Money::of((string) $last->total, $currency),
            $start,
            new \DateTimeImmutable((string) $sub->end_date, $utc),
            $this->clock->now()
        );
    }

    /**
     * @param Money|null $discount set only by a staff grant: the discount to give (the full price for a complimentary
     *                              grant). A staff grant never settles itself here and never reuses an open order
     *                              when the grant is free, because that order would still ask for money.
     */
    private function renewalOrderLocked(object $sub, string $actorType, ?int $actorId, ?string $ip, ?Money $discount = null, ?string $notes = null): int
    {
        $status = SubscriptionStatus::from((string) $sub->status);

        if (!\in_array($status, [SubscriptionStatus::Active, SubscriptionStatus::Grace, SubscriptionStatus::Expired], true)) {
            throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NOT_RENEWABLE');
        }

        $targetId = $sub->pending_plan_id ? (int) $sub->pending_plan_id : (int) $sub->plan_id;
        $type     = $sub->pending_plan_id ? OrderType::Downgrade : OrderType::Renewal;
        $plan     = $this->plan($targetId);

        // Existing subscribers keep renewing an unpublished plan; archived or trashed plans are retired.
        if (!\in_array((int) $plan->state, [0, 1], true)) {
            throw new StateConflictException('COM_JSM_ERROR_PLAN_RETIRED');
        }

        $terms = PlanTerms::fromPlan($plan);

        if (!$terms->isRenewable()) {
            throw new StateConflictException('COM_JSM_ERROR_SUBSCRIPTION_NOT_RENEWABLE');
        }

        foreach ($this->orders->openForSubscription((int) $sub->id, [OrderType::Renewal, OrderType::Downgrade]) as $open) {
            if ($open->order_type === $type->value && (int) $this->orders->item((int) $open->id)->plan_id === $targetId && ($discount === null || $discount->isZero())) {
                return (int) $open->id;
            }

            if (!$this->orders->hasPaymentInFlight((int) $open->id)) {
                $this->orders->close((int) $open->id, OrderStatus::Cancelled, $actorType, $actorId, 'replaced by a renewal for the current plan');
            }
        }

        $orderId = $this->orders->create(
            [
                'user_id'         => (int) $sub->user_id,
                'member_id'       => (int) $sub->member_id,
                'subscription_id' => (int) $sub->id,
                'ip_address'      => $ip,
                // Payable until access would end (grace included), not only order_expiry_hours: an order issued
                // days before the period ends must not expire and be re-issued before the member can pay it.
                'expires_at'      => $this->renewalDeadline($sub, $plan),
                'notes'           => $notes,
            ],
            $type,
            $terms,
            0,
            $discount ?? Money::zero($terms->price->currency),
            null
        );

        if ($discount === null) {
            $this->fulfilIfFree($orderId);
        }

        return $orderId;
    }

    private function renewalDeadline(object $sub, object $plan): ?\DateTimeImmutable
    {
        if ($sub->status === 'grace' && $sub->grace_end) {
            return new \DateTimeImmutable((string) $sub->grace_end, new \DateTimeZone('UTC'));
        }

        if (!$sub->end_date || $sub->status !== 'active') {
            return null;
        }

        $graceDays = $plan->grace_days === null ? $this->defaultGraceDays : (int) $plan->grace_days;

        return (new \DateTimeImmutable((string) $sub->end_date, new \DateTimeZone('UTC')))->modify('+' . $graceDays . ' days');
    }

    private function fulfilIfFree(int $orderId): void
    {
        $order = $this->orders->get($orderId);

        if (Money::of((string) $order->total, (string) $order->currency)->isZero()) {
            $this->fulfilment->fulfilZeroTotal($orderId, AuditLogService::ACTOR_SYSTEM, null);
        }
    }

    /** Locks the buyer's member row (serialising their checkouts) and requires an active member. */
    private function lockActiveMember(int $userId): int
    {
        $memberId = $this->members->ensureMember($userId);
        $member   = $this->tx->lock('#__jsm_members', $memberId) ?? throw new NotFoundException('COM_JSM_ERROR_MEMBER_NOT_FOUND');

        if ($member->status !== MemberStatus::Active->value) {
            throw new StateConflictException('COM_JSM_ERROR_MEMBER_NOT_ACTIVE');
        }

        return $memberId;
    }

    /** A first-time subscriber to a recurring plan with a trial gets it; anyone who ever held the plan does not. */
    private function trialDays(int $userId, PlanTerms $terms): int
    {
        if ($terms->trialDays <= 0 || !$terms->isRecurring()) {
            return 0;
        }

        $planId = $terms->planId;
        $held   = (int) $this->db->setQuery(
            $this->db->createQuery()->select('COUNT(*)')->from($this->db->quoteName('#__jsm_subscriptions'))
                ->where([
                    $this->db->quoteName('user_id') . ' = :uid',
                    $this->db->quoteName('plan_id') . ' = :pid',
                    $this->db->quoteName('start_date') . ' IS NOT NULL',
                ])
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->bind(':pid', $planId, ParameterType::INTEGER)
        )->loadResult();

        return $held > 0 ? 0 : $terms->trialDays;
    }

    /** Active, in grace or suspended: buying the plan again would bypass renewal or a suspension. */
    private function holdsPlan(int $userId, int $planId): bool
    {
        return (int) $this->db->setQuery(
            $this->db->createQuery()->select('COUNT(*)')->from($this->db->quoteName('#__jsm_subscriptions'))
                ->where([
                    $this->db->quoteName('user_id') . ' = :uid',
                    $this->db->quoteName('plan_id') . ' = :pid',
                    $this->db->quoteName('status') . " IN ('active', 'grace', 'suspended')",
                ])
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->bind(':pid', $planId, ParameterType::INTEGER)
        )->loadResult() > 0;
    }

    /** @return list<object> */
    private function openNewOrders(int $userId, int $planId): array
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        return $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['o.id', 'o.coupon_code']))
                ->from($this->db->quoteName('#__jsm_orders', 'o'))
                ->join('INNER', $this->db->quoteName('#__jsm_order_items', 'i'), $this->db->quoteName('i.order_id') . ' = ' . $this->db->quoteName('o.id'))
                ->where([
                    $this->db->quoteName('o.user_id') . ' = :uid',
                    $this->db->quoteName('i.plan_id') . ' = :pid',
                    $this->db->quoteName('o.order_type') . ' = ' . $this->db->quote(OrderType::New->value),
                    $this->db->quoteName('o.status') . ' = ' . $this->db->quote(OrderStatus::Pending->value),
                    $this->db->quoteName('o.expires_at') . ' > :now',
                ])
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->bind(':pid', $planId, ParameterType::INTEGER)
                ->bind(':now', $now)
        )->loadObjectList();
    }

    private function plan(int $planId): object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_plans'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $planId, ParameterType::INTEGER)
        )->loadObject() ?: throw new NotFoundException('COM_JSM_ERROR_PLAN_NOT_FOUND');
    }
}
