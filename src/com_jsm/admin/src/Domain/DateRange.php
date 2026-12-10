<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Half-open [start, end) range in UTC. Calendar ranges are computed in the site timezone
 * and converted to UTC, so "this month" means the site's month, not the server's.
 */
final class DateRange
{
    public const DB_FORMAT = 'Y-m-d H:i:s';

    public function __construct(public readonly \DateTimeImmutable $start, public readonly \DateTimeImmutable $end)
    {
        if ($end <= $start) {
            throw new \InvalidArgumentException('DateRange end must be after start');
        }
    }

    public static function monthOf(\DateTimeImmutable $instant, \DateTimeZone $siteZone): self
    {
        $local = $instant->setTimezone($siteZone);
        $start = $local->modify('first day of this month')->setTime(0, 0);
        $end   = $start->modify('+1 month');
        $utc   = new \DateTimeZone('UTC');

        return new self($start->setTimezone($utc), $end->setTimezone($utc));
    }

    public function startDb(): string
    {
        return $this->start->setTimezone(new \DateTimeZone('UTC'))->format(self::DB_FORMAT);
    }

    public function endDb(): string
    {
        return $this->end->setTimezone(new \DateTimeZone('UTC'))->format(self::DB_FORMAT);
    }
}
