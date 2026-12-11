<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\ValidationException;

/**
 * The scheduled maintenance routines, shared by the Joomla Task plugin (plg_task_jsm) and the administrator's
 * "Run now" button. Each routine is one TaskRunner run: locked, recorded and idempotent.
 *
 * All times are compared in UTC inside the database; nothing depends on the server's or the site's time zone or on
 * visitors (use the CLI scheduler or a web cron for exact timing, see CONFIGURATION.md).
 */
final class AutomationService
{
    /** routine id => default batch size */
    public const ROUTINES = [
        'jsm.subscriptions.expire'  => 500,
        'jsm.subscriptions.grace'   => 500,
        'jsm.renewals.reminders'    => 500,
        'jsm.renewals.orders'       => 200,
        'jsm.renewals.charge'       => 50,
        'jsm.payments.cleanup'      => 500,
        'jsm.notifications.send'    => 50,
        'jsm.notifications.retry'   => 50,
        'jsm.users.groups'          => 500,
    ];

    public const MAX_BATCH = 5000;

    public function __construct(
        private readonly TaskRunner $runner,
        private readonly Settings $settings,
        private readonly SubscriptionService $subscriptions,
        private readonly RenewalService $renewals,
        private readonly PaymentService $payments,
        private readonly OrderService $orders,
        private readonly NotificationService $notifications,
        private readonly UserGroupSync $userGroups
    ) {
    }

    /**
     * @return array{run_id: int, status: string, summary: array<string, int|string>, error: ?string}
     * @throws ValidationException for an unknown routine
     */
    public function run(string $routine, ?int $batch = null, string $trigger = 'scheduler'): array
    {
        if (!\array_key_exists($routine, self::ROUTINES)) {
            throw new ValidationException(['routine' => 'COM_JSM_ERROR_ROUTINE_UNKNOWN']);
        }

        $limit = max(1, min(self::MAX_BATCH, $batch ?? self::ROUTINES[$routine]));

        return $this->runner->run($routine, $trigger, fn (): array => $this->work($routine, $limit));
    }

    /** @return array<string, int> */
    private function work(string $routine, int $limit): array
    {
        return match ($routine) {
            'jsm.subscriptions.expire' => $this->subscriptions->processLifecycle($this->settings->graceDays, $limit, SubscriptionService::LIFECYCLE_ENDED),
            'jsm.subscriptions.grace'  => array_intersect_key(
                $this->subscriptions->processLifecycle($this->settings->graceDays, $limit, SubscriptionService::LIFECYCLE_GRACE),
                ['expired' => 0]
            ),
            'jsm.renewals.reminders'   => $this->renewals->sendReminders($limit),
            'jsm.renewals.orders'      => $this->renewals->issueOrders($limit),
            'jsm.renewals.charge'      => $this->renewals->chargeDue($limit),
            'jsm.payments.cleanup'     => [
                'payments_expired' => $this->payments->expireDue($limit),
                'orders_expired'   => $this->orders->expireDue($limit),
                'runs_pruned'      => $this->runner->prune(),
            ],
            'jsm.notifications.send'   => $this->notifications->send($limit),
            'jsm.notifications.retry'  => $this->notifications->retryFailed($limit),
            'jsm.users.groups'         => $this->userGroups->reconcileAll($limit),
            default                    => throw new \LogicException('Unhandled routine ' . $routine),
        };
    }
}
