<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Validates and normalises raw plan input into a consistent record.
 *
 * Billing rules:
 *  - free:      price 0, no interval; duration_days optional (NULL = unlimited)
 *  - one_time:  price > 0, no interval, duration_days required (fixed access period)
 *  - monthly / quarterly / semi_annual / annual: price > 0, preset interval
 *  - custom:    price > 0, interval_unit (day|week|month|year) + interval_count (1-999)
 *  - lifetime:  price >= 0, is_lifetime = 1, no interval, no duration
 *  - fixed_end_month + fixed_end_day (optional): year-based plans only (annual, custom with unit year);
 *    access ends on that calendar day instead of rolling. No month = off; no day = last day of the month;
 *    silently stored as NULL for other plan types
 *  - trial_days and allow_auto_renew only apply to recurring plans
 */
final class PlanDefinition
{
    public const INTERVAL_UNITS = ['day', 'week', 'month', 'year'];
    public const STATES         = [-2, 0, 1, 2];
    public const MAX_FEATURES   = 50;

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> normalised record (plan columns + 'features' list)
     * @throws ValidationException
     */
    public static function normalise(array $input, string $defaultCurrency, \DateTimeImmutable $now): array
    {
        $errors = [];

        $title = trim((string) ($input['title'] ?? ''));

        if ($title === '') {
            $errors['title'] = 'COM_JSM_ERROR_PLAN_TITLE_REQUIRED';
        } elseif (mb_strlen($title) > 255) {
            $errors['title'] = 'COM_JSM_ERROR_PLAN_TITLE_TOO_LONG';
        }

        $type = PlanType::tryFrom((string) ($input['plan_type'] ?? ''));

        if ($type === null) {
            $errors['plan_type'] = 'COM_JSM_ERROR_PLAN_TYPE_INVALID';
        }

        $currency = strtoupper(trim((string) ($input['currency'] ?? '')) ?: $defaultCurrency);
        $price    = null;

        try {
            $price = Money::of(trim((string) ($input['price'] ?? '0')) ?: '0', $currency);
        } catch (\InvalidArgumentException) {
            $errors[preg_match('/^[A-Z]{3}$/', $currency) ? 'price' : 'currency'] = preg_match('/^[A-Z]{3}$/', $currency)
                ? 'COM_JSM_ERROR_PLAN_PRICE_INVALID'
                : 'COM_JSM_ERROR_PLAN_CURRENCY_INVALID';
        }

        $intervalUnit  = null;
        $intervalCount = 1;
        $durationDays  = self::optionalInt($input['duration_days'] ?? null);
        $isLifetime    = 0;

        if ($type !== null && $price !== null) {
            if ($price->isNegative()) {
                $errors['price'] = 'COM_JSM_ERROR_PLAN_PRICE_NEGATIVE';
            } elseif ($type === PlanType::Free && !$price->isZero()) {
                $errors['price'] = 'COM_JSM_ERROR_PLAN_FREE_MUST_BE_ZERO';
            } elseif (!\in_array($type, [PlanType::Free, PlanType::Lifetime], true) && $price->isZero()) {
                $errors['price'] = 'COM_JSM_ERROR_PLAN_PRICE_REQUIRED';
            }

            if (($preset = $type->presetInterval()) !== null) {
                $intervalUnit  = $preset['unit'];
                $intervalCount = $preset['count'];
                $durationDays  = null;
            } elseif ($type === PlanType::Custom) {
                $intervalUnit  = (string) ($input['interval_unit'] ?? '');
                $intervalCount = (int) ($input['interval_count'] ?? 0);
                $durationDays  = null;

                if (!\in_array($intervalUnit, self::INTERVAL_UNITS, true)) {
                    $errors['interval_unit'] = 'COM_JSM_ERROR_PLAN_INTERVAL_UNIT_INVALID';
                }

                if ($intervalCount < 1 || $intervalCount > 999) {
                    $errors['interval_count'] = 'COM_JSM_ERROR_PLAN_INTERVAL_COUNT_INVALID';
                }
            } elseif ($type === PlanType::Lifetime) {
                $isLifetime   = 1;
                $durationDays = null;
            } elseif ($type === PlanType::OneTime && ($durationDays === null || $durationDays < 1)) {
                $errors['duration_days'] = 'COM_JSM_ERROR_PLAN_DURATION_REQUIRED';
            }

            if ($durationDays !== null && ($durationDays < 1 || $durationDays > 36500)) {
                $errors['duration_days'] = 'COM_JSM_ERROR_PLAN_DURATION_INVALID';
            }
        }

        $recurring  = $type !== null && $type->isRecurring();
        $trialDays  = $recurring ? (int) ($input['trial_days'] ?? 0) : 0;
        $graceDays  = self::optionalInt($input['grace_days'] ?? null);
        $autoRenew  = $recurring ? (int) (bool) ($input['allow_auto_renew'] ?? 1) : 0;

        if ($trialDays < 0 || $trialDays > 365) {
            $errors['trial_days'] = 'COM_JSM_ERROR_PLAN_TRIAL_INVALID';
        }

        if ($graceDays !== null && ($graceDays < 0 || $graceDays > 365)) {
            $errors['grace_days'] = 'COM_JSM_ERROR_PLAN_GRACE_INVALID';
        }

        [$fixedEndMonth, $fixedEndDay] = self::fixedEnd($input, $type, $intervalUnit, $errors);

        $state = (int) ($input['state'] ?? 0);

        if (!\in_array($state, self::STATES, true)) {
            $errors['state'] = 'COM_JSM_ERROR_PLAN_STATE_INVALID';
        }

        $access = (int) ($input['access'] ?? 1);

        if ($access < 1) {
            $errors['access'] = 'COM_JSM_ERROR_PLAN_ACCESS_INVALID';
        }

        $language = (string) ($input['language'] ?? '*');

        if ($language !== '*' && !preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $language)) {
            $errors['language'] = 'COM_JSM_ERROR_PLAN_LANGUAGE_INVALID';
        }

        $features = self::normaliseFeatures($input['features'] ?? [], $errors);

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $alias = self::slug((string) ($input['alias'] ?? '')) ?: self::slug($title);

        if ($alias === '') {
            // Titles in non-Latin scripts (e.g. Thai) produce no ASCII slug: same fallback as Joomla core.
            $alias = 'plan-' . $now->format('YmdHis');
        }

        return [
            'title'            => $title,
            'alias'            => mb_substr($alias, 0, 255),
            'description'      => (string) ($input['description'] ?? ''),
            'catid'            => max(0, (int) ($input['catid'] ?? 0)),
            'plan_type'        => $type->value,
            'price'            => $price->toDecimal(),
            'currency'         => $price->currency,
            'interval_unit'    => $intervalUnit,
            'interval_count'   => $intervalCount,
            'duration_days'    => $durationDays,
            'trial_days'       => $trialDays,
            'is_lifetime'      => $isLifetime,
            'grace_days'       => $graceDays,
            'fixed_end_month'  => $fixedEndMonth,
            'fixed_end_day'    => $fixedEndDay,
            'allow_auto_renew' => $autoRenew,
            'state'            => $state,
            'ordering'         => (int) ($input['ordering'] ?? 0),
            'access'           => $access,
            'language'         => $language,
            'features'         => $features,
        ];
    }

    /** Year-based plans (annual, or custom with a year unit) are the only ones that can have a fixed expiry date. */
    public static function isYearBased(PlanType $type, ?string $unit): bool
    {
        return $type === PlanType::Annual || ($type === PlanType::Custom && $unit === 'year');
    }

    /** URL-safe ASCII slug, same shape as Joomla aliases. */
    public static function slug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = (string) preg_replace('/[^a-z0-9]+/', '-', $value);

        return trim($value, '-');
    }

    /**
     * @param mixed                 $raw
     * @param array<string, string> $errors
     * @return list<array{title: string, description: string}>
     */
    private static function normaliseFeatures(mixed $raw, array &$errors): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $features = [];

        foreach (array_values($raw) as $row) {
            if (!\is_array($row)) {
                continue;
            }

            $title       = trim((string) ($row['title'] ?? ''));
            $description = trim((string) ($row['description'] ?? ''));

            if ($title === '' && $description === '') {
                continue; // empty repeatable row
            }

            if ($title === '' || mb_strlen($title) > 255) {
                $errors['features'] = 'COM_JSM_ERROR_PLAN_FEATURE_TITLE_INVALID';
                continue;
            }

            $features[] = ['title' => $title, 'description' => $description];
        }

        if (\count($features) > self::MAX_FEATURES) {
            $errors['features'] = 'COM_JSM_ERROR_PLAN_TOO_MANY_FEATURES';
        }

        return $features;
    }

    /**
     * Fixed expiry date: only for year-based plans; silently dropped otherwise. No month = feature off; no day =
     * last day of the month.
     *
     * @param array<string, mixed>  $input
     * @param array<string, string> $errors
     * @return array{0: ?int, 1: ?int} [month, day]
     */
    private static function fixedEnd(array $input, ?PlanType $type, ?string $unit, array &$errors): array
    {
        $month = self::optionalInt($input['fixed_end_month'] ?? null);
        $day   = self::optionalInt($input['fixed_end_day'] ?? null);

        if ($type === null || !self::isYearBased($type, $unit) || $month === null) {
            return [null, null];
        }

        if ($month < 1 || $month > 12) {
            $errors['fixed_end_month'] = 'COM_JSM_ERROR_PLAN_FIXED_END_INVALID';

            return [null, null];
        }

        $max = (int) (new \DateTimeImmutable(sprintf('2024-%02d-01', $month)))->format('t');
        $day ??= $max;

        if ($day < 1 || $day > $max) {
            $errors['fixed_end_day'] = 'COM_JSM_ERROR_PLAN_FIXED_END_INVALID';
        }

        return [$month, $day];
    }

    private static function optionalInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }
}
