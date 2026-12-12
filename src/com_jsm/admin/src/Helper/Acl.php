<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Helper;

/**
 * Single source of truth for which Joomla ACL action guards each JSM admin task that is not a
 * stock core.* MVC action. Unknown tasks map to null and controllers must deny them.
 */
final class Acl
{
    public const TASKS = [
        'member.add'        => 'jsm.member.manage',
        'member.edit'       => 'jsm.member.manage',
        'member.save'       => 'jsm.member.manage',
        'member.suspend'    => 'jsm.member.manage',
        'member.reactivate' => 'jsm.member.manage',
        'members.export'    => 'jsm.export',
        'reports.export'    => 'jsm.export',
        'donations.export'  => 'jsm.export',
        'subscription.suspend'     => 'jsm.subscription.manage',
        'subscription.resume'      => 'jsm.subscription.manage',
        'subscription.cancel'      => 'jsm.subscription.manage',
        'subscriptions.maintenance' => 'jsm.subscription.manage',
        'order.cancel'             => 'jsm.subscription.manage',
        'payment.approve'          => 'jsm.payment.approve',
        'payment.reject'           => 'jsm.payment.approve',
        'payment.reconcile'        => 'jsm.payment.approve',
        'payment.slip'             => 'jsm.payment.approve',
        'payment.refund'           => 'jsm.payment.refund',
        'paymentmethod.save'       => 'core.edit',
        'paymentmethod.publish'    => 'core.edit.state',
        'paymentmethod.unpublish'  => 'core.edit.state',
        'notification.requeue'     => 'jsm.subscription.manage',
        'receipt.download'        => 'core.manage',
        'receipt.resend'          => 'jsm.payment.approve',
        'automation.run'           => 'jsm.subscription.manage',
        'grant.complimentary'      => 'jsm.subscription.manage',
        'grant.offline'            => 'jsm.payment.approve',
    ];

    public static function actionFor(string $task): ?string
    {
        return self::TASKS[strtolower($task)] ?? null;
    }
}
