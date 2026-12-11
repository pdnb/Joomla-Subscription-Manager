<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

use Jsm\Component\Jsm\Administrator\Domain\Money;

/** A provider's authoritative answer about one payment. */
final class VerificationResult
{
    /** @param array<string, mixed> $providerResponse sanitised, stored on the charge transaction */
    public function __construct(
        public readonly VerificationOutcome $outcome,
        public readonly ?string $providerReference = null,
        public readonly ?Money $amount = null,
        public readonly ?string $chargeReference = null,
        public readonly ?string $clientReference = null,
        public readonly array $providerResponse = [],
        public readonly ?string $failureReason = null,
        public readonly ?string $redirectUrl = null,
        /** Provider reference of a payment method saved for automatic renewal (never card data). */
        public readonly ?string $savedMethodReference = null
    ) {
    }

    public static function manual(): self
    {
        return new self(VerificationOutcome::Manual);
    }
}
