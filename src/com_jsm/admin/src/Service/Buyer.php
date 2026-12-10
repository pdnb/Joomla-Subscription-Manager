<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

/**
 * The logged-in member placing or changing an order, built by the controller from the Joomla session identity
 * (never from request input): user id, view levels for plan visibility, and the site language filter.
 */
final class Buyer
{
    /**
     * @param list<int> $accessLevels
     * @param ?string   $language content language, or null on a monolingual site
     */
    public function __construct(
        public readonly int $userId,
        public readonly array $accessLevels,
        public readonly ?string $language,
        public readonly ?string $ipAddress = null
    ) {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('A buyer must be a logged-in user');
        }
    }
}
