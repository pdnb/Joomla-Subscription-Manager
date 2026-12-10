<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** Credit for the unused part of a paid period, used when a member moves to another plan mid-term. */
final class Proration
{
    /**
     * Value of the remaining time of [$start, $end) at $now, rounded down to the minor unit so the member is
     * never credited more than they paid. Zero outside the period.
     */
    public static function credit(Money $paid, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $now): Money
    {
        $total     = $end->getTimestamp() - $start->getTimestamp();
        $remaining = $end->getTimestamp() - $now->getTimestamp();

        if ($total <= 0 || $remaining <= 0 || $paid->minor <= 0) {
            return Money::zero($paid->currency);
        }

        $remaining = min($remaining, $total);

        // intdiv on integers: no float rounding. minor (<= 10^15) * seconds (< 2^32) fits in 64-bit only for
        // realistic amounts, so guard against overflow explicitly.
        if ($paid->minor > intdiv(PHP_INT_MAX, $remaining)) {
            throw new \OverflowException('Amount too large to prorate');
        }

        return Money::ofMinor(intdiv($paid->minor * $remaining, $total), $paid->currency);
    }
}
