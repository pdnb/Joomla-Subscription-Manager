<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\BillingTerms;
use Jsm\Component\Jsm\Administrator\Domain\CouponDefinition;
use Jsm\Component\Jsm\Administrator\Domain\CouponRule;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\PlanTerms;
use Jsm\Component\Jsm\Administrator\Domain\PlanType;
use Jsm\Component\Jsm\Administrator\Domain\Proration;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BillingDomainTest extends TestCase
{
    private static function at(string $s): \DateTimeImmutable
    {
        return new \DateTimeImmutable($s, new \DateTimeZone('UTC'));
    }

    /** @return array<string, array{string, string, int, ?int, string}> */
    public static function intervals(): array
    {
        return [
            'month end clamps to Feb'          => ['2026-01-31 10:00:00', 'month', 1, null, '2026-02-28 10:00:00'],
            'leap year Feb 29'                 => ['2028-01-31 10:00:00', 'month', 1, null, '2028-02-29 10:00:00'],
            'anchor restores day 31 after Feb' => ['2026-02-28 10:00:00', 'month', 1, 31, '2026-03-31 10:00:00'],
            'quarter crosses year'             => ['2026-11-30 00:00:00', 'month', 3, null, '2027-02-28 00:00:00'],
            'year from Feb 29'                 => ['2028-02-29 00:00:00', 'year', 1, null, '2029-02-28 00:00:00'],
            'twelve months = one year'         => ['2026-05-15 08:30:00', 'month', 12, null, '2027-05-15 08:30:00'],
            'weeks'                            => ['2026-12-28 00:00:00', 'week', 2, null, '2027-01-11 00:00:00'],
            'days'                             => ['2026-12-31 23:00:00', 'day', 1, null, '2027-01-01 23:00:00'],
        ];
    }

    #[DataProvider('intervals')]
    public function testAddIntervalKeepsBillingDay(string $from, string $unit, int $count, ?int $anchor, string $expected): void
    {
        self::assertSame($expected, PlanTerms::addInterval(self::at($from), $unit, $count, $anchor)->format('Y-m-d H:i:s'));
    }

    public function testRejectsBadIntervals(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PlanTerms::addInterval(self::at('2026-01-01'), 'fortnight', 1);
    }

    private static function terms(PlanType $type, ?string $unit = null, int $count = 1, ?int $duration = null, bool $lifetime = false, string $price = '299.00', int $trial = 0): PlanTerms
    {
        return new PlanTerms(7, 'Gold', $type, $unit, $count, $duration, $trial, $lifetime, Money::of($price, 'THB'));
    }

    public function testPeriodEndPerPlanType(): void
    {
        $start = self::at('2026-01-31 12:00:00');

        self::assertSame('2026-02-28 12:00:00', self::terms(PlanType::Monthly, 'month')->periodEnd($start)?->format('Y-m-d H:i:s'));
        self::assertSame('2026-03-02 12:00:00', self::terms(PlanType::OneTime, null, 1, 30)->periodEnd($start)?->format('Y-m-d H:i:s'));
        self::assertNull(self::terms(PlanType::Lifetime, null, 1, null, true)->periodEnd($start));
        self::assertNull(self::terms(PlanType::Free, null, 1, null, false, '0.00')->periodEnd($start));

        self::assertTrue(self::terms(PlanType::Monthly, 'month')->isRecurring());
        self::assertTrue(self::terms(PlanType::Monthly, 'month')->isRenewable());
        self::assertTrue(self::terms(PlanType::OneTime, null, 1, 30)->isRenewable());
        self::assertFalse(self::terms(PlanType::OneTime, null, 1, 30)->isRecurring());
        self::assertFalse(self::terms(PlanType::Lifetime, null, 1, null, true)->isRenewable());
        self::assertFalse(self::terms(PlanType::Free, null, 1, null, false, '0.00')->isRenewable());
    }

    public function testTermsFromOrderItemUseTheSnapshotNotThePlan(): void
    {
        $item = (object) [
            'plan_id' => 3, 'plan_title' => 'Gold (2026 price)', 'plan_type' => 'monthly', 'interval_unit' => 'month',
            'interval_count' => 1, 'duration_days' => null, 'trial_days' => 0, 'is_lifetime' => 0,
            'unit_price' => '199.00', 'currency' => 'THB',
        ];
        $terms = PlanTerms::fromOrderItem($item);

        self::assertSame(3, $terms->planId);
        self::assertSame('Gold (2026 price)', $terms->title);
        self::assertSame('199.00', $terms->price->toDecimal());
    }

    public function testProrationCreditsOnlyUnusedTimeRoundedDown(): void
    {
        $paid  = Money::of('300.00', 'THB');
        $start = self::at('2026-01-01 00:00:00');
        $end   = self::at('2026-01-31 00:00:00'); // 30 days

        self::assertSame('200.00', Proration::credit($paid, $start, $end, self::at('2026-01-11 00:00:00'))->toDecimal());
        self::assertSame('300.00', Proration::credit($paid, $start, $end, self::at('2025-12-01 00:00:00'))->toDecimal(), 'capped at the full period');
        self::assertSame('0.00', Proration::credit($paid, $start, $end, $end)->toDecimal());
        self::assertSame('0.00', Proration::credit(Money::zero('THB'), $start, $end, self::at('2026-01-11'))->toDecimal());
        // 1/3 of 100.00 = 33.333.. -> 33.33 (never rounds up)
        self::assertSame('33.33', Proration::credit(Money::of('100.00', 'THB'), self::at('2026-01-01'), self::at('2026-01-04'), self::at('2026-01-03'))->toDecimal());
    }

    /** @param array<string, mixed> $overrides */
    private static function coupon(array $overrides = []): object
    {
        return (object) ($overrides + [
            'id' => 1, 'code' => 'SAVE10', 'state' => 1, 'discount_type' => 'percent', 'discount_value' => '10.0000',
            'currency' => null, 'starts_at' => null, 'ends_at' => null, 'usage_limit' => null, 'usage_count' => 0,
            'per_member_limit' => null, 'min_order_amount' => null, 'plan_ids' => null,
        ]);
    }

    public function testCouponDiscounts(): void
    {
        $now = self::at('2026-06-01 00:00:00');
        $sub = Money::of('299.00', 'THB');

        self::assertSame('29.90', CouponRule::discount(self::coupon(), $sub, 1, $now, 0)->toDecimal());
        self::assertSame('37.38', CouponRule::discount(self::coupon(['discount_value' => '12.5000']), $sub, 1, $now, 0)->toDecimal(), 'half-up');
        self::assertSame('50.00', CouponRule::discount(self::coupon(['discount_type' => 'fixed', 'discount_value' => '50.0000', 'currency' => 'THB']), $sub, 1, $now, 0)->toDecimal());
        self::assertSame('299.00', CouponRule::discount(self::coupon(['discount_type' => 'fixed', 'discount_value' => '500.0000', 'currency' => 'THB']), $sub, 1, $now, 0)->toDecimal(), 'never more than the order');
        self::assertSame('299.00', CouponRule::discount(self::coupon(['discount_value' => '100.0000']), $sub, 1, $now, 0)->toDecimal());
        self::assertSame('29.90', CouponRule::discount(self::coupon(['plan_ids' => '[1,2]']), $sub, 2, $now, 0)->toDecimal());
    }

    /** @return array<string, array{array<string, mixed>, int, string}> */
    public static function rejectedCoupons(): array
    {
        return [
            'unpublished'      => [['state' => 0], 0, 'COM_JSM_COUPON_INVALID'],
            'not started'      => [['starts_at' => '2026-07-01 00:00:00'], 0, 'COM_JSM_COUPON_NOT_STARTED'],
            'expired'          => [['ends_at' => '2026-06-01 00:00:00'], 0, 'COM_JSM_COUPON_EXPIRED'],
            'used up'          => [['usage_limit' => 5, 'usage_count' => 5], 0, 'COM_JSM_COUPON_USED_UP'],
            'member limit'     => [['per_member_limit' => 1], 1, 'COM_JSM_COUPON_MEMBER_LIMIT'],
            'other plan'       => [['plan_ids' => '[2,3]'], 0, 'COM_JSM_COUPON_NOT_FOR_PLAN'],
            'below minimum'    => [['min_order_amount' => '300.00'], 0, 'COM_JSM_COUPON_MIN_AMOUNT'],
            'wrong currency'   => [['discount_type' => 'fixed', 'discount_value' => '10.0000', 'currency' => 'USD'], 0, 'COM_JSM_COUPON_CURRENCY'],
            'unknown type'     => [['discount_type' => 'bogo'], 0, 'COM_JSM_COUPON_INVALID'],
        ];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('rejectedCoupons')]
    public function testCouponRejections(array $overrides, int $memberUses, string $key): void
    {
        try {
            CouponRule::discount(self::coupon($overrides), Money::of('299.00', 'THB'), 1, self::at('2026-06-01 00:00:00'), $memberUses);
            self::fail('Coupon should have been rejected');
        } catch (ValidationException $e) {
            self::assertSame(['coupon_code' => $key], $e->errors);
        }
    }

    public function testCouponDefinitionNormalises(): void
    {
        $out = CouponDefinition::normalise([
            'code' => ' summer-26 ', 'discount_type' => 'percent', 'discount_value' => '15.5', 'currency' => 'USD',
            'starts_at' => '2026-06-01 00:00:00', 'ends_at' => '', 'usage_limit' => '100', 'per_member_limit' => '',
            'min_order_amount' => '100', 'plan_ids' => ['3', '1', '3', 'x'], 'state' => '1',
        ]);

        self::assertSame('SUMMER-26', $out['code']);
        self::assertNull($out['currency'], 'percent coupons carry no currency');
        self::assertNull($out['ends_at']);
        self::assertSame(100, $out['usage_limit']);
        self::assertNull($out['per_member_limit']);
        self::assertSame('100.00', $out['min_order_amount']);
        self::assertSame('[1,3]', $out['plan_ids']);

        $fixed = CouponDefinition::normalise(['code' => 'FLAT50', 'discount_type' => 'fixed', 'discount_value' => '50', 'currency' => 'thb']);
        self::assertSame('50.00', $fixed['discount_value']);
        self::assertSame('THB', $fixed['currency']);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidCouponInput(): array
    {
        $base = ['code' => 'OK10', 'discount_type' => 'percent', 'discount_value' => '10'];

        return [
            'short code'        => [['code' => 'AB'] + $base, 'code'],
            'code with spaces'  => [['code' => 'A B C'] + $base, 'code'],
            'percent over 100'  => [['discount_value' => '100.01'] + $base, 'discount_value'],
            'percent zero'      => [['discount_value' => '0'] + $base, 'discount_value'],
            'percent as float'  => [['discount_value' => '1e2'] + $base, 'discount_value'],
            'fixed no currency' => [['discount_type' => 'fixed', 'discount_value' => '10'] + $base, 'currency'],
            'fixed 3 decimals'  => [['discount_type' => 'fixed', 'discount_value' => '10.005', 'currency' => 'THB'] + $base, 'discount_value'],
            'unknown type'      => [['discount_type' => 'free'] + $base, 'discount_type'],
            'end before start'  => [['starts_at' => '2026-06-02', 'ends_at' => '2026-06-01'] + $base, 'ends_at'],
            'bad date'          => [['starts_at' => '31/12/2026'] + $base, 'starts_at'],
            'negative limit'    => [['usage_limit' => '-1'] + $base, 'usage_limit'],
            'negative minimum'  => [['min_order_amount' => '-5'] + $base, 'min_order_amount'],
        ];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidCouponInput')]
    public function testCouponDefinitionRejects(array $input, string $field): void
    {
        try {
            CouponDefinition::normalise($input);
            self::fail('Input should have been rejected');
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->errors);
        }
    }

    public function testSettingsAreClamped(): void
    {
        $s = Settings::fromArray([
            'default_currency' => 'bad!', 'grace_days' => -4, 'order_expiry_hours' => 0,
            'order_number_prefix' => 'jsm', 'renewal_lead_days' => 999, 'max_renewal_attempts' => 0,
        ]);

        self::assertSame('THB', $s->defaultCurrency);
        self::assertSame(0, $s->graceDays);
        self::assertSame(1, $s->orderExpiryHours);
        self::assertSame('JSM', $s->orderPrefix);
        self::assertSame(60, $s->renewalLeadDays);
        self::assertSame(1, $s->maxRenewalAttempts);
    }

    public function testOnlyPaidStatesAreEntitled(): void
    {
        self::assertFalse(SubscriptionStatus::Pending->isEntitled(), 'a pending (unpaid) subscription grants nothing');
        self::assertFalse(SubscriptionStatus::Pending->canTransitionTo(SubscriptionStatus::Grace));
        self::assertTrue(SubscriptionStatus::Grace->isEntitled());
        self::assertFalse(SubscriptionStatus::Cancelled->canTransitionTo(SubscriptionStatus::Active));
    }

    private static function fixedTerms(PlanType $type, ?string $unit, int $count, ?int $day, ?int $month): PlanTerms
    {
        return new PlanTerms(7, 'Annual', $type, $unit, $count, null, 0, false, Money::of('999.00', 'THB'), $day, $month);
    }

    /** @return array<string, array{PlanType, string, int, int, int, string, string}> */
    public static function fixedEnds(): array
    {
        return [
            'annual 31 Dec'            => [PlanType::Annual, 'year', 1, 31, 12, '2026-11-15 03:00:00', '2026-12-31 16:59:59'],
            'custom 3 years'           => [PlanType::Custom, 'year', 3, 31, 12, '2026-11-15 03:00:00', '2028-12-31 16:59:59'],
            'renewal from fixed moment' => [PlanType::Annual, 'year', 1, 31, 12, '2026-12-31 16:59:59', '2027-12-31 16:59:59'],
            '30 Sep, passed this year'  => [PlanType::Annual, 'year', 1, 30, 9, '2026-10-05 00:00:00', '2027-09-30 16:59:59'],
            '29 Feb non-leap target'    => [PlanType::Annual, 'year', 1, 29, 2, '2026-03-01 00:00:00', '2027-02-28 16:59:59'],
            '29 Feb leap target'        => [PlanType::Annual, 'year', 1, 29, 2, '2027-03-01 00:00:00', '2028-02-29 16:59:59'],
            'local date already next'   => [PlanType::Annual, 'year', 1, 31, 12, '2026-12-31 17:30:00', '2027-12-31 16:59:59'],
        ];
    }

    #[DataProvider('fixedEnds')]
    public function testFixedEndDate(PlanType $type, string $unit, int $count, int $day, int $month, string $from, string $expected): void
    {
        $terms = self::fixedTerms($type, $unit, $count, $day, $month);
        $zone  = new \DateTimeZone('Asia/Bangkok');

        self::assertTrue($terms->hasFixedEnd());
        self::assertSame($expected, $terms->periodEnd(self::at($from), null, $zone)?->format('Y-m-d H:i:s'));
        self::assertSame('UTC', $terms->fixedEnd(self::at($from), $zone)->format('e'));
        // anchorDay is ignored for fixed plans
        self::assertSame($expected, $terms->periodEnd(self::at($from), 15, $zone)?->format('Y-m-d H:i:s'));
    }

    public function testFixedEndIgnoredForNonYearPlans(): void
    {
        $monthly = self::fixedTerms(PlanType::Monthly, 'month', 1, 31, 12);

        self::assertFalse($monthly->hasFixedEnd());
        self::assertSame('2026-02-28 10:00:00', $monthly->periodEnd(self::at('2026-01-31 10:00:00'), null, new \DateTimeZone('Asia/Bangkok'))?->format('Y-m-d H:i:s'));

        $customMonths = self::fixedTerms(PlanType::Custom, 'month', 12, 31, 12);
        self::assertFalse($customMonths->hasFixedEnd());
        self::assertFalse(self::terms(PlanType::Annual, 'year')->hasFixedEnd());
    }

    public function testFixedEndFromRowAndRejectsBadValues(): void
    {
        $row = (object) [
            'id' => 1, 'title' => 'A', 'price' => '10.00', 'currency' => 'THB', 'plan_type' => 'annual',
            'interval_unit' => 'year', 'interval_count' => 1, 'duration_days' => null, 'trial_days' => 0, 'is_lifetime' => 0,
            'fixed_end_day' => '31', 'fixed_end_month' => '12',
        ];
        self::assertTrue(PlanTerms::fromPlan($row)->hasFixedEnd());

        unset($row->fixed_end_day, $row->fixed_end_month);
        self::assertFalse(PlanTerms::fromPlan($row)->hasFixedEnd());

        $row->fixed_end_day = $row->fixed_end_month = '';
        self::assertNull(PlanTerms::fromPlan($row)->fixedEndMonth);

        $this->expectException(\InvalidArgumentException::class);
        self::fixedTerms(PlanType::Annual, 'year', 1, 1, 13);
    }

    public function testBillingTermsFixedEnd(): void
    {
        $plan = (object) ['plan_type' => 'annual', 'interval_unit' => 'year', 'fixed_end_day' => 31, 'fixed_end_month' => 12];
        self::assertSame(['COM_JSM_TERMS_FIXED_END', [31, 'DECEMBER']], BillingTerms::fixedEnd($plan));

        $plan->plan_type = 'custom';
        $plan->interval_unit = 'month';
        self::assertNull(BillingTerms::fixedEnd($plan));
        self::assertNull(BillingTerms::fixedEnd((object) ['plan_type' => 'annual', 'interval_unit' => 'year']));
        self::assertNull(BillingTerms::fixedEnd((object) ['plan_type' => 'annual', 'interval_unit' => 'year', 'fixed_end_day' => 1, 'fixed_end_month' => 13]));
    }
}
