<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

enum PlanType: string
{
    case Free       = 'free';
    case OneTime    = 'one_time';
    case Monthly    = 'monthly';
    case Quarterly  = 'quarterly';
    case SemiAnnual = 'semi_annual';
    case Annual     = 'annual';
    case Lifetime   = 'lifetime';
    case Custom     = 'custom';

    /**
     * Fixed billing interval for preset types, or null when the plan stores its own
     * (custom) or has no recurrence (free/one-time with explicit duration, lifetime).
     *
     * @return array{unit: string, count: int}|null
     */
    public function presetInterval(): ?array
    {
        return match ($this) {
            self::Monthly    => ['unit' => 'month', 'count' => 1],
            self::Quarterly  => ['unit' => 'month', 'count' => 3],
            self::SemiAnnual => ['unit' => 'month', 'count' => 6],
            self::Annual     => ['unit' => 'year', 'count' => 1],
            default          => null,
        };
    }

    public function isRecurring(): bool
    {
        return $this->presetInterval() !== null || $this === self::Custom;
    }
}
