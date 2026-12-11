<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\PaymentContext;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\RefundRequest;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Payment\WebhookEvent;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRejectedException;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;
use Jsm\Plugin\JsmPayment\TwoCTwoP\Gateway\Jwt;
use Jsm\Plugin\JsmPayment\TwoCTwoP\Gateway\TwoCTwoPGateway;
use Jsm\Tests\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** 2C2P PGW adapter against the request/response shapes in developer.2c2p.com (no network). */
final class TwoCTwoPGatewayTest extends TestCase
{
    private const SECRET   = 'ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789';
    private const MERCHANT = 'JT01';
    private const NUMBER   = 'JSM-P261211-AB12CD34';
    private const INVOICE  = 'P261211AB12CD34';
    private const PAY_URL  = 'https://sandbox-pgw-ui.2c2p.com/payment/4.1/#/token/kSAops9Zwhos8hSTSeLTUcHh';
    private const NOTIFY   = 'https://example.test/index.php?option=com_jsm&task=webhook.receive&provider=twoctwop';
    private const PARAMS   = ['mode' => 'sandbox', 'merchant_id' => self::MERCHANT, 'secret_key' => self::SECRET, 'currencies' => 'THB,JPY', 'api_version' => '4.3'];

    // ------------------------------------------------------------------ JWT

    public function testJwtRoundTrip(): void
    {
        $token = Jwt::encode(['merchantID' => self::MERCHANT, 'amount' => 299.5, 'th' => 'ไทย'], self::SECRET);

        self::assertSame(['merchantID' => self::MERCHANT, 'amount' => 299.5, 'th' => 'ไทย'], Jwt::decode($token, self::SECRET));
        self::assertSame(['alg' => 'HS256', 'typ' => 'JWT'], json_decode(Jwt::base64UrlDecode(explode('.', $token)[0]), true));
    }

    public function testJwtRejectsForgeries(): void
    {
        $token = Jwt::encode(['respCode' => '0000'], self::SECRET);
        [$h, $p, $s] = explode('.', $token);
        $none  = Jwt::base64UrlEncode('{"alg":"none","typ":"JWT"}');
        $hs512 = Jwt::base64UrlEncode('{"alg":"HS512","typ":"JWT"}');
        $other = Jwt::base64UrlEncode('{"respCode":"0000","amount":1}');

        $cases = [
            'wrong secret'   => [$token, 'another-secret-value'],
            'tampered body'  => [$h . '.' . $other . '.' . $s, self::SECRET],
            'alg none'       => [$none . '.' . $p . '.', self::SECRET],
            'alg none sig'   => [$none . '.' . $p . '.' . $s, self::SECRET],
            'other alg'      => [$hs512 . '.' . $p . '.' . Jwt::base64UrlEncode(hash_hmac('sha512', $hs512 . '.' . $p, self::SECRET, true)), self::SECRET],
            'two parts'      => [$h . '.' . $p, self::SECRET],
            'garbage'        => ['not a token', self::SECRET],
            'empty secret'   => [$token, ''],
            'list payload'   => [self::signedRaw('[1,2]'), self::SECRET],
        ];

        foreach ($cases as $name => [$candidate, $secret]) {
            try {
                Jwt::decode($candidate, $secret);
                self::fail($name . ' must be rejected');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ configuration

    public function testConfigurationErrorsAndCapabilities(): void
    {
        $gateway = self::gateway(new FakeHttpClient(), ['merchant_id' => 'bad id!', 'secret_key' => 'short', 'currencies' => 'JPY']);

        self::assertSame([
            'PLG_JSMPAYMENT_TWOCTWOP_ERR_MERCHANT_ID',
            'PLG_JSMPAYMENT_TWOCTWOP_ERR_SECRET_KEY',
            'PLG_JSMPAYMENT_TWOCTWOP_ERR_CURRENCIES',
        ], $gateway->configurationErrors());

        $ok   = self::gateway(new FakeHttpClient());
        $caps = $ok->capabilities();

        self::assertSame([], $ok->configurationErrors());
        self::assertSame('twoctwop', $ok->getName());
        self::assertFalse($caps->manualVerification);
        self::assertFalse($caps->refunds, 'refunds are made in the 2C2P portal and only recorded');
        self::assertFalse($caps->recurring);
        self::assertTrue($caps->webhooks);
        self::assertTrue($caps->postReturn);
        self::assertSame(['THB'], $caps->currencies, 'zero-decimal JPY is not offered');
    }

    public function testInvoiceNumberIsAlphanumericAndShort(): void
    {
        self::assertSame(self::INVOICE, TwoCTwoPGateway::invoiceNo(self::NUMBER));
        self::assertSame('P261211AB12CD34', TwoCTwoPGateway::invoiceNo('MY-SHOP-P261211-AB12CD34'));
        self::assertSame('P261211AB12CD34', TwoCTwoPGateway::invoiceNo('P261211-AB12CD34'));
        self::assertMatchesRegularExpression('/^[A-Z0-9]{1,20}$/', TwoCTwoPGateway::invoiceNo('x_y.z-' . str_repeat('A', 40)));
    }

    // ------------------------------------------------------------------ create

    public function testCreatesPaymentTokenWithServerAmount(): void
    {
        $http = (new FakeHttpClient())->respond(200, self::signed([
            'webPaymentUrl' => self::PAY_URL, 'paymentToken' => 'kSAops9Zwhos8hSTSeLTUcHh', 'respCode' => '0000', 'respDesc' => 'Success',
        ]));

        $instruction = self::gateway($http, ['payment_channels' => 'cc, qr, bogus', 'locale' => 'th'])->createPayment(self::context());
        $request     = $http->requests[0];
        $sent        = Jwt::decode((string) json_decode((string) $request['body'], true)['payload'], self::SECRET);

        self::assertSame('POST', $request['method']);
        self::assertSame('https://sandbox-pgw.2c2p.com/payment/4.3/paymentToken', $request['url']);
        self::assertSame('application/json', $request['headers']['Content-Type']);
        self::assertSame(self::MERCHANT, $sent['merchantID']);
        self::assertSame(self::INVOICE, $sent['invoiceNo']);
        self::assertSame(1299.5, $sent['amount']);
        self::assertSame('THB', $sent['currencyCode']);
        self::assertSame('Gold &amp; Silver plan', $sent['description']);
        self::assertSame('https://example.test/return?number=' . self::NUMBER, $sent['frontendReturnUrl']);
        self::assertSame(self::NOTIFY, $sent['backendReturnUrl']);
        self::assertSame(['CC', 'QR'], $sent['paymentChannel']);
        self::assertSame('th', $sent['locale']);
        self::assertSame(self::NUMBER, $sent['userDefined1']);
        self::assertArrayNotHasKey('paymentExpiry', $sent, 'the docs give no timezone for it');

        self::assertSame(PaymentInstruction::REDIRECT, $instruction->type);
        self::assertSame(self::INVOICE, $instruction->providerReference);
        self::assertSame(self::PAY_URL, $instruction->redirectUrl);
        self::assertEquals(self::now()->modify('+20 minutes'), $instruction->expiresAt);
    }

    public function testProductionHostAndVersion(): void
    {
        $http = (new FakeHttpClient())->respond(200, self::signed(['webPaymentUrl' => self::PAY_URL, 'respCode' => '0000']));
        self::gateway($http, ['mode' => 'production', 'api_version' => '4.5'])->createPayment(self::context());

        self::assertSame('https://pgw.2c2p.com/payment/4.5/paymentToken', $http->requests[0]['url']);
    }

    public function testTokenFailuresThrow(): void
    {
        $answers = [
            'refused'        => [200, self::signed(['respCode' => '9015', 'respDesc' => 'Merchant not found'])],
            'http error'     => [502, 'Bad gateway'],
            'unsigned error' => [200, ['respCode' => '9042', 'respDesc' => 'Invalid JWT']],
            'bad signature'  => [200, ['payload' => Jwt::encode(['respCode' => '0000', 'webPaymentUrl' => self::PAY_URL], 'forged-secret-value!')]],
            'http url'       => [200, self::signed(['respCode' => '0000', 'webPaymentUrl' => 'http://pgw.example/pay'])],
        ];

        foreach ($answers as $name => [$status, $body]) {
            try {
                self::gateway((new FakeHttpClient())->respond($status, $body))->createPayment(self::context());
                self::fail($name . ' must throw');
            } catch (GatewayException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ verify

    public function testPaidInquiry(): void
    {
        $http   = (new FakeHttpClient())->respond(200, self::signed(self::inquiry('0000')));
        $result = self::gateway($http)->verifyPayment(self::context(self::INVOICE));
        $sent   = Jwt::decode((string) json_decode((string) $http->requests[0]['body'], true)['payload'], self::SECRET);

        self::assertSame('https://sandbox-pgw.2c2p.com/payment/4.3/paymentInquiry', $http->requests[0]['url']);
        self::assertSame(['merchantID' => self::MERCHANT, 'invoiceNo' => self::INVOICE], $sent);
        self::assertSame(VerificationOutcome::Paid, $result->outcome);
        self::assertSame(self::INVOICE, $result->providerReference);
        self::assertSame(self::NUMBER, $result->clientReference);
        self::assertTrue(Money::of('1299.50', 'THB')->equals($result->amount));
        self::assertSame('TR123456', $result->chargeReference);
        self::assertArrayNotHasKey('accountNo', $result->providerResponse, 'masked card numbers are not stored');
        self::assertNull($result->redirectUrl);
    }

    /** @return iterable<string, array{string, bool, VerificationOutcome}> */
    public static function outcomes(): iterable
    {
        yield 'pending'                 => ['0001', true, VerificationOutcome::Pending];
        yield 'in progress'             => ['2001', true, VerificationOutcome::Pending];
        yield 'pending after window'    => ['0001', false, VerificationOutcome::Pending];
        yield 'cancelled'               => ['0003', true, VerificationOutcome::Failed];
        yield 'browser closed'          => ['4080', true, VerificationOutcome::Failed];
        yield 'expired'                 => ['5009', true, VerificationOutcome::Expired];
        yield 'not found, open'         => ['2002', true, VerificationOutcome::Pending];
        yield 'not found, past window'  => ['2002', false, VerificationOutcome::Expired];
        yield 'declined, open'          => ['4005', true, VerificationOutcome::Pending];
        yield 'declined, past window'   => ['4005', false, VerificationOutcome::Failed];
        yield 'failed, past window'     => ['9035', false, VerificationOutcome::Failed];
    }

    #[DataProvider('outcomes')]
    public function testInquiryOutcomes(string $code, bool $open, VerificationOutcome $expected): void
    {
        $http    = (new FakeHttpClient())->respond(200, self::signed(['merchantID' => self::MERCHANT, 'invoiceNo' => self::INVOICE, 'respCode' => $code, 'respDesc' => 'x']));
        // Window ends at now + 5 min (open) or ended 16 minutes ago, past the 15-minute grace (closed).
        $expires = $open ? self::now()->modify('+5 minutes') : self::now()->modify('-16 minutes');
        $result  = self::gateway($http)->verifyPayment(self::context(self::INVOICE, $expires));

        self::assertSame($expected, $result->outcome);
        self::assertNull($result->amount);
        self::assertSame($expected === VerificationOutcome::Pending ? self::PAY_URL : null, $result->redirectUrl);
        self::assertSame(\in_array($expected, [VerificationOutcome::Failed, VerificationOutcome::Expired], true), $result->failureReason !== null);
    }

    public function testDeclineWithinGraceStaysPending(): void
    {
        $http   = (new FakeHttpClient())->respond(200, self::signed(['merchantID' => self::MERCHANT, 'invoiceNo' => self::INVOICE, 'respCode' => '4005']));
        $result = self::gateway($http)->verifyPayment(self::context(self::INVOICE, self::now()->modify('-10 minutes')));

        self::assertSame(VerificationOutcome::Pending, $result->outcome);
    }

    public function testInquiryProblemsThrow(): void
    {
        $answers = [
            'system error'     => self::signed(['respCode' => '0999']),
            'no code'          => self::signed(['invoiceNo' => self::INVOICE]),
            'other merchant'   => self::signed(['merchantID' => 'OTHER'] + self::inquiry('0000')),
            'other invoice'    => self::signed(['invoiceNo' => 'P000000000000'] + self::inquiry('0000')),
        ];

        foreach ($answers as $name => $body) {
            try {
                self::gateway((new FakeHttpClient())->respond(200, $body))->verifyPayment(self::context(self::INVOICE));
                self::fail($name . ' must throw');
            } catch (GatewayException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(GatewayException::class);
        self::gateway(new FakeHttpClient())->verifyPayment(self::context('P999999999999'));
    }

    public function testAmountsAreExactOrNull(): void
    {
        self::assertSame('1299.50', TwoCTwoPGateway::amount(1299.5, 'THB')?->toDecimal());
        self::assertSame('1299.50', TwoCTwoPGateway::amount('1299.50000', 'THB')?->toDecimal());
        self::assertSame('100.00', TwoCTwoPGateway::amount(100, 'THB')?->toDecimal());
        self::assertSame('0.10', TwoCTwoPGateway::amount(0.1, 'THB')?->toDecimal());
        self::assertNull(TwoCTwoPGateway::amount('1299.505', 'THB'), 'a third decimal is a mismatch, not rounded');
        self::assertNull(TwoCTwoPGateway::amount('-5', 'THB'));
        self::assertNull(TwoCTwoPGateway::amount('12abc', 'THB'));
        self::assertNull(TwoCTwoPGateway::amount(null, 'THB'));
        self::assertNull(TwoCTwoPGateway::amount('10.00', ''));
    }

    public function testPaidWithWrongAmountReportsTheReportedAmount(): void
    {
        $http   = (new FakeHttpClient())->respond(200, self::signed(['amount' => 1.0] + self::inquiry('0000')));
        $result = self::gateway($http)->verifyPayment(self::context(self::INVOICE));

        // PaymentService::verificationProblem() compares this with the stored amount and refuses the payment.
        self::assertSame(VerificationOutcome::Paid, $result->outcome);
        self::assertSame('1.00', $result->amount?->toDecimal());
    }

    // ------------------------------------------------------------------ webhook

    public function testNotificationIsVerifiedAndClassified(): void
    {
        $event = self::gateway(new FakeHttpClient())->handleWebhook(self::notification(self::inquiry('0000') + ['userDefined1' => self::NUMBER]));

        self::assertSame(WebhookEvent::KIND_PAYMENT, $event->kind);
        self::assertSame(self::INVOICE, $event->objectReference);
        self::assertSame(self::NUMBER, $event->clientReference);
        self::assertSame('payment.0000', $event->eventType);
        self::assertSame(hash('sha256', self::INVOICE . '|0000|TR123456'), $event->eventId);

        $again = self::gateway(new FakeHttpClient())->handleWebhook(self::notification(self::inquiry('0000')));
        self::assertSame($event->eventId, $again->eventId, 'a retried notification has the same event id');
    }

    public function testForgedNotificationsAreRejected(): void
    {
        $cases = [
            'not json'        => 'payload=abc',
            'no payload'      => '{"respCode":"0000"}',
            'wrong secret'    => json_encode(['payload' => Jwt::encode(self::inquiry('0000'), 'forged-secret-value!')]),
            'other merchant'  => json_encode(['payload' => Jwt::encode(['merchantID' => 'OTHER'] + self::inquiry('0000'), self::SECRET)]),
            'bad invoice'     => json_encode(['payload' => Jwt::encode(['invoiceNo' => '../x'] + self::inquiry('0000'), self::SECRET)]),
        ];

        foreach ($cases as $name => $body) {
            try {
                self::gateway(new FakeHttpClient())->handleWebhook(new WebhookRequest((string) $body, [], self::now()));
                self::fail($name . ' must be rejected');
            } catch (WebhookRejectedException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(WebhookRejectedException::class);
        self::gateway(new FakeHttpClient(), ['secret_key' => ''])->handleWebhook(self::notification(self::inquiry('0000')));
    }

    public function testRefundIsNotOffered(): void
    {
        $this->expectException(GatewayException::class);
        self::gateway(new FakeHttpClient())->refund(new RefundRequest(1, 'k', Money::of('10.00', 'THB'), self::NUMBER, 'TR123456', 'test'));
    }

    // ------------------------------------------------------------------ helpers

    /** @param array<string, mixed> $params */
    private static function gateway(FakeHttpClient $http, array $params = []): TwoCTwoPGateway
    {
        return new TwoCTwoPGateway($params + self::PARAMS, $http, self::NOTIFY);
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-11 08:00:00', new \DateTimeZone('UTC'));
    }

    private static function context(?string $reference = null, ?\DateTimeImmutable $expires = null): PaymentContext
    {
        return new PaymentContext(
            7,
            self::NUMBER,
            str_repeat('a', 32),
            Money::of('1299.50', 'THB'),
            'JSM-O261211-0001',
            'Gold & Silver plan',
            self::now(),
            self::now()->modify('+24 hours'),
            $reference,
            'https://example.test/return?number=' . self::NUMBER,
            null,
            'member@example.test',
            false,
            $expires ?? self::now()->modify('+20 minutes'),
            self::PAY_URL
        );
    }

    /** @return array<string, mixed> */
    private static function inquiry(string $code): array
    {
        return [
            'merchantID' => self::MERCHANT, 'invoiceNo' => self::INVOICE, 'accountNo' => '411111XXXXXX1111', 'amount' => 1299.5,
            'currencyCode' => 'THB', 'tranRef' => 'TR123456', 'referenceNo' => 'REF1', 'approvalCode' => '123456', 'eci' => '05',
            'transactionDateTime' => '20261211150102', 'channelCode' => 'VI', 'respCode' => $code, 'respDesc' => 'Transaction is successful.',
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private static function signed(array $payload): array
    {
        return ['payload' => Jwt::encode($payload, self::SECRET)];
    }

    /** @param array<string, mixed> $payload */
    private static function notification(array $payload): WebhookRequest
    {
        return new WebhookRequest(json_encode(self::signed($payload), JSON_THROW_ON_ERROR), ['content-type' => 'application/json'], self::now());
    }

    private static function signedRaw(string $json): string
    {
        $h = Jwt::base64UrlEncode('{"alg":"HS256","typ":"JWT"}');
        $p = Jwt::base64UrlEncode($json);

        return $h . '.' . $p . '.' . Jwt::base64UrlEncode(hash_hmac('sha256', $h . '.' . $p, self::SECRET, true));
    }
}
