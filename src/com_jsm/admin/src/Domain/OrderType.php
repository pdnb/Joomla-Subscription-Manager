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
}
