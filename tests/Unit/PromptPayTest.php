<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\PaymentContext;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRejectedException;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;
use Jsm\Plugin\JsmPayment\Bank\Gateway\BankTransferGateway;
use Jsm\Plugin\JsmPayment\PromptPay\Gateway\PromptPayGateway;
use Jsm\Plugin\JsmPayment\PromptPay\Gateway\PromptPayPayload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PromptPay EMVCo payloads, checked against the published vectors of the reference implementation
 * (github.com/dtinth/promptpay-qr), plus the two manual-verification gateways.
 */
final class PromptPayTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?string, string}> */
    public static function vectors(): iterable
    {
        yield 'mobile' => [PromptPayPayload::MOBILE, '0801234567', null, '00020101021129370016A000000677010111011300668012345675802TH530376463046197'];
        yield 'mobile with dashes' => [PromptPayPayload::MOBILE, '080-123-4567', null, '00020101021129370016A000000677010111011300668012345675802TH530376463046197'];
        yield 'mobile in +66 form' => [PromptPayPayload::MOBILE, '+66-89-123-4567', null, '00020101021129370016A000000677010111011300668912345675802TH5303764630429C1'];
        yield 'national id' => [PromptPayPayload::NATIONAL_ID, '1111111111111', null, '00020101021129370016A000000677010111021311111111111115802TH530376463047B5A'];
        yield 'tax id with leading zero' => [PromptPayPayload::NATIONAL_ID, '0123456789012', null, '00020101021129370016A000000677010111021301234567890125802TH530376463040CBD'];
        yield 'e-wallet' => [PromptPayPayload::EWALLET, '012345678901234', null, '00020101021129390016A00000067701011103150123456789012345802TH530376463049781'];
        yield 'with amount' => [PromptPayPayload::MOBILE, '000-000-0000', '4.22', '00020101021229370016A000000677010111011300660000000005802TH530376454044.226304E469'];
    }

    #[DataProvider('vectors')]
    public function testPayloadMatchesReference(string $type, string $id, ?string $amount, string $expected): void
    {
        self::assertSame($expected, PromptPayPayload::build($type, $id, $amount !== null ? Money::of($amount, 'THB') : null));
    }

    public function testCrcIsCcittFalse(): void
    {
        self::assertSame(0x29B1, PromptPayPayload::crc16('123456789'), 'CRC-16/CCITT-FALSE check value');
    }

    public function testInvalidProxiesAreRefused(): void
    {
        foreach ([[PromptPayPayload::MOBILE, '12345'], [PromptPayPayload::NATIONAL_ID, '123'], [PromptPayPayload::EWALLET, 'abc'], ['iban', '0801234567']] as [$type, $id]) {
            try {
                PromptPayPayload::digits($type, $id);
                self::fail($type . ' ' . $id . ' must be refused');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testNonThbAmountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PromptPayPayload::build(PromptPayPayload::MOBILE, '0801234567', Money::of('10.00', 'USD'));
    }

    public function testPromptPayGatewayShowsQrAndNeverConfirmsByItself(): void
    {
        $gateway = new PromptPayGateway(['proxy_type' => 'mobile', 'proxy_id' => '0801234567', 'account_name' => 'JSM Co.', 'qr_expiry_minutes' => 15]);

        self::assertSame([], $gateway->configurationErrors());
        self::assertTrue($gateway->capabilities()->manualVerification);
        self::assertTrue($gateway->capabilities()->slipUpload);
        self::assertFalse($gateway->capabilities()->acceptsCurrency('USD'));

        $context     = self::context(Money::of('299.00', 'THB'));
        $instruction = $gateway->createPayment($context);

        self::assertSame(PaymentInstruction::QR, $instruction->type);
        self::assertSame('2026-12-10 08:15:00', $instruction->expiresAt?->format('Y-m-d H:i:s'));
        self::assertSame(PromptPayPayload::build('mobile', '0801234567', Money::of('299.00', 'THB')), $instruction->display['qr_payload']);
        self::assertSame(['JSM Co.', '299.00', 'THB', 'JSM-P261210-AAAA'], [$instruction->display['account_name'], $instruction->display['amount'], $instruction->display['currency'], $instruction->display['reference']]);
        self::assertSame(VerificationOutcome::Manual, $gateway->verifyPayment($context)->outcome, 'showing a QR proves nothing');

        $this->expectException(WebhookRejectedException::class);
        $gateway->handleWebhook(new WebhookRequest('{}', [], new \DateTimeImmutable()));
    }

    public function testPromptPayConfigurationErrors(): void
    {
        self::assertSame(['PLG_JSMPAYMENT_PROMPTPAY_ERR_PROXY'], (new PromptPayGateway([]))->configurationErrors());
        self::assertSame(['PLG_JSMPAYMENT_PROMPTPAY_ERR_ACCOUNT_NAME'], (new PromptPayGateway(['proxy_type' => 'mobile', 'proxy_id' => '0801234567']))->configurationErrors());

        $this->expectException(GatewayException::class);
        (new PromptPayGateway([]))->createPayment(self::context(Money::of('1.00', 'THB')));
    }

    public function testBankTransferGivesInstructionsAndNeedsAnOfficer(): void
    {
        self::assertSame(
            ['PLG_JSMPAYMENT_BANK_ERR_BANK_NAME', 'PLG_JSMPAYMENT_BANK_ERR_ACCOUNT_NAME', 'PLG_JSMPAYMENT_BANK_ERR_ACCOUNT_NUMBER'],
            (new BankTransferGateway([]))->configurationErrors()
        );

        $gateway     = new BankTransferGateway(['bank_name' => 'Test Bank', 'account_name' => 'JSM Co.', 'account_number' => '123-4-56789-0', 'transfer_hours' => 48, 'currencies' => 'thb, usd, x']);
        $instruction = $gateway->createPayment(self::context(Money::of('299.00', 'THB')));

        self::assertSame(['THB', 'USD'], $gateway->capabilities()->currencies);
        self::assertTrue($gateway->capabilities()->manualVerification);
        self::assertFalse($gateway->capabilities()->refunds);
        self::assertSame(PaymentInstruction::INSTRUCTIONS, $instruction->type);
        self::assertSame('2026-12-12 08:00:00', $instruction->expiresAt?->format('Y-m-d H:i:s'));
        self::assertSame('123-4-56789-0', $instruction->display['account_number']);
        self::assertArrayNotHasKey('branch', $instruction->display, 'empty fields are left out');
        self::assertSame(VerificationOutcome::Manual, $gateway->verifyPayment(self::context(Money::of('299.00', 'THB')))->outcome);
    }

    private static function context(Money $amount): PaymentContext
    {
        $now = new \DateTimeImmutable('2026-12-10 08:00:00', new \DateTimeZone('UTC'));

        return new PaymentContext(1, 'JSM-P261210-AAAA', str_repeat('a', 32), $amount, 'JSM-000001', 'Gold', $now, $now->modify('+24 hours'));
    }
}
