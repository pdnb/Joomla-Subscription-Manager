<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Helper\Acl;
use PHPUnit\Framework\TestCase;

final class AclTest extends TestCase
{
    public function testMemberTasksRequireMemberManage(): void
    {
        foreach (['member.add', 'member.edit', 'member.save', 'member.suspend', 'member.reactivate', 'MEMBER.SUSPEND'] as $task) {
            self::assertSame('jsm.member.manage', Acl::actionFor($task), $task);
        }
    }

    public function testExportRequiresExportPermission(): void
    {
        self::assertSame('jsm.export', Acl::actionFor('members.export'));
        self::assertSame('jsm.export', Acl::actionFor('reports.export'));
    }

    public function testPaymentTasksRequirePaymentPermissions(): void
    {
        foreach (['payment.approve', 'payment.reject', 'payment.reconcile', 'payment.slip'] as $task) {
            self::assertSame('jsm.payment.approve', Acl::actionFor($task), $task);
        }

        self::assertSame('jsm.payment.refund', Acl::actionFor('payment.refund'));
        self::assertSame('core.edit.state', Acl::actionFor('paymentmethod.publish'));
        self::assertNull(Acl::actionFor('payment.delete'));
        self::assertNull(Acl::actionFor('payment.markpaid'));
    }

    public function testGrantTasksFollowTheMode(): void
    {
        self::assertSame('jsm.subscription.manage', Acl::actionFor('grant.complimentary'));
        self::assertSame('jsm.payment.approve', Acl::actionFor('grant.offline'));
        self::assertSame('jsm.payment.approve', Acl::actionFor('GRANT.OFFLINE'));

        foreach (['grant.save', 'grant.', 'grant.gift', 'grant'] as $task) {
            self::assertNull(Acl::actionFor($task), $task);
        }
    }

    public function testUnknownTasksAreDenied(): void
    {
        foreach (['member.delete', 'members.publish', 'member.suspendx', '', 'export'] as $task) {
            self::assertNull(Acl::actionFor($task), $task);
        }
    }

    public function testEveryMappedActionIsDeclaredInAccessXml(): void
    {
        $xml      = simplexml_load_file(dirname(__DIR__, 2) . '/src/com_jsm/admin/access.xml');
        $declared = array_map('strval', $xml->xpath('//section[@name="component"]/action/@name') ?: []);

        foreach (array_unique(Acl::TASKS) as $action) {
            self::assertContains($action, $declared);
        }
    }
}
