<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

use Jsm\Component\Jsm\Administrator\Domain\Money;

/** What a gateway may know about one JSM payment. Built by PaymentService from the database, never from input. */
final class PaymentContext
{
    public function __construct(
        public readonly int $paymentId,
        public readonly string $paymentNumber,
        public readonly string $idempotencyKey,
        public readonly Money $amount,
        public readonly string $orderNumber,
        public readonly string $description,
        public readonly \DateTimeImmutable $now,
        public readonly \DateTimeImmutable $latestExpiry,
        public readonly ?string $providerReference = null,
        public readonly ?string $returnUrl = null,
        public readonly ?string $cancelUrl = null,
        public readonly ?string $payerEmail = null,
        /** Ask the provider to keep the payment method for automatic renewal (only when the member chose auto-renew). */
        public readonly bool $saveForRenewal = false,
        /** End of the stored payment window; null until the provider has answered createPayment(). */
        public readonly ?\DateTimeImmutable $expiresAt = null,
        /** The provider checkout URL stored when the payment was created, for providers whose status check has none. */
        public readonly ?string $redirectUrl = null
    ) {
    }
}
