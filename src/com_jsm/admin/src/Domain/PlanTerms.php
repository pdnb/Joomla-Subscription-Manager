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
        public readonly Money $price
    ) {
        if ($intervalUnit !== null && !\in_array($intervalUnit, self::UNITS, true)) {
            throw new \InvalidArgumentException('Unknown interval unit: ' . $intervalUnit);
        }

        if ($intervalCount < 1) {
            throw new \InvalidArgumentException('Interval count must be positive');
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
            Money::of($price, (string) $row->currency)
        );
    }

    public function isRecurring(): bool
    {
        return !$this->lifetime && $this->type->isRecurring() && $this->intervalUnit !== null;
    }

    /**
     * End of an access period that starts at $from. Null = no end (lifetime, or a free plan without duration).
     * Month and year steps keep the billing day ($anchorDay, default the start day) and clamp it to the
     * length of the target month: 31 Jan -> 28/29 Feb -> 31 Mar.
     */
    public function periodEnd(\DateTimeImmutable $from, ?int $anchorDay = null): ?\DateTimeImmutable
    {
        if ($this->lifetime) {
            return null;
        }

        if ($this->isRecurring()) {
            return self::addInterval($from, (string) $this->intervalUnit, $this->intervalCount, $anchorDay);
        }

        return $this->durationDays === null ? null : $from->modify('+' . $this->durationDays . ' days');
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
