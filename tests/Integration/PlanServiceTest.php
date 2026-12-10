<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Jsm\Component\Jsm\Administrator\Service\ListQueries;
use Jsm\Component\Jsm\Administrator\Service\PlanCatalogService;
use Jsm\Component\Jsm\Administrator\Service\PlanService;

final class PlanServiceTest extends DatabaseTestCase
{
    private static PlanService $plans;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $clock        = new FrozenClock('2026-12-10 08:00:00');
        self::$plans  = new PlanService(self::$db, $clock, new AuditLogService(self::$db, $clock), 'THB');
    }

    /** @param array<string,mixed> $extra */
    private static function create(string $title, array $extra = []): int
    {
        return self::$plans->save($extra + ['title' => $title, 'plan_type' => 'monthly', 'price' => '299', 'state' => 1], 7);
    }

    public function testCreateWithFeaturesAndAudit(): void
    {
        $id = self::create('Gold', ['features' => [['title' => 'HD', 'description' => ''], ['title' => 'Offline', 'description' => 'Up to 5']]]);

        $plan = self::$plans->find($id);
        self::assertSame(['gold', 'monthly', '299.00', 'month', '1', '7'], [$plan->alias, $plan->plan_type, $plan->price, $plan->interval_unit, (string) $plan->interval_count, (string) $plan->created_by]);
        self::assertSame(['HD', 'Offline'], array_column(self::$plans->getFeatures($id), 'title'));

        $log = self::$db->setQuery("SELECT action, new_values FROM jt_jsm_audit_logs WHERE entity_type = 'plan' AND entity_id = " . $id)->loadObject();
        self::assertSame('plan.create', $log->action);
        self::assertSame('299.00', json_decode($log->new_values, true)['price']);
    }

    public function testUpdateReplacesFeaturesAndAuditsOnlyChanges(): void
    {
        $id = self::create('Silver', ['features' => [['title' => 'A', 'description' => '']]]);
        self::$plans->save(['id' => $id, 'title' => 'Silver', 'plan_type' => 'monthly', 'price' => '349', 'state' => 1, 'features' => [['title' => 'B', 'description' => ''], ['title' => 'C', 'description' => '']]], 8);

        self::assertSame(['B', 'C'], array_column(self::$plans->getFeatures($id), 'title'));

        $log = self::$db->setQuery("SELECT old_values, new_values, actor_id FROM jt_jsm_audit_logs WHERE action = 'plan.update' AND entity_id = " . $id)->loadObject();
        self::assertSame(['price' => '299.00'], json_decode($log->old_values, true));
        self::assertSame(['price' => '349.00'], json_decode($log->new_values, true));
        self::assertSame('8', (string) $log->actor_id);
    }

    public function testDuplicateAliasRejected(): void
    {
        self::create('Bronze');

        try {
            self::create('Bronze');
            self::fail('expected alias conflict');
        } catch (ValidationException $e) {
            self::assertSame(['alias' => 'COM_JSM_ERROR_PLAN_ALIAS_TAKEN'], $e->errors);
        }
    }

    public function testFailedValidationWritesNothing(): void
    {
        $before = (int) self::$db->setQuery('SELECT COUNT(*) FROM jt_jsm_plans')->loadResult();

        try {
            self::$plans->save(['title' => 'Bad', 'plan_type' => 'monthly', 'price' => '0'], 1);
        } catch (ValidationException) {
        }

        self::assertSame($before, (int) self::$db->setQuery('SELECT COUNT(*) FROM jt_jsm_plans')->loadResult());
    }

    public function testPriceChangeDoesNotRewriteOrderHistoryAndBlocksDelete(): void
    {
        $id     = self::create('Platinum', ['price' => '500']);
        $user   = self::insert('#__users', ['name' => 'Buyer', 'username' => 'buyer', 'email' => 'buyer@example.test']);
        $member = self::insert('#__jsm_members', ['user_id' => $user, 'created' => '2026-12-01 00:00:00', 'modified' => '2026-12-01 00:00:00']);
        $order  = self::insert('#__jsm_orders', ['order_number' => 'HIST-1', 'user_id' => $user, 'member_id' => $member, 'subtotal' => '500.00', 'total' => '500.00', 'currency' => 'THB', 'created' => '2026-12-01 00:00:00', 'modified' => '2026-12-01 00:00:00']);
        self::insert('#__jsm_order_items', ['order_id' => $order, 'plan_id' => $id, 'plan_title' => 'Platinum', 'plan_type' => 'monthly', 'interval_unit' => 'month', 'unit_price' => '500.00', 'total' => '500.00', 'currency' => 'THB']);

        self::$plans->save(['id' => $id, 'title' => 'Platinum Plus', 'plan_type' => 'annual', 'price' => '5000', 'state' => 1], 7);

        $item = self::$db->setQuery('SELECT plan_title, plan_type, unit_price FROM jt_jsm_order_items WHERE order_id = ' . $order)->loadObject();
        self::assertSame(['Platinum', 'monthly', '500.00'], [$item->plan_title, $item->plan_type, $item->unit_price], 'order snapshot untouched');

        self::assertSame(['order_items' => 1, 'subscriptions' => 0], self::$plans->usage($id));
        $this->expectException(StateConflictException::class);
        self::$plans->delete($id, 7);
    }

    public function testUnusedPlanDeletesWithFeaturesAndIsAudited(): void
    {
        $id = self::create('Temp', ['features' => [['title' => 'x', 'description' => '']]]);
        self::$plans->delete($id, 9);

        self::assertNull(self::$plans->find($id));
        self::assertSame(0, (int) self::$db->setQuery('SELECT COUNT(*) FROM jt_jsm_plan_features WHERE plan_id = ' . $id)->loadResult());
        self::assertSame(1, (int) self::$db->setQuery("SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = 'plan.delete' AND entity_id = " . $id)->loadResult());
    }

    public function testCatalogShowsOnlyPublishedVisibleLanguagePlans(): void
    {
        $pub     = self::create('Cat Public', ['ordering' => 1]);
        $special = self::create('Cat Special', ['access' => 3]);
        $draft   = self::create('Cat Draft', ['state' => 0]);
        $thai    = self::create('Cat Thai', ['language' => 'th-TH', 'ordering' => 2, 'features' => [['title' => 'TH', 'description' => '']]]);
        $catalog = new PlanCatalogService(self::$db);

        $ids = array_map(static fn ($p) => (int) $p->id, $catalog->listPublished([1, 2], 'en-GB'));
        self::assertContains($pub, $ids);
        self::assertNotContains($special, $ids, 'access level filtered');
        self::assertNotContains($draft, $ids, 'unpublished filtered');
        self::assertNotContains($thai, $ids, 'other language filtered');

        $thIds = array_map(static fn ($p) => (int) $p->id, $catalog->listPublished([1, 2], 'th-TH'));
        self::assertContains($thai, $thIds);
        $monolingual = array_map(static fn ($p) => (int) $p->id, $catalog->listPublished([1, 2], null));
        self::assertContains($thai, $monolingual, 'no language filter on a monolingual site');
        self::assertContains($pub, $monolingual);
        self::assertSame(['TH'], array_column($catalog->getPublished($thai, [1], 'th-TH')->features, 'title'));

        $this->expectException(\Jsm\Component\Jsm\Administrator\Domain\NotFoundException::class);
        $catalog->getPublished($draft, [1, 2, 3], 'en-GB');
    }

    public function testAdminListSearchFilterAndInjectionSafeOrdering(): void
    {
        self::create('Searchable Diamond', ['plan_type' => 'annual', 'price' => '9000']);

        $rows = self::$db->setQuery(ListQueries::plans(self::$db, ['search' => 'diamond']))->loadObjectList();
        self::assertSame(['Searchable Diamond'], array_column($rows, 'title'));

        $rows = self::$db->setQuery(ListQueries::plans(self::$db, ['plan_type' => 'annual']))->loadObjectList();
        self::assertContains('Searchable Diamond', array_column($rows, 'title'));
        self::assertNotContains('Gold', array_column($rows, 'title'));

        // Hostile ordering/search values must not break or alter the query.
        $q    = ListQueries::plans(self::$db, ['ordering' => 'p.id; DROP TABLE jt_jsm_plans', 'direction' => 'DESC;--', 'search' => "' OR 1=1 --"]);
        self::assertSame([], self::$db->setQuery($q)->loadObjectList());
        self::assertStringContainsString('ORDER BY `p`.`ordering` ASC', (string) $q);
        self::assertGreaterThan(0, (int) self::$db->setQuery('SELECT COUNT(*) FROM jt_jsm_plans')->loadResult());
    }
}
