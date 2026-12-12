<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\NotificationEvent;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Domain\PlanTerms;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Orders and their line items.
 *
 * Line items are written once, at order creation, with a full snapshot of the plan's commercial terms
 * (title, type, interval, duration, trial, lifetime flag, unit price, currency). This class has no code path
 * that updates an order item, so editing or repricing a plan never changes what an order sold.
 *
 * Orders only become 'paid' through OrderFulfilmentService, after a verified payment (or for a zero total).
 */
final class OrderService
{
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx,
        private readonly CouponService $coupons,
        private readonly SubscriptionHistory $history,
        private readonly Settings $settings,
        private readonly ?NotificationService $notifications = null
    ) {
    }

    private static function later(\DateTimeImmutable $default, mixed $requested): \DateTimeImmutable
    {
        return $requested instanceof \DateTimeImmutable && $requested > $default ? $requested : $default;
    }

    /**
     * Creates a pending order with one snapshot line. Must run inside a transaction. A renewal may ask for a later
     * payment deadline (expires_at) than order_expiry_hours; an earlier one is ignored.
     *
     * @param array{user_id: int, member_id: int, subscription_id: ?int, ip_address?: ?string, notes?: ?string, expires_at?: ?\DateTimeImmutable, announce?: bool} $header
     */
    public function create(array $header, OrderType $type, PlanTerms $terms, int $appliedTrialDays, Money $discount, ?object $coupon): int
    {
        if (!$this->tx->active()) {
            throw new \LogicException('Orders are created inside a transaction');
        }

        $subtotal = $terms->price;
        $discount = $discount->min($subtotal);
        $total    = $subtotal->subtract($discount);
        $now      = $this->clock->now();

        $order = (object) [
            'order_number'    => 'TMP-' . bin2hex(random_bytes(12)),
            'user_id'         => $header['user_id'],
            'member_id'       => $header['member_id'],
            'subscription_id' => $header['subscription_id'],
            'order_type'      => $type->value,
            'status'          => OrderStatus::Pending->value,
            'subtotal'        => $subtotal->toDecimal(),
            'discount_total'  => $discount->toDecimal(),
            'tax_total'       => '0.00',
            'total'           => $total->toDecimal(),
            'currency'        => $subtotal->currency,
            'coupon_id'       => $coupon ? (int) $coupon->id : null,
            'coupon_code'     => $coupon ? (string) $coupon->code : null,
            'ip_address'      => isset($header['ip_address']) ? substr((string) $header['ip_address'], 0, 45) : null,
            'expires_at'      => self::later($now->modify('+' . $this->settings->orderExpiryHours . ' hours'), $header['expires_at'] ?? null)->format(DateRange::DB_FORMAT),
            'notes'           => $header['notes'] ?? null,
            'created'         => $now->format(DateRange::DB_FORMAT),
            'modified'        => $now->format(DateRange::DB_FORMAT),
        ];
        $orderId = $this->insertNumbered($order);

        $item = (object) [
            'order_id'       => $orderId,
            'plan_id'        => $terms->planId,
            'plan_title'     => mb_substr($terms->title, 0, 255),
            'plan_type'      => $terms->type->value,
            'interval_unit'  => $terms->intervalUnit,
            'interval_count' => $terms->intervalCount,
            'duration_days'  => $terms->durationDays,
            'trial_days'     => $appliedTrialDays,
            'is_lifetime'    => $terms->lifetime ? 1 : 0,
            'fixed_end_month' => $terms->hasFixedEnd() ? $terms->fixedEndMonth : null,
            'fixed_end_day'   => $terms->hasFixedEnd() ? $terms->fixedEndDay : null,
            'unit_price'     => $subtotal->toDecimal(),
            'quantity'       => 1,
            'discount'       => $discount->toDecimal(),
            'total'          => $total->toDecimal(),
            'currency'       => $subtotal->currency,
        ];
        $this->db->insertObject('#__jsm_order_items', $item);

        if ($coupon !== null && !$discount->isZero()) {
            $this->coupons->reserve($coupon, (int) $header['user_id'], $orderId, $discount);
        }

        $this->audit->record('order.create', 'order', $orderId, AuditLogService::ACTOR_SYSTEM, null, null, [
            'type'     => $type->value,
            'plan_id'  => $terms->planId,
            'subtotal' => $subtotal->toDecimal(),
            'discount' => $discount->toDecimal(),
            'total'    => $total->toDecimal(),
            'currency' => $subtotal->currency,
            'coupon'   => $coupon?->code,
            'user_id'  => $header['user_id'],
        ]);

        // Renewal orders are announced by RenewalService, which knows whether they will be charged automatically.
        // A staff grant (announce = false) is paid in the same transaction: the "please pay" mail would be wrong.
        if ($type !== OrderType::Renewal && !$total->isZero() && ($header['announce'] ?? true)) {
            $this->notifications?->orderEvent(NotificationEvent::OrderCreated, $orderId, 'order_created:' . $orderId);
        }

        return $orderId;
    }

    /**
     * Creates the pending order of a donation: no member, no subscription and no order line. Must run inside a
     * transaction. No "please pay" e-mail: the donor is sent to the payment page straight away.
     */
    public function createDonation(int $userId, Money $amount, ?string $ipAddress = null): int
    {
        if (!$this->tx->active()) {
            throw new \LogicException('Orders are created inside a transaction');
        }

        $now     = $this->clock->now();
        $orderId = $this->insertNumbered((object) [
            'order_number'   => 'TMP-' . bin2hex(random_bytes(12)),
            'user_id'        => $userId,
            'order_type'     => OrderType::Donation->value,
            'status'         => OrderStatus::Pending->value,
            'subtotal'       => $amount->toDecimal(),
            'discount_total' => '0.00',
            'tax_total'      => '0.00',
            'total'          => $amount->toDecimal(),
            'currency'       => $amount->currency,
            'ip_address'     => $ipAddress === null ? null : substr($ipAddress, 0, 45),
            'expires_at'     => $now->modify('+' . $this->settings->orderExpiryHours . ' hours')->format(DateRange::DB_FORMAT),
            'created'        => $now->format(DateRange::DB_FORMAT),
            'modified'       => $now->format(DateRange::DB_FORMAT),
        ]);

        $this->audit->record('order.create', 'order', $orderId, AuditLogService::ACTOR_SYSTEM, null, null, [
            'type'     => OrderType::Donation->value,
            'total'    => $amount->toDecimal(),
            'currency' => $amount->currency,
            'user_id'  => $userId,
        ]);

        return $orderId;
    }

    /** Inserts the order, then gives it its number: sequential, derived from the id (unique because the id is). */
    private function insertNumbered(object $order): int
    {
        $this->db->insertObject('#__jsm_orders', $order, 'id');
        $orderId = (int) $order->id;

        $updateOrders = (object) [
            'id'           => $orderId,
            'order_number' => $this->settings->orderPrefix . '-' . str_pad((string) $orderId, 6, '0', STR_PAD_LEFT),
        ];
        $this->db->updateObject('#__jsm_orders', $updateOrders, 'id');

        return $orderId;
    }

    /**
     * Moves an open order to cancelled / expired / failed: releases its coupon and, for a 'new' order, closes the
     * pending subscription it would have activated. Lock order: subscription, then order.
     *
     * @throws NotFoundException|StateConflictException
     */
    public function close(int $orderId, OrderStatus $target, string $actorType, ?int $actorId, ?string $reason = null): void
    {
        if (!\in_array($target, [OrderStatus::Cancelled, OrderStatus::Expired, OrderStatus::Failed], true)) {
            throw new \InvalidArgumentException('close() only cancels, expires or fails orders');
        }

        $this->tx->run(function () use ($orderId, $target, $actorType, $actorId, $reason): void {
            $peek = $this->get($orderId);
            $sub  = $peek->subscription_id ? $this->tx->lock('#__jsm_subscriptions', (int) $peek->subscription_id) : null;
            $order = $this->tx->lock('#__jsm_orders', $orderId) ?? throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');

            $current = OrderStatus::from((string) $order->status);

            if (!$current->canTransitionTo($target)) {
                throw new StateConflictException('COM_JSM_ERROR_ORDER_NOT_OPEN');
            }

            $now = $this->clock->now()->format(DateRange::DB_FORMAT);
            $row = (object) ['id' => $orderId, 'status' => $target->value, 'modified' => $now];

            if ($target === OrderStatus::Cancelled) {
                $row->cancelled_at = $now;
            }

            $this->db->updateObject('#__jsm_orders', $row, 'id');
            $this->coupons->release($orderId);

            if ($sub !== null && $order->order_type === OrderType::New->value && $sub->status === SubscriptionStatus::Pending->value) {
                $subTarget = $target === OrderStatus::Cancelled ? SubscriptionStatus::Cancelled : SubscriptionStatus::Failed;

                $updateSubscriptions = (object) [
                    'id'                => (int) $sub->id,
                    'status'            => $subTarget->value,
                    'auto_renew_status' => 'off',
                    'cancelled_at'      => $subTarget === SubscriptionStatus::Cancelled ? $now : null,
                    'version'           => (int) $sub->version + 1,
                    'modified'          => $now,
                ];
                $this->db->updateObject('#__jsm_subscriptions', $updateSubscriptions, 'id', true);

                $this->history->record(
                    (int) $sub->id,
                    $subTarget === SubscriptionStatus::Cancelled ? SubscriptionHistory::CANCEL : SubscriptionHistory::FAIL,
                    SubscriptionStatus::Pending->value,
                    $subTarget->value,
                    $actorType,
                    $actorId,
                    ['order_id' => $orderId, 'reason' => $reason ?? 'order ' . $target->value]
                );
            }

            $this->audit->record('order.' . $target->value, 'order', $orderId, $actorType, $actorId, ['status' => $current->value], array_filter(
                ['status' => $target->value, 'reason' => $reason],
                static fn ($v) => $v !== null
            ));
        });
    }

    /**
     * The member cancels their own unpaid order. Refused while a payment for it is in flight (e.g. a bank slip
     * waiting for verification), so money cannot arrive for an order that no longer exists.
     *
     * @throws NotFoundException|StateConflictException
     */
    public function cancelByUser(int $orderId, int $userId): void
    {
        $order = $this->getForUser($orderId, $userId);

        if ($this->hasPaymentInFlight($orderId)) {
            throw new StateConflictException('COM_JSM_ERROR_ORDER_PAYMENT_IN_PROGRESS');
        }

        $this->close((int) $order->id, OrderStatus::Cancelled, AuditLogService::ACTOR_USER, $userId, 'cancelled by member');
    }

    /** Administrator cancels an unpaid order. */
    public function cancelByAdmin(int $orderId, int $adminId, string $reason): void
    {
        if ($this->hasPaymentInFlight($orderId)) {
            throw new StateConflictException('COM_JSM_ERROR_ORDER_PAYMENT_IN_PROGRESS');
        }

        $this->close($orderId, OrderStatus::Cancelled, AuditLogService::ACTOR_ADMIN, $adminId, trim($reason) ?: 'cancelled by administrator');
    }

    /**
     * Expires pending orders past expires_at that have no payment in flight (pending or awaiting verification;
     * PaymentService::expireDue() closes stale payments first). Each order is closed in its own
     * transaction, so one failure does not block the rest. Returns the number expired.
     */
    public function expireDue(int $limit = 500): int
    {
        $now = $this->clock->now()->format(DateRange::DB_FORMAT);
        $ids = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('o.id'))
                ->from($this->db->quoteName('#__jsm_orders', 'o'))
                ->where([
                    $this->db->quoteName('o.status') . ' = ' . $this->db->quote(OrderStatus::Pending->value),
                    $this->db->quoteName('o.expires_at') . ' <= :now',
                    'NOT EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__jsm_payments', 'p') . ' WHERE '
                        . $this->db->quoteName('p.order_id') . ' = ' . $this->db->quoteName('o.id') . ' AND '
                        . $this->db->quoteName('p.status') . ' IN (' . implode(',', array_map([$this->db, 'quote'], PaymentStatus::awaitingValues())) . '))',
                ])
                ->bind(':now', $now)
                ->order($this->db->quoteName('o.id'))
                ->setLimit($limit)
        )->loadColumn();

        $count = 0;

        foreach ($ids as $id) {
            try {
                $this->close((int) $id, OrderStatus::Expired, AuditLogService::ACTOR_SYSTEM, null, 'payment window elapsed');
                $count++;
            } catch (StateConflictException) {
                // Paid or closed concurrently: nothing to do.
            }
        }

        return $count;
    }

    /** Marks a locked pending order paid and makes its coupon use permanent. Inside a transaction only. */
    public function markPaid(object $order, \DateTimeImmutable $paidAt): void
    {
        if (!OrderStatus::from((string) $order->status)->canTransitionTo(OrderStatus::Paid)) {
            throw new StateConflictException('COM_JSM_ERROR_ORDER_NOT_OPEN');
        }

        $updateOrders = (object) [
            'id'       => (int) $order->id,
            'status'   => OrderStatus::Paid->value,
            'paid_at'  => $paidAt->format(DateRange::DB_FORMAT),
            'modified' => $this->clock->now()->format(DateRange::DB_FORMAT),
        ];
        $this->db->updateObject('#__jsm_orders', $updateOrders, 'id');

        $this->coupons->apply((int) $order->id);
    }

    /** @throws NotFoundException */
    public function get(int $orderId): object
    {
        $row = $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_orders'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $orderId, ParameterType::INTEGER)
        )->loadObject();

        return $row ?: throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');
    }

    /** The order only if it belongs to $userId; otherwise the same NotFound as a missing order (no probing). */
    public function getForUser(int $orderId, int $userId): object
    {
        $order = $this->get($orderId);

        if ($userId <= 0 || (int) $order->user_id !== $userId) {
            throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');
        }

        return $order;
    }

    /** The single line item of an order. */
    public function item(int $orderId): object
    {
        return $this->itemOrNull($orderId) ?? throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');
    }

    /** The order's line item; null for a donation, which has none. */
    public function itemOrNull(int $orderId): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_order_items'))
                ->where($this->db->quoteName('order_id') . ' = :id')->bind(':id', $orderId, ParameterType::INTEGER)
                ->order($this->db->quoteName('id'))
        )->loadObject() ?: null;
    }

    /** @return list<object> */
    public function payments(int $orderId): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(
                    ['p.id', 'p.payment_number', 'p.provider', 'p.amount', 'p.refunded_amount', 'p.currency', 'p.status', 'p.paid_at', 'p.created', 'm.title'],
                    ['id', 'payment_number', 'provider', 'amount', 'refunded_amount', 'currency', 'status', 'paid_at', 'created', 'method_title']
                ))
                ->from($this->db->quoteName('#__jsm_payments', 'p'))
                ->join('LEFT', $this->db->quoteName('#__jsm_payment_methods', 'm'), $this->db->quoteName('m.id') . ' = ' . $this->db->quoteName('p.payment_method_id'))
                ->where($this->db->quoteName('p.order_id') . ' = :id')->bind(':id', $orderId, ParameterType::INTEGER)
                ->order($this->db->quoteName('p.id'))
        )->loadObjectList();
    }

    /** @return list<object> the user's orders, newest first */
    public function listForUser(int $userId, int $limit = 100): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(
                    ['o.id', 'o.order_number', 'o.order_type', 'o.status', 'o.total', 'o.currency', 'o.expires_at', 'o.paid_at', 'o.created', 'i.plan_title'],
                    ['id', 'order_number', 'order_type', 'status', 'total', 'currency', 'expires_at', 'paid_at', 'created', 'plan_title']
                ))
                ->from($this->db->quoteName('#__jsm_orders', 'o'))
                ->join('INNER', $this->db->quoteName('#__jsm_order_items', 'i'), $this->db->quoteName('i.order_id') . ' = ' . $this->db->quoteName('o.id'))
                ->where($this->db->quoteName('o.user_id') . ' = :uid')
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->order($this->db->quoteName('o.id') . ' DESC')
                ->setLimit($limit)
        )->loadObjectList();
    }

    /**
     * Open (pending) orders of a subscription, optionally of some types only.
     *
     * @param list<OrderType> $types
     * @return list<object>
     */
    public function openForSubscription(int $subscriptionId, array $types = []): array
    {
        $query = $this->db->createQuery()
            ->select('*')
            ->from($this->db->quoteName('#__jsm_orders'))
            ->where([
                $this->db->quoteName('subscription_id') . ' = :sid',
                $this->db->quoteName('status') . ' = ' . $this->db->quote(OrderStatus::Pending->value),
            ])
            ->bind(':sid', $subscriptionId, ParameterType::INTEGER)
            ->order($this->db->quoteName('id'));

        if ($types !== []) {
            $query->whereIn($this->db->quoteName('order_type'), array_map(static fn (OrderType $t) => $t->value, $types), ParameterType::STRING);
        }

        return $this->db->setQuery($query)->loadObjectList();
    }

    public function hasPaymentInFlight(int $orderId): bool
    {
        return (int) $this->db->setQuery(
            $this->db->createQuery()->select('COUNT(*)')->from($this->db->quoteName('#__jsm_payments'))
                ->where($this->db->quoteName('order_id') . ' = :id')
                ->whereIn($this->db->quoteName('status'), PaymentStatus::awaitingValues(), ParameterType::STRING)
                ->bind(':id', $orderId, ParameterType::INTEGER)
        )->loadResult() > 0;
    }
}
