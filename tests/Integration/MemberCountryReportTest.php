<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\CsvCell;
use Jsm\Component\Jsm\Administrator\Service\ReportService;

/**
 * Members by country and type. The database is fresh for this class; the fixture is built once. Plans R (category
 * Regular), S (Student) and X (no category); members by number:
 *
 *  1 R "Thailand"; 2 S in grace "TH"; 3 R, then S ending later, "Japan"; 4 R expired; 5 R, account suspended;
 *  6 X lifetime, then R; 7 R "Iran, Islamic Republic of"; 8 S with a formula as country; 9 R no value;
 *  10 R never paid; 11 R with values under other fields only; 12 account of a deleted user;
 *  13 R expired, then S never paid.
 */
final class MemberCountryReportTest extends BillingTestCase
{
    private const FORMULA = '=HYPERLINK("http://evil.test")';

    /** @var array<int, int> member number => member id */
    private static array $members = [];

    /** @var array<string, int> */
    private static array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$members === []) {
            $this->fixture();
        }
    }

    private static function field(string $context, string $name, int $state = 1): int
    {
        return self::insert('#__fields', ['context' => $context, 'name' => $name, 'state' => $state]);
    }

    private static function fieldValue(int $fieldId, int $userId, string $value): void
    {
        self::$db->setQuery('INSERT INTO jt_fields_values (field_id, item_id, value) VALUES (' . $fieldId . ', ' . self::$db->quote((string) $userId) . ', ' . self::$db->quote($value) . ')')->execute();
    }

    private function subscribe(int $userId, int $planId, bool $paid = true): int
    {
        $order = $this->services->checkout()->placeOrder(self::buyer($userId), $planId, '', false);

        if ($paid) {
            $this->pay($order);
        }

        $this->clock->advance('+1 day');

        return (int) $this->order($order)->subscription_id;
    }

    private static function setStatus(int $subscriptionId, string $status): void
    {
        self::$db->setQuery('UPDATE jt_jsm_subscriptions SET status = ' . self::$db->quote($status) . ' WHERE id = ' . $subscriptionId)->execute();
    }

    private function fixture(): void
    {
        $regular = self::insert('#__categories', ['title' => 'Regular', 'extension' => 'com_jsm']);
        $student = self::insert('#__categories', ['title' => 'Student', 'extension' => 'com_jsm']);
        $r       = self::plan(['title' => 'R', 'catid' => $regular]);
        $s       = self::plan(['title' => 'S', 'catid' => $student]);
        $x       = self::plan(['title' => 'X', 'catid' => 0, 'plan_type' => 'lifetime', 'interval_unit' => null, 'is_lifetime' => 1, 'allow_auto_renew' => 0]);

        $country = self::field('com_users.user', 'country_of_citizenship');
        $article = self::field('com_content.article', 'country_of_citizenship');
        $old     = self::field('com_users.user', 'country_of_citizenship_old', 0);

        $values = [1 => 'Thailand', 2 => 'TH', 3 => 'Japan', 4 => 'Japan', 5 => 'Japan', 6 => '  japan ', 7 => 'Iran, Islamic  Republic of', 8 => self::FORMULA, 10 => 'Thailand', 12 => 'Thailand', 13 => 'Indonesia'];
        $users  = [];

        for ($n = 1; $n <= 13; $n++) {
            $users[$n] = self::user('Member' . $n);

            if (isset($values[$n])) {
                self::fieldValue($country, $users[$n], $values[$n]);
            }
        }

        self::fieldValue($article, $users[11], 'Thailand');
        self::fieldValue($old, $users[11], 'Thailand');

        $subs = [];

        foreach ([1 => [$r], 2 => [$s], 3 => [$r, $s], 4 => [$r], 5 => [$r], 6 => [$x, $r], 7 => [$r], 8 => [$s], 9 => [$r], 11 => [$r], 12 => [$r]] as $n => $plans) {
            foreach ($plans as $plan) {
                $subs[$n][] = $this->subscribe($users[$n], $plan);
            }
        }

        $this->subscribe($users[10], $r, false);
        $lapsed = $this->subscribe($users[13], $r);
        self::setStatus($lapsed, 'expired');
        $this->subscribe($users[13], $s, false);

        self::setStatus($subs[2][0], 'grace');
        self::setStatus($subs[4][0], 'expired');
        self::$db->setQuery("UPDATE jt_jsm_members SET status = 'suspended' WHERE user_id = " . $users[5])->execute();
        self::$db->setQuery("UPDATE jt_jsm_members SET status = 'user_deleted' WHERE user_id = " . $users[12])->execute();

        // Members are created in checkout order, which is not the number order: 10 and 13 come last.
        foreach ($users as $n => $userId) {
            self::$members[$n] = (int) self::value('SELECT id FROM jt_jsm_members WHERE user_id = ' . $userId);
        }

        self::$ids = ['regular' => $regular, 'student' => $student, 'field' => $country, 'user9' => $users[9]];
    }

    /**
     * @param list<array{member_id: int}> $list
     *
     * @return list<int> the member numbers of the list, in its order
     */
    private static function numbers(array $list): array
    {
        $numbers = array_flip(self::$members);

        return array_map(static fn (array $m): int => $numbers[$m['member_id']], $list);
    }

    /** @return list<array{string, int, int, int, int}> label, total, Regular, Student, no category */
    private function table(string $scope): array
    {
        return array_map(static fn (array $c): array => [
            $c['country'], $c['total'], $c['by_type'][self::$ids['regular']] ?? 0, $c['by_type'][self::$ids['student']] ?? 0, $c['by_type'][0] ?? 0,
        ], $this->services->reports()->membersByCountryAndType($scope)['countries']);
    }

    /** @return list<list<scalar|null>> */
    private function export(string $type, string $scope): array
    {
        $zone = new \DateTimeZone('Asia/Bangkok');
        // A range long before any data: snapshots ignore it.
        $range = ReportService::range('2000-01-01', '2000-01-31', $zone);

        return iterator_to_array($this->services->reports()->export($type, $range, $zone, 'month', $scope), false);
    }

    public function testCurrentMembersCountOnceUnderCountryAndType(): void
    {
        $report = $this->services->reports()->membersByCountryAndType();

        self::assertTrue($report['field_found']);
        self::assertSame(8, $report['total']);
        self::assertSame(
            [['id' => self::$ids['regular'], 'title' => 'Regular'], ['id' => self::$ids['student'], 'title' => 'Student'], ['id' => 0, 'title' => '']],
            $report['types']
        );
        self::assertSame([
            ['Japan', 2, 0, 1, 1],
            ['Thailand', 2, 1, 1, 0],
            ['Iran', 1, 1, 0, 0],
            [self::FORMULA, 1, 0, 1, 0],
            ['', 2, 2, 0, 0],
        ], $this->table('current'));
        self::assertSame([true, true, true, false, false], array_column($report['countries'], 'recognised'));
        self::assertSame(['JP', 'TH', 'IR', '', ''], array_column($report['countries'], 'code'));
        self::assertSame($this->table('current'), $this->table('nonsense'), 'an unknown scope means current');
    }

    public function testAllMembersIncludeLapsedAndSuspendedButNotDeletedOnes(): void
    {
        self::assertSame(12, $this->services->reports()->membersByCountryAndType('all')['total']);
        self::assertSame([
            ['Japan', 4, 2, 1, 1],
            ['Thailand', 3, 2, 1, 0],
            ['Indonesia', 1, 0, 1, 0],
            ['Iran', 1, 1, 0, 0],
            [self::FORMULA, 1, 0, 1, 0],
            ['', 2, 2, 0, 0],
        ], $this->table('all'));
    }

    public function testListOrderAndTheSubscriptionThatCounts(): void
    {
        $current = $this->services->reports()->memberList('current');
        self::assertSame([7, 3, 6, 1, 2, 8, 9, 11], self::numbers($current));

        $all = $this->services->reports()->memberList('all');
        self::assertSame([13, 7, 4, 5, 3, 6, 1, 10, 2, 8, 9, 11], self::numbers($all));

        $byNumber = array_combine(self::numbers($all), $all);
        self::assertSame(['S', 'Student'], [$byNumber[3]['plan'], $byNumber[3]['type']], 'the subscription ending last');
        self::assertSame(['X', 0, null], [$byNumber[6]['plan'], $byNumber[6]['type_id'], $byNumber[6]['end_date']], 'lifetime wins');
        self::assertSame(['S', 'pending'], [$byNumber[13]['plan'], $byNumber[13]['status']], 'none entitled: the newest');
        self::assertSame(['grace', 'active'], [$byNumber[2]['status'], $byNumber[2]['member_status']]);
        self::assertSame('suspended', $byNumber[5]['member_status']);
    }

    public function testMissingFieldMeansNoCountry(): void
    {
        $report = (new ReportService(self::$db, 'no_such_field'))->membersByCountryAndType();

        self::assertFalse($report['field_found']);
        self::assertSame([''], array_column($report['countries'], 'country'));
        self::assertSame(8, $report['countries'][0]['total']);
    }

    public function testUnrecognisedSpellingsThatDifferOnlyInCaseAreOneCountry(): void
    {
        self::fieldValue(self::$ids['field'], self::$ids['user9'], strtolower(self::FORMULA));

        try {
            $countries = $this->services->reports()->membersByCountryAndType()['countries'];
            $unknown   = array_values(array_filter($countries, static fn (array $c): bool => !$c['recognised'] && $c['country'] !== ''));
            self::assertCount(1, $unknown);
            self::assertSame(2, $unknown[0]['total']);
        } finally {
            self::$db->setQuery('DELETE FROM jt_fields_values WHERE item_id = ' . self::$db->quote((string) self::$ids['user9']))->execute();
        }
    }

    public function testExports(): void
    {
        $counts = $this->export('members-by-country', 'current');
        self::assertSame(['country_code', 'country', 'type', 'members'], $counts[0]);
        self::assertSame([
            ['JP', 'Japan', 'Student', 1],
            ['JP', 'Japan', '', 1],
            ['TH', 'Thailand', 'Regular', 1],
            ['TH', 'Thailand', 'Student', 1],
            ['IR', 'Iran', 'Regular', 1],
            ['', self::FORMULA, 'Student', 1],
            ['', '', 'Regular', 2],
        ], \array_slice($counts, 1));
        self::assertSame(12, array_sum(array_column(\array_slice($this->export('members-by-country', 'all'), 1), 3)));

        $list = $this->export('member-list', 'current');
        self::assertSame(['member_id', 'user_id', 'name', 'username', 'email', 'country_code', 'country', 'type', 'plan', 'subscription_status', 'member_status', 'end_utc', 'member_since_utc'], $list[0]);
        self::assertCount(9, $list);
        self::assertCount(13, $this->export('member-list', 'all'));

        foreach ($list as $row) {
            self::assertCount(\count($list[0]), $row);
        }

        $rows = array_column(\array_slice($list, 1), null, 0);
        self::assertSame('', $rows[self::$members[6]][11], 'no end date for a lifetime subscription');
        self::assertNotSame('', $rows[self::$members[1]][11]);

        $csv = implode('', array_map([CsvCell::class, 'line'], array_merge($counts, $list)));
        self::assertStringContainsString('"\'=HYPERLINK(""http://evil.test"")"', $csv, 'the hostile country is exported as text');
        self::assertDoesNotMatchRegularExpression('/(^|,)"?[=+@]/m', $csv);
    }
}
