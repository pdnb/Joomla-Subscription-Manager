<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Immutable commercial terms of a plan at one moment: built from a live plan row when an order is created,
 * and from the order item snapshot afterwards, so later plan edits never change what was sold.
 */
final class PlanTerms
{
    private const UNITS = ['day', 'week', 'month', 'year'];

    public function __construct(
        public readonly int $planId,
        public readonly string $title,
        public readonly PlanType $type,
        public readonly ?string $intervalUnit,
        public readonly int $intervalCount,
        public readonly ?int $durationDays,
        public readonly int $trialDays,
        public readonly bool $lifetime,
        public readonly Money $price,
        public readonly ?int $fixedEndDay = null,
        public readonly ?int $fixedEndMonth = null
    ) {
        if ($intervalUnit !== null && !\in_array($intervalUnit, self::UNITS, true)) {
            throw new \InvalidArgumentException('Unknown interval unit: ' . $intervalUnit);
        }

        if ($intervalCount < 1) {
            throw new \InvalidArgumentException('Interval count must be positive');
        }

        if (($fixedEndDay === null) !== ($fixedEndMonth === null)) {
            throw new \InvalidArgumentException('Fixed end needs both day and month');
        }

        if ($fixedEndMonth !== null && ($fixedEndMonth < 1 || $fixedEndMonth > 12 || $fixedEndDay < 1 || $fixedEndDay > 31)) {
            throw new \InvalidArgumentException('Fixed end day/month out of range');
        }
    }

    /** From a #__jsm_plans row. */
    public static function fromPlan(object $plan): self
    {
        return self::build($plan, (int) $plan->id, (string) $plan->title, (string) $plan->price);
    }

    /** From a #__jsm_order_items row (the price snapshot). */
    public static function fromOrderItem(object $item): self
    {
        return self::build($item, (int) $item->plan_id, (string) $item->plan_title, (string) $item->unit_price);
    }

    private static function build(object $row, int $planId, string $title, string $price): self
    {
        $type = PlanType::tryFrom((string) $row->plan_type)
            ?? throw new \InvalidArgumentException('Unknown plan type: ' . $row->plan_type);

        return new self(
            $planId,
            $title,
            $type,
            $row->interval_unit === null || $row->interval_unit === '' ? null : (string) $row->interval_unit,
            max(1, (int) $row->interval_count),
            $row->duration_days === null ? null : (int) $row->duration_days,
            (int) $row->trial_days,
            (bool) (int) $row->is_lifetime,
            Money::of($price, (string) $row->currency),
            self::optionalSmallInt($row->fixed_end_day ?? null),
            self::optionalSmallInt($row->fixed_end_month ?? null)
        );
    }

    private static function optionalSmallInt(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    /** Fixed expiry date applies: both day and month set on a recurring year-based plan. */
    public function hasFixedEnd(): bool
    {
        return $this->fixedEndDay !== null
            && $this->fixedEndMonth !== null
            && $this->isRecurring()
            && PlanDefinition::isYearBased($this->type, $this->intervalUnit);
    }

    public function isRecurring(): bool
    {
        return !$this->lifetime && $this->type->isRecurring() && $this->intervalUnit !== null;
    }

    /**
     * End of an access period that starts at $from. Null = no end (lifetime, or a free plan without duration).
     * Month and year steps keep the billing day ($anchorDay, default the start day) and clamp it to the
     * length of the target month: 31 Jan -> 28/29 Feb -> 31 Mar.
     * Plans with a fixed end date (hasFixedEnd) ignore $anchorDay and end on that day in $zone (default UTC),
     * see fixedEnd().
     */
    public function periodEnd(\DateTimeImmutable $from, ?int $anchorDay = null, ?\DateTimeZone $zone = null): ?\DateTimeImmutable
    {
        if ($this->lifetime) {
            return null;
        }

        if ($this->hasFixedEnd()) {
            return $this->fixedEnd($from, $zone ?? new \DateTimeZone('UTC'));
        }

        if ($this->isRecurring()) {
            return self::addInterval($from, (string) $this->intervalUnit, $this->intervalCount, $anchorDay);
        }

        return $this->durationDays === null ? null : $from->modify('+' . $this->durationDays . ' days');
    }

    /**
     * End of a term on a fixed calendar date (J3 rule). A fresh term ends at 23:59:59 (in $zone) on the next
     * configured day/month that has not yet passed, plus (N - 1) years for an N-year plan. Renewing from an end
     * date that is itself the fixed moment is not "not yet passed", so it rolls to the next year and gives N full
     * years. The day is clamped per target year from the configured day (29 Feb -> 28 Feb in non-leap years).
     * Returns UTC.
     */
    public function fixedEnd(\DateTimeImmutable $from, \DateTimeZone $zone): \DateTimeImmutable
    {
        if ($this->fixedEndDay === null || $this->fixedEndMonth === null) {
            throw new \LogicException('Plan has no fixed end date');
        }

        $local = $from->setTimezone($zone);
        $year  = (int) $local->format('Y');
        $at    = fn (int $y): \DateTimeImmutable => $local->setDate(
            $y,
            $this->fixedEndMonth,
            min($this->fixedEndDay, (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $this->fixedEndMonth)))->format('t'))
        )->setTime(23, 59, 59);

        if ($at($year) <= $local) {
            $year++;
        }

        return $at($year + $this->intervalCount - 1)->setTimezone(new \DateTimeZone('UTC'));
    }

    /** A plan that can be extended by another paid (or free) period. */
    public function isRenewable(): bool
    {
        return !$this->lifetime && ($this->isRecurring() || $this->durationDays !== null);
    }

    public static function addInterval(\DateTimeImmutable $from, string $unit, int $count, ?int $anchorDay = null): \DateTimeImmutable
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('Interval count must be positive');
        }

        if ($unit === 'day' || $unit === 'week') {
            return $from->modify('+' . ($unit === 'week' ? $count * 7 : $count) . ' days');
        }

        if ($unit !== 'month' && $unit !== 'year') {
            throw new \InvalidArgumentException('Unknown interval unit: ' . $unit);
        }

        $months = $unit === 'year' ? $count * 12 : $count;
        $year   = (int) $from->format('Y');
        $month  = (int) $from->format('n') + $months;
        $year  += intdiv($month - 1, 12);
        $month  = ($month - 1) % 12 + 1;
        $day    = $anchorDay ?? (int) $from->format('j');
        $last   = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');

        return $from->setDate($year, $month, min(max(1, $day), $last));
    }
}
