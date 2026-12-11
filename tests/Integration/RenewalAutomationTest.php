<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Payment\ChargeResult;
use Jsm\Component\Jsm\Administrator\Payment\ChargeStatus;
use Jsm\Component\Jsm\Administrator\Payment\GatewayRegistry;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Jsm\Component\Jsm\Administrator\Service\NotificationService;
use Jsm\Component\Jsm\Administrator\Service\PaymentService;
use Jsm\Component\Jsm\Administrator\Service\RenewalService;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use Jsm\Component\Jsm\Administrator\Service\TaskRunner;
use Jsm\Tests\Support\FakeMailSender;
use Jsm\Tests\Support\FakeRecurringGateway;

/**
 * Phase 6: scheduled routines against the real schema. Each test starts from a quiet database (earlier
 * subscriptions retired, queue emptied), because the routines work on every due row, not on one test's rows.
 */
final class RenewalAutomationTest extends BillingTestCase
{
    private FakeRecurringGateway $gateway;
    private FakeMailSender $mail;

    protected function setUp(): void
    {
        $this->clock   = new FrozenClock(self::START);
        $this->gateway = new FakeRecurringGateway();
        $this->mail    = new FakeMailSender();
        $this->boot();

        self::$db->setQuery("UPDATE jt_jsm_payment_methods SET state = 1 WHERE plugin = 'gateway'")->execute();
        self::$db->setQuery("UPDATE jt_jsm_subscriptions SET status = 'expired', auto_renew_status = 'off', provider_token_ref = NULL, payment_method_id = NULL, next_billing_at = NULL")->execute();
        self::$db->setQuery("UPDATE jt_jsm_charge_attempts SET status = 'failed' WHERE status IN ('pending', 'processing')")->execute();
        self::$db->setQuery('DELETE FROM jt_jsm_notifications')->execute();
        self::$db->setQuery('DELETE FROM jt_jsm_task_runs')->execute();
    }

    /** @param array<string, mixed> $overrides Settings constructor arguments */
    private function boot(array $overrides = [], bool $gatewayEnabled = true): void
    {
        $settings = new Settings(...($overrides + [
            'defaultCurrency'         => 'THB',
            'graceDays'               => 3,
            'orderExpiryHours'        => 72,
            'orderPrefix'             => 'JSM',
            'renewalLeadDays'         => 7,
            'maxRenewalAttempts'      => 3,
            'reminderDays'            => [7, 1],
            'retryDays'               => [1, 2],
            'notificationMaxAttempts' => 3,
            'siteUrl'                 => 'https://site.test',
            'siteName'                => 'Test Site',
            'siteTimezone'            => 'Asia/Bangkok',
            'siteLanguage'            => 'en-GB',
            'chargeLeadHours'         => 24,
        ]));
        $this->services = new ServiceFactory(self::$db, $this->clock, $settings, new GatewayRegistry($gatewayEnabled ? [$this->gateway] : []), null, $this->mail);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Member who paid by card with auto-renew on: checkout asks the gateway to save the method and JSM keeps
     * only its reference.
     *
     * @return array{int, int} [user id, subscription id]
     */
    private function cardSubscriber(?int $uid = null): array
    {
        $uid ??= self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), self::plan(), '', true);
        $payment = $this->services->payments()->start($orderId, $uid, 'gateway', static fn (string $n): array => ['https://site.test/ok/' . $n, 'https://site.test/cancel/' . $n]);
        self::assertSame(PaymentService::FULFILLED, $this->services->payments()->reconcile((int) $payment['payment']->id, AuditLogService::ACTOR_SYSTEM, null));

        return [$uid, (int) $this->order($orderId)->subscription_id];
    }

    /** @return array{int, int} [user id, subscription id] paid by bank transfer (no saved method) */
    private function manualSubscriber(bool $autoRenew, ?int $uid = null): array
    {
        $uid ??= self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), self::plan(), '', $autoRenew);
        $this->pay($orderId);

        return [$uid, (int) $this->order($orderId)->subscription_id];
    }

    /** @return list<string> events queued for a subscription, oldest first */
    private static function events(int $subId): array
    {
        return self::$db->setQuery(
            "SELECT event FROM jt_jsm_notifications WHERE (related_type = 'subscription' AND related_id = " . $subId . ')'
            . " OR (related_type = 'order' AND related_id IN (SELECT id FROM jt_jsm_orders WHERE subscription_id = " . $subId . '))'
            . " OR (related_type = 'payment' AND related_id IN (SELECT p.id FROM jt_jsm_payments p JOIN jt_jsm_orders o ON o.id = p.order_id WHERE o.subscription_id = " . $subId . '))'
            . ' ORDER BY id'
        )->loadColumn();
    }

    private static function notification(string $event, int $subId): object
    {
        return self::$db->setQuery("SELECT * FROM jt_jsm_notifications WHERE event = '" . $event . "' AND related_type = 'subscription' AND related_id = " . $subId)->loadObject()
            ?: throw new \RuntimeException('no ' . $event . ' for subscription ' . $subId);
    }

    /** @return list<object> */
    private static function attempts(int $subId): array
    {
        return self::$db->setQuery('SELECT * FROM jt_jsm_charge_attempts WHERE subscription_id = ' . $subId . ' ORDER BY id')->loadObjectList();
    }

    private function openRenewal(int $subId): ?object
    {
        return self::$db->setQuery("SELECT * FROM jt_jsm_orders WHERE subscription_id = " . $subId . " AND order_type = 'renewal' ORDER BY id DESC")->loadObject() ?: null;
    }

    // ------------------------------------------------------------------ saved methods and mode

    public function testCheckoutSavesTheMethodReferenceOnlyWhenAutoRenewIsOn(): void
    {
        [$uid, $subId] = $this->cardSubscriber();
        $sub           = $this->sub($subId);

        self::assertTrue($this->gateway->created[0]->saveForRenewal, 'auto-renew asks the provider to save the method');
        self::assertMatchesRegularExpression('/^cus_test0001\|pm_test\d+xx$/', (string) $sub->provider_token_ref);
        self::assertSame(RenewalService::MODE_AUTOMATIC, $this->services->renewals()->renewalMode($sub));

        // Without auto-renew nothing is saved.
        $other   = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($other), self::plan(), '', false);
        $payment = $this->services->payments()->start($orderId, $other, 'gateway', static fn (string $n): array => ['https://site.test/a', 'https://site.test/b']);
        $this->services->payments()->reconcile((int) $payment['payment']->id, AuditLogService::ACTOR_SYSTEM, null);
        self::assertFalse($this->gateway->created[1]->saveForRenewal);
        self::assertNull($this->sub((int) $this->order($orderId)->subscription_id)->provider_token_ref);

        // Turning auto-renew off forgets the reference: no future charge is possible.
        $this->services->subscriptions()->setAutoRenew($subId, $uid, false);
        $sub = $this->sub($subId);
        self::assertSame([null, null], [$sub->provider_token_ref, $sub->payment_method_id]);
        self::assertSame(RenewalService::MODE_MANUAL, $this->services->renewals()->renewalMode($sub));

        // A gateway that stops supporting recurring charges switches subscriptions to manual renewal.
        [, $second]               = $this->cardSubscriber();
        $this->gateway->recurring = false;
        self::assertSame(RenewalService::MODE_MANUAL, $this->services->renewals()->renewalMode($this->sub($second)));
    }

    // ------------------------------------------------------------------ automatic charging

    public function testAutomaticRenewalChargesOnceAheadOfTheEndDate(): void
    {
        [, $subId] = $this->cardSubscriber();
        self::assertSame('2027-01-10 08:00:00', $this->sub($subId)->end_date);

        $this->clock->advance('+29 days'); // 2 days before the end: outside the 24 h charge lead
        self::assertSame(0, $this->services->renewals()->chargeDue()['charged']);
        self::assertCount(0, $this->gateway->charges);

        $this->clock->advance('+1 day');
        $counts = $this->services->renewals()->chargeDue();
        self::assertSame(1, $counts['charged']);

        $sub = $this->sub($subId);
        self::assertSame(['active', '2027-02-10 08:00:00', '2027-02-10 08:00:00', 'active'], [$sub->status, $sub->end_date, $sub->next_billing_at, $sub->auto_renew_status], 'the new period continues from the old end date');
        self::assertNotNull($sub->provider_token_ref, 'the saved method stays for the next cycle');

        [$attempt] = self::attempts($subId);
        self::assertSame(['succeeded', 1], [$attempt->status, (int) $attempt->attempt_no]);
        self::assertSame('jsm-renew-' . $subId . '-20270110080000-1', $attempt->idempotency_key);
        self::assertSame($attempt->idempotency_key, $this->gateway->charges[0]->idempotencyKey);
        self::assertSame('paid', $this->order((int) $attempt->order_id)->status);
        self::assertSame('300.00', $this->gateway->charges[0]->amount->toDecimal());
        self::assertSame(
            (string) self::$db->setQuery("SELECT title FROM jt_jsm_payment_methods WHERE plugin = '" . $attempt->provider . "'")->loadResult(),
            $this->services->renewals()->attempts($subId)[0]->method_title,
            'the subscription page names the attempt method by its title'
        );

        // Running again (or in parallel) charges nothing more.
        self::assertSame(0, array_sum($this->services->renewals()->chargeDue()));
        self::assertCount(1, $this->gateway->charges);

        $events = self::events($subId);
        self::assertContains('subscription_renewed', $events);
        self::assertContains('payment_confirmed', $events);
        self::assertNotContains('renewal_order', $events, 'automatic renewals are not asked to pay an order');
    }

    public function testDeclinesAreRetriedOnScheduleThenAutomaticRenewalStops(): void
    {
        [, $subId]             = $this->cardSubscriber();
        $this->gateway->answers = [FakeRecurringGateway::declined('insufficient_funds', true)];

        $this->clock->advance('+30 days'); // 2027-01-09 08:00
        self::assertSame(1, $this->services->renewals()->chargeDue()['retry_scheduled']);
        $sub = $this->sub($subId);
        self::assertSame(['1', '2027-01-10 08:00:00', 'active'], [(string) $sub->renewal_attempts, $sub->next_billing_at, $sub->auto_renew_status]);
        self::assertSame('failed', self::attempts($subId)[0]->status);
        self::assertSame('failed', $this->services->payments()->get((int) self::attempts($subId)[0]->payment_id)->status);

        $failed = self::notification('payment_failed', $subId);
        $tags   = json_decode((string) $failed->data, true);
        self::assertSame('2027-01-10 15:00 (UTC+07:00)', $tags['retry_date'], 'dates are shown in the recipient time zone');
        self::assertSame('300.00 THB', $tags['amount']);

        self::assertSame(0, array_sum($this->services->renewals()->chargeDue()), 'not due again before the retry date');

        $this->clock->advance('+1 day');
        self::assertSame(1, $this->services->renewals()->chargeDue()["retry_scheduled"]);
        self::assertSame('2027-01-12 08:00:00', $this->sub($subId)->next_billing_at, 'second retry waits 2 days');

        $this->clock->advance('+2 days');
        self::assertSame(1, $this->services->renewals()->chargeDue()['stopped']);

        $sub = $this->sub($subId);
        self::assertSame(['failed', null, null], [$sub->auto_renew_status, $sub->provider_token_ref, $sub->next_billing_at]);
        self::assertSame([1, 2, 3], array_map(static fn (object $a): int => (int) $a->attempt_no, self::attempts($subId)));
        self::assertCount(3, array_unique(array_map(static fn ($c): string => $c->idempotencyKey, $this->gateway->charges)));
        self::assertContains('auto_renew_stopped', self::events($subId));

        // The renewal order stays open for a manual payment until the grace period ends.
        $order = $this->openRenewal($subId);
        self::assertSame(['pending', '2027-01-13 08:00:00'], [$order->status, $order->expires_at]);

        self::assertSame(0, array_sum($this->services->renewals()->chargeDue()));
        self::assertCount(3, $this->gateway->charges, 'never charged after stopping');
    }

    public function testPermanentDeclineOrAuthenticationStopsAtOnce(): void
    {
        [, $expired] = $this->cardSubscriber();
        $this->clock->advance('+30 days');
        $this->gateway->answers = [FakeRecurringGateway::declined('expired_card', false)];
        self::assertSame(1, $this->services->renewals()->chargeDue()['stopped']);
        self::assertSame('failed', $this->sub($expired)->auto_renew_status);

        $this->clock->advance('-30 days');
        [, $sca] = $this->cardSubscriber();
        $this->clock->advance('+30 days');
        $this->gateway->answers = [new ChargeResult(ChargeStatus::RequiresAction, 'pi_sca1', null, null, false, 'authentication_required', 'Authentication required')];
        self::assertSame(1, $this->services->renewals()->chargeDue()['stopped']);
        self::assertSame('requires_action', self::attempts($sca)[0]->status);
        self::assertSame('failed', $this->sub($sca)->auto_renew_status);
    }

    public function testUnansweredChargeIsRepeatedWithTheSameIdempotencyKey(): void
    {
        [, $subId]             = $this->cardSubscriber();
        $this->gateway->answers = [FakeRecurringGateway::unreachable(), FakeRecurringGateway::succeeded()];

        $this->clock->advance('+30 days');
        self::assertSame(1, $this->services->renewals()->chargeDue()['deferred']);
        $attempt = self::attempts($subId)[0];
        self::assertSame('pending', $attempt->status);
        self::assertNull($this->services->payments()->get((int) $attempt->payment_id)->provider_reference);

        // A member trying to pay meanwhile is told a payment is in progress, not charged twice.
        self::assertSame(PaymentService::NONE, $this->services->payments()->reconcile((int) $attempt->payment_id, AuditLogService::ACTOR_SYSTEM, null));

        $this->clock->advance('+1 hour');
        self::assertSame(1, $this->services->renewals()->chargeDue()['charged']);
        self::assertSame($this->gateway->charges[0]->idempotencyKey, $this->gateway->charges[1]->idempotencyKey);
        self::assertCount(1, self::attempts($subId));
        self::assertSame('2027-02-10 08:00:00', $this->sub($subId)->end_date);
    }

    public function testProviderEventSettlesAnUnansweredCharge(): void
    {
        [, $subId]             = $this->cardSubscriber();
        $this->gateway->answers = [FakeRecurringGateway::unreachable()];

        $this->clock->advance('+30 days');
        self::assertSame(1, $this->services->renewals()->chargeDue()['deferred']);
        $payment = $this->services->payments()->get((int) self::attempts($subId)[0]->payment_id);

        // The charge went through at the provider; its event names the payment number from the intent metadata.
        $this->gateway->intentOutcome = VerificationOutcome::Paid;
        $other = $this->services->webhooks()->receive('gateway', FakeRecurringGateway::intentEvent('evt_x1', 'pi_foreign_1', 'JSM-P000000-NOPE', $this->clock->now()));
        self::assertSame(200, $other['status']);
        self::assertNull($this->services->payments()->findByProviderReference('gateway', 'pi_foreign_1'), 'an unknown payment number links nothing');

        $this->services->webhooks()->receive('gateway', FakeRecurringGateway::intentEvent('evt_l1', 'pi_late_1', (string) $payment->payment_number, $this->clock->now()));
        $payment = $this->services->payments()->get((int) $payment->id);
        self::assertSame(['succeeded', 'pi_late_1'], [$payment->status, $payment->provider_reference]);
        self::assertSame('2027-02-10 08:00:00', $this->sub($subId)->end_date);

        $this->clock->advance('+1 hour');
        self::assertSame(1, $this->services->renewals()->chargeDue()['charged'], 'the attempt is closed as charged');
        self::assertSame('succeeded', self::attempts($subId)[0]->status);
        self::assertCount(1, $this->gateway->charges, 'not called again');
    }

    public function testChargeConfirmedAfterJsmGaveUpIsKeptForRefund(): void
    {
        [, $subId]             = $this->cardSubscriber();
        $this->gateway->answers = [FakeRecurringGateway::unreachable()];

        $this->clock->advance('+30 days');
        $this->services->renewals()->chargeDue();
        $this->clock->advance('+21 hours');
        $this->services->renewals()->chargeDue();
        $payment = $this->services->payments()->get((int) self::attempts($subId)[0]->payment_id);
        self::assertSame('failed', $payment->status);

        $this->gateway->intentOutcome = VerificationOutcome::Paid;
        $this->services->webhooks()->receive('gateway', FakeRecurringGateway::intentEvent('evt_l2', 'pi_late_2', (string) $payment->payment_number, $this->clock->now()));
        self::assertSame('failed', $this->services->payments()->get((int) $payment->id)->status, 'a closed payment is not reopened');
        self::assertSame(['payment.reference_linked', 'payment.late_success'], array_values(array_filter(
            self::$db->setQuery("SELECT action FROM jt_jsm_audit_logs WHERE entity_type = 'payment' AND entity_id = " . (int) $payment->id . ' ORDER BY id')->loadColumn(),
            static fn (string $a): bool => \in_array($a, ['payment.reference_linked', 'payment.late_success'], true)
        )));
        self::assertSame('unapplied', self::value("SELECT status FROM jt_jsm_transactions WHERE payment_id = " . (int) $payment->id . " AND provider_reference = 'pi_late_2'"));
    }

    public function testProviderSilenceForTwentyHoursCountsAsARetryableFailure(): void
    {
        [, $subId]             = $this->cardSubscriber();
        $this->gateway->answers = [FakeRecurringGateway::unreachable()];

        $this->clock->advance('+30 days');
        $this->services->renewals()->chargeDue();
        $this->clock->advance('+21 hours');
        self::assertSame(1, $this->services->renewals()->chargeDue()['retry_scheduled']);
        self::assertSame(['failed', 'provider_unreachable'], [self::attempts($subId)[0]->status, self::attempts($subId)[0]->error_code]);
        self::assertSame('1', (string) $this->sub($subId)->renewal_attempts);
    }

    public function testGatewayDisabledDuringAChargeIsNeitherCancelledNorDeferredForever(): void
    {
        [, $subId]             = $this->cardSubscriber();
        $this->gateway->answers = [FakeRecurringGateway::unreachable()];

        $this->clock->advance('+30 days');
        self::assertSame(1, $this->services->renewals()->chargeDue()['deferred']);
        $paymentId = (int) self::attempts($subId)[0]->payment_id;

        $this->boot([], false); // the administrator disables the gateway plugin
        self::assertFalse($this->services->payments()->isManual($this->services->payments()->get($paymentId)), 'an off-session charge that may have gone through is never treated as a manual payment');
        self::assertSame(PaymentService::NONE, $this->services->payments()->reconcile($paymentId, AuditLogService::ACTOR_SYSTEM, null));

        $this->clock->advance('+10 hours');
        self::assertSame(1, $this->services->renewals()->chargeDue()['deferred'], 'waits for the gateway with the same key');
        self::assertSame('pending', $this->services->payments()->get($paymentId)->status);

        $this->clock->advance('+11 hours');
        self::assertSame(1, $this->services->renewals()->chargeDue()['retry_scheduled']);
        self::assertSame(['failed', 'provider_unavailable'], [self::attempts($subId)[0]->status, self::attempts($subId)[0]->error_code]);
        self::assertSame('failed', $this->services->payments()->get($paymentId)->status, 'the member can now pay the renewal order another way');
        self::assertSame(RenewalService::MODE_MANUAL, $this->services->renewals()->renewalMode($this->sub($subId)));
        self::assertSame(0, array_sum($this->services->renewals()->chargeDue()));
        self::assertCount(1, $this->gateway->charges);
    }

    public function testProcessingChargeIsSettledByALaterRun(): void
    {
        [, $subId]             = $this->cardSubscriber();
        $this->gateway->answers = [new ChargeResult(ChargeStatus::Processing, 'pi_proc_1')];

        $this->clock->advance('+30 days');
        self::assertSame(1, $this->services->renewals()->chargeDue()['processing']);
        $payment = $this->services->payments()->get((int) self::attempts($subId)[0]->payment_id);
        self::assertSame(['pending', 'pi_proc_1'], [$payment->status, $payment->provider_reference]);

        self::assertSame(1, $this->services->renewals()->chargeDue()['processing'], 'still processing at the provider');
        self::assertCount(1, $this->gateway->charges, 'a processing charge is checked, never repeated');

        $this->gateway->intentOutcome = VerificationOutcome::Paid;
        self::assertSame(1, $this->services->renewals()->chargeDue()['charged']);
        self::assertSame('succeeded', self::attempts($subId)[0]->status);
        self::assertSame('2027-02-10 08:00:00', $this->sub($subId)->end_date);
    }

    // ------------------------------------------------------------------ manual renewal

    public function testManualRenewalGetsAnOrderAndRemindersButIsNeverCharged(): void
    {
        [, $subId] = $this->manualSubscriber(true);
        self::assertSame(RenewalService::MODE_MANUAL, $this->services->renewals()->renewalMode($this->sub($subId)));

        $this->clock->advance('+24 days'); // 7 days before the end: inside the renewal lead
        $counts = $this->services->renewals()->issueOrders();
        self::assertSame(['issued' => 1, 'announced' => 1, 'skipped' => 0], $counts);
        self::assertSame(['issued' => 0, 'announced' => 0, 'skipped' => 0], $this->services->renewals()->issueOrders(), 'one open renewal order per subscription');

        $order = $this->openRenewal($subId);
        self::assertSame('2027-01-13 08:00:00', $order->expires_at, 'payable until the grace period ends, not 72 hours');
        self::assertContains('renewal_order', self::events($subId));

        $this->clock->advance('+6 days');
        $charge = $this->services->renewals()->chargeDue();
        self::assertSame(0, $charge['charged'] + $charge['skipped'], 'no saved method: not even considered');
        self::assertCount(0, $this->gateway->charges);

        $this->clock->advance('+2 days');
        self::assertSame(0, $this->services->renewals()->issueOrders()['issued'], 'the open order is not replaced after 72 hours');
    }

    public function testRemindersOncePerThresholdAndModeSpecificTemplates(): void
    {
        [, $manual]   = $this->manualSubscriber(false);
        [, $auto]     = $this->cardSubscriber();
        [$uid, $stop] = $this->manualSubscriber(false);
        $this->services->subscriptions()->cancelAtPeriodEnd($stop, $uid);

        $this->clock->advance('+26 days'); // 5 days left: the 7-day reminder
        self::assertSame(2, $this->services->renewals()->sendReminders()['queued']);
        self::assertSame(0, $this->services->renewals()->sendReminders()['queued'], 'once per threshold');

        self::assertSame(['renewal_reminder_manual'], array_values(array_filter(self::events($manual), static fn (string $e): bool => str_starts_with($e, 'renewal_reminder'))));
        $autoTags = json_decode((string) self::notification('renewal_reminder_auto', $auto)->data, true);
        self::assertSame(['5', '300.00 THB', '2027-01-10 15:00 (UTC+07:00)'], [$autoTags['days'], $autoTags['amount'], $autoTags['end_date']]);
        self::assertSame([], array_filter(self::events($stop), static fn (string $e): bool => str_starts_with($e, 'renewal_reminder')), 'no reminder after cancelling');

        $this->clock->advance('+4 days 12 hours'); // 12 hours left: the 1-day reminder
        self::assertSame(2, $this->services->renewals()->sendReminders()['queued']);
        self::assertSame(0, $this->services->renewals()->sendReminders()['queued']);
        self::assertSame(2, (int) self::value("SELECT COUNT(*) FROM jt_jsm_notifications WHERE event = 'renewal_reminder_manual' AND related_id = " . $manual));
    }

    // ------------------------------------------------------------------ lifecycle routines

    public function testExpiryAndGraceRoutinesAreSeparateIdempotentAndNotify(): void
    {
        [, $subId] = $this->manualSubscriber(false);
        $run       = fn (string $routine): array => $this->services->automation()->run($routine)['summary'];

        $this->clock->advance('+31 days');
        self::assertSame(['expired' => 0], $run('jsm.subscriptions.grace'), 'the grace routine does not touch active subscriptions');
        self::assertSame(['grace' => 1, 'expired' => 0, 'cancelled' => 0], $run('jsm.subscriptions.expire'));
        self::assertSame(['grace' => 0, 'expired' => 0, 'cancelled' => 0], $run('jsm.subscriptions.expire'));
        self::assertSame('grace', $this->sub($subId)->status);

        $this->clock->advance('+3 days');
        self::assertSame(['grace' => 0, 'expired' => 0, 'cancelled' => 0], $run('jsm.subscriptions.expire'), 'the expiry routine leaves grace to its own routine');
        self::assertSame(['expired' => 1], $run('jsm.subscriptions.grace'));
        self::assertSame(['expired' => 0], $run('jsm.subscriptions.grace'));

        $events = self::events($subId);
        self::assertSame(1, \count(array_keys($events, 'grace_started', true)));
        self::assertSame(1, \count(array_keys($events, 'subscription_expired', true)));
        self::assertSame(6, (int) self::value("SELECT COUNT(*) FROM jt_jsm_task_runs WHERE routine LIKE 'jsm.subscriptions.%' AND status = 'ok'"), 'every run is recorded');
    }

    // ------------------------------------------------------------------ notification delivery

    public function testDeliveryBacksOffThenAbandonsAndCanBeRequeued(): void
    {
        [, $subId]            = $this->manualSubscriber(false);
        $id                   = (int) self::notification('subscription_activated', $subId)->id;
        $this->mail->failWith = 'SMTP connect() failed';
        self::$db->setQuery('DELETE FROM jt_jsm_notifications WHERE id <> ' . $id)->execute(); // follow one message

        self::assertSame(1, $this->services->notifications()->send()['failed']);
        $row = $this->services->notifications()->get($id);
        self::assertSame(['failed', 1, '2026-12-10 08:05:00', 'SMTP connect() failed'], [$row->status, (int) $row->attempts, $row->next_attempt_at, $row->last_error]);

        self::assertSame(0, array_sum($this->services->notifications()->retryFailed()), 'not before the back-off');
        self::assertSame(0, array_sum($this->services->notifications()->send()), 'send() only takes queued rows');

        $this->clock->advance('+5 minutes');
        self::assertSame(1, $this->services->notifications()->retryFailed()['failed']);
        self::assertSame('2026-12-10 08:15:00', $this->services->notifications()->get($id)->next_attempt_at, 'the delay doubles');

        $this->clock->advance('+10 minutes');
        self::assertSame(1, $this->services->notifications()->retryFailed()['abandoned']);
        self::assertSame(0, array_sum($this->services->notifications()->retryFailed()));

        $this->services->notifications()->requeue($id);
        $this->mail->failWith = null;
        self::assertSame(1, $this->services->notifications()->send()['sent']);
        $row = $this->services->notifications()->get($id);
        self::assertSame(['sent', '2026-12-10 08:15:00'], [$row->status, $row->sent_at]);

        $message = end($this->mail->sent);
        self::assertSame('com_jsm.subscription_activated', $message->templateId);
        self::assertSame('https://site.test/index.php?option=com_jsm&view=member', $message->tags['link']);
        self::assertSame('Test Site', $message->tags['sitename']);
        self::assertArrayNotHasKey('provider_token_ref', $message->tags);

        $this->expectException(\Jsm\Component\Jsm\Administrator\Domain\StateConflictException::class);
        $this->services->notifications()->requeue($id);
    }

    public function testRecipientLanguageTimeZoneBlockedUsersAndDeduplication(): void
    {
        $thai = self::insert('#__users', ['name' => 'สมชาย ใจดี', 'username' => 'somchai_' . bin2hex(random_bytes(3)), 'email' => 'somchai@example.test', 'params' => '{"language":"th-TH","timezone":"America/New_York"}']);
        [, $subId] = $this->manualSubscriber(false, $thai);

        $row  = self::notification('subscription_activated', $subId);
        $tags = json_decode((string) $row->data, true);
        self::assertSame(['th-TH', 'somchai@example.test', 'สมชาย ใจดี'], [$row->language, $row->recipient, $tags['name']]);
        self::assertSame('2027-01-10 03:00 (UTC-05:00)', $tags['end_date']);

        // The same event never queues twice, even when a routine or webhook runs again.
        self::assertFalse($this->services->notifications()->subscriptionEvent(\Jsm\Component\Jsm\Administrator\Domain\NotificationEvent::SubscriptionActivated, $subId, (string) $row->dedupe_key));

        $blocked = self::insert('#__users', ['name' => 'Blocked', 'username' => 'blocked_' . bin2hex(random_bytes(3)), 'email' => 'blocked@example.test', 'block' => 1]);
        [, $blockedSub] = $this->manualSubscriber(false, $blocked);
        $skipped = self::notification('subscription_activated', $blockedSub);
        self::assertSame([NotificationService::SKIPPED, ''], [$skipped->status, $skipped->recipient]);
        self::assertSame(0, array_sum($this->services->notifications()->retryFailed()));

        // Administrators hear about new subscriptions when no address is configured: unblocked users receiving system e-mails.
        $admin = self::insert('#__users', ['name' => 'Admin', 'username' => 'admin_' . bin2hex(random_bytes(3)), 'email' => 'admin@example.test', 'sendEmail' => 1]);
        self::insert('#__users', ['name' => 'Old admin', 'username' => 'old_' . bin2hex(random_bytes(3)), 'email' => 'old-admin@example.test', 'sendEmail' => 1, 'block' => 1]);
        $this->manualSubscriber(false);
        self::assertSame(['admin@example.test'], self::$db->setQuery("SELECT recipient FROM jt_jsm_notifications WHERE event = 'new_subscription' AND status = 'queued'")->loadColumn());
        self::$db->setQuery('UPDATE jt_users SET sendEmail = 0 WHERE id = ' . $admin)->execute();
    }

    public function testDisabledNotificationsQueueNothing(): void
    {
        $this->boot(['notificationsEnabled' => false]);
        [, $subId] = $this->manualSubscriber(false);
        self::assertSame([], self::events($subId));
    }

    // ------------------------------------------------------------------ task runner

    public function testRoutinesAreLockedRecordedAndFailuresAreKept(): void
    {
        $other = new \mysqli((string) getenv('JSM_TEST_DB_HOST'), (string) getenv('JSM_TEST_DB_USER'), (string) getenv('JSM_TEST_DB_PASS'));
        $other->query("SELECT GET_LOCK('jsm.jsm.notifications.send', 0)");

        try {
            $skipped = $this->services->automation()->run('jsm.notifications.send', null, 'cli');
            self::assertSame(TaskRunner::SKIPPED, $skipped['status']);
        } finally {
            $other->query("SELECT RELEASE_LOCK('jsm.jsm.notifications.send')");
            $other->close();
        }

        $ok = $this->services->automation()->run('jsm.notifications.send', 10, 'admin');
        self::assertSame(TaskRunner::OK, $ok['status']);
        $row = self::$db->setQuery('SELECT * FROM jt_jsm_task_runs WHERE id = ' . $ok['run_id'])->loadObject();
        self::assertSame(['ok', 'admin'], [$row->status, $row->trigger_source]);
        self::assertNotNull($row->finished);

        $failed = $this->services->taskRunner()->run('jsm.test', 'admin', static fn (): array => throw new \RuntimeException('boom'));
        self::assertSame([TaskRunner::FAILED, 'RuntimeException: boom'], [$failed['status'], $failed['error']]);
        self::assertSame('task.failed', self::value("SELECT action FROM jt_jsm_audit_logs WHERE entity_type = 'task_run' AND entity_id = " . $failed['run_id']));

        // The lock was released after the failure.
        self::assertSame(TaskRunner::OK, $this->services->taskRunner()->run('jsm.test', 'admin', static fn (): array => [])['status']);
        self::assertArrayHasKey('jsm.test', $this->services->taskRunner()->lastRuns());

        $this->expectException(ValidationException::class);
        $this->services->automation()->run('jsm.unknown');
    }

    public function testEveryRoutineRunsOnAQuietSite(): void
    {
        foreach (array_keys(\Jsm\Component\Jsm\Administrator\Service\AutomationService::ROUTINES) as $routine) {
            $result = $this->services->automation()->run($routine);
            self::assertSame(TaskRunner::OK, $result['status'], $routine . ': ' . ($result['error'] ?? ''));
        }
    }
}
