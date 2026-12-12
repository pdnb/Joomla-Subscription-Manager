<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\NotificationEvent;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * The only way an order becomes paid and a subscription becomes active, renewed or changed.
 *
 * onPaymentSucceeded() trusts nothing from the browser: it re-reads the payment and order under row locks and
 * requires that the payment belongs to the order, has status 'succeeded' (set in Phase 4 by a verified gateway
 * callback or a payment officer's approval), and matches the order total and currency exactly. It is idempotent:
 * a repeated call for the same payment is a no-op, and UNIQUE(payment_id, action) on the history table blocks a
 * second application even under a race.
 */
final class OrderFulfilmentService
{
    private const FULFILLED = 'fulfilled';
    private const ALREADY   = 'already';
    private const DUPLICATE = 'duplicate';
    private const CLOSED    = 'closed';
    private const MISMATCH  = 'mismatch';

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx,
        private readonly OrderService $orders,
        private readonly SubscriptionService $subscriptions,
        private readonly ?NotificationService $notifications = null,
        private readonly ?ReceiptService $receipts = null
    ) {
    }

    /**
     * @return bool true when this call fulfilled the order, false when this payment had already fulfilled it
     * @throws NotFoundException|StateConflictException when the payment is not verified, does not match the order,
     *         arrives for a closed order or pays an order a second time (audited for manual review / refund)
     */
    public function onPaymentSucceeded(int $paymentId, string $actorType, ?int $actorId): bool
    {
        $peek  = $this->payment($paymentId) ?? throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');
        $order = $this->orders->get((int) $peek->order_id);

        $outcome = $this->tx->run(function () use ($paymentId, $order, $actorType, $actorId): string {
            if ($order->subscription_id) {
                $this->subscriptions->lockOrFail((int) $order->subscription_id);
            }

            $order   = $this->tx->lock('#__jsm_orders', (int) $order->id) ?? throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');
            $payment = $this->tx->lock('#__jsm_payments', $paymentId) ?? throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');

            if ((int) $payment->order_id !== (int) $order->id) {
                return $this->reject(self::MISMATCH, $order, $payment, $actorType, $actorId, 'payment belongs to another order');
            }

            if (PaymentStatus::tryFrom((string) $payment->status) !== PaymentStatus::Succeeded) {
                throw new StateConflictException('COM_JSM_ERROR_PAYMENT_NOT_VERIFIED');
            }

            if ($order->status === OrderStatus::Paid->value) {
                return $this->paidBy($paymentId)
                    ? self::ALREADY
                    : $this->reject(self::DUPLICATE, $order, $payment, $actorType, $actorId, 'order was already paid by another payment');
            }

            if ($order->status !== OrderStatus::Pending->value) {
                return $this->reject(self::CLOSED, $order, $payment, $actorType, $actorId, 'payment received for a ' . $order->status . ' order');
            }

            $paid = Money::of((string) $payment->amount, (string) $payment->currency);
            $due  = Money::of((string) $order->total, (string) $order->currency);

            if (!$paid->equals($due)) {
                return $this->reject(self::MISMATCH, $order, $payment, $actorType, $actorId, sprintf(
                    'paid %s %s, due %s %s',
                    $paid->toDecimal(),
                    $paid->currency,
                    $due->toDecimal(),
                    $due->currency
                ));
            }

            $paidAt = $payment->paid_at ? new \DateTimeImmutable((string) $payment->paid_at, new \DateTimeZone('UTC')) : $this->clock->now();
            $this->fulfilLocked($order, $paymentId, $paidAt, $actorType, $actorId);

            return self::FULFILLED;
        });

        return match ($outcome) {
            self::FULFILLED => true,
            self::ALREADY   => false,
            self::DUPLICATE => throw new StateConflictException('COM_JSM_ERROR_ORDER_ALREADY_PAID'),
            self::CLOSED    => throw new StateConflictException('COM_JSM_ERROR_ORDER_NOT_OPEN'),
            default         => throw new StateConflictException('COM_JSM_ERROR_PAYMENT_MISMATCH'),
        };
    }

    /**
     * Completes an order that costs nothing (free plan, free trial, 100% coupon, fully credited plan change).
     * There is no payment to verify; the server-computed total must be exactly zero.
     */
    public function fulfilZeroTotal(int $orderId, string $actorType, ?int $actorId): void
    {
        $this->tx->run(function () use ($orderId, $actorType, $actorId): void {
            $peek = $this->orders->get($orderId);

            if ($peek->subscription_id) {
                $this->subscriptions->lockOrFail((int) $peek->subscription_id);
            }

            $order = $this->tx->lock('#__jsm_orders', $orderId) ?? throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');

            if (!Money::of((string) $order->total, (string) $order->currency)->isZero()) {
                throw new StateConflictException('COM_JSM_ERROR_ORDER_REQUIRES_PAYMENT');
            }

            if ($order->status !== OrderStatus::Pending->value) {
                throw new StateConflictException('COM_JSM_ERROR_ORDER_NOT_OPEN');
            }

            $this->fulfilLocked($order, null, $this->clock->now(), $actorType, $actorId);
        });
    }

    private function fulfilLocked(object $order, ?int $paymentId, \DateTimeImmutable $paidAt, string $actorType, ?int $actorId): void
    {
        if ($order->order_type === OrderType::Donation->value) {
            $this->fulfilDonation($order, $paymentId ?? throw new StateConflictException('COM_JSM_ERROR_PAYMENT_NOT_VERIFIED'), $paidAt, $actorType, $actorId);

            return;
        }

        $item   = $this->orders->item((int) $order->id);
        $planId = (int) $item->plan_id;
        $plan = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('allow_auto_renew'))->from($this->db->quoteName('#__jsm_plans'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $planId, ParameterType::INTEGER)
        )->loadResult();

        $this->orders->markPaid($order, $paidAt);

        if ($order->subscription_id) {
            $this->subscriptions->applyPaidOrder($order, $item, $paymentId, (bool) (int) $plan, $actorType, $actorId);
        }

        $this->audit->record('order.paid', 'order', (int) $order->id, $actorType, $actorId, ['status' => $order->status], [
            'status'     => OrderStatus::Paid->value,
            'payment_id' => $paymentId,
            'total'      => (string) $order->total,
            'currency'   => (string) $order->currency,
        ]);

        if ($paymentId !== null) {
            $this->notifications?->paymentEvent(NotificationEvent::PaymentConfirmed, $paymentId, 'payment_confirmed:' . $paymentId);
            // After applyPaidOrder, so the receipt line sees the subscription's new end date; same transaction.
            $this->receipts?->issueForPayment($paymentId, $paidAt);
        }

        if ($order->order_type === OrderType::New->value && $order->subscription_id) {
            $this->notifications?->adminSubscriptionEvent((int) $order->id);
        }
    }

    /** A donation buys nothing: the order is marked paid, the payment noted on the donation and the receipt issued. */
    private function fulfilDonation(object $order, int $paymentId, \DateTimeImmutable $paidAt, string $actorType, ?int $actorId): void
    {
        $this->orders->markPaid($order, $paidAt);

        $orderId = (int) $order->id;
        $this->db->setQuery(
            $this->db->createQuery()->update($this->db->quoteName('#__jsm_donations'))
                ->set($this->db->quoteName('payment_id') . ' = :pid')
                ->where($this->db->quoteName('order_id') . ' = :oid')
                ->bind(':pid', $paymentId, ParameterType::INTEGER)
                ->bind(':oid', $orderId, ParameterType::INTEGER)
        )->execute();

        $this->audit->record('order.paid', 'order', $orderId, $actorType, $actorId, ['status' => $order->status], [
            'status'     => OrderStatus::Paid->value,
            'payment_id' => $paymentId,
            'total'      => (string) $order->total,
            'currency'   => (string) $order->currency,
        ]);
        $this->receipts?->issueForPayment($paymentId, $paidAt);
    }

    /** Audits a payment that cannot be applied (committed with the transaction) and returns the outcome. */
    private function reject(string $outcome, object $order, object $payment, string $actorType, ?int $actorId, string $detail): string
    {
        $this->audit->record('order.payment_rejected', 'order', (int) $order->id, $actorType, $actorId, null, [
            'outcome'    => $outcome,
            'payment_id' => (int) $payment->id,
            'detail'     => $detail,
        ]);

        return $outcome;
    }

    /** Whether this payment is the one that already fulfilled its order (a subscription change or a donation). */
    private function paidBy(int $paymentId): bool
    {
        foreach (['#__jsm_subscription_history', '#__jsm_donations'] as $table) {
            $count = (int) $this->db->setQuery(
                $this->db->createQuery()->select('COUNT(*)')->from($this->db->quoteName($table))
                    ->where($this->db->quoteName('payment_id') . ' = :pid')
                    ->bind(':pid', $paymentId, ParameterType::INTEGER)
            )->loadResult();

            if ($count > 0) {
                return true;
            }
        }

        return false;
    }

    private function payment(int $paymentId): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_payments'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $paymentId, ParameterType::INTEGER)
        )->loadObject() ?: null;
    }
}
