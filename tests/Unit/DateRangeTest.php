<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use PHPUnit\Framework\TestCase;

final class DateRangeTest extends TestCase
{
    public function testMonthBoundsFollowSiteTimezone(): void
    {
        // 2026-11-30 18:00 UTC is already 1 December in Bangkok (UTC+7).
        $clock = new FrozenClock('2026-11-30 18:00:00');
        $range = DateRange::monthOf($clock->now(), new \DateTimeZone('Asia/Bangkok'));

        self::assertSame('2026-11-30 17:00:00', $range->startDb());
        self::assertSame('2026-12-31 17:00:00', $range->endDb());
    }

    public function testUtcSiteZone(): void
    {
        $range = DateRange::monthOf(new \DateTimeImmutable('2026-02-15 12:00:00', new \DateTimeZone('UTC')), new \DateTimeZone('UTC'));
        self::assertSame('2026-02-01 00:00:00', $range->startDb());
        self::assertSame('2026-03-01 00:00:00', $range->endDb());
    }

    public function testRejectsInvertedRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $now = new \DateTimeImmutable();
        new DateRange($now, $now);
    }

    public function testFrozenClockAlwaysUtc(): void
    {
        $clock = new FrozenClock(new \DateTimeImmutable('2026-01-01 07:00:00', new \DateTimeZone('Asia/Bangkok')));
        self::assertSame('UTC', $clock->now()->getTimezone()->getName());
        self::assertSame('2026-01-01 00:00:00', $clock->now()->format('Y-m-d H:i:s'));
    }
}
