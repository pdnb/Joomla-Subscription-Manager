<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\NotificationEvent;
use Jsm\Component\Jsm\Administrator\Notification\NotificationFormatter;
use Jsm\Component\Jsm\Administrator\Service\NotificationService;
use Jsm\Component\Jsm\Administrator\Service\RenewalService;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use PHPUnit\Framework\TestCase;

/** Phase 6 pure rules: settings parsing, reminder thresholds, back-off, formatting and template registration. */
final class RenewalDomainTest extends TestCase
{
    public function testIntListParsing(): void
    {
        self::assertSame([1, 7], Settings::intList('7, 1', 0, 365, 10));
        self::assertSame([1, 3, 14], Settings::intList('14;3 1,1, x, -2, 999', 1, 365, 10), 'junk, duplicates and out-of-range values are dropped');
        self::assertSame([3, 1, 1], Settings::intList('3,1,1', 1, 30, 10, false), 'retry schedules keep their order');
        self::assertSame([1, 2], Settings::intList('1,2,3', 1, 30, 2));
        self::assertSame([], Settings::intList('', 1, 30, 5));
    }

    public function testRetryDelayRepeatsTheLastValue(): void
    {
        $settings = new Settings('THB', 3, 72, 'JSM', 7, 3, retryDays: [1, 3]);
        self::assertSame([1, 1, 3, 3, 3], [$settings->retryDelayDays(0), $settings->retryDelayDays(1), $settings->retryDelayDays(2), $settings->retryDelayDays(3), $settings->retryDelayDays(9)]);
        self::assertSame(1, (new Settings('THB', 3, 72, 'JSM', 7, 3, retryDays: []))->retryDelayDays(4));
    }

    public function testReminderThresholdSendsOnlyTheNearestReminder(): void
    {
        $t = [7, 1];
        self::assertNull(RenewalService::reminderThreshold(8, $t));
        self::assertSame(7, RenewalService::reminderThreshold(7, $t));
        self::assertSame(7, RenewalService::reminderThreshold(2, $t));
        self::assertSame(1, RenewalService::reminderThreshold(1, $t), 'a late run skips the missed 7-day reminder');
        self::assertSame(1, RenewalService::reminderThreshold(0, $t));
        self::assertNull(RenewalService::reminderThreshold(-1, $t), 'never after the end date');
        self::assertNull(RenewalService::reminderThreshold(3, []));
    }

    public function testBackoffDoublesAndIsCapped(): void
    {
        self::assertSame([5, 10, 20, 40, 1440, 1440], array_map(NotificationService::backoffMinutes(...), [1, 2, 3, 4, 10, 60]));
    }

    public function testFormatterUsesTheRecipientTimeZone(): void
    {
        self::assertSame('2027-01-10 15:00 (UTC+07:00)', NotificationFormatter::date('2027-01-10 08:00:00', 'Asia/Bangkok'));
        self::assertSame('2027-01-10 03:00 (UTC-05:00)', NotificationFormatter::date('2027-01-10 08:00:00', 'America/New_York'));
        self::assertSame('2027-07-10 04:00 (UTC-04:00)', NotificationFormatter::date('2027-07-10 08:00:00', 'America/New_York'), 'daylight saving time');
        self::assertSame('2027-01-10 08:00 (UTC+00:00)', NotificationFormatter::date('2027-01-10 08:00:00', 'Not/AZone'));
        self::assertSame('', NotificationFormatter::date(null, 'UTC'));
        self::assertSame('1,250.00 THB', NotificationFormatter::money('1250', 'THB'));

        $now = new \DateTimeImmutable('2026-12-10 08:00:00', new \DateTimeZone('UTC'));
        self::assertSame([1, 1, 0], [
            NotificationFormatter::daysUntil($now, $now->modify('+1 hour')),
            NotificationFormatter::daysUntil($now, $now->modify('+24 hours')),
            NotificationFormatter::daysUntil($now, $now),
        ]);
        self::assertSame('ab', NotificationFormatter::text("a\x00b", 10));
    }

    public function testEveryEventHasARegisteredTemplateWithItsTags(): void
    {
        // The installer is an anonymous class on Joomla CMS interfaces, so its constants are read from the source.
        $script    = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/com_jsm/script.php');
        $templates = self::constant($script, 'TEMPLATES');
        $common    = self::constant($script, 'COMMON_TAGS');

        self::assertSame(array_map(static fn (NotificationEvent $e): string => $e->value, NotificationEvent::cases()), array_keys($templates));

        $ini = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/com_jsm/admin/language/en-GB/com_jsm.ini');

        foreach (NotificationEvent::cases() as $event) {
            self::assertSame(array_merge($common, $templates[$event->value]), $event->tags(), $event->value);
            self::assertSame('com_jsm.' . $event->value, $event->templateId());

            foreach (['SUBJECT', 'BODY'] as $part) {
                preg_match('/^' . $event->languageKey($part) . '="(.*)"$/m', $ini, $m);
                self::assertNotEmpty($m, $event->languageKey($part));
                preg_match_all('/\{([A-Z_]+)\}/', $m[1], $used);

                foreach ($used[1] as $tag) {
                    self::assertContains(strtolower($tag), $event->tags(), $event->value . ' uses {' . $tag . '} which is not one of its tags');
                }
            }
        }

        self::assertTrue(NotificationEvent::NewSubscription->toAdministrators());
        self::assertFalse(NotificationEvent::PaymentFailed->toAdministrators());
    }

    /** @return array<mixed> a literal array constant of the installer script */
    private static function constant(string $source, string $name): array
    {
        self::assertSame(1, preg_match('/private const ' . $name . ' = (\[.*?\]);/s', $source, $m), $name);

        return eval('return ' . $m[1] . ';');
    }
}
