<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

enum OrderType: string
{
    case New       = 'new';
    case Renewal   = 'renewal';
    case Upgrade   = 'upgrade';
    case Downgrade = 'downgrade';
    /** A gift without a plan: no order line, no subscription; its details are in #__jsm_donations. */
    case Donation  = 'donation';
}
