<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** Kept separate from SubscriptionStatus by design. */
enum AutoRenewStatus: string
{
    case Off       = 'off';
    case Active    = 'active';
    case Cancelled = 'cancelled';
    case Failed    = 'failed';
}
