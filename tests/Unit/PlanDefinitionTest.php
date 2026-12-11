<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\PlanDefinition;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlanDefinitionTest extends TestCase
{
    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-10 08:00:00', new \DateTimeZone('UTC'));
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    private static function ok(array $in): array
    {
        return PlanDefinition::normalise($in + ['title' => 'Gold'], 'THB', self::now());
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,string>
     */
    private static function errors(array $in): array
    {
        try {
            PlanDefinition::normalise($in, 'THB', self::now());
        } catch (ValidationException $e) {
            return $e->errors;
        }

        self::fail('Expected ValidationException');
    }

    public function testPresetIntervalsOverrideInput(): void
    {
        $p = self::ok(['plan_type' => 'quarterly', 'price' => '900', 'interval_unit' => 'day', 'interval_count' => 7, 'duration_days' => 5]);
        self::assertSame(['month', 3, null], [$p['interval_unit'], $p['interval_count'], $p['duration_days']]);
        self::assertSame('900.00', $p['price']);
        self::assertSame('THB', $p['currency']);
        self::assertSame(1, $p['allow_auto_renew']);
    }

    public function testCustomIntervalRequiresUnitAndCount(): void
    {
        $p = self::ok(['plan_type' => 'custom', 'price' => '10', 'interval_unit' => 'week', 'interval_count' => 2]);
        self::assertSame(['week', 2], [$p['interval_unit'], $p['interval_count']]);

        $e = self::errors(['title' => 'X', 'plan_type' => 'custom', 'price' => '10', 'interval_unit' => 'fortnight', 'interval_count' => 0]);
        self::assertArrayHasKey('interval_unit', $e);
        self::assertArrayHasKey('interval_count', $e);
    }

    public function testLifetimeAndOneTime(): void
    {
        $l = self::ok(['plan_type' => 'lifetime', 'price' => '4999', 'trial_days' => 7, 'allow_auto_renew' => 1]);
        self::assertSame([1, null, null, 0, 0], [$l['is_lifetime'], $l['interval_unit'], $l['duration_days'], $l['trial_days'], $l['allow_auto_renew']]);

        $o = self::ok(['plan_type' => 'one_time', 'price' => '199', 'duration_days' => 30]);
        self::assertSame([null, 30, 0], [$o['interval_unit'], $o['duration_days'], $o['is_lifetime']]);

        self::assertArrayHasKey('duration_days', self::errors(['title' => 'X', 'plan_type' => 'one_time', 'price' => '199']));
    }

    public function testPriceRules(): void
    {
        self::assertSame('COM_JSM_ERROR_PLAN_FREE_MUST_BE_ZERO', self::errors(['title' => 'X', 'plan_type' => 'free', 'price' => '1'])['price']);
        self::assertSame('COM_JSM_ERROR_PLAN_PRICE_REQUIRED', self::errors(['title' => 'X', 'plan_type' => 'monthly', 'price' => '0'])['price']);
        self::assertSame('COM_JSM_ERROR_PLAN_PRICE_NEGATIVE', self::errors(['title' => 'X', 'plan_type' => 'monthly', 'price' => '-5'])['price']);
        self::assertSame('COM_JSM_ERROR_PLAN_PRICE_INVALID', self::errors(['title' => 'X', 'plan_type' => 'monthly', 'price' => '1.999'])['price']);
        self::assertSame('COM_JSM_ERROR_PLAN_CURRENCY_INVALID', self::errors(['title' => 'X', 'plan_type' => 'monthly', 'price' => '1', 'currency' => 'BAHT'])['currency']);
        self::assertSame('0.00', self::ok(['plan_type' => 'free', 'price' => ''])['price']);
    }

    /** @return iterable<array{array<string,mixed>, string}> */
    public static function invalidInputs(): iterable
    {
        yield [['title' => '', 'plan_type' => 'monthly', 'price' => '1'], 'title'];
        yield [['title' => str_repeat('a', 256), 'plan_type' => 'monthly', 'price' => '1'], 'title'];
        yield [['title' => 'X', 'plan_type' => 'weekly', 'price' => '1'], 'plan_type'];
        yield [['title' => 'X', 'plan_type' => 'monthly', 'price' => '1', 'trial_days' => 400], 'trial_days'];
        yield [['title' => 'X', 'plan_type' => 'monthly', 'price' => '1', 'grace_days' => -1], 'grace_days'];
        yield [['title' => 'X', 'plan_type' => 'monthly', 'price' => '1', 'state' => 5], 'state'];
        yield [['title' => 'X', 'plan_type' => 'monthly', 'price' => '1', 'access' => 0], 'access'];
        yield [['title' => 'X', 'plan_type' => 'monthly', 'price' => '1', 'language' => 'thai'], 'language'];
        yield [['title' => 'X', 'plan_type' => 'monthly', 'price' => '1', 'features' => [['title' => '', 'description' => 'only desc']]], 'features'];
    }

    /** @param array<string,mixed> $in */
    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidInput(array $in, string $field): void
    {
        self::assertArrayHasKey($field, self::errors($in));
    }

    public function testFeaturesSkipEmptyRowsAndLimit(): void
    {
        $p = self::ok(['plan_type' => 'monthly', 'price' => '1', 'features' => [
            'features0' => ['title' => ' HD video ', 'description' => ''],
            'features1' => ['title' => '', 'description' => ''],
            'features2' => ['title' => 'Downloads', 'description' => 'Unlimited'],
        ]]);
        self::assertSame([['title' => 'HD video', 'description' => ''], ['title' => 'Downloads', 'description' => 'Unlimited']], $p['features']);

        $many = array_fill(0, 51, ['title' => 'f', 'description' => '']);
        self::assertArrayHasKey('features', self::errors(['title' => 'X', 'plan_type' => 'monthly', 'price' => '1', 'features' => $many]));
    }

    public function testAliasGeneration(): void
    {
        self::assertSame('gold-plan-2026', self::ok(['title' => 'Gold Plan 2026!', 'plan_type' => 'monthly', 'price' => '1'])['alias']);
        self::assertSame('custom-alias', self::ok(['alias' => 'Custom Alias', 'plan_type' => 'monthly', 'price' => '1'])['alias']);
        self::assertSame('plan-20261210080000', self::ok(['title' => 'แพ็กเกจทอง', 'plan_type' => 'monthly', 'price' => '1'])['alias']);
    }

    public function testFixedEndAcceptedForYearBasedPlans(): void
    {
        $r = self::ok(['plan_type' => 'annual', 'price' => '1', 'fixed_end_month' => '12', 'fixed_end_day' => '31']);
        self::assertSame([12, 31], [$r['fixed_end_month'], $r['fixed_end_day']]);

        $r = self::ok(['plan_type' => 'annual', 'price' => '1', 'fixed_end_month' => 2, 'fixed_end_day' => 29]);
        self::assertSame([2, 29], [$r['fixed_end_month'], $r['fixed_end_day']]);

        $r = self::ok(['plan_type' => 'custom', 'interval_unit' => 'year', 'interval_count' => 3, 'price' => '1', 'fixed_end_month' => 9, 'fixed_end_day' => 30]);
        self::assertSame([9, 30], [$r['fixed_end_month'], $r['fixed_end_day']]);
    }

    public function testFixedEndDefaultsAndIgnoredCases(): void
    {
        $r = self::ok(['plan_type' => 'annual', 'price' => '1', 'fixed_end_month' => 12, 'fixed_end_day' => '']);
        self::assertSame(31, $r['fixed_end_day']);

        $r = self::ok(['plan_type' => 'annual', 'price' => '1', 'fixed_end_month' => '', 'fixed_end_day' => 31]);
        self::assertSame([null, null], [$r['fixed_end_month'], $r['fixed_end_day']]);

        $r = self::ok(['plan_type' => 'monthly', 'price' => '1', 'fixed_end_month' => 12, 'fixed_end_day' => 31]);
        self::assertSame([null, null], [$r['fixed_end_month'], $r['fixed_end_day']]);

        $r = self::ok(['plan_type' => 'custom', 'interval_unit' => 'month', 'interval_count' => 12, 'price' => '1', 'fixed_end_month' => 12, 'fixed_end_day' => 31]);
        self::assertSame([null, null], [$r['fixed_end_month'], $r['fixed_end_day']]);
    }

    public function testFixedEndRejectsInvalidDates(): void
    {
        self::assertArrayHasKey('fixed_end_month', self::errors(['title' => 'X', 'plan_type' => 'annual', 'price' => '1', 'fixed_end_month' => 13, 'fixed_end_day' => 1]));
        self::assertArrayHasKey('fixed_end_day', self::errors(['title' => 'X', 'plan_type' => 'annual', 'price' => '1', 'fixed_end_month' => 4, 'fixed_end_day' => 31]));
        self::assertArrayHasKey('fixed_end_day', self::errors(['title' => 'X', 'plan_type' => 'annual', 'price' => '1', 'fixed_end_month' => 2, 'fixed_end_day' => 30]));
    }
}
