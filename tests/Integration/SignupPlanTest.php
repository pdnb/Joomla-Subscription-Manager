<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

/**
 * The plan a visitor picks on the registration form (1.12.0): remembered on the member row, validated against what
 * the public can see, used once, expired after 30 days.
 */
final class SignupPlanTest extends BillingTestCase
{
    private const GUEST_LEVELS = [1, 5];

    private function remember(int $userId, int $planId, ?string $language = null): bool
    {
        return $this->services->members()->rememberSignupPlan($userId, $planId, self::GUEST_LEVELS, $language);
    }

    private function take(int $userId): ?int
    {
        return $this->services->members()->takeSignupPlan($userId, $this->clock->now()->modify('-30 days'));
    }

    public function testRememberThenTakeReturnsThePlanOnce(): void
    {
        $uid  = self::user();
        $plan = self::plan();

        self::assertTrue($this->remember($uid, $plan));
        $row = self::$db->setQuery('SELECT signup_plan_id, signup_plan_at FROM jt_jsm_members WHERE user_id = ' . $uid)->loadObject();
        self::assertSame([(string) $plan, self::START], [(string) $row->signup_plan_id, (string) $row->signup_plan_at]);

        self::assertSame($plan, $this->take($uid));
        self::assertNull($this->take($uid), 'used at most once');
        self::assertNull(self::value('SELECT signup_plan_id FROM jt_jsm_members WHERE user_id = ' . $uid));
        self::assertNull(self::value('SELECT signup_plan_at FROM jt_jsm_members WHERE user_id = ' . $uid));
    }

    public function testRememberingCreatesTheMemberRowAndAuditsIt(): void
    {
        $uid  = self::user();
        $plan = self::plan();
        self::assertNull($this->services->members()->memberIdForUser($uid));

        self::assertTrue($this->remember($uid, $plan));

        $memberId = $this->services->members()->memberIdForUser($uid);
        self::assertNotNull($memberId);
        $log = self::$db->setQuery("SELECT actor_type, actor_id, new_values FROM jt_jsm_audit_logs WHERE action = 'member.signup_plan' AND entity_id = " . $memberId)->loadObject();
        self::assertSame(['user', (string) $uid, ['plan_id' => $plan]], [$log->actor_type, (string) $log->actor_id, json_decode((string) $log->new_values, true)]);
    }

    public function testAnotherChoiceReplacesTheFirst(): void
    {
        $uid = self::user();
        $a   = self::plan();
        $b   = self::plan();
        $this->remember($uid, $a);
        $this->remember($uid, $b);

        self::assertSame($b, $this->take($uid));
    }

    public function testAnExpiredChoiceIsNotUsedAndIsCleared(): void
    {
        $uid  = self::user();
        $plan = self::plan();
        $this->remember($uid, $plan);

        $this->clock->advance('+30 days +1 second');
        self::assertNull($this->take($uid));
        self::assertNull(self::value('SELECT signup_plan_id FROM jt_jsm_members WHERE user_id = ' . $uid), 'cleared even though expired');
    }

    public function testExactlyThirtyDaysIsStillValid(): void
    {
        $uid  = self::user();
        $plan = self::plan();
        $this->remember($uid, $plan);

        $this->clock->advance('+30 days');
        self::assertSame($plan, $this->take($uid));
    }

    public function testHiddenUnpublishedArchivedAndUnknownPlansAreIgnored(): void
    {
        $uid    = self::user();
        $audits = (int) self::value("SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = 'member.signup_plan'");

        $cases = [
            'unpublished' => self::plan(['state' => 0]),
            'archived'    => self::plan(['state' => 2]),
            'trashed'     => self::plan(['state' => -2]),
            'members-only' => self::plan(['access' => 2]),
            'other language' => self::plan(['language' => 'th-TH']),
            'unknown'     => 987654,
            'zero'        => 0,
            'negative'    => -3,
        ];

        foreach ($cases as $label => $planId) {
            self::assertFalse($this->remember($uid, $planId, 'en-GB'), $label);
        }

        self::assertNull($this->services->members()->memberIdForUser($uid), 'an ignored choice creates nothing');
        self::assertSame($audits, (int) self::value("SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = 'member.signup_plan'"));
        self::assertNull($this->take($uid));
    }

    public function testAPlanForTheCurrentLanguageOrAllLanguagesIsAccepted(): void
    {
        $uid = self::user();

        self::assertTrue($this->remember($uid, self::plan(['language' => 'en-GB']), 'en-GB'));
        self::assertTrue($this->remember($uid, self::plan(['language' => '*']), 'en-GB'));
        self::assertTrue($this->remember($uid, self::plan(['language' => 'th-TH']), null), 'no language filter on a single-language site');
    }

    public function testTakingForAUserWithNothingRememberedIsNull(): void
    {
        self::assertNull($this->take(self::user()));
        self::assertNull($this->take(424242));
    }

    public function testHoldsPlanCountsActiveGraceAndSuspendedOnly(): void
    {
        $uid  = self::user();
        $plan = self::plan();
        self::assertFalse($this->services->members()->holdsPlan($uid, $plan));

        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false);
        self::assertFalse($this->services->members()->holdsPlan($uid, $plan), 'a pending order is not a membership');
        $this->pay($orderId);
        self::assertTrue($this->services->members()->holdsPlan($uid, $plan));
        self::assertFalse($this->services->members()->holdsPlan($uid, self::plan()), 'another plan');

        foreach (['grace' => true, 'suspended' => true, 'expired' => false, 'cancelled' => false] as $status => $holds) {
            self::$db->setQuery("UPDATE jt_jsm_subscriptions SET status = '" . $status . "' WHERE plan_id = " . $plan)->execute();
            self::assertSame($holds, $this->services->members()->holdsPlan($uid, $plan), $status);
        }
    }

    public function testASuspendedMemberIsNotActive(): void
    {
        $members = $this->services->members();
        $uid     = self::user();
        self::assertTrue($members->isActiveOrNew($uid), 'no row yet');

        $id = $members->ensureMember($uid);
        self::assertTrue($members->isActiveOrNew($uid));
        $members->suspend($id, 'test', 1);
        self::assertFalse($members->isActiveOrNew($uid));
    }
}
