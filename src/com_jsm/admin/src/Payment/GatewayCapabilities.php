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
     * @param bool              $postReturn         the provider sends the payer back with a cross-site form POST, which
     *                                              carries no session cookie: return through the public bounce task
     */
    public function __construct(
        public readonly bool $manualVerification,
        public readonly bool $refunds,
        public readonly bool $recurring,
        public readonly bool $webhooks,
        public readonly bool $slipUpload,
        public readonly ?array $currencies = null,
        public readonly bool $postReturn = false
    ) {
    }

    public function acceptsCurrency(string $currency): bool
    {
        return $this->currencies === null || \in_array(strtoupper($currency), $this->currencies, true);
    }
}
