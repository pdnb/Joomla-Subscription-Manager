<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Payment\GatewayRegistry;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Service\PaymentService;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use Jsm\Plugin\JsmPayment\Bank\Gateway\BankTransferGateway;
use Jsm\Tests\Support\FakeMailSender;

/**
 * Staff grant a membership by hand (1.11.0): complimentary and paid-offline, end dates by plan rules, every
 * refusal, all-or-nothing rollback, the hidden offline method and refunds of offline payments.
 */
final class AdminGrantTest extends PaymentTestCase
{
    private const ADMIN = 900;

    private FakeMailSender $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->build(self::START);
    }

    private function build(string $now): void
    {
        $this->clock    = new FrozenClock($now);
        $this->mailer   = new FakeMailSender();
        $this->services = new ServiceFactory(
            self::$db,
            $this->clock,
            new Settings('THB', 3, 72, 'JSM', 7, 3, $this->storage, 1024, siteTimezone: 'Asia/Bangkok'),
            new GatewayRegistry([
                new BankTransferGateway(['bank_name' => 'Test Bank', 'account_name' => 'JSM Co.', 'account_number' => '123-4-56789-0', 'transfer_hours' => 48]),
                $this->hosted,
            ]),
            null,
            $this->mailer,
            static fn (int $groupId): bool => false
        );
    }

    /**
     * A yearly plan that ends every 31 December.
     *
     * @param array<string, scalar|null> $overrides
     */
    private static function fixedPlan(string $price = '1200.00', array $overrides = []): int
    {
        return self::plan($overrides + ['plan_type' => 'annual', 'interval_unit' => 'year', 'interval_count' => 1, 'price' => $price, 'fixed_end_month' => 12, 'fixed_end_day' => 31]);
    }

    /** @return array{order_id: int, payment_id: ?int, subscription_id: int} */
    private function grant(int $userId, int $planId, string $mode = 'offline', string $amount = '1200.00', string $reference = '', string $note = ''): array
    {
        return $this->services->checkout()->adminGrant($userId, $planId, $mode, self::ADMIN, $amount, $reference, $note);
    }

    /** A member who bought the plan the normal way. */
    private function subscribed(int $userId, int $planId): int
    {
        $orderId = $this->services->checkout()->placeOrder(self::buyer($userId), $planId, '', false);
        $this->pay($orderId);

        return (int) $this->order($orderId)->subscription_id;
    }

    private static function rowCount(string $table, int $userId): int
    {
        return (int) self::value('SELECT COUNT(*) FROM jt_jsm_' . $table . ' WHERE user_id = ' . $userId);
    }

    /** @return array{members: int, subscriptions: int, orders: int, payments: int} */
    private static function rows(int $userId): array
    {
        return [
            'members'       => self::rowCount('members', $userId),
            'subscriptions' => self::rowCount('subscriptions', $userId),
            'orders'        => self::rowCount('orders', $userId),
            'payments'      => self::rowCount('payments', $userId),
        ];
    }

    /** DDL cannot go through prepared statements. */
    private static function raw(string $sql): void
    {
        $connection = self::$db->getConnection();
        self::assertInstanceOf(\mysqli::class, $connection);
        $connection->query($sql);
    }

    private function expectRefusal(string $exception, string $message, callable $operation): void
    {
        try {
            $operation();
            self::fail('expected ' . $message);
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e, $e->getMessage());

            if ($e instanceof ValidationException) {
                self::assertContains($message, array_values($e->errors));
            } else {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------ complimentary

    public function testComplimentaryGrantCreatesTheMemberAndAFixedDateSubscriptionWithoutPaymentOrReceipt(): void
    {
        $uid  = self::user();
        $plan = self::fixedPlan();
        self::assertSame(0, self::rowCount('members', $uid), 'a plain Joomla user, not yet a member');

        $result = $this->grant($uid, $plan, 'complimentary', '', '', '  Honorary member  ');

        self::assertNull($result['payment_id']);
        self::assertSame(1, self::rowCount('members', $uid));

        $sub = $this->sub($result['subscription_id']);
        self::assertSame(['active', $plan, '2026-12-10 08:00:00', '2026-12-31 16:59:59'], [$sub->status, (int) $sub->plan_id, $sub->start_date, $sub->end_date]);

        $order = $this->order($result['order_id']);
        self::assertSame(['paid', 'new', '1200.00', '1200.00', '0.00', 'Complimentary (staff): Honorary member'], [$order->status, $order->order_type, $order->subtotal, $order->discount_total, $order->total, $order->notes]);
        self::assertSame(0, self::rowCount('payments', $uid));
        self::assertSame(0, (int) self::value('SELECT COUNT(*) FROM jt_jsm_receipts WHERE order_id = ' . $result['order_id']));
        self::assertSame(0, (int) self::value('SELECT COUNT(*) FROM jt_jsm_notifications WHERE event IN (\'receipt\', \'order_created\') AND user_id = ' . $uid));

        $audit = self::$db->setQuery("SELECT * FROM jt_jsm_audit_logs WHERE action = 'subscription.admin_grant' AND entity_id = " . $result['subscription_id'])->loadObject();
        self::assertSame(['subscription', 'admin', self::ADMIN], [$audit->entity_type, $audit->actor_type, (int) $audit->actor_id]);
        $new = json_decode((string) $audit->new_values, true);
        self::assertSame(['complimentary', $uid, $plan, $result['order_id'], null, 'Honorary member'], [$new['mode'], $new['user_id'], $new['plan_id'], $new['order_id'], $new['payment_id'], $new['note']]);
        self::assertSame(['subscription' => ['create', 'activate']], ['subscription' => self::actions($result['subscription_id'])]);
    }

    public function testComplimentaryGrantNeedsAReasonAndLeavesNothingBehind(): void
    {
        $uid  = self::user();
        $plan = self::fixedPlan();

        foreach (['', '   '] as $note) {
            $this->expectRefusal(ValidationException::class, 'COM_JSM_ERROR_GRANT_REASON_REQUIRED', fn () => $this->grant($uid, $plan, 'complimentary', '', '', $note));
        }

        self::assertSame(['members' => 0, 'subscriptions' => 0, 'orders' => 0, 'payments' => 0], self::rows($uid));
    }

    public function testComplimentaryRenewalOfAnActiveMembershipAddsAWholeYear(): void
    {
        $uid   = self::user();
        $plan  = self::fixedPlan();
        $subId = $this->subscribed($uid, $plan);
        // The member had already been sent a renewal order; the free grant replaces it.
        $open = $this->services->checkout()->renew(self::buyer($uid), $subId);

        $result = $this->grant($uid, $plan, 'complimentary', '', '', 'Sponsored for 2027');

        self::assertSame($subId, $result['subscription_id']);
        self::assertSame('2027-12-31 16:59:59', $this->sub($subId)->end_date);
        self::assertSame('cancelled', $this->order($open)->status);
        self::assertSame(['paid', 'renewal', '0.00'], [$this->order($result['order_id'])->status, $this->order($result['order_id'])->order_type, $this->order($result['order_id'])->total]);
        self::assertSame(1, self::rowCount('payments', $uid) , 'only the original purchase has a payment');
    }

    public function testComplimentaryGrantOfAFreePlanWorks(): void
    {
        $uid  = self::user();
        $plan = self::plan(['plan_type' => 'lifetime', 'price' => '0.00', 'interval_unit' => null, 'is_lifetime' => 1]);

        $result = $this->grant($uid, $plan, 'complimentary', '', '', 'Founder');

        self::assertSame('active', $this->sub($result['subscription_id'])->status);
        self::assertSame('0.00', $this->order($result['order_id'])->total);
    }

    // ------------------------------------------------------------------ paid offline

    public function testOfflineGrantRecordsASucceededPaymentIssuesTheReceiptAndSyncsGroups(): void
    {
        $group = self::insert('#__usergroups', ['title' => 'Paid members']);
        $uid   = self::user();
        $plan  = self::fixedPlan();
        $this->services->userGroups()->setPlanGroups($plan, [$group]);

        $result = $this->grant($uid, $plan, 'offline', '1200', ' CASH-0042 ', 'Paid at the conference desk');

        $payment = $this->services->payments()->get((int) $result['payment_id']);
        self::assertSame(
            ['offline', 'succeeded', '1200.00', 'THB', 'CASH-0042', self::ADMIN, 'Paid at the conference desk', '2026-12-10 08:00:00', $result['order_id']],
            [$payment->provider, $payment->status, $payment->amount, $payment->currency, $payment->provider_reference, (int) $payment->verified_by, $payment->verification_note, $payment->paid_at, (int) $payment->order_id]
        );
        self::assertSame(PaymentService::INSTRUCTION_OFFLINE, PaymentService::instructionType($payment));
        self::assertSame('Recorded by staff (offline)', $this->services->payments()->method((int) $payment->payment_method_id)->title);
        self::assertSame(['payment.recorded_offline'], array_slice(self::audits((int) $payment->id), 0, 1));

        $charge = self::$db->setQuery('SELECT * FROM jt_jsm_transactions WHERE payment_id = ' . (int) $payment->id)->loadObject();
        self::assertSame(['charge', 'succeeded', '1200.00', 'offline'], [$charge->type, $charge->status, $charge->amount, $charge->provider]);

        $order = $this->order($result['order_id']);
        self::assertSame(['paid', 'new', '1200.00', '0.00'], [$order->status, $order->order_type, $order->total, $order->discount_total]);
        self::assertSame(['active', '2026-12-31 16:59:59'], [$this->sub($result['subscription_id'])->status, $this->sub($result['subscription_id'])->end_date]);
        self::assertSame([$group], array_map('intval', self::$db->setQuery('SELECT group_id FROM jt_user_usergroup_map WHERE user_id = ' . $uid)->loadColumn()));

        // The receipt is issued and mailed as for any payment; no "please pay" order mail precedes it.
        $receipt = self::$db->setQuery('SELECT * FROM jt_jsm_receipts WHERE payment_id = ' . (int) $payment->id)->loadObject();
        self::assertSame(['1200.00', 'THB', $uid], [$receipt->amount, $receipt->currency, (int) $receipt->user_id]);
        self::assertSame(1, (int) self::value("SELECT COUNT(*) FROM jt_jsm_notifications WHERE event = 'receipt' AND status = 'queued' AND user_id = " . $uid));
        self::assertSame(0, (int) self::value("SELECT COUNT(*) FROM jt_jsm_notifications WHERE event = 'order_created' AND related_id = " . $result['order_id']));

        $this->services->notifications()->send();
        $templates = array_map(static fn ($m): string => $m->templateId, $this->mailer->sent);
        self::assertContains('com_jsm.receipt', $templates);
        self::assertContains('com_jsm.payment_confirmed', $templates);

        $audit = json_decode((string) self::value("SELECT new_values FROM jt_jsm_audit_logs WHERE action = 'subscription.admin_grant' AND entity_id = " . $result['subscription_id']), true);
        self::assertSame(['offline', (int) $payment->id, 'CASH-0042'], [$audit['mode'], $audit['payment_id'], $audit['reference']]);
    }

    public function testOfflineGrantRefusesAnyOtherAmountAndLeavesNothingBehind(): void
    {
        $uid  = self::user();
        $plan = self::fixedPlan();

        foreach (['1199.99', '1200.01', '600', '0', '-1200'] as $amount) {
            $this->expectRefusal(ValidationException::class, 'COM_JSM_ERROR_PAYMENT_AMOUNT_MISMATCH', fn () => $this->grant($uid, $plan, 'offline', $amount));
        }

        foreach (['', 'abc', '12,00', '1200.001'] as $amount) {
            $this->expectRefusal(ValidationException::class, 'COM_JSM_ERROR_PAYMENT_AMOUNT_INVALID', fn () => $this->grant($uid, $plan, 'offline', $amount));
        }

        self::assertSame(['members' => 0, 'subscriptions' => 0, 'orders' => 0, 'payments' => 0], self::rows($uid));
    }

    public function testOfflineGrantOfAFreePlanIsRefused(): void
    {
        $uid  = self::user();
        $plan = self::plan(['plan_type' => 'lifetime', 'price' => '0.00', 'interval_unit' => null, 'is_lifetime' => 1]);

        $this->expectRefusal(ValidationException::class, 'COM_JSM_ERROR_GRANT_FREE_PLAN', fn () => $this->grant($uid, $plan, 'offline', '0.00'));
        self::assertSame(['members' => 0, 'subscriptions' => 0, 'orders' => 0, 'payments' => 0], self::rows($uid));
    }

    public function testOfflineRenewalOfAnActiveFixedDateMembershipMovesTheEndOneYear(): void
    {
        $uid   = self::user();
        $plan  = self::fixedPlan();
        $subId = $this->subscribed($uid, $plan);
        self::assertSame('2026-12-31 16:59:59', $this->sub($subId)->end_date);

        $result = $this->grant($uid, $plan, 'offline', '1200.00', 'TRF-1', 'Bank transfer to the old account');

        self::assertSame($subId, $result['subscription_id']);
        self::assertSame(['active', '2027-12-31 16:59:59'], [$this->sub($subId)->status, $this->sub($subId)->end_date]);
        self::assertSame(['renewal', 'paid'], [$this->order($result['order_id'])->order_type, $this->order($result['order_id'])->status]);
        self::assertSame(['create', 'activate', 'renew'], self::actions($subId));
        self::assertSame(1, self::rowCount('subscriptions', $uid), 'still one subscription');
        self::assertSame(2, (int) self::value('SELECT COUNT(*) FROM jt_jsm_receipts WHERE user_id = ' . $uid), 'purchase and grant each have a receipt');
    }

    public function testAnOpenRenewalOrderIsPaidInsteadOfDuplicated(): void
    {
        $uid   = self::user();
        $plan  = self::fixedPlan();
        $subId = $this->subscribed($uid, $plan);
        $open  = $this->services->checkout()->renew(self::buyer($uid), $subId);

        $result = $this->grant($uid, $plan, 'offline', '1200.00');

        self::assertSame($open, $result['order_id']);
        self::assertSame('2027-12-31 16:59:59', $this->sub($subId)->end_date);
        self::assertSame(1, (int) self::value("SELECT COUNT(*) FROM jt_jsm_orders WHERE subscription_id = $subId AND order_type = 'renewal'"));
    }

    public function testRenewalFromExpiredStartsANewPeriodByTheFixedDateRule(): void
    {
        $uid   = self::user();
        $plan  = self::fixedPlan();
        $subId = $this->subscribed($uid, $plan);

        $this->clock->advance('+2 years');
        $this->services->subscriptions()->processLifecycle(3);
        $this->services->subscriptions()->processLifecycle(3);
        self::assertSame('expired', $this->sub($subId)->status);
        self::assertSame('2028-12-10 08:00:00', $this->clock->now()->format('Y-m-d H:i:s'));

        $result = $this->grant($uid, $plan, 'offline', '1200.00');

        self::assertSame($subId, $result['subscription_id']);
        self::assertSame(['active', '2028-12-31 16:59:59'], [$this->sub($subId)->status, $this->sub($subId)->end_date]);
    }

    public function testAnotherPlanOrACancelledSubscriptionStartsANewOne(): void
    {
        $uid   = self::user();
        $plan  = self::fixedPlan();
        $other = self::fixedPlan('2400.00');
        $subId = $this->subscribed($uid, $plan);

        $second = $this->grant($uid, $other, 'offline', '2400');
        self::assertNotSame($subId, $second['subscription_id']);

        $this->services->subscriptions()->cancelNow($subId, 'left', self::ADMIN, null);
        $third = $this->grant($uid, $plan, 'complimentary', '', '', 'Back again');
        self::assertNotSame($subId, $third['subscription_id']);
        self::assertSame('active', $this->sub($third['subscription_id'])->status);
    }

    public function testAnOpenNewOrderForThePlanIsReplaced(): void
    {
        $uid  = self::user();
        $plan = self::fixedPlan();
        $open = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false);

        $result = $this->grant($uid, $plan, 'offline', '1200.00');

        self::assertSame('cancelled', $this->order($open)->status);
        self::assertSame('paid', $this->order($result['order_id'])->status);
        self::assertSame('cancelled', $this->sub((int) $this->order($open)->subscription_id)->status);
    }

    // ------------------------------------------------------------------ refusals

    public function testRefusals(): void
    {
        $plan = self::fixedPlan();

        // A suspended member.
        $suspended = self::user();
        $this->services->members()->suspend($this->services->members()->ensureMember($suspended), 'chargeback', 1);
        $this->expectRefusal(StateConflictException::class, 'COM_JSM_ERROR_GRANT_MEMBER_SUSPENDED', fn () => $this->grant($suspended, $plan, 'complimentary', '', '', 'x'));
        self::assertSame(0, self::rowCount('orders', $suspended));

        // A suspended subscription on the plan.
        $held = self::user();
        $sub  = $this->subscribed($held, $plan);
        $this->services->subscriptions()->suspend($sub, 'review', self::ADMIN, null);
        $this->expectRefusal(StateConflictException::class, 'COM_JSM_ERROR_GRANT_SUBSCRIPTION_SUSPENDED', fn () => $this->grant($held, $plan, 'offline', '1200'));
        self::assertSame('suspended', $this->sub($sub)->status);

        // Archived and trashed plans (an unpublished one is still allowed).
        foreach ([2, -2] as $state) {
            $retired = self::fixedPlan('1200.00', ['state' => $state]);
            $this->expectRefusal(StateConflictException::class, 'COM_JSM_ERROR_PLAN_RETIRED', fn () => $this->grant(self::user(), $retired, 'complimentary', '', '', 'x'));
        }

        $hidden = self::fixedPlan('1200.00', ['state' => 0]);
        self::assertSame('active', $this->sub($this->grant(self::user(), $hidden, 'complimentary', '', '', 'x')['subscription_id'])->status);

        // A plan change scheduled for the next renewal.
        $scheduledUser = self::user();
        $scheduledSub  = $this->subscribed($scheduledUser, $plan);
        self::$db->setQuery('UPDATE jt_jsm_subscriptions SET pending_plan_id = ' . self::fixedPlan('600.00') . ' WHERE id = ' . $scheduledSub)->execute();
        $this->expectRefusal(StateConflictException::class, 'COM_JSM_ERROR_GRANT_PLAN_CHANGE_SCHEDULED', fn () => $this->grant($scheduledUser, $plan, 'offline', '1200'));
        self::assertSame('2026-12-31 16:59:59', $this->sub($scheduledSub)->end_date);

        // Unknown user, plan and mode.
        $this->expectRefusal(NotFoundException::class, 'COM_JSM_ERROR_USER_NOT_FOUND', fn () => $this->grant(999999, $plan, 'complimentary', '', '', 'x'));
        $this->expectRefusal(NotFoundException::class, 'COM_JSM_ERROR_PLAN_NOT_FOUND', fn () => $this->grant(self::user(), 999999, 'complimentary', '', '', 'x'));
        $this->expectRefusal(ValidationException::class, 'COM_JSM_ERROR_GRANT_MODE', fn () => $this->grant(self::user(), $plan, 'gift', '1200'));
    }

    public function testAPaymentInFlightIsNeverOverridden(): void
    {
        $plan = self::fixedPlan();

        // A new order whose bank transfer is waiting for a slip check.
        $uid     = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false);
        $this->startPayment($orderId, $uid, 'bank');
        $this->expectRefusal(StateConflictException::class, 'COM_JSM_ERROR_ORDER_AWAITING_PAYMENT', fn () => $this->grant($uid, $plan, 'offline', '1200'));
        self::assertSame('pending', $this->order($orderId)->status);
        self::assertSame(1, self::rowCount('orders', $uid));

        // A renewal order with a payment in flight.
        $member = self::user();
        $subId  = $this->subscribed($member, $plan);
        $renew  = $this->services->checkout()->renew(self::buyer($member), $subId);
        $this->startPayment($renew, $member, 'bank');
        $this->expectRefusal(StateConflictException::class, 'COM_JSM_ERROR_ORDER_AWAITING_PAYMENT', fn () => $this->grant($member, $plan, 'complimentary', '', '', 'x'));
        self::assertSame(['pending', '2026-12-31 16:59:59'], [$this->order($renew)->status, $this->sub($subId)->end_date]);
    }

    public function testAReferenceCanBeUsedOnlyOnceAndTheRefusedGrantRollsBackCompletely(): void
    {
        $plan  = self::fixedPlan();
        $first = $this->grant(self::user(), $plan, 'offline', '1200.00', 'REF-77');
        self::assertNotNull($first['payment_id']);

        $uid = self::user();
        $this->expectRefusal(ValidationException::class, 'COM_JSM_ERROR_OFFLINE_REFERENCE_USED', fn () => $this->grant($uid, $plan, 'offline', '1200.00', 'REF-77'));
        // The member, subscription and order were created before the payment failed: all rolled back.
        self::assertSame(['members' => 0, 'subscriptions' => 0, 'orders' => 0, 'payments' => 0], self::rows($uid));

        // Without a reference, as many payments as wanted.
        $this->grant($uid, $plan, 'offline', '1200.00');
        $this->grant(self::user(), $plan, 'offline', '1200.00');
    }

    public function testAFailureAfterThePaymentWasRecordedRollsEverythingBack(): void
    {
        $uid  = self::user();
        $plan = self::fixedPlan();

        // Issuing the receipt is the last step of fulfilment; make it fail.
        self::raw("CREATE TRIGGER jt_jsm_grant_fail BEFORE INSERT ON jt_jsm_receipts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'receipt failed'");

        try {
            $this->grant($uid, $plan, 'offline', '1200.00', 'REF-ROLLBACK');
            self::fail('the grant must fail');
        } catch (\Throwable $e) {
            self::assertStringContainsString('receipt failed', $e->getMessage());
        } finally {
            self::raw('DROP TRIGGER IF EXISTS jt_jsm_grant_fail');
        }

        self::assertSame(['members' => 0, 'subscriptions' => 0, 'orders' => 0, 'payments' => 0], self::rows($uid));
        self::assertSame(0, (int) self::value("SELECT COUNT(*) FROM jt_jsm_payments WHERE provider_reference = 'REF-ROLLBACK'"));
        self::assertSame(0, (int) self::value("SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = 'payment.recorded_offline' AND new_values LIKE '%REF-ROLLBACK%'"));

        // And the same grant works once the fault is gone, with the same reference.
        self::assertNotNull($this->grant($uid, $plan, 'offline', '1200.00', 'REF-ROLLBACK')['payment_id']);
    }

    public function testAnOrderThatCannotBeFulfilledFailsTheWholeGrant(): void
    {
        // recordOffline() throws when fulfilment is refused, so money is never recorded without a membership.
        $uid     = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), self::fixedPlan(), '', false);
        self::$db->setQuery("UPDATE jt_jsm_orders SET status = 'cancelled' WHERE id = " . $orderId)->execute();

        $this->expectRefusal(StateConflictException::class, 'COM_JSM_ERROR_ORDER_NOT_OPEN', fn () => $this->services->transactions()->run(
            fn () => $this->services->payments()->recordOffline($orderId, self::ADMIN, '', '')
        ));
        self::assertSame(0, self::rowCount('payments', $uid));
    }

    // ------------------------------------------------------------------ the hidden method and refunds

    public function testTheOfflineMethodIsNeverOfferedOrEditable(): void
    {
        $payments  = $this->services->payments();
        $methodId  = (int) self::value("SELECT id FROM jt_jsm_payment_methods WHERE plugin = 'offline'");
        self::assertGreaterThan(0, $methodId, 'seeded by the schema');

        self::assertNotContains('offline', array_map(static fn (object $m): string => (string) $m->plugin, $payments->methods()));

        [$uid, $orderId] = $this->pendingOrder('300.00');
        self::assertNotContains('offline', array_map(static fn (object $m): string => (string) $m->plugin, $payments->availableMethods($this->order($orderId))));

        foreach ([true, false] as $publish) {
            $this->expectRefusal(ValidationException::class, 'COM_JSM_ERROR_PAYMENT_METHOD_RESERVED', fn () => $payments->setMethodState($methodId, $publish, self::ADMIN));
        }

        $this->expectRefusal(ValidationException::class, 'COM_JSM_ERROR_PAYMENT_METHOD_RESERVED', fn () => $payments->saveMethod($methodId, 'Renamed', '', 1, self::ADMIN));
        $this->expectRefusal(ValidationException::class, 'COM_JSM_ERROR_PAYMENT_METHOD_UNAVAILABLE', fn () => $this->startPayment($orderId, $uid, 'offline'));
        self::assertSame(0, (int) self::value('SELECT state FROM jt_jsm_payment_methods WHERE id = ' . $methodId));
        self::assertSame('Recorded by staff (offline)', $payments->method($methodId)->title);
    }

    public function testAnOfflinePaymentCanBeRefundedByRecordingTheRefund(): void
    {
        $uid    = self::user();
        $result = $this->grant($uid, self::fixedPlan(), 'offline', '1200.00', 'CASH-9');
        $id     = (int) $result['payment_id'];
        $pay    = $this->services->payments();

        self::assertTrue($pay->isManual($pay->get($id)));

        self::assertSame(RefundResult::SUCCEEDED, $this->services->refunds()->refund($id, self::ADMIN, '200.00', 'Overcharged by mistake'));
        self::assertSame(['partially_refunded', '200.00'], [$pay->get($id)->status, $pay->get($id)->refunded_amount]);

        self::assertSame(RefundResult::SUCCEEDED, $this->services->refunds()->refund($id, self::ADMIN, '1000.00', 'Left the society', 'CASH-9-REFUND'));
        self::assertSame(['refunded', '1200.00'], [$pay->get($id)->status, $pay->get($id)->refunded_amount]);

        // A staff-recorded payment is not an open payment: nothing to approve or reject afterwards.
        $this->expectRefusal(StateConflictException::class, 'COM_JSM_ERROR_PAYMENT_NOT_AWAITING', fn () => $pay->reject($id, self::ADMIN, 'no'));
    }
}
