<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

/** The payer's next step after createPayment(). */
final class PaymentInstruction
{
    public const REDIRECT     = 'redirect';
    public const INSTRUCTIONS = 'instructions';
    public const QR           = 'qr';

    /**
     * @param array<string, string> $display          data the payment page shows (bank account, QR payload ...)
     * @param array<string, mixed>  $providerResponse sanitised provider answer, stored with the payment's audit
     */
    public function __construct(
        public readonly string $type,
        public readonly ?string $providerReference = null,
        public readonly ?string $redirectUrl = null,
        public readonly ?\DateTimeImmutable $expiresAt = null,
        public readonly array $display = [],
        public readonly array $providerResponse = []
    ) {
        if (!\in_array($type, [self::REDIRECT, self::INSTRUCTIONS, self::QR], true)) {
            throw new \InvalidArgumentException('Unknown instruction type ' . $type);
        }

        if ($type === self::REDIRECT && ($redirectUrl === null || !str_starts_with($redirectUrl, 'https://'))) {
            throw new GatewayException('Gateway returned no HTTPS redirect URL');
        }
    }
}
