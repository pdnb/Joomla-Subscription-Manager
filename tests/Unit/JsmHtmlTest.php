<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use PHPUnit\Framework\TestCase;

final class JsmHtmlTest extends TestCase
{
    public function testMoneyFormatting(): void
    {
        self::assertSame('1,234,567.80 THB', JsmHtml::money('1234567.8', 'thb'));
        self::assertSame('-1,000.00 USD', JsmHtml::money('-1000', 'USD'));
        self::assertSame('&ndash;', JsmHtml::money('<script>', 'THB'));
    }

    public function testStatusBadgeEscapesUnknownValues(): void
    {
        $html = JsmHtml::statusBadge('<img src=x onerror=alert(1)>');
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img', $html);
        self::assertStringContainsString('bg-success', JsmHtml::statusBadge('active'));
    }

    public function testAuditRedactsSecretsRecursively(): void
    {
        $out = AuditLogService::redact([
            'amount'        => '100.00',
            'api_key'       => 'sk_live_x',
            'webhookSecret' => 'abc',
            'nested'        => ['access_token' => 't', 'status' => 'ok'],
        ]);

        self::assertSame('100.00', $out['amount']);
        self::assertSame('[REDACTED]', $out['api_key']);
        self::assertSame('[REDACTED]', $out['webhookSecret']);
        self::assertSame('[REDACTED]', $out['nested']['access_token']);
        self::assertSame('ok', $out['nested']['status']);
    }

    public function testRedactionDoesNotHitOrdinaryWords(): void
    {
        foreach (['company', 'expansion', 'keyword', 'discard_reason', 'spinner', 'monkey'] as $benign) {
            self::assertFalse(AuditLogService::isSecretKey($benign), $benign);
        }

        foreach (['pan', 'card_number', 'cardNumber', 'cvv', 'api_key', 'apiKey', 'private_key', 'clientSecret', 'access_token', 'Authorization', 'x_signature', 'passwd'] as $secret) {
            self::assertTrue(AuditLogService::isSecretKey($secret), $secret);
        }
    }
}
