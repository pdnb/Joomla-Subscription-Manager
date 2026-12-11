<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Payment\ChargeStatus;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\PaymentContext;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\RefundRequest;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Payment\SavedMethodCharge;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Payment\WebhookEvent;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRejectedException;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;
use Jsm\Plugin\JsmPayment\Gateway\Gateway\GatewayFactory;
use Jsm\Plugin\JsmPayment\Gateway\Gateway\StripeCheckoutGateway;
use Jsm\Plugin\JsmPayment\Gateway\Gateway\UnconfiguredGateway;
use Jsm\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

/** Stripe Checkout adapter against recorded request/response shapes from Stripe's API reference (no network). */
final class StripeCheckoutGatewayTest extends TestCase
{
    private const SECRET  = 'whsec_testsecret';
    private const NOW     = 1796889600; // 2026-12-10 08:00:00 UTC
    private const PARAMS  = ['provider' => 'stripe', 'mode' => 'test', 'secret_key' => 'sk_test_abc123', 'webhook_secret' => self::SECRET, 'currencies' => 'THB,USD,JPY', 'session_minutes' => 60];

    // ------------------------------------------------------------------ signatures

    public function testValidSignatureIsAccepted(): void
    {
        StripeCheckoutGateway::verifySignature('{"a":1}', self::header('{"a":1}', self::NOW), self::SECRET, self::NOW + 10);
        $this->addToAssertionCount(1);
    }

    public function testAnyV1MayMatchAndV0IsIgnored(): void
    {
        $body   = '{"a":1}';
        $good   = hash_hmac('sha256', self::NOW . '.' . $body, self::SECRET);
        $header = 't=' . self::NOW . ',v1=' . str_repeat('0', 64) . ',v1=' . $good . ',v0=' . str_repeat('f', 64);

        StripeCheckoutGateway::verifySignature($body, $header, self::SECRET, self::NOW);
        $this->addToAssertionCount(1);

        $this->expectException(WebhookRejectedException::class);
        StripeCheckoutGateway::verifySignature($body, 't=' . self::NOW . ',v0=' . $good, self::SECRET, self::NOW);
    }

    public function testRejectedSignatures(): void
    {
        $body  = '{"a":1}';
        $cases = [
            'wrong secret'      => [self::header($body, self::NOW, 'whsec_other'), self::NOW],
            'tampered body'     => [self::header('{"a":2}', self::NOW), self::NOW],
            'stale timestamp'   => [self::header($body, self::NOW - 301), self::NOW],
            'future timestamp'  => [self::header($body, self::NOW + 301), self::NOW],
            'missing header'    => ['', self::NOW],
            'no v1'             => ['t=' . self::NOW, self::NOW],
            'no timestamp'      => ['v1=' . hash_hmac('sha256', self::NOW . '.' . $body, self::SECRET), self::NOW],
        ];

        foreach ($cases as $name => [$header, $now]) {
            try {
                StripeCheckoutGateway::verifySignature($body, $header, self::SECRET, $now);
                self::fail($name . ' must be rejected');
            } catch (WebhookRejectedException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(WebhookRejectedException::class);
        StripeCheckoutGateway::verifySignature($body, self::header($body, self::NOW), self::SECRET, self::NOW, 0);
    }

    // ------------------------------------------------------------------ configuration

    public function testConfigurationRules(): void
    {
        $http = new FakeHttpClient();

        self::assertSame([], (new StripeCheckoutGateway(self::PARAMS, $http))->configurationErrors());
        self::assertSame(['THB', 'USD'], (new StripeCheckoutGateway(self::PARAMS, $http))->capabilities()->currencies, 'zero-decimal JPY is not offered');
        self::assertContains('PLG_JSMPAYMENT_GATEWAY_ERR_SECRET_KEY', (new StripeCheckoutGateway(['mode' => 'live'] + self::PARAMS, $http))->configurationErrors(), 'test key in live mode');
        self::assertContains('PLG_JSMPAYMENT_GATEWAY_ERR_SECRET_KEY', (new StripeCheckoutGateway(['secret_key' => 'pk_test_abc'] + self::PARAMS, $http))->configurationErrors(), 'publishable key');
        self::assertContains('PLG_JSMPAYMENT_GATEWAY_ERR_WEBHOOK_SECRET', (new StripeCheckoutGateway(['webhook_secret' => ''] + self::PARAMS, $http))->configurationErrors());
        self::assertInstanceOf(UnconfiguredGateway::class, GatewayFactory::create(['provider' => 'unknown'], $http));
        self::assertNotSame([], GatewayFactory::create(['provider' => 'unknown'], $http)->configurationErrors());

        $this->expectException(GatewayException::class);
        (new StripeCheckoutGateway(['secret_key' => ''] + self::PARAMS, $http))->createPayment(self::context());
    }

    // ------------------------------------------------------------------ checkout

    public function testCreatesCheckoutSessionWithServerAmount(): void
    {
        $http = (new FakeHttpClient())->respond(200, ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'livemode' => false, 'expires_at' => self::NOW + 3600, 'customer_details' => ['email' => 'x@example.test']]);
        $instruction = (new StripeCheckoutGateway(self::PARAMS + ['api_version' => '2025-03-31.basil'], $http))->createPayment(self::context());

        self::assertSame(PaymentInstruction::REDIRECT, $instruction->type);
        self::assertSame('cs_test_1', $instruction->providerReference);
        self::assertSame('https://checkout.stripe.com/c/pay/cs_test_1', $instruction->redirectUrl);
        self::assertArrayNotHasKey('customer_details', $instruction->providerResponse, 'payer details are not stored');

        $request = $http->requests[0];
        self::assertSame(['POST', 'https://api.stripe.com/v1/checkout/sessions'], [$request['method'], $request['url']]);
        self::assertSame('Bearer sk_test_abc123', $request['headers']['Authorization']);
        self::assertSame(str_repeat('k', 32), $request['headers']['Idempotency-Key']);
        self::assertSame('2025-03-31.basil', $request['headers']['Stripe-Version']);

        $form = $http->form(0);
        self::assertSame('payment', $form['mode']);
        self::assertSame(['currency' => 'thb', 'unit_amount' => '29900', 'product_data' => ['name' => 'Gold Monthly']], $form['line_items'][0]['price_data']);
        self::assertSame('JSM-P261210-AAAA', $form['client_reference_id']);
        self::assertSame((string) (self::NOW + 3600), $form['expires_at']);
        self::assertSame('member@example.test', $form['customer_email']);
    }

    public function testSessionExpiryNeverExceedsTheLatestAllowed(): void
    {
        $http = (new FakeHttpClient())->respond(200, ['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/x', 'livemode' => false]);
        (new StripeCheckoutGateway(['session_minutes' => 9999] + self::PARAMS, $http))->createPayment(self::context(latest: '+2 hours'));

        self::assertSame((string) (self::NOW + 7200), $http->form(0)['expires_at']);
    }

    public function testProviderErrorsAndModeMismatchAreGatewayErrors(): void
    {
        $cases = [
            'http error'     => [402, ['error' => ['type' => 'invalid_request_error', 'message' => 'Amount too small']]],
            'not json'       => [502, '<html>bad gateway</html>'],
            'live object'    => [200, ['id' => 'cs_live_1', 'url' => 'https://checkout.stripe.com/x', 'livemode' => true]],
            'no https url'   => [200, ['id' => 'cs_test_1', 'url' => 'http://evil.test/', 'livemode' => false]],
        ];

        foreach ($cases as $name => [$status, $body]) {
            try {
                (new StripeCheckoutGateway(self::PARAMS, (new FakeHttpClient())->respond($status, $body)))->createPayment(self::context());
                self::fail($name . ' must fail');
            } catch (GatewayException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testVerificationOutcomes(): void
    {
        $session = ['id' => 'cs_test_1', 'object' => 'checkout.session', 'livemode' => false, 'amount_total' => 29900, 'currency' => 'thb', 'client_reference_id' => 'JSM-P261210-AAAA', 'payment_intent' => 'pi_123', 'url' => 'https://checkout.stripe.com/x'];
        $cases   = [
            [['status' => 'complete', 'payment_status' => 'paid'], VerificationOutcome::Paid],
            [['status' => 'complete', 'payment_status' => 'unpaid'], VerificationOutcome::Pending],
            [['status' => 'open', 'payment_status' => 'unpaid'], VerificationOutcome::Pending],
            [['status' => 'expired', 'payment_status' => 'unpaid'], VerificationOutcome::Expired],
            [['status' => 'complete', 'payment_status' => 'no_payment_required'], VerificationOutcome::Failed],
        ];

        foreach ($cases as [$state, $outcome]) {
            $http   = (new FakeHttpClient())->respond(200, $state + $session);
            $result = (new StripeCheckoutGateway(self::PARAMS, $http))->verifyPayment(self::context('cs_test_1'));

            self::assertSame($outcome, $result->outcome, json_encode($state, JSON_THROW_ON_ERROR));
            self::assertSame(['GET', 'https://api.stripe.com/v1/checkout/sessions/cs_test_1'], [$http->requests[0]['method'], $http->requests[0]['url']]);
            self::assertTrue(Money::of('299.00', 'THB')->equals($result->amount));
            self::assertSame(['cs_test_1', 'pi_123', 'JSM-P261210-AAAA'], [$result->providerReference, $result->chargeReference, $result->clientReference]);
            self::assertSame($state['status'] === 'open' ? 'https://checkout.stripe.com/x' : null, $result->redirectUrl);
        }

        $this->expectException(GatewayException::class);
        (new StripeCheckoutGateway(self::PARAMS, new FakeHttpClient()))->verifyPayment(self::context('../../v1/charges'));
    }

    // ------------------------------------------------------------------ saved methods and off-session renewals

    public function testCheckoutSavesTheMethodOnlyWhenEnabledAndRequested(): void
    {
        $saving = ['save_payment_methods' => 1] + self::PARAMS;
        $http   = (new FakeHttpClient())->respond(200, ['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/x', 'expires_at' => self::NOW + 3600])->respond(200, ['id' => 'cs_test_2', 'url' => 'https://checkout.stripe.com/y', 'expires_at' => self::NOW + 3600])->respond(200, ['id' => 'cs_test_3', 'url' => 'https://checkout.stripe.com/z', 'expires_at' => self::NOW + 3600]);

        (new StripeCheckoutGateway($saving, $http))->createPayment(self::context(save: true));
        self::assertSame(['off_session', 'always'], [$http->form(0)['payment_intent_data']['setup_future_usage'] ?? null, $http->form(0)['customer_creation'] ?? null]);

        (new StripeCheckoutGateway($saving, $http))->createPayment(self::context());
        (new StripeCheckoutGateway(self::PARAMS, $http))->createPayment(self::context(save: true));

        foreach ([1, 2] as $i) {
            self::assertArrayNotHasKey('customer_creation', $http->form($i), 'no auto-renew, or saving disabled: nothing is kept');
            self::assertArrayNotHasKey('setup_future_usage', $http->form($i)['payment_intent_data'] ?? []);
        }

        self::assertTrue((new StripeCheckoutGateway($saving, $http))->capabilities()->recurring);
        self::assertFalse((new StripeCheckoutGateway(self::PARAMS, $http))->capabilities()->recurring);
    }

    public function testVerifiedCheckoutReportsOnlyTheSavedMethodReference(): void
    {
        $session = ['id' => 'cs_test_1', 'object' => 'checkout.session', 'livemode' => false, 'amount_total' => 29900, 'currency' => 'thb', 'client_reference_id' => 'JSM-P261210-AAAA', 'status' => 'complete', 'payment_status' => 'paid', 'customer' => 'cus_Abc123456',
            'payment_intent' => ['id' => 'pi_123', 'object' => 'payment_intent', 'payment_method' => 'pm_Card98765', 'status' => 'succeeded']];
        $http    = (new FakeHttpClient())->respond(200, $session)->respond(200, ['customer' => 'cus_bad id'] + $session);
        $gateway = new StripeCheckoutGateway(['save_payment_methods' => 1] + self::PARAMS, $http);

        $result = $gateway->verifyPayment(self::context('cs_test_1'));
        self::assertSame('https://api.stripe.com/v1/checkout/sessions/cs_test_1?expand%5B%5D=payment_intent', $http->requests[0]['url']);
        self::assertSame([VerificationOutcome::Paid, 'pi_123', 'cus_Abc123456|pm_Card98765'], [$result->outcome, $result->chargeReference, $result->savedMethodReference]);
        self::assertNull($gateway->verifyPayment(self::context('cs_test_1'))->savedMethodReference, 'malformed ids are not stored');
    }

    public function testOffSessionChargeRequest(): void
    {
        $http   = (new FakeHttpClient())->respond(200, ['id' => 'pi_r1', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount_received' => 29900, 'currency' => 'thb', 'livemode' => false, 'metadata' => ['payment_number' => 'JSM-P1']]);
        $result = (new StripeCheckoutGateway(['save_payment_methods' => 1] + self::PARAMS, $http))->chargeSaved(self::charge());

        self::assertSame(['POST', 'https://api.stripe.com/v1/payment_intents'], [$http->requests[0]['method'], $http->requests[0]['url']]);
        self::assertSame('jsm-renew-5-20270110080000-1', $http->requests[0]['headers']['Idempotency-Key'] ?? null, 'a repeated request can never charge twice');
        $form = $http->form(0);
        self::assertSame(['29900', 'thb', 'cus_Abc123456', 'pm_Card98765', 'true', 'true', 'JSM-P1', '1'], [$form['amount'], $form['currency'], $form['customer'], $form['payment_method'], $form['off_session'], $form['confirm'], $form['metadata']['payment_number'], $form['metadata']['jsm_renewal']]);
        self::assertArrayNotHasKey('card', $form);

        self::assertSame([ChargeStatus::Succeeded, 'pi_r1', 'JSM-P1'], [$result->status, $result->reference, $result->clientReference]);
        self::assertTrue(Money::of('299.00', 'THB')->equals($result->amount));
    }

    public function testOffSessionDeclinesAndErrors(): void
    {
        $decline = static fn (string $code, ?string $decline = null, string $intentStatus = 'requires_payment_method'): array => ['error' => array_filter([
            'type' => 'card_error', 'code' => $code, 'decline_code' => $decline, 'message' => 'Your card was declined.',
            'payment_intent' => ['id' => 'pi_d1', 'object' => 'payment_intent', 'status' => $intentStatus, 'livemode' => false],
        ])];
        $cases = [
            'insufficient funds' => [$decline('card_declined', 'insufficient_funds'), ChargeStatus::Failed, true, 'insufficient_funds'],
            'expired card'       => [$decline('expired_card'), ChargeStatus::Failed, false, 'expired_card'],
            'stolen card'        => [$decline('card_declined', 'stolen_card'), ChargeStatus::Failed, false, 'stolen_card'],
            'authentication'     => [$decline('authentication_required', null, 'requires_action'), ChargeStatus::RequiresAction, false, 'authentication_required'],
        ];

        foreach ($cases as $name => [$body, $status, $retryable, $code]) {
            $result = (new StripeCheckoutGateway(['save_payment_methods' => 1] + self::PARAMS, (new FakeHttpClient())->respond(402, $body)))->chargeSaved(self::charge());
            self::assertSame([$status, $retryable, $code, 'pi_d1'], [$result->status, $result->retryable, $result->code, $result->reference], $name);
        }

        $invalid = (new StripeCheckoutGateway(['save_payment_methods' => 1] + self::PARAMS, new FakeHttpClient()))->chargeSaved(self::charge('not-a-reference'));
        self::assertSame([ChargeStatus::Failed, false, 'invalid_saved_method'], [$invalid->status, $invalid->retryable, $invalid->code]);

        foreach ([[500, ['error' => ['type' => 'api_error', 'message' => 'oops']]], [429, ['error' => ['type' => 'invalid_request_error', 'code' => 'rate_limit']]]] as [$httpStatus, $body]) {
            try {
                (new StripeCheckoutGateway(['save_payment_methods' => 1] + self::PARAMS, (new FakeHttpClient())->respond($httpStatus, $body)))->chargeSaved(self::charge());
                self::fail('an unknown outcome must not be reported as a decline');
            } catch (GatewayException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(GatewayException::class);
        (new StripeCheckoutGateway(self::PARAMS, new FakeHttpClient()))->chargeSaved(self::charge());
    }

    public function testRenewalChargeIsVerifiedByItsPaymentIntent(): void
    {
        $intent = ['id' => 'pi_r1', 'object' => 'payment_intent', 'amount' => 29900, 'currency' => 'thb', 'livemode' => false, 'metadata' => ['payment_number' => 'JSM-P261210-AAAA']];
        $cases  = [
            ['succeeded', VerificationOutcome::Paid],
            ['processing', VerificationOutcome::Pending],
            ['requires_payment_method', VerificationOutcome::Failed],
            ['canceled', VerificationOutcome::Failed],
        ];

        foreach ($cases as [$status, $outcome]) {
            $http   = (new FakeHttpClient())->respond(200, ['status' => $status, 'amount_received' => $status === 'succeeded' ? 29900 : 0] + $intent);
            $result = (new StripeCheckoutGateway(['save_payment_methods' => 1] + self::PARAMS, $http))->verifyPayment(self::context('pi_r1'));
            self::assertSame('https://api.stripe.com/v1/payment_intents/pi_r1', $http->requests[0]['url']);
            self::assertSame($outcome, $result->outcome, $status);
        }

        $this->expectException(GatewayException::class);
        (new StripeCheckoutGateway(self::PARAMS, (new FakeHttpClient())->respond(200, ['status' => 'succeeded', 'livemode' => true] + $intent)))->verifyPayment(self::context('pi_r1'));
    }

    private static function charge(string $reference = 'cus_Abc123456|pm_Card98765'): SavedMethodCharge
    {
        return new SavedMethodCharge($reference, Money::of('299.00', 'THB'), 'jsm-renew-5-20270110080000-1', 'JSM-P1', 'JSM-000005', 'Gold Monthly renewal');
    }

    // ------------------------------------------------------------------ webhooks

    public function testWebhookEventsAreClassified(): void
    {
        $gateway = new StripeCheckoutGateway(self::PARAMS, new FakeHttpClient());

        $payment = $gateway->handleWebhook(self::event('evt_1', 'checkout.session.completed', ['id' => 'cs_test_1', 'object' => 'checkout.session']));
        self::assertSame([WebhookEvent::KIND_PAYMENT, 'cs_test_1', 'evt_1', null], [$payment->kind, $payment->objectReference, $payment->eventId, $payment->clientReference]);

        $intent = $gateway->handleWebhook(self::event('evt_4', 'payment_intent.succeeded', ['id' => 'pi_r1', 'object' => 'payment_intent', 'metadata' => ['payment_number' => 'JSM-P1', 'jsm_renewal' => '1']]));
        self::assertSame([WebhookEvent::KIND_PAYMENT, 'pi_r1', 'JSM-P1'], [$intent->kind, $intent->objectReference, $intent->clientReference], 'renewal charges can be linked by payment number');
        self::assertNull($gateway->handleWebhook(self::event('evt_5', 'payment_intent.payment_failed', ['id' => 'pi_r2', 'object' => 'payment_intent', 'metadata' => ['payment_number' => 7]]))->clientReference);

        $refund = $gateway->handleWebhook(self::event('evt_2', 'refund.updated', ['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'thb']));
        self::assertSame([WebhookEvent::KIND_REFUND, 're_1', RefundResult::SUCCEEDED], [$refund->kind, $refund->objectReference, $refund->refund?->status]);
        self::assertTrue(Money::of('100.00', 'THB')->equals($refund->refund?->amount));

        self::assertSame(WebhookEvent::KIND_IGNORED, $gateway->handleWebhook(self::event('evt_3', 'customer.created', ['id' => 'cus_1']))->kind);
    }

    public function testWebhookFromOtherModeOrWithBadSignatureIsRejected(): void
    {
        $gateway = new StripeCheckoutGateway(self::PARAMS, new FakeHttpClient());

        foreach ([self::event('evt_1', 'checkout.session.completed', ['id' => 'cs_live_1'], true), self::event('evt_1', 'checkout.session.completed', ['id' => 'cs_test_1'], false, 'whsec_wrong')] as $request) {
            try {
                $gateway->handleWebhook($request);
                self::fail('must be rejected');
            } catch (WebhookRejectedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ refunds

    public function testRefundUsesPaymentIntentAndIdempotencyKey(): void
    {
        $http   = (new FakeHttpClient())->respond(200, ['id' => 're_1', 'object' => 'refund', 'status' => 'pending', 'amount' => 5000, 'currency' => 'thb', 'payment_intent' => 'pi_123']);
        $result = (new StripeCheckoutGateway(self::PARAMS, $http))->refund(new RefundRequest(7, 'refund-key', Money::of('50.00', 'THB'), 'JSM-P261210-AAAA', 'pi_123', 'duplicate charge'));

        self::assertSame([RefundResult::PENDING, 're_1'], [$result->status, $result->providerReference]);
        self::assertSame('https://api.stripe.com/v1/refunds', $http->requests[0]['url']);
        self::assertSame('refund-key', $http->requests[0]['headers']['Idempotency-Key']);
        self::assertSame(['pi_123', '5000', 'requested_by_customer'], [$http->form(0)['payment_intent'], $http->form(0)['amount'], $http->form(0)['reason']]);

        $this->expectException(GatewayException::class);
        (new StripeCheckoutGateway(self::PARAMS, new FakeHttpClient()))->refund(new RefundRequest(7, 'k', Money::of('50.00', 'THB'), 'JSM-P', null, 'x'));
    }

    // ------------------------------------------------------------------ helpers

    private static function header(string $body, int $timestamp, string $secret = self::SECRET): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** @param array<string, mixed> $object */
    private static function event(string $id, string $type, array $object, bool $live = false, string $secret = self::SECRET): WebhookRequest
    {
        $body = json_encode(['id' => $id, 'object' => 'event', 'type' => $type, 'livemode' => $live, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);

        return new WebhookRequest($body, ['Stripe-Signature' => self::header($body, self::NOW, $secret)], new \DateTimeImmutable('@' . self::NOW));
    }

    private static function context(?string $reference = null, string $latest = '+24 hours', bool $save = false): PaymentContext
    {
        $now = new \DateTimeImmutable('@' . self::NOW);

        return new PaymentContext(1, 'JSM-P261210-AAAA', str_repeat('k', 32), Money::of('299.00', 'THB'), 'JSM-000001', 'Gold Monthly', $now, $now->modify($latest), $reference, 'https://site.test/return', 'https://site.test/cancel', 'member@example.test', saveForRenewal: $save);
    }
}
