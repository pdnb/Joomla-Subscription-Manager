<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\PaymentContext;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\RefundRequest;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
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

    // ------------------------------------------------------------------ webhooks

    public function testWebhookEventsAreClassified(): void
    {
        $gateway = new StripeCheckoutGateway(self::PARAMS, new FakeHttpClient());

        $payment = $gateway->handleWebhook(self::event('evt_1', 'checkout.session.completed', ['id' => 'cs_test_1', 'object' => 'checkout.session']));
        self::assertSame([WebhookEvent::KIND_PAYMENT, 'cs_test_1', 'evt_1'], [$payment->kind, $payment->objectReference, $payment->eventId]);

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

    private static function context(?string $reference = null, string $latest = '+24 hours'): PaymentContext
    {
        $now = new \DateTimeImmutable('@' . self::NOW);

        return new PaymentContext(1, 'JSM-P261210-AAAA', str_repeat('k', 32), Money::of('299.00', 'THB'), 'JSM-000001', 'Gold Monthly', $now, $now->modify($latest), $reference, 'https://site.test/return', 'https://site.test/cancel', 'member@example.test');
    }
}
