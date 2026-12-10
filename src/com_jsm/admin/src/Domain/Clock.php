<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** Source of "now" in UTC. Injected so time-dependent logic is testable. */
interface Clock
{
    public function now(): \DateTimeImmutable;
}
