<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

final class GatewayCapabilities
{
    /**
     * @param bool              $manualVerification a payment officer confirms payments (no provider confirmation)
     * @param list<string>|null $currencies         ISO codes accepted; null means any
     */
    public function __construct(
        public readonly bool $manualVerification,
        public readonly bool $refunds,
        public readonly bool $recurring,
        public readonly bool $webhooks,
        public readonly bool $slipUpload,
        public readonly ?array $currencies = null
    ) {
    }

    public function acceptsCurrency(string $currency): bool
    {
        return $this->currencies === null || \in_array(strtoupper($currency), $this->currencies, true);
    }
}
