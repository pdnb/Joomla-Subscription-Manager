<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Describes a plan's billing terms as a language key + arguments, for display
 * in admin lists, the pricing table and later order snapshots.
 */
final class BillingTerms
{
    private const MONTH_KEYS = ['JANUARY', 'FEBRUARY', 'MARCH', 'APRIL', 'MAY', 'JUNE', 'JULY', 'AUGUST', 'SEPTEMBER', 'OCTOBER', 'NOVEMBER', 'DECEMBER'];

    /**
     * Fixed expiry date of a year-based plan row (or order item snapshot), or null when it has none.
     * Format with Text::sprintf($key, $day, Text::_($monthKey)); the month key is a Joomla core key (JANUARY..DECEMBER).
     *
     * @return array{0: string, 1: array{0: int, 1: string}}|null [language key, [day, month language key]]
     */
    public static function fixedEnd(object $plan): ?array
    {
        $type  = PlanType::tryFrom((string) ($plan->plan_type ?? ''));
        $month = (int) ($plan->fixed_end_month ?? 0);
        $day   = (int) ($plan->fixed_end_day ?? 0);
        $unit  = isset($plan->interval_unit) && $plan->interval_unit !== '' ? (string) $plan->interval_unit : null;

        if ($type === null || $month < 1 || $month > 12 || $day < 1 || $day > 31 || !PlanDefinition::isYearBased($type, $unit)) {
            return null;
        }

        return ['COM_JSM_TERMS_FIXED_END', [$day, self::MONTH_KEYS[$month - 1]]];
    }

    /** @return array{0: string, 1: list<int|string>} [language key, sprintf args] */
    public static function describe(object $plan): array
    {
        $type = PlanType::tryFrom((string) ($plan->plan_type ?? ''));

        return match ($type) {
            PlanType::Free     => $plan->duration_days ? ['COM_JSM_TERMS_FREE_DAYS', [(int) $plan->duration_days]] : ['COM_JSM_TERMS_FREE', []],
            PlanType::Lifetime => ['COM_JSM_TERMS_LIFETIME', []],
            PlanType::OneTime  => ['COM_JSM_TERMS_ONE_TIME_DAYS', [(int) $plan->duration_days]],
            null               => ['COM_JSM_TERMS_UNKNOWN', []],
            default            => self::recurring((string) $plan->interval_unit, (int) $plan->interval_count),
        };
    }

    /** @return array{0: string, 1: list<int|string>} */
    private static function recurring(string $unit, int $count): array
    {
        $unit = strtoupper(\in_array($unit, PlanDefinition::INTERVAL_UNITS, true) ? $unit : 'month');

        return $count === 1
            ? ['COM_JSM_TERMS_EVERY_' . $unit, []]
            : ['COM_JSM_TERMS_EVERY_N_' . $unit . 'S', [$count]];
    }
}
