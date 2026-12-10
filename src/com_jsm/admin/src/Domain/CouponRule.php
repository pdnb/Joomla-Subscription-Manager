<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Decides whether a coupon applies to an order and how much it takes off. All money in minor units.
 * Failures raise ValidationException on the coupon_code field with a specific reason.
 */
final class CouponRule
{
    public const PERCENT = 'percent';
    public const FIXED   = 'fixed';

    /**
     * @param object $coupon          #__jsm_coupons row
     * @param int    $memberUses      reserved + applied usages of this coupon by the member
     * @throws ValidationException
     */
    public static function discount(object $coupon, Money $subtotal, int $planId, \DateTimeImmutable $now, int $memberUses): Money
    {
        $fail = static fn (string $key) => new ValidationException(['coupon_code' => $key]);

        if ((int) $coupon->state !== 1) {
            throw $fail('COM_JSM_COUPON_INVALID');
        }

        if ($coupon->starts_at !== null && $now < new \DateTimeImmutable((string) $coupon->starts_at, new \DateTimeZone('UTC'))) {
            throw $fail('COM_JSM_COUPON_NOT_STARTED');
        }

        if ($coupon->ends_at !== null && $now >= new \DateTimeImmutable((string) $coupon->ends_at, new \DateTimeZone('UTC'))) {
            throw $fail('COM_JSM_COUPON_EXPIRED');
        }

        if ($coupon->usage_limit !== null && (int) $coupon->usage_count >= (int) $coupon->usage_limit) {
            throw $fail('COM_JSM_COUPON_USED_UP');
        }

        if ($coupon->per_member_limit !== null && $memberUses >= (int) $coupon->per_member_limit) {
            throw $fail('COM_JSM_COUPON_MEMBER_LIMIT');
        }

        $plans = self::planIds($coupon->plan_ids ?? null);

        if ($plans !== [] && !\in_array($planId, $plans, true)) {
            throw $fail('COM_JSM_COUPON_NOT_FOR_PLAN');
        }

        if ($coupon->min_order_amount !== null) {
            $min = Money::of((string) $coupon->min_order_amount, $subtotal->currency);

            if ($subtotal->compare($min) < 0) {
                throw $fail('COM_JSM_COUPON_MIN_AMOUNT');
            }
        }

        if ($coupon->discount_type === self::PERCENT) {
            $discount = $subtotal->percentage(self::decimal((string) $coupon->discount_value));
        } elseif ($coupon->discount_type === self::FIXED) {
            if (strtoupper((string) $coupon->currency) !== $subtotal->currency) {
                throw $fail('COM_JSM_COUPON_CURRENCY');
            }

            $discount = Money::of(self::decimal((string) $coupon->discount_value, 2), $subtotal->currency);
        } else {
            throw $fail('COM_JSM_COUPON_INVALID');
        }

        return $discount->min($subtotal);
    }

    /** @return list<int> */
    public static function planIds(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }

        $ids = json_decode($json, true);

        return \is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i) => $i > 0))) : [];
    }

    /** DECIMAL(15,4) from the DB -> trimmed decimal string with at most $scale places (no float). */
    private static function decimal(string $value, int $scale = 4): string
    {
        if (!preg_match('/^(\d+)(?:\.(\d+))?$/', trim($value), $m)) {
            throw new ValidationException(['coupon_code' => 'COM_JSM_COUPON_INVALID']);
        }

        $frac = rtrim(substr($m[2] ?? '', 0, $scale), '0');

        return $frac === '' ? $m[1] : $m[1] . '.' . $frac;
    }
}
