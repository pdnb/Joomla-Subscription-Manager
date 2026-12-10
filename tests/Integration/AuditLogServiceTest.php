<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;

final class AuditLogServiceTest extends DatabaseTestCase
{
    public function testRecordsRedactedEntry(): void
    {
        $service = new AuditLogService(self::$db, new FrozenClock('2026-12-10 01:02:03'));

        $id = $service->record(
            'payment.approve',
            'payment',
            42,
            AuditLogService::ACTOR_ADMIN,
            7,
            ['status' => 'pending_verification'],
            ['status' => 'succeeded', 'gateway_secret' => 'should-not-be-stored'],
            '203.0.113.5',
            str_repeat('A', 400)
        );

        $row = self::$db->setQuery(
            self::$db->getQuery(true)->select('*')->from('#__jsm_audit_logs')->where('id = ' . (int) $id)
        )->loadObject();

        self::assertSame('payment.approve', $row->action);
        self::assertSame('42', (string) $row->entity_id);
        self::assertSame('2026-12-10 01:02:03', $row->created);
        self::assertStringNotContainsString('should-not-be-stored', (string) $row->new_values);
        self::assertSame(['status' => 'succeeded', 'gateway_secret' => '[REDACTED]'], json_decode((string) $row->new_values, true));
        self::assertSame(255, \strlen((string) $row->user_agent));
    }

    public function testNullableFieldsAndValidation(): void
    {
        $service = new AuditLogService(self::$db, new FrozenClock('2026-12-10 00:00:00'));
        $id      = $service->record('task.expire', 'subscription', null, AuditLogService::ACTOR_SYSTEM, null);
        self::assertGreaterThan(0, $id);

        $this->expectException(\InvalidArgumentException::class);
        $service->record('x', 'y', 1, 'hacker', 1);
    }

    public function testSqlInjectionAttemptIsStoredLiterally(): void
    {
        $service = new AuditLogService(self::$db, new FrozenClock('2026-12-10 00:00:00'));
        $evil    = "x'); DROP TABLE jt_jsm_audit_logs; --";
        $id      = $service->record($evil, 'member', 1, AuditLogService::ACTOR_USER, 1);

        $action = self::$db->setQuery('SELECT action FROM jt_jsm_audit_logs WHERE id = ' . (int) $id)->loadResult();
        self::assertSame($evil, $action);
    }

    public function testFinancialHistoryIsProtectedByForeignKeys(): void
    {
        $ts     = '2026-12-01 00:00:00';
        $user   = self::insert('#__users', ['name' => 'Fk', 'email' => 'fk@example.test']);
        $member = self::insert('#__jsm_members', ['user_id' => $user, 'created' => $ts, 'modified' => $ts]);
        $plan   = self::insert('#__jsm_plans', ['title' => 'P', 'alias' => 'p-fk', 'created' => $ts, 'modified' => $ts]);
        $order  = self::insert('#__jsm_orders', [
            'order_number' => 'FK-1', 'user_id' => $user, 'member_id' => $member, 'subtotal' => '1.00',
            'total' => '1.00', 'currency' => 'THB', 'created' => $ts, 'modified' => $ts,
        ]);
        self::insert('#__jsm_order_items', [
            'order_id' => $order, 'plan_id' => $plan, 'plan_title' => 'P', 'plan_type' => 'monthly',
            'unit_price' => '1.00', 'total' => '1.00', 'currency' => 'THB',
        ]);

        $this->expectException(\Joomla\Database\Exception\ExecutionFailureException::class);
        self::$db->setQuery('DELETE FROM jt_jsm_plans WHERE id = ' . (int) $plan)->execute();
    }
}
