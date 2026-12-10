<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\BillingTerms;
use Jsm\Component\Jsm\Administrator\Domain\CsvCell;
use Jsm\Component\Jsm\Administrator\Domain\MemberProfile;
use Jsm\Component\Jsm\Administrator\Domain\MemberStatus;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use PHPUnit\Framework\TestCase;

final class MemberDomainTest extends TestCase
{
    public function testProfileWhitelistDropsPrivilegedKeys(): void
    {
        $out = MemberProfile::normalise([
            'phone' => '+66 81-234-5678', 'country' => 'th', 'company' => ' ACME ',
            'status' => 'active', 'user_id' => 999, 'suspend_reason' => 'x', 'notes' => 'admin only',
        ]);

        self::assertSame(MemberProfile::FIELDS, array_keys($out));
        self::assertSame('TH', $out['country']);
        self::assertSame('ACME', $out['company']);
        self::assertNull($out['tax_id']);
        self::assertArrayNotHasKey('notes', $out);
        self::assertArrayHasKey('notes', MemberProfile::normalise(['notes' => 'n'], true));
    }

    public function testProfileValidation(): void
    {
        try {
            MemberProfile::normalise(['phone' => 'call me', 'tax_id' => '12', 'country' => 'THA', 'postcode' => '<script>']);
            self::fail('expected exception');
        } catch (ValidationException $e) {
            self::assertSame(['phone', 'tax_id', 'postcode', 'country'], array_keys($e->errors));
        }
    }

    public function testMemberStatusTransitions(): void
    {
        self::assertTrue(MemberStatus::Active->canTransitionTo(MemberStatus::Suspended));
        self::assertTrue(MemberStatus::Suspended->canTransitionTo(MemberStatus::Active));
        self::assertFalse(MemberStatus::Active->canTransitionTo(MemberStatus::Active));
        self::assertFalse(MemberStatus::Suspended->canTransitionTo(MemberStatus::Suspended));
        self::assertFalse(MemberStatus::UserDeleted->canTransitionTo(MemberStatus::Active));
    }

    public function testCsvFormulaInjectionNeutralised(): void
    {
        self::assertSame("'=HYPERLINK(\"http://x\")", CsvCell::safe('=HYPERLINK("http://x")'));
        self::assertSame("'+1", CsvCell::safe('+1'));
        self::assertSame("'-2", CsvCell::safe('-2'));
        self::assertSame("'@SUM(A1)", CsvCell::safe('@SUM(A1)'));
        self::assertSame('สมชาย', CsvCell::safe('สมชาย'));
        self::assertSame("1,\"a,b\",'=1+1\n", CsvCell::line([1, 'a,b', '=1+1']));
    }

    public function testBillingTerms(): void
    {
        $p = static fn (array $a): object => (object) ($a + ['duration_days' => null, 'interval_unit' => null, 'interval_count' => 1]);

        self::assertSame(['COM_JSM_TERMS_EVERY_MONTH', []], BillingTerms::describe($p(['plan_type' => 'monthly', 'interval_unit' => 'month'])));
        self::assertSame(['COM_JSM_TERMS_EVERY_N_MONTHS', [3]], BillingTerms::describe($p(['plan_type' => 'quarterly', 'interval_unit' => 'month', 'interval_count' => 3])));
        self::assertSame(['COM_JSM_TERMS_EVERY_N_WEEKS', [2]], BillingTerms::describe($p(['plan_type' => 'custom', 'interval_unit' => 'week', 'interval_count' => 2])));
        self::assertSame(['COM_JSM_TERMS_LIFETIME', []], BillingTerms::describe($p(['plan_type' => 'lifetime'])));
        self::assertSame(['COM_JSM_TERMS_ONE_TIME_DAYS', [30]], BillingTerms::describe($p(['plan_type' => 'one_time', 'duration_days' => 30])));
        self::assertSame(['COM_JSM_TERMS_FREE', []], BillingTerms::describe($p(['plan_type' => 'free'])));
    }
}
