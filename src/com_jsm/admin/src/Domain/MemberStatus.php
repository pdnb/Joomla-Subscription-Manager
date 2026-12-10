<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

enum MemberStatus: string
{
    case Active      = 'active';
    case Suspended   = 'suspended';
    /** The Joomla user was deleted; the member row is kept for financial history. */
    case UserDeleted = 'user_deleted';

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Active      => $target === self::Suspended || $target === self::UserDeleted,
            self::Suspended   => $target === self::Active || $target === self::UserDeleted,
            self::UserDeleted => false,
        };
    }
}
