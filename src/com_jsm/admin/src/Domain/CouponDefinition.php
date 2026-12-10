<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Validates administrator coupon input.
 *
 *  - code: 3-64 characters A-Z 0-9 _ -, stored upper-case (codes are matched case-insensitively)
 *  - percent: 0 < value <= 100, up to 4 decimals, no currency
 *  - fixed: value > 0 with 2 decimals, currency required
 *  - starts_at / ends_at: UTC 'Y-m-d H:i:s' (the form converts from the user's timezone), end after start
 *  - usage_limit / per_member_limit: empty = unlimited, otherwise 1..1 000 000
 */
final class CouponDefinition
{
    public const STATES = [-2, 0, 1, 2];

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> coupon columns
     * @throws ValidationException
     */
    public static function normalise(array $input): array
    {
        $errors = [];
        $code   = self::normaliseCode((string) ($input['code'] ?? ''));

        if (!preg_match('/^[A-Z0-9_-]{3,64}$/', $code)) {
            $errors['code'] = 'COM_JSM_ERROR_COUPON_CODE_INVALID';
        }

        $title = trim((string) ($input['title'] ?? ''));

        if (mb_strlen($title) > 255) {
            $errors['title'] = 'COM_JSM_ERROR_COUPON_TITLE_TOO_LONG';
        }

        $type     = (string) ($input['discount_type'] ?? '');
        $value    = trim((string) ($input['discount_value'] ?? ''));
        $currency = null;

        if ($type === CouponRule::PERCENT) {
            if (!self::validPercent($value)) {
                $errors['discount_value'] = 'COM_JSM_ERROR_COUPON_PERCENT_INVALID';
            }
        } elseif ($type === CouponRule::FIXED) {
            $currency = strtoupper(trim((string) ($input['currency'] ?? '')));

            if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                $errors['currency'] = 'COM_JSM_ERROR_COUPON_CURRENCY_REQUIRED';
            }

            try {
                if (Money::of($value, 'XXX')->minor <= 0) {
                    $errors['discount_value'] = 'COM_JSM_ERROR_COUPON_AMOUNT_INVALID';
                }
            } catch (\InvalidArgumentException) {
                $errors['discount_value'] = 'COM_JSM_ERROR_COUPON_AMOUNT_INVALID';
            }
        } else {
            $errors['discount_type'] = 'COM_JSM_ERROR_COUPON_TYPE_INVALID';
        }

        $startsAt = self::optionalDate($input['starts_at'] ?? null, 'starts_at', $errors);
        $endsAt   = self::optionalDate($input['ends_at'] ?? null, 'ends_at', $errors);

        if ($startsAt !== null && $endsAt !== null && $endsAt <= $startsAt) {
            $errors['ends_at'] = 'COM_JSM_ERROR_COUPON_DATES';
        }

        $usageLimit     = self::optionalCount($input['usage_limit'] ?? null, 'usage_limit', $errors);
        $perMemberLimit = self::optionalCount($input['per_member_limit'] ?? null, 'per_member_limit', $errors);

        $min = trim((string) ($input['min_order_amount'] ?? ''));

        if ($min !== '') {
            try {
                $minMoney = Money::of($min, 'XXX');
                $min      = $minMoney->toDecimal();

                if ($minMoney->isNegative()) {
                    $errors['min_order_amount'] = 'COM_JSM_ERROR_COUPON_MIN_INVALID';
                }
            } catch (\InvalidArgumentException) {
                $errors['min_order_amount'] = 'COM_JSM_ERROR_COUPON_MIN_INVALID';
            }
        }

        $planIds = array_values(array_unique(array_filter(
            array_map('intval', \is_array($input['plan_ids'] ?? null) ? $input['plan_ids'] : []),
            static fn (int $id) => $id > 0
        )));
        sort($planIds);

        $state = (int) ($input['state'] ?? 1);

        if (!\in_array($state, self::STATES, true)) {
            $errors['state'] = 'COM_JSM_ERROR_STATE_INVALID';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [
            'code'             => $code,
            'title'            => $title,
            'discount_type'    => $type,
            'discount_value'   => $type === CouponRule::FIXED ? Money::of($value, 'XXX')->toDecimal() : $value,
            'currency'         => $currency,
            'starts_at'        => $startsAt,
            'ends_at'          => $endsAt,
            'usage_limit'      => $usageLimit,
            'per_member_limit' => $perMemberLimit,
            'min_order_amount' => $min === '' ? null : $min,
            'plan_ids'         => $planIds === [] ? null : json_encode($planIds),
            'state'            => $state,
        ];
    }

    public static function normaliseCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /** 0 < value <= 100 with up to 4 decimals, compared as integers (no float). */
    private static function validPercent(string $value): bool
    {
        if (!preg_match('/^(\d{1,3})(?:\.(\d{1,4}))?$/', $value, $m)) {
            return false;
        }

        $scaled = (int) $m[1] * 10000 + (int) str_pad($m[2] ?? '', 4, '0');

        return $scaled > 0 && $scaled <= 1000000;
    }

    /** @param array<string, string> $errors */
    private static function optionalDate(mixed $value, string $field, array &$errors): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'))
            ?: \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, new \DateTimeZone('UTC'))
            ?: \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        if ($date === false) {
            $errors[$field] = 'COM_JSM_ERROR_COUPON_DATE_INVALID';

            return null;
        }

        return $date->format(DateRange::DB_FORMAT);
    }

    /** @param array<string, string> $errors */
    private static function optionalCount(mixed $value, string $field, array &$errors): ?int
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (!ctype_digit($value) || (int) $value < 1 || (int) $value > 1000000) {
            $errors[$field] = 'COM_JSM_ERROR_COUPON_LIMIT_INVALID';

            return null;
        }

        return (int) $value;
    }
}
