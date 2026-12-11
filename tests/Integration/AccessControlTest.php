<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\AccessDecision;
use Jsm\Component\Jsm\Administrator\Domain\AccessDeniedException;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\ResourceType;
use Jsm\Component\Jsm\Administrator\Domain\RestrictionMode;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use Jsm\Component\Jsm\Administrator\Service\SubscriptionAccessService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * SubscriptionAccessService, access rules and protected downloads on a real database: who gets in, who does not
 * (guests, other plans, expired, suspended, blocked), category inheritance, downloads with limits and logging,
 * and attempts to reach files by forged tokens or tampered paths.
 */
final class AccessControlTest extends BillingTestCase
{
    private string $storage;

    /** @var array{root: int, parent: int, child: int, other: int} */
    private static array $cats;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // A com_content tree: parent(1..6) > child(2..3); other(7..8); root is the "system" node.
        self::insert('#__categories', ['title' => 'ROOT', 'extension' => 'system', 'lft' => 0, 'rgt' => 100, 'level' => 0]);
        $parent = self::insert('#__categories', ['title' => 'Premium', 'extension' => 'com_content', 'lft' => 1, 'rgt' => 6, 'level' => 1]);
        $child  = self::insert('#__categories', ['title' => 'Premium / Guides', 'extension' => 'com_content', 'lft' => 2, 'rgt' => 3, 'level' => 2, 'parent_id' => $parent]);
        $other  = self::insert('#__categories', ['title' => 'News', 'extension' => 'com_content', 'lft' => 7, 'rgt' => 8, 'level' => 1]);
        self::$cats = ['root' => 0, 'parent' => $parent, 'child' => $child, 'other' => $other];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage  = sys_get_temp_dir() . '/jsm-dl-' . bin2hex(random_bytes(4));
        $this->services = new ServiceFactory(self::$db, $this->clock, new Settings('THB', 3, 72, 'JSM', 7, 3, $this->storage, 1024, 1));
        self::$db->setQuery('DELETE FROM jt_jsm_plan_access')->execute();
        self::$db->setQuery('DELETE FROM jt_jsm_access_rules')->execute();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storage)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }

            rmdir($this->storage);
        }
    }

    public function testUnprotectedResourcesAreOpenToEveryone(): void
    {
        $access  = $this->access();
        $article = self::article(self::$cats['other']);

        self::assertFalse($access->hasRules(ResourceType::Article, ResourceType::Category));
        $d = $access->canAccessResource(0, ResourceType::Article, $article);
        self::assertTrue($d->granted);
        self::assertSame(AccessDecision::UNRESTRICTED, $d->reason);
        self::assertFalse($d->isProtected());
    }

    public function testArticleRuleGrantsOnlySubscribersOfMappedPlans(): void
    {
        $gold    = self::plan();
        $silver  = self::plan();
        $article = self::article(self::$cats['other']);
        $this->rule(ResourceType::Article, $article, [$gold]);

        [$goldUser]   = $this->subscriber($gold);
        [$silverUser] = $this->subscriber($silver);
        $stranger     = self::user();
        $access       = $this->access();

        self::assertSame(AccessDecision::GUEST, $access->canAccessResource(0, ResourceType::Article, $article)->reason);
        self::assertSame(AccessDecision::NO_PLAN, $access->canAccessResource($stranger, ResourceType::Article, $article)->reason);
        self::assertSame(AccessDecision::NO_PLAN, $access->canAccessResource($silverUser, ResourceType::Article, $article)->reason);
        self::assertSame(AccessDecision::ENTITLED, $access->canAccessResource($goldUser, ResourceType::Article, $article)->reason);
        self::assertSame(AccessDecision::BYPASS, $access->canAccessResource($stranger, ResourceType::Article, $article, true)->reason);

        self::assertTrue($access->hasActiveSubscription($goldUser));
        self::assertTrue($access->canAccessPlan($goldUser, $gold));
        self::assertFalse($access->canAccessPlan($goldUser, $silver));
        self::assertSame([$gold], $access->getUserPlans($goldUser));
        self::assertSame([$article], $access->getUserEntitlements($goldUser)['resources']['article']);
        self::assertSame([], $access->getUserEntitlements($silverUser)['resources']['article']);
    }

    /** @return iterable<string, array{0: array<string, string|null>, 1: string, 2: bool}> */
    public static function subscriptionStates(): iterable
    {
        yield 'active, no end'                     => [['status' => 'active', 'end_date' => null], 'active', true];
        yield 'active, ends later'                 => [['status' => 'active', 'end_date' => '2027-01-10 08:00:00'], 'active', true];
        yield 'active, ended inside grace (3 d)'   => [['status' => 'active', 'end_date' => '2026-12-08 08:00:00'], 'active', true];
        yield 'active, ended beyond grace'         => [['status' => 'active', 'end_date' => '2026-12-01 08:00:00'], 'active', false];
        yield 'grace, grace still running'         => [['status' => 'grace', 'end_date' => '2026-12-09 08:00:00', 'grace_end' => '2026-12-12 08:00:00'], 'active', true];
        yield 'grace, grace over'                  => [['status' => 'grace', 'end_date' => '2026-12-01 08:00:00', 'grace_end' => '2026-12-04 08:00:00'], 'active', false];
        yield 'expired'                            => [['status' => 'expired', 'end_date' => '2026-12-01 08:00:00'], 'active', false];
        yield 'cancelled'                          => [['status' => 'cancelled', 'end_date' => '2027-01-10 08:00:00'], 'active', false];
        yield 'suspended subscription'             => [['status' => 'suspended', 'end_date' => '2027-01-10 08:00:00'], 'active', false];
        yield 'pending (unpaid)'                   => [['status' => 'pending', 'end_date' => null], 'active', false];
        yield 'starts in the future'               => [['status' => 'active', 'start_date' => '2026-12-20 08:00:00', 'end_date' => '2027-01-20 08:00:00'], 'active', false];
        yield 'member suspended'                   => [['status' => 'active', 'end_date' => '2027-01-10 08:00:00'], 'suspended', false];
        yield 'member flagged user deleted'        => [['status' => 'active', 'end_date' => '2027-01-10 08:00:00'], 'user_deleted', false];
    }

    /**
     * @param array<string, string|null> $sub
     */
    #[DataProvider('subscriptionStates')]
    public function testOnlyCurrentSubscriptionsOfActiveMembersAreEntitled(array $sub, string $memberStatus, bool $expected): void
    {
        $plan    = self::plan();
        $article = self::article(self::$cats['other']);
        $this->rule(ResourceType::Article, $article, [$plan]);
        [$user] = $this->subscriber($plan, $sub, $memberStatus);

        self::assertSame($expected, $this->access()->canAccessResource($user, ResourceType::Article, $article)->granted);
    }

    public function testBlockedJoomlaAccountLosesAccess(): void
    {
        $plan    = self::plan();
        $article = self::article(self::$cats['other']);
        $this->rule(ResourceType::Article, $article, [$plan]);
        [$user] = $this->subscriber($plan);

        self::assertTrue($this->access()->canAccessResource($user, ResourceType::Article, $article)->granted);
        self::$db->setQuery('UPDATE jt_users SET block = 1 WHERE id = ' . $user)->execute();
        self::assertFalse($this->access()->canAccessResource($user, ResourceType::Article, $article)->granted);
    }

    public function testExpiryEndsAccessWithoutWaitingForMaintenance(): void
    {
        $plan    = self::plan(['grace_days' => 0]);
        $article = self::article(self::$cats['other']);
        $this->rule(ResourceType::Article, $article, [$plan]);
        [$user] = $this->subscriber($plan, ['status' => 'active', 'end_date' => '2026-12-10 09:00:00']);

        self::assertTrue($this->access()->canAccessResource($user, ResourceType::Article, $article)->granted);
        $this->clock->advance('+2 hours');
        self::assertFalse($this->access()->canAccessResource($user, ResourceType::Article, $article)->granted, 'plan grace of 0 days overrides the 3-day default');
    }

    public function testCategoryRulesCoverSubcategoriesAndTheNearestRuleWins(): void
    {
        $gold   = self::plan();
        $silver = self::plan();
        $this->rule(ResourceType::Category, self::$cats['parent'], [$gold]);

        $inParent = self::article(self::$cats['parent']);
        $inChild  = self::article(self::$cats['child']);
        $outside  = self::article(self::$cats['other']);
        [$goldUser]   = $this->subscriber($gold);
        [$silverUser] = $this->subscriber($silver);

        $access = $this->access();
        self::assertTrue($access->canAccessResource($goldUser, ResourceType::Article, $inChild)->granted);
        self::assertFalse($access->canAccessResource($silverUser, ResourceType::Article, $inChild)->granted, 'subcategory inherits');
        self::assertFalse($access->canAccessResource($silverUser, ResourceType::Category, self::$cats['child'])->granted);
        self::assertTrue($access->canAccessResource($silverUser, ResourceType::Article, $outside)->granted);

        // A rule on the child category (silver) overrides the parent's; an article rule overrides both.
        $this->rule(ResourceType::Category, self::$cats['child'], [$silver]);
        $this->rule(ResourceType::Article, $inParent, [$silver], RestrictionMode::Preview);
        $access = $this->access();
        self::assertTrue($access->canAccessResource($silverUser, ResourceType::Article, $inChild)->granted);
        self::assertFalse($access->canAccessResource($goldUser, ResourceType::Article, $inChild)->granted);
        self::assertTrue($access->canAccessResource($silverUser, ResourceType::Article, $inParent)->granted);
        self::assertSame(RestrictionMode::Preview, $access->getResourceRestriction(ResourceType::Article, $inParent)?->mode);
    }

    public function testUnpublishedRulesAndRulesWithoutPlans(): void
    {
        $plan    = self::plan();
        $article = self::article(self::$cats['other']);
        [$user]  = $this->subscriber($plan);
        $ruleId  = $this->rule(ResourceType::Article, $article, []);

        $d = $this->access()->canAccessResource($user, ResourceType::Article, $article);
        self::assertFalse($d->granted, 'a rule without plans locks everyone out');
        self::assertTrue($this->access()->canAccessResource($user, ResourceType::Article, $article, true)->granted, 'except bypass users');

        self::$db->setQuery('UPDATE jt_jsm_access_rules SET state = 0 WHERE id = ' . $ruleId)->execute();
        self::assertSame(AccessDecision::UNRESTRICTED, $this->access()->canAccessResource(0, ResourceType::Article, $article)->reason);
    }

    public function testMenuAndModuleRules(): void
    {
        $plan   = self::plan();
        $menu   = self::insert('#__menu', ['title' => 'Members area', 'client_id' => 0]);
        $module = self::insert('#__modules', ['title' => 'Members box', 'client_id' => 0]);
        $this->rule(ResourceType::Menu, $menu, [$plan], RestrictionMode::Hide);
        $this->rule(ResourceType::Module, $module, [$plan], RestrictionMode::Hide);
        [$user] = $this->subscriber($plan);

        $access = $this->access();
        self::assertSame([$menu], $access->restrictedIds(ResourceType::Menu));
        self::assertFalse($access->canAccessResource(self::user(), ResourceType::Menu, $menu)->granted);
        self::assertFalse($access->canAccessResource(0, ResourceType::Module, $module)->granted);
        self::assertTrue($access->canAccessResource($user, ResourceType::Module, $module)->granted);
        self::assertSame([$module], $access->getUserEntitlements($user)['resources']['module']);
    }

    public function testArticleModulesAreRecognisedByTheirIntroText(): void
    {
        $plan      = self::plan();
        $this->rule(ResourceType::Category, self::$cats['parent'], [$plan]);
        $protected = self::article(self::$cats['child'], '<p>Members-only teaser 42</p>');
        self::article(self::$cats['other'], '<p>Public teaser</p>');

        $access = $this->access();
        self::assertSame([['id' => $protected, 'catid' => self::$cats['child']]], $access->protectedArticlesWithIntro('<p>Members-only teaser 42</p>'));
        self::assertSame([], $access->protectedArticlesWithIntro('<p>Public teaser</p>'));
        self::assertSame([], $access->protectedArticlesWithIntro(''));
    }

    public function testRuleValidationAndAudit(): void
    {
        $rules   = $this->services->accessRules();
        $plan    = self::plan();
        $article = self::article(self::$cats['other']);
        $module  = self::insert('#__modules', ['title' => 'Box', 'client_id' => 0]);
        $admin   = self::user('Admin');

        $cases = [
            'resource_type'    => ['resource_type' => 'download', 'resource_id' => 1, 'restriction_mode' => 'full'],
            'resource_id'      => ['resource_type' => 'article', 'resource_id' => 999999, 'restriction_mode' => 'full'],
            'restriction_mode' => ['resource_type' => 'module', 'resource_id' => $module, 'restriction_mode' => 'preview'],
            'redirect_url'     => ['resource_type' => 'article', 'resource_id' => $article, 'restriction_mode' => 'full', 'redirect_url' => '//evil.example/x'],
            'plan_ids'         => ['resource_type' => 'article', 'resource_id' => $article, 'restriction_mode' => 'full', 'plan_ids' => [999999]],
            'preview_length'   => ['resource_type' => 'article', 'resource_id' => $article, 'restriction_mode' => 'preview', 'preview_length' => 6000],
        ];

        foreach ($cases as $field => $input) {
            try {
                $rules->save($input, $admin);
                self::fail('Expected a validation error for ' . $field);
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->errors);
            }
        }

        $id = $rules->save(['resource_type' => 'article', 'resource_id' => $article, 'restriction_mode' => 'preview', 'preview_length' => 120, 'plan_ids' => [$plan, $plan], 'message' => "Join <b>now</b>"], $admin);
        self::assertSame([$plan], $rules->planIds('article', $article));

        try {
            $rules->save(['resource_type' => 'article', 'resource_id' => $article, 'restriction_mode' => 'full'], $admin);
            self::fail('Duplicate rule accepted');
        } catch (ValidationException $e) {
            self::assertSame('COM_JSM_ERROR_RULE_DUPLICATE', $e->errors['resource_id']);
        }

        // Moving the rule to another article moves its plans.
        $other = self::article(self::$cats['other']);
        $rules->save(['resource_type' => 'article', 'resource_id' => $other, 'restriction_mode' => 'full', 'plan_ids' => [$plan]], $admin, $id);
        self::assertSame([], $rules->planIds('article', $article));
        self::assertSame([$plan], $rules->planIds('article', $other));

        $rules->delete($id, $admin);
        self::assertSame([], $rules->planIds('article', $other));
        self::assertSame(
            ['access_rule.create', 'access_rule.update', 'access_rule.delete'],
            self::$db->setQuery("SELECT action FROM jt_jsm_audit_logs WHERE entity_type = 'access_rule' AND entity_id = " . $id . ' ORDER BY id')->loadColumn()
        );
    }

    public function testDownloadIsServedOnlyToEntitledMembersAndEveryAttemptIsLogged(): void
    {
        $plan  = self::plan();
        $other = self::plan();
        [$member]   = $this->subscriber($plan);
        [$outsider] = $this->subscriber($other);
        $download   = $this->download([$plan]);
        $token      = (string) self::value('SELECT file_token FROM jt_jsm_downloads WHERE id = ' . $download);
        $downloads  = $this->services->downloads();

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);

        $file = $downloads->authorize($token, $member, false, '203.0.113.5', 'UA');
        self::assertFileExists($file['path']);
        self::assertSame('guide.pdf', $file['name']);
        self::assertStringStartsWith(str_replace('\\', '/', (string) realpath($this->storage)), str_replace('\\', '/', $file['path']));
        self::assertSame('%PDF-1.4 protected', file_get_contents($file['path']));

        foreach ([$outsider, 0] as $user) {
            try {
                $downloads->authorize($token, $user, false);
                self::fail('Download served to a user without the plan');
            } catch (AccessDeniedException $e) {
                self::assertSame($user === 0 ? AccessDecision::GUEST : AccessDecision::NO_PLAN, $e->reason);
            }
        }

        self::assertSame(['served', 'denied', 'denied'], self::$db->setQuery('SELECT status FROM jt_jsm_download_logs WHERE download_id = ' . $download . ' ORDER BY id')->loadColumn());
        self::assertSame('203.0.113.5', self::value('SELECT ip_address FROM jt_jsm_download_logs WHERE download_id = ' . $download . " AND status = 'served'"));

        // Forged and unknown tokens are 404s, without revealing anything.
        foreach (['../../configuration.php', strtoupper($token), str_repeat('a', 32), ''] as $forged) {
            try {
                $downloads->authorize($forged, $member, false);
                self::fail('Forged token accepted: ' . $forged);
            } catch (NotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testDownloadLimitIsPerMemberAndBypassUsersAreNotCounted(): void
    {
        $plan     = self::plan();
        [$a]      = $this->subscriber($plan);
        [$b]      = $this->subscriber($plan);
        $download = $this->download([$plan], 2);
        $token    = (string) self::value('SELECT file_token FROM jt_jsm_downloads WHERE id = ' . $download);
        $service  = $this->services->downloads();

        $service->authorize($token, $a, false);
        $service->authorize($token, $a, false);

        try {
            $service->authorize($token, $a, false);
            self::fail('Limit not enforced');
        } catch (AccessDeniedException $e) {
            self::assertSame('limit', $e->reason);
        }

        $service->authorize($token, $b, false);
        $mine = self::entry($service->listForUser($a), $download);
        self::assertTrue($mine->accessible);
        self::assertTrue($mine->limitReached);
        self::assertSame(0, $mine->remaining);
        self::assertSame(1, self::entry($service->listForUser($b), $download)->remaining);
        self::assertFalse(self::entry($service->listForUser(self::user()), $download)->accessible);
    }

    public function testExpiredMembersAndUnpublishedFilesAreRefused(): void
    {
        $plan     = self::plan();
        [$user, $subId] = $this->subscriber($plan);
        $download = $this->download([$plan]);
        $token    = (string) self::value('SELECT file_token FROM jt_jsm_downloads WHERE id = ' . $download);
        $service  = $this->services->downloads();

        $service->authorize($token, $user, false);
        self::$db->setQuery("UPDATE jt_jsm_subscriptions SET status = 'expired' WHERE id = " . $subId)->execute();
        $this->services = new ServiceFactory(self::$db, $this->clock, new Settings('THB', 3, 72, 'JSM', 7, 3, $this->storage, 1024, 1));

        try {
            $this->services->downloads()->authorize($token, $user, false);
            self::fail('Expired member downloaded');
        } catch (AccessDeniedException) {
            self::addToAssertionCount(1);
        }

        self::$db->setQuery('UPDATE jt_jsm_downloads SET state = 0 WHERE id = ' . $download)->execute();
        $this->expectException(NotFoundException::class);
        $this->services->downloads()->authorize($token, $user, true);
    }

    public function testATamperedStoragePathIsNeverOpened(): void
    {
        $plan     = self::plan();
        [$user]   = $this->subscriber($plan);
        $download = $this->download([$plan]);
        $token    = (string) self::value('SELECT file_token FROM jt_jsm_downloads WHERE id = ' . $download);
        self::$db->setQuery("UPDATE jt_jsm_downloads SET stored_path = 'downloads/2026/12/../../../../configuration.php' WHERE id = " . $download)->execute();

        $this->expectException(\InvalidArgumentException::class);
        $this->services->downloads()->authorize($token, $user, false);
    }

    public function testDownloadsWithHistoryCannotBeDeletedButUnusedOnesLoseTheirFile(): void
    {
        $plan  = self::plan();
        [$user] = $this->subscriber($plan);
        $admin = self::user('Admin');
        $used  = $this->download([$plan]);
        $this->services->downloads()->authorize((string) self::value('SELECT file_token FROM jt_jsm_downloads WHERE id = ' . $used), $user, false);

        try {
            $this->services->downloads()->delete($used, $admin);
            self::fail('Download with history deleted');
        } catch (StateConflictException) {
            self::assertSame(1, (int) self::value('SELECT COUNT(*) FROM jt_jsm_downloads WHERE id = ' . $used));
        }

        $unused = $this->download([$plan]);
        $path   = $this->services->downloads()->authorize((string) self::value('SELECT file_token FROM jt_jsm_downloads WHERE id = ' . $unused), 0, true)['path'];
        self::$db->setQuery('DELETE FROM jt_jsm_download_logs WHERE download_id = ' . $unused)->execute();
        $this->services->downloads()->delete($unused, $admin);
        self::assertFileDoesNotExist($path);
        self::assertSame(0, (int) self::value("SELECT COUNT(*) FROM jt_jsm_plan_access WHERE resource_type = 'download' AND resource_id = " . $unused));
    }

    public function testNewDownloadNeedsAFileAndReplacingTheFileRemovesTheOldOne(): void
    {
        $admin = self::user('Admin');

        try {
            $this->services->downloads()->save(['title' => 'No file'], null, $admin);
            self::fail('Download without file accepted');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('file', $e->errors);
        }

        $id      = $this->download([]);
        $oldPath = $this->services->downloads()->authorize((string) self::value('SELECT file_token FROM jt_jsm_downloads WHERE id = ' . $id), 0, true)['path'];
        $tmp     = tempnam(sys_get_temp_dir(), 'jsm');
        file_put_contents($tmp, 'version 2');
        $this->services->downloads()->save(['title' => 'Guide v2', 'state' => 1], ['tmp' => $tmp, 'name' => 'C:\\fake\\..\\guide-v2.txt', 'is_upload' => true], $admin, $id);

        self::assertFileDoesNotExist($oldPath);
        $row = $this->services->downloads()->get($id);
        self::assertSame('guide-v2.txt', $row->original_name);
        self::assertMatchesRegularExpression('#^downloads/\d{4}/\d{2}/[a-f0-9]{32}\.bin$#', (string) $row->stored_path);
    }

    /** @param list<object> $list */
    private static function entry(array $list, int $id): object
    {
        foreach ($list as $row) {
            if ((int) $row->id === $id) {
                return $row;
            }
        }

        self::fail('Download ' . $id . ' not listed');
    }

    private function access(): SubscriptionAccessService
    {
        return (new ServiceFactory(self::$db, $this->clock, new Settings('THB', 3, 72, 'JSM', 7, 3)))->access();
    }

    private static function article(int $catid, string $intro = '<p>Intro</p>'): int
    {
        return self::insert('#__content', ['catid' => $catid, 'title' => 'Article', 'introtext' => $intro, 'fulltext' => '<p>Secret body</p>']);
    }

    /** @param list<int> $plans */
    private function rule(ResourceType $type, int $id, array $plans, RestrictionMode $mode = RestrictionMode::Full): int
    {
        $ruleId = self::insert('#__jsm_access_rules', [
            'resource_type' => $type->value, 'resource_id' => $id, 'restriction_mode' => $mode->value, 'state' => 1,
            'created' => self::START, 'modified' => self::START,
        ]);
        $this->services->accessRules()->replacePlans($type->value, $id, $plans);

        return $ruleId;
    }

    /**
     * A user with a member row and one subscription (active, no end date unless overridden).
     *
     * @param array<string, string|null> $sub
     * @return array{0: int, 1: int} user id, subscription id
     */
    private function subscriber(int $planId, array $sub = [], string $memberStatus = 'active'): array
    {
        $user   = self::user();
        $member = self::insert('#__jsm_members', ['user_id' => $user, 'status' => $memberStatus, 'created' => self::START, 'modified' => self::START]);
        $subId  = self::insert('#__jsm_subscriptions', $sub + [
            'user_id' => $user, 'member_id' => $member, 'plan_id' => $planId, 'status' => 'active',
            'start_date' => '2026-12-01 08:00:00', 'end_date' => null, 'created' => self::START, 'modified' => self::START,
        ]);

        return [$user, $subId];
    }

    /** @param list<int> $plans */
    private function download(array $plans, ?int $limit = null): int
    {
        $tmp = tempnam(sys_get_temp_dir(), 'jsm');
        file_put_contents($tmp, '%PDF-1.4 protected');

        return $this->services->downloads()->save(
            ['title' => 'Guide', 'plan_ids' => $plans, 'download_limit' => $limit === null ? '' : (string) $limit, 'state' => 1],
            ['tmp' => $tmp, 'name' => 'guide.pdf', 'is_upload' => true],
            self::user('Admin')
        );
    }
}
