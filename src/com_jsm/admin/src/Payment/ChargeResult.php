<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;


use Jsm\Component\Jsm\Administrator\Domain\Money;

/** The provider's answer to a saved-method charge. */
final class ChargeResult
{
    /** @param array<string, mixed> $providerResponse sanitised fields only */
    public function __construct(
        public readonly ChargeStatus $status,
        /** Provider id of the charge attempt (for Stripe the PaymentIntent id), when the provider created one. */
        public readonly ?string $reference = null,
        /** Amount the provider reports as charged (succeeded only). */
        public readonly ?Money $amount = null,
        /** The client reference the provider echoes back (our payment number). */
        public readonly ?string $clientReference = null,
        /** Worth trying again later without the payer (temporary issuer or network problem). */
        public readonly bool $retryable = false,
        public readonly ?string $code = null,
        public readonly ?string $message = null,
        public readonly array $providerResponse = []
    ) {
    }
}
