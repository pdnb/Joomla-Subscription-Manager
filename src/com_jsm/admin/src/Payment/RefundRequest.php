<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

use Jsm\Component\Jsm\Administrator\Domain\Money;

final class RefundRequest
{
    public function __construct(
        public readonly int $transactionId,
        public readonly string $idempotencyKey,
        public readonly Money $amount,
        public readonly string $paymentNumber,
        public readonly ?string $chargeReference,
        public readonly string $reason
    ) {
    }
}
