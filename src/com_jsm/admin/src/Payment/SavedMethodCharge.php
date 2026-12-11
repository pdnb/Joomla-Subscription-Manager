<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;


use Jsm\Component\Jsm\Administrator\Domain\Money;

/** A merchant-initiated (off-session) charge request for a renewal order. */
final class SavedMethodCharge
{
    public function __construct(
        /** Provider reference of the saved payment method, as stored on the subscription; never card data. */
        public readonly string $savedMethodReference,
        public readonly Money $amount,
        /** Stable per attempt: a repeated call (crash, timeout, re-run) returns the provider's first answer. */
        public readonly string $idempotencyKey,
        public readonly string $paymentNumber,
        public readonly string $orderNumber,
        public readonly string $description
    ) {
    }
}
