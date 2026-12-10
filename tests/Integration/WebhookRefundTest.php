<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;
use Jsm\Tests\Support\FakeHostedGateway;

final class WebhookRefundTest extends PaymentTestCase
{
    // ------------------------------------------------------------------ webhooks

    public function testUnknownProvidersAndManualMethodsHaveNoWebhook(): void
    {
        $request = new WebhookRequest('{}', [], $this->clock->now());

        foreach (['nope', 'bank', 'promptpay', '../gateway', ''] as $provider) {
            self::assertSame(404, $this->services->webhooks()->receive($provider, $request)['status'], $provider);
        }
    }

    public function testBadSignatureIsLoggedAndChangesNothing(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $id              = (int) $this->startPayment($orderId, $uid, 'gateway')['payment']->id;
        $reference       = (string) $this->services->payments()->get($id)->provider_reference;
        $this->hosted->outcome = VerificationOutcome::Paid;

        $forged = new WebhookRequest(json_encode(['id' => 'evt_forged', 'kind' => 'payment', 'ref' => $reference], JSON_THROW_ON_ERROR), ['X-Test-Signature' => str_repeat('0', 64)], $this->clock->now());

        self::assertSame(['status' => 400, 'message' => 'rejected'], $this->services->webhooks()->receive('gateway', $forged));
        self::assertSame('pending', $this->services->payments()->get($id)->status, 'a forged event must not even trigger verification');

        $row = self::$db->setQuery("SELECT * FROM jt_jsm_webhook_events WHERE status = 'rejected' ORDER BY id DESC")->loadObject();
        self::assertSame(['0', null], [(string) $row->signature_valid, $row->payload], 'unauthenticated payloads are not stored');
        self::assertStringNotContainsString('signature', strtolower((string) $row->headers));
        self::assertSame(413, $this->services->webhooks()->receive('gateway', new WebhookRequest(str_repeat('x', 262145), [], $this->clock->now()))['status']);
    }

    public function testEventIsProcessedOnceAndVerifiedWithTheProvider(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $id              = (int) $this->startPayment($orderId, $uid, 'gateway')['payment']->id;
        $event           = ['id' => 'evt_' . $id, 'kind' => 'payment', 'ref' => (string) $this->services->payments()->get($id)->provider_reference];

        // The event says "completed", but the provider still reports pending: nothing happens.
        self::assertSame(['status' => 200, 'message' => 'processed'], $this->services->webhooks()->receive('gateway', FakeHostedGateway::signed($event, $this->clock->now())));
        self::assertSame('pending', $this->services->payments()->get($id)->status);

        $event['id']           = 'evt_' . $id . '_b';
        $this->hosted->outcome = VerificationOutcome::Paid;

        for ($i = 0; $i < 3; $i++) {
            $result = $this->services->webhooks()->receive('gateway', FakeHostedGateway::signed($event, $this->clock->now()));
            self::assertSame(200, $result['status']);
            self::assertSame($i === 0 ? 'processed' : 'duplicate', $result['message']);
        }

        self::assertSame(['succeeded', 'paid'], [$this->services->payments()->get($id)->status, $this->order($orderId)->status]);
        self::assertSame(['create', 'activate'], self::actions((int) $this->order($orderId)->subscription_id), 'activated exactly once');
        self::assertCount(1, $this->services->payments()->transactions($id));

        $logged = self::$db->setQuery("SELECT * FROM jt_jsm_webhook_events WHERE event_id = " . self::$db->quote($event['id']))->loadObject();
        self::assertSame(['processed', '3', (string) $id], [$logged->status, (string) $logged->attempts, (string) $logged->payment_id]);
        self::assertCount(2, $this->services->payments()->webhookEvents($id));
    }

    public function testEventForUnknownPaymentIsIgnoredAndOutageAsksForRetry(): void
    {
        $result = $this->services->webhooks()->receive('gateway', FakeHostedGateway::signed(['id' => 'evt_orphan', 'kind' => 'payment', 'ref' => 'cs_test_nobody'], $this->clock->now()));
        self::assertSame(['status' => 200, 'message' => 'ignored'], $result);

        [$uid, $orderId] = $this->pendingOrder();
        $id              = (int) $this->startPayment($orderId, $uid, 'gateway')['payment']->id;
        $event           = ['id' => 'evt_retry_' . $id, 'kind' => 'payment', 'ref' => (string) $this->services->payments()->get($id)->provider_reference];

        $this->hosted->unreachable = true;
        self::assertSame(500, $this->services->webhooks()->receive('gateway', FakeHostedGateway::signed($event, $this->clock->now()))['status']);

        $this->hosted->unreachable = false;
        $this->hosted->outcome     = VerificationOutcome::Paid;
        self::assertSame(['status' => 200, 'message' => 'processed'], $this->services->webhooks()->receive('gateway', FakeHostedGateway::signed($event, $this->clock->now())), 'a failed event is processed on redelivery');
        self::assertSame('succeeded', $this->services->payments()->get($id)->status);
    }

    // ------------------------------------------------------------------ refunds

    public function testManualRefundIsRecordedWithLimits(): void
    {
        [$uid, $orderId] = $this->pendingOrder('300.00');
        $payments        = $this->services->payments();
        $refunds         = $this->services->refunds();
        $id              = (int) $this->startPayment($orderId, $uid, 'bank')['payment']->id;

        try {
            $refunds->refund($id, 900, '100', 'too early');
            self::fail('unpaid payments are not refundable');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_REFUND_NOT_REFUNDABLE', $e->getMessage());
        }

        $payments->submitSlip($id, $uid, self::png('m'), 's.png', true);
        $payments->approve($id, 900, 'ok', '300.00');

        foreach ([['100', '', 'reason', 'COM_JSM_ERROR_REFUND_REASON'], ['0', 'x', 'amount', 'COM_JSM_ERROR_PAYMENT_AMOUNT_INVALID'], ['-5', 'x', 'amount', 'COM_JSM_ERROR_PAYMENT_AMOUNT_INVALID'], ['300.01', 'x', 'amount', 'COM_JSM_ERROR_REFUND_TOO_MUCH']] as [$amount, $reason, $field, $error]) {
            try {
                $refunds->refund($id, 900, $amount, $reason);
                self::fail($amount . ' / ' . $reason . ' must be refused');
            } catch (ValidationException $e) {
                self::assertSame($error, $e->errors[$field]);
            }
        }

        self::assertSame(RefundResult::SUCCEEDED, $refunds->refund($id, 900, '100.00', 'Partial goodwill refund', 'KBANK-778899'));
        self::assertSame(['partially_refunded', '100.00'], [$payments->get($id)->status, $payments->get($id)->refunded_amount]);

        self::assertSame(RefundResult::SUCCEEDED, $refunds->refund($id, 900, '200', 'Rest'));
        self::assertSame(['refunded', '300.00'], [$payments->get($id)->status, $payments->get($id)->refunded_amount]);

        $rows = self::$db->setQuery("SELECT type, status, amount, provider_reference, note, created_by FROM jt_jsm_transactions WHERE type = 'refund' AND payment_id = " . $id . ' ORDER BY id')->loadObjectList();
        self::assertSame(['refund', 'succeeded', '100.00', 'KBANK-778899', 'Partial goodwill refund', '900'], array_values(array_map('strval', (array) $rows[0])));
        self::assertContains('payment.refund_recorded', self::audits($id));
        self::assertSame('active', $this->sub((int) $this->order($orderId)->subscription_id)->status, 'a refund does not end the subscription by itself');
    }

    public function testProviderRefundIsPendingUntilConfirmed(): void
    {
        [$uid, $orderId] = $this->pendingOrder('300.00');
        $payments        = $this->services->payments();
        $refunds         = $this->services->refunds();
        $id              = (int) $this->startPayment($orderId, $uid, 'gateway')['payment']->id;
        $this->hosted->outcome = VerificationOutcome::Paid;
        $payments->reconcile($id, 'provider', null);

        self::assertSame(RefundResult::PENDING, $refunds->refund($id, 900, '120.00', 'Customer request'));

        $request = $this->hosted->refundRequests[0];
        self::assertSame(['pi_' . $id, '120.00'], [$request->chargeReference, $request->amount->toDecimal()]);
        self::assertSame(32, \strlen($request->idempotencyKey));
        self::assertSame('succeeded', $payments->get($id)->status, 'nothing refunded until the provider confirms');
        self::assertTrue(Money::of('180.00', 'THB')->equals($refunds->remaining($payments->get($id))), 'pending refunds reserve their amount');

        try {
            $refunds->refund($id, 900, '180.01', 'Too much');
            self::fail('over-refund including the pending one');
        } catch (ValidationException $e) {
            self::assertSame('COM_JSM_ERROR_REFUND_TOO_MUCH', $e->errors['amount']);
        }

        $txn       = $refunds->findRefund('gateway', 're_' . $request->transactionId);
        $wrong     = ['id' => 'evt_rf_bad_' . $id, 'kind' => 'refund', 'ref' => 're_' . $request->transactionId, 'status' => RefundResult::SUCCEEDED, 'amount' => '300.00'];
        $confirmed = ['id' => 'evt_rf_' . $id, 'kind' => 'refund', 'ref' => 're_' . $request->transactionId, 'status' => RefundResult::SUCCEEDED, 'amount' => '120.00'];

        self::assertNotNull($txn);
        $this->services->webhooks()->receive('gateway', FakeHostedGateway::signed($wrong, $this->clock->now()));
        self::assertSame('pending', (string) self::value("SELECT status FROM jt_jsm_transactions WHERE provider_reference = 're_" . $request->transactionId . "'"), 'amount mismatch is audited, not applied');
        self::assertContains('payment.refund_mismatch', self::audits($id));

        $this->services->webhooks()->receive('gateway', FakeHostedGateway::signed($confirmed, $this->clock->now()));
        $this->services->webhooks()->receive('gateway', FakeHostedGateway::signed(['id' => 'evt_rf_again_' . $id] + $confirmed, $this->clock->now()));

        self::assertSame(['partially_refunded', '120.00'], [$payments->get($id)->status, $payments->get($id)->refunded_amount], 'applied once');
        self::assertSame('succeeded', (string) self::value("SELECT status FROM jt_jsm_transactions WHERE provider_reference = 're_" . $request->transactionId . "'"));
    }

    public function testFailedProviderRefundReleasesTheAmount(): void
    {
        [$uid, $orderId] = $this->pendingOrder('300.00');
        $payments        = $this->services->payments();
        $id              = (int) $this->startPayment($orderId, $uid, 'gateway')['payment']->id;
        $this->hosted->outcome = VerificationOutcome::Paid;
        $payments->reconcile($id, 'provider', null);

        $this->hosted->refundAnswer = new RefundResult(RefundResult::FAILED, 're_failed', Money::of('300.00', 'THB'), [], 'insufficient_funds');
        self::assertSame(RefundResult::FAILED, $this->services->refunds()->refund($id, 900, '300.00', 'Full refund'));
        self::assertSame('succeeded', $payments->get($id)->status);
        self::assertTrue(Money::of('300.00', 'THB')->equals($this->services->refunds()->remaining($payments->get($id))));
        self::assertStringContainsString('insufficient_funds', (string) self::value("SELECT note FROM jt_jsm_transactions WHERE type = 'refund' AND payment_id = " . $id));
    }
}
