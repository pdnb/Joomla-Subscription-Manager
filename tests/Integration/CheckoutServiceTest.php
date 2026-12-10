<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Service\MemberPortalService;

final class CheckoutServiceTest extends BillingTestCase
{
    public function testPlacedOrderIsPendingAndGrantsNothing(): void
    {
        $uid     = self::user();
        $plan    = self::plan(['title' => 'Gold Monthly', 'price' => '299.00']);
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', true);
        $order   = $this->order($orderId);
        $item    = $this->services->orders()->item($orderId);
        $sub     = $this->sub((int) $order->subscription_id);

        self::assertMatchesRegularExpression('/^JSM-\d{6}$/', $order->order_number);
        self::assertSame(['pending', 'new', '299.00', '0.00', '299.00', 'THB'], [$order->status, $order->order_type, $order->subtotal, $order->discount_total, $order->total, $order->currency]);
        self::assertSame('2026-12-13 08:00:00', $order->expires_at, '72-hour payment window');
        self::assertSame('203.0.113.9', $order->ip_address);
        self::assertSame(['Gold Monthly', 'monthly', 'month', '1', '299.00', '299.00'], [$item->plan_title, $item->plan_type, $item->interval_unit, (string) $item->interval_count, $item->unit_price, $item->total]);

        self::assertSame('pending', $sub->status);
        self::assertNull($sub->start_date);
        self::assertSame('active', $sub->auto_renew_status);
        self::assertFalse((new MemberPortalService(self::$db))->getOverview($uid)['entitled'], 'an unpaid order must not entitle');
    }

    public function testVerifiedPaymentActivatesExactlyOnce(): void
    {
        $uid       = self::user();
        $orderId   = $this->services->checkout()->placeOrder(self::buyer($uid), self::plan(), '', false);
        $subId     = (int) $this->order($orderId)->subscription_id;
        $paymentId = $this->pay($orderId);
        $sub       = $this->sub($subId);

        self::assertSame(['active', '2026-12-10 08:00:00', '2027-01-10 08:00:00'], [$sub->status, $sub->start_date, $sub->end_date]);
        self::assertSame('paid', $this->order($orderId)->status);
        self::assertSame(['create', 'activate'], self::actions($subId));
        self::assertSame((string) $paymentId, (string) self::value("SELECT payment_id FROM jt_jsm_subscription_history WHERE action = 'activate' AND subscription_id = " . $subId));

        // Same payment again (e.g. a repeated webhook): no-op.
        self::assertFalse($this->services->fulfilment()->onPaymentSucceeded($paymentId, 'provider', null));
        self::assertSame(['create', 'activate'], self::actions($subId));
        self::assertSame('2027-01-10 08:00:00', $this->sub($subId)->end_date);

        // A second, different payment for the paid order is refused and audited for refund review.
        $second = $this->payment($orderId);

        try {
            $this->services->fulfilment()->onPaymentSucceeded($second, 'provider', null);
            self::fail('Second payment must not be applied');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_ORDER_ALREADY_PAID', $e->getMessage());
        }

        self::assertSame('2027-01-10 08:00:00', $this->sub($subId)->end_date);
        self::assertSame(1, (int) self::value("SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = 'order.payment_rejected' AND entity_id = " . $orderId));
    }

    public function testUnverifiedOrWrongPaymentsNeverActivate(): void
    {
        $uid     = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), self::plan(['price' => '500.00']), '', false);
        $subId   = (int) $this->order($orderId)->subscription_id;

        foreach (['pending', 'pending_verification', 'failed', 'rejected'] as $status) {
            try {
                $this->services->fulfilment()->onPaymentSucceeded($this->payment($orderId, $status), 'provider', null);
                self::fail('Payment in status ' . $status . ' must not activate');
            } catch (StateConflictException $e) {
                self::assertSame('COM_JSM_ERROR_PAYMENT_NOT_VERIFIED', $e->getMessage());
            }
        }

        foreach ([['499.99', 'THB'], ['500.01', 'THB'], ['500.00', 'USD']] as [$amount, $currency]) {
            try {
                $this->services->fulfilment()->onPaymentSucceeded($this->payment($orderId, 'succeeded', $amount, $currency), 'provider', null);
                self::fail("Payment of {$amount} {$currency} must not activate a 500.00 THB order");
            } catch (StateConflictException $e) {
                self::assertSame('COM_JSM_ERROR_PAYMENT_MISMATCH', $e->getMessage());
            }
        }

        self::assertSame('pending', $this->sub($subId)->status);
        self::assertSame('pending', $this->order($orderId)->status);
        self::assertSame(3, (int) self::value("SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = 'order.payment_rejected' AND entity_id = " . $orderId));
    }

    public function testPriceSnapshotIsImmutable(): void
    {
        $uid     = self::user();
        $plan    = self::plan(['title' => 'Snapshot', 'price' => '299.00']);
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false);

        self::$db->setQuery("UPDATE jt_jsm_plans SET price = '399.00', title = 'Snapshot (new price)' WHERE id = " . $plan)->execute();

        $item = $this->services->orders()->item($orderId);
        self::assertSame(['299.00', 'Snapshot'], [$item->unit_price, $item->plan_title]);

        $this->pay($orderId); // the order is paid at the price it was sold for
        $renewal = $this->services->checkout()->renew(self::buyer($uid), (int) $this->order($orderId)->subscription_id);

        self::assertSame('399.00', $this->order($renewal)->total, 'new orders use the current price');
        self::assertSame('299.00', $this->services->orders()->item($orderId)->unit_price, 'old order untouched');
    }

    public function testResubmitIsIdempotentAndADifferentChoiceReplacesTheOpenOrder(): void
    {
        $uid  = self::user();
        $plan = self::plan();
        $this->services->coupons()->save(['code' => 'TENOFF', 'discount_type' => 'percent', 'discount_value' => '10', 'state' => 1], 1);

        $first = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false);
        self::assertSame($first, $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false), 'double submit');

        $second = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, 'tenoff', false);
        self::assertNotSame($first, $second);
        self::assertSame('cancelled', $this->order($first)->status);
        self::assertSame('cancelled', $this->sub((int) $this->order($first)->subscription_id)->status);
        self::assertSame(['270.00', 'TENOFF'], [$this->order($second)->total, $this->order($second)->coupon_code]);
    }

    public function testLimitedCouponIsReservedReleasedAndApplied(): void
    {
        $plan = self::plan(['price' => '300.00']);
        $cid  = $this->services->coupons()->save(['code' => 'ONLYONE', 'discount_type' => 'fixed', 'discount_value' => '50', 'currency' => 'THB', 'usage_limit' => '1', 'state' => 1], 1);
        $a    = self::user('A');
        $b    = self::user('B');

        $orderA = $this->services->checkout()->placeOrder(self::buyer($a), $plan, 'ONLYONE', false);
        self::assertSame('250.00', $this->order($orderA)->total);
        self::assertSame(1, (int) $this->services->coupons()->get($cid)->usage_count);

        try {
            $this->services->checkout()->placeOrder(self::buyer($b), $plan, 'ONLYONE', false);
            self::fail('The only use is reserved by A');
        } catch (ValidationException $e) {
            self::assertSame(['coupon_code' => 'COM_JSM_COUPON_USED_UP'], $e->errors);
        }

        $this->services->orders()->cancelByUser($orderA, $a);
        self::assertSame(0, (int) $this->services->coupons()->get($cid)->usage_count);
        self::assertSame('released', self::value('SELECT status FROM jt_jsm_coupon_usages WHERE order_id = ' . $orderA));

        $orderB = $this->services->checkout()->placeOrder(self::buyer($b), $plan, 'ONLYONE', false);
        $this->pay($orderB);
        self::assertSame('applied', self::value('SELECT status FROM jt_jsm_coupon_usages WHERE order_id = ' . $orderB));
        self::assertSame(1, (int) $this->services->coupons()->get($cid)->usage_count);

        try {
            $this->services->coupons()->delete($cid, 1);
            self::fail('A used coupon must not be deleted');
        } catch (StateConflictException) {
        }
    }

    public function testFreeTrialOncePerPlanAndNotWithACoupon(): void
    {
        $uid  = self::user();
        $plan = self::plan(['trial_days' => 14, 'price' => '300.00']);
        $this->services->coupons()->save(['code' => 'TRIALX', 'discount_type' => 'percent', 'discount_value' => '20', 'state' => 1], 1);

        try {
            $this->services->checkout()->placeOrder(self::buyer($uid), $plan, 'TRIALX', true);
            self::fail('Coupons do not combine with a trial');
        } catch (ValidationException $e) {
            self::assertSame(['coupon_code' => 'COM_JSM_COUPON_NOT_WITH_TRIAL'], $e->errors);
        }

        $quote = $this->services->checkout()->quote(self::buyer($uid), $plan);
        self::assertSame([14, '0.00'], [$quote['trial_days'], $quote['total']->toDecimal()]);

        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', true);
        $order   = $this->order($orderId);
        $sub     = $this->sub((int) $order->subscription_id);

        self::assertSame(['paid', '0.00', '300.00'], [$order->status, $order->total, $order->subtotal]);
        self::assertSame(['active', '2026-12-24 08:00:00', '2026-12-24 08:00:00', '2026-12-24 08:00:00'], [$sub->status, $sub->end_date, $sub->trial_end, $sub->next_billing_at]);
        self::assertSame('14', (string) $this->services->orders()->item($orderId)->trial_days);

        // The trial is spent: after cancelling, the same member pays full price.
        $this->services->subscriptions()->cancelNow((int) $sub->id, 'test', 1, null);
        self::assertSame(0, $this->services->checkout()->quote(self::buyer($uid), $plan)['trial_days']);
    }

    public function testZeroTotalOrdersActivateWithoutPayment(): void
    {
        $free    = self::plan(['plan_type' => 'lifetime', 'price' => '0.00', 'interval_unit' => null, 'is_lifetime' => 1]);
        $uid     = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $free, '', true);
        $sub     = $this->sub((int) $this->order($orderId)->subscription_id);

        self::assertSame(['paid', 'active', null, 'off'], [$this->order($orderId)->status, $sub->status, $sub->end_date, $sub->auto_renew_status]);

        $this->services->coupons()->save(['code' => 'FULL', 'discount_type' => 'percent', 'discount_value' => '100', 'state' => 1], 1);
        $paidPlan = self::plan(['price' => '300.00']);
        $orderId  = $this->services->checkout()->placeOrder(self::buyer($uid), $paidPlan, 'full', false);

        self::assertSame(['paid', '0.00'], [$this->order($orderId)->status, $this->order($orderId)->total]);
        self::assertSame('applied', self::value('SELECT status FROM jt_jsm_coupon_usages WHERE order_id = ' . $orderId));

        try {
            $this->services->fulfilment()->fulfilZeroTotal($this->services->checkout()->placeOrder(self::buyer(self::user()), $paidPlan, '', false), 'system', null);
            self::fail('A priced order is never fulfilled as free');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_ORDER_REQUIRES_PAYMENT', $e->getMessage());
        }
    }

    public function testCheckoutGuards(): void
    {
        $plan = self::plan();
        $uid  = self::user();

        $this->pay($this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false));

        try {
            $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false);
            self::fail('Already subscribed');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_ALREADY_SUBSCRIBED', $e->getMessage());
        }

        $hidden = self::plan(['access' => 3]);

        try {
            $this->services->checkout()->placeOrder(self::buyer($uid), $hidden, '', false);
            self::fail('Plans the buyer cannot see cannot be bought');
        } catch (NotFoundException) {
        }

        $draft = self::plan(['state' => 0]);

        try {
            $this->services->checkout()->placeOrder(self::buyer($uid), $draft, '', false);
            self::fail('Unpublished plans cannot be bought');
        } catch (NotFoundException) {
        }

        $suspended = self::user();
        $memberId  = $this->services->members()->ensureMember($suspended);
        $this->services->members()->suspend($memberId, 'chargeback', 1);

        try {
            $this->services->checkout()->placeOrder(self::buyer($suspended), $plan, '', false);
            self::fail('Suspended members cannot buy');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_MEMBER_NOT_ACTIVE', $e->getMessage());
        }
    }

    public function testOrdersAreScopedToTheirOwner(): void
    {
        $owner   = self::user();
        $other   = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($owner), self::plan(), '', false);

        self::assertSame($orderId, (int) $this->services->orders()->getForUser($orderId, $owner)->id);

        foreach ([fn () => $this->services->orders()->getForUser($orderId, $other), fn () => $this->services->orders()->cancelByUser($orderId, $other)] as $call) {
            try {
                $call();
                self::fail('Another member must not see or cancel the order');
            } catch (NotFoundException) {
            }
        }

        self::assertSame('pending', $this->order($orderId)->status);
        self::assertSame([], $this->services->orders()->listForUser($other));
    }

    public function testUnpaidOrdersExpireAndReleaseEverything(): void
    {
        $cid     = $this->services->coupons()->save(['code' => 'EXPIRE5', 'discount_type' => 'percent', 'discount_value' => '5', 'state' => 1], 1);
        $uid     = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), self::plan(), 'EXPIRE5', false);
        $slip    = $this->services->checkout()->placeOrder(self::buyer(self::user()), self::plan(), '', false);
        $this->payment($slip, 'pending_verification');

        $this->clock->advance('+71 hours');
        $this->services->orders()->expireDue();
        self::assertSame('pending', $this->order($orderId)->status, 'still inside the payment window');

        $this->clock->advance('+2 hours');
        self::assertGreaterThanOrEqual(1, $this->services->orders()->expireDue());

        self::assertSame(OrderStatus::Expired->value, $this->order($orderId)->status);
        self::assertSame('failed', $this->sub((int) $this->order($orderId)->subscription_id)->status);
        self::assertSame(0, (int) $this->services->coupons()->get($cid)->usage_count);
        self::assertSame('pending', $this->order($slip)->status, 'orders with a slip awaiting review are kept');

        // A payment that arrives after expiry is not applied; it is audited for refund.
        try {
            $this->services->fulfilment()->onPaymentSucceeded($this->payment($orderId), 'provider', null);
            self::fail('Expired orders are not fulfilled');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_ORDER_NOT_OPEN', $e->getMessage());
        }

        self::assertSame(0, $this->services->orders()->expireDue(), 'idempotent');
    }
}
