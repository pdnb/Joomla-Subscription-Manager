<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Subscription lifecycle status. Stored as VARCHAR; this enum is the single source of valid values
 * and allowed transitions.
 */
enum SubscriptionStatus: string
{
    case Pending   = 'pending';
    case Active    = 'active';
    case Grace     = 'grace';
    case Expired   = 'expired';
    case Suspended = 'suspended';
    case Cancelled = 'cancelled';
    case Failed    = 'failed';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending   => [self::Active, self::Failed, self::Cancelled],
            self::Active    => [self::Grace, self::Expired, self::Suspended, self::Cancelled],
            self::Grace     => [self::Active, self::Expired, self::Suspended, self::Cancelled],
            self::Expired   => [self::Active, self::Cancelled],
            self::Suspended => [self::Active, self::Expired, self::Cancelled],
            self::Cancelled, self::Failed => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return \in_array($target, $this->allowedTransitions(), true);
    }

    /** Statuses that grant access to protected resources. */
    public function isEntitled(): bool
    {
        return $this === self::Active || $this === self::Grace;
    }

    public function isTerminal(): bool
    {
        return $this->allowedTransitions() === [];
    }

    /** @return list<string> */
    public static function entitledValues(): array
    {
        return [self::Active->value, self::Grace->value];
    }
}
