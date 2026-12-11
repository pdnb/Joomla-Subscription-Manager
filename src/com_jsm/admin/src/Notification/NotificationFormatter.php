<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Notification;

use Jsm\Component\Jsm\Administrator\Domain\DateRange;

/** Pure formatting of tag values; kept apart so it can be unit tested without Joomla. */
final class NotificationFormatter
{
    /**
     * A UTC database datetime shown in the recipient's time zone with its offset, e.g. "2026-12-31 23:59 (UTC+07:00)".
     * Invalid zones fall back to UTC; empty input gives an empty string.
     */
    public static function date(?string $utc, string $timezone): string
    {
        if ($utc === null || trim($utc) === '') {
            return '';
        }

        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Exception) {
            $zone = new \DateTimeZone('UTC');
        }

        $date = \DateTimeImmutable::createFromFormat(DateRange::DB_FORMAT, $utc, new \DateTimeZone('UTC'));

        if ($date === false) {
            return '';
        }

        $local = $date->setTimezone($zone);

        return $local->format('Y-m-d H:i') . ' (UTC' . $local->format('P') . ')';
    }

    /** "1,250.00 THB" */
    public static function money(string $decimal, string $currency): string
    {
        return number_format((float) $decimal, 2, '.', ',') . ' ' . $currency;
    }

    /** Whole days from $now until $until, rounded up (a reminder 6.5 days ahead says 7). */
    public static function daysUntil(\DateTimeImmutable $now, \DateTimeImmutable $until): int
    {
        $seconds = $until->getTimestamp() - $now->getTimestamp();

        return $seconds <= 0 ? 0 : (int) ceil($seconds / 86400);
    }

    /** Plain single-line text of limited length for a tag value. */
    public static function text(?string $value, int $max = 255): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)) ?? '');

        return mb_substr($value, 0, $max);
    }
}
