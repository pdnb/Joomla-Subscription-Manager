<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

/** What a donor typed, unchecked: DonationService::place() validates every field. */
final class DonationInput
{
    public function __construct(
        public readonly string $amount,
        public readonly string $name,
        public readonly string $country,
        public readonly string $taxId,
        public readonly string $address,
        public readonly string $method
    ) {
    }
}
