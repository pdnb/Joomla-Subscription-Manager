<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

use Jsm\Component\Jsm\Administrator\Domain\Money;

final class RefundResult
{
    public const SUCCEEDED = 'succeeded';
    public const PENDING   = 'pending';
    public const FAILED    = 'failed';

    /** @param array<string, mixed> $providerResponse */
    public function __construct(
        public readonly string $status,
        public readonly ?string $providerReference,
        public readonly ?Money $amount = null,
        public readonly array $providerResponse = [],
        public readonly ?string $failureReason = null
    ) {
        if (!\in_array($status, [self::SUCCEEDED, self::PENDING, self::FAILED], true)) {
            throw new \InvalidArgumentException('Unknown refund status ' . $status);
        }
    }
}
