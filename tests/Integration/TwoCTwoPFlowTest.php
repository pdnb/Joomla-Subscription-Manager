<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Payment\GatewayRegistry;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use Jsm\Plugin\JsmPayment\TwoCTwoP\Gateway\Jwt;
use Jsm\Plugin\JsmPayment\TwoCTwoP\Gateway\TwoCTwoPGateway;
use Jsm\Tests\Support\FakeHttpClient;

/** The real 2C2P adapter (scripted HTTP answers) through PaymentService, WebhookService and RefundService. */
final class TwoCTwoPFlowTest extends PaymentTestCase
{
    private const SECRET   = 'ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789';
    private const MERCHANT = 'JT01';
    private const PAY_URL  = 'https://sandbox-pgw-ui.2c2p.com/payment/4.1/#/token/abc123';

    private FakeHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();

        $this->http     = new FakeHttpClient();
        $registry       = new GatewayRegistry([
            new TwoCTwoPGateway(['mode' => 'sandbox', 'merchant_id' => self::MERCHANT, 'secret_key' => self::SECRET, 'currencies' => 'THB'], $this->http, 'https://site.test/notify'),
        ]);
        $this->services = new ServiceFactory(self::$db, $this->clock, new Settings('THB', 3, 72, 'JSM', 7, 3, $this->storage, 1024), $registry);

        self::$db->setQuery("UPDATE jt_jsm_payment_methods SET state = 1 WHERE plugin = 'twoctwop'")->execute();
    }

    public function testCheckoutIsPaidExactlyOnceThroughSignedNotifications(): void
    {
        [$uid, $orderId] = $this->pendingOrder('300.00');
        $started         = $this->start($orderId, $uid);
        $payment         = $started['payment'];
        $id              = (int) $payment->id;
        $invoice         = TwoCTwoPGateway::invoiceNo((string) $payment->payment_number);

        self::assertSame(PaymentInstruction::REDIRECT, $started['instruction']?->type);
        self::assertSame(self::PAY_URL, $started['instruction']->redirectUrl);
        self::assertSame($invoice, $payment->provider_reference);
        self::assertSame('2026-12-10 08:20:00', $payment->expires_at);
        self::assertSame(self::PAY_URL, json_decode((string) $payment->instructions, true)['redirect_url']);

        $sent = Jwt::decode((string) json_decode((string) $this->http->requests[0]['body'], true)['payload'], self::SECRET);
        self::assertSame([300.0, 'THB', 'https://site.test/notify'], [(float) $sent['amount'], $sent['currencyCode'], $sent['backendReturnUrl']]);

        $notification = $this->notification(['merchantID' => self::MERCHANT, 'invoiceNo' => $invoice, 'respCode' => '0000', 'tranRef' => 'TR9', 'amount' => 300.0]);
        $this->http->respond(200, $this->signed($this->inquiry($invoice, '0000')));

        for ($i = 0; $i < 3; $i++) {
            $result = $this->services->webhooks()->receive('twoctwop', $notification);
            self::assertSame([200, $i === 0 ? 'processed' : 'duplicate'], [$result['status'], $result['message']]);
        }

        self::assertCount(2, $this->http->requests, 'one token request and one inquiry; duplicates are not re-verified');
        self::assertSame(['succeeded', 'paid'], [$this->services->payments()->get($id)->status, $this->order($orderId)->status]);
        self::assertSame(['create', 'activate'], self::actions((int) $this->order($orderId)->subscription_id));

        $transactions = $this->services->payments()->transactions($id);
        self::assertCount(1, $transactions);
        self::assertSame('TR9', $transactions[0]->provider_reference);
    }

    public function testForgedNotificationIsRejectedWithoutAsking2C2P(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $invoice         = TwoCTwoPGateway::invoiceNo((string) $this->start($orderId, $uid)['payment']->payment_number);
        $forged          = new WebhookRequest(
            json_encode(['payload' => Jwt::encode(['merchantID' => self::MERCHANT, 'invoiceNo' => $invoice, 'respCode' => '0000'], 'attacker-secret-1234')], JSON_THROW_ON_ERROR),
            ['content-type' => 'application/json'],
            $this->clock->now()
        );

        self::assertSame(['status' => 400, 'message' => 'rejected'], $this->services->webhooks()->receive('twoctwop', $forged));
        self::assertCount(1, $this->http->requests, 'only the token request');
        self::assertSame('pending', $this->order($orderId)->status);
    }

    public function testWrongAmountIsNotAccepted(): void
    {
        [$uid, $orderId] = $this->pendingOrder('300.00');
        $payment         = $this->start($orderId, $uid)['payment'];
        $invoice         = TwoCTwoPGateway::invoiceNo((string) $payment->payment_number);

        $this->http->respond(200, $this->signed(['amount' => 3.0] + $this->inquiry($invoice, '0000')));
        $this->services->payments()->reconcile((int) $payment->id, 'system', null);

        self::assertSame('pending', $this->services->payments()->get((int) $payment->id)->status);
        self::assertContains('payment.verification_mismatch', self::audits((int) $payment->id));
    }

    public function testDeclineStaysResumableUntilTheWindowAndGraceEnd(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $id              = (int) $this->start($orderId, $uid)['payment']->id;
        $invoice         = TwoCTwoPGateway::invoiceNo((string) $this->services->payments()->get($id)->payment_number);
        $payments        = $this->services->payments();

        $this->http->respond(200, $this->signed($this->inquiry($invoice, '4005')));
        self::assertSame(self::PAY_URL, $payments->resumeUrl($id, $uid), 'the payer can try another card on the same page');
        self::assertSame('pending', $payments->get($id)->status);

        $this->clock->advance('+30 minutes'); // window ended 10 minutes ago: still within the 15-minute grace
        $this->http->respond(200, $this->signed($this->inquiry($invoice, '4005')));
        $payments->reconcile($id, 'system', null);
        self::assertSame('pending', $payments->get($id)->status);

        $this->clock->advance('+10 minutes');
        $this->http->respond(200, $this->signed($this->inquiry($invoice, '4005')));
        $payments->reconcile($id, 'system', null);
        self::assertSame('failed', $payments->get($id)->status);
    }

    public function testRefundIsRecordedWithThePortalReference(): void
    {
        [$uid, $orderId] = $this->pendingOrder('300.00');
        $id              = (int) $this->start($orderId, $uid)['payment']->id;
        $invoice         = TwoCTwoPGateway::invoiceNo((string) $this->services->payments()->get($id)->payment_number);

        $this->http->respond(200, $this->signed($this->inquiry($invoice, '0000')));
        $this->services->payments()->reconcile($id, 'system', null);
        self::assertSame('succeeded', $this->services->payments()->get($id)->status);

        try {
            $this->services->refunds()->refund($id, 900, '100.00', 'Goodwill');
            self::fail('a refund made in the 2C2P portal needs its reference');
        } catch (ValidationException $e) {
            self::assertSame(['external_reference' => 'COM_JSM_ERROR_REFUND_REFERENCE_REQUIRED'], $e->errors);
        }

        $requests = \count($this->http->requests);
        self::assertSame(RefundResult::SUCCEEDED, $this->services->refunds()->refund($id, 900, '100.00', 'Goodwill', '2C2P-RF-001'));
        self::assertCount($requests, $this->http->requests, '2C2P is not called');
        self::assertSame('100.00', (string) $this->services->payments()->get($id)->refunded_amount);
        self::assertContains('payment.refund_recorded', self::audits($id));
    }

    /** @return array{payment: object, instruction: ?PaymentInstruction} */
    private function start(int $orderId, int $userId): array
    {
        $this->http->respond(200, $this->signed(['webPaymentUrl' => self::PAY_URL, 'paymentToken' => 'abc123', 'respCode' => '0000', 'respDesc' => 'Success']));

        return $this->startPayment($orderId, $userId, 'twoctwop');
    }

    /** @return array<string, mixed> */
    private function inquiry(string $invoice, string $code): array
    {
        return ['merchantID' => self::MERCHANT, 'invoiceNo' => $invoice, 'amount' => 300.0, 'currencyCode' => 'THB', 'tranRef' => 'TR9', 'respCode' => $code, 'respDesc' => 'x'];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function signed(array $payload): array
    {
        return ['payload' => Jwt::encode($payload, self::SECRET)];
    }

    /** @param array<string, mixed> $payload */
    private function notification(array $payload): WebhookRequest
    {
        return new WebhookRequest(json_encode($this->signed($payload), JSON_THROW_ON_ERROR), ['content-type' => 'application/json'], $this->clock->now());
    }
}
