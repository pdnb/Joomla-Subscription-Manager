<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

/**
 * The recurring billing workflow, run on a schedule (Phase 6 task plugin) or by an administrator:
 *
 *  1. expire unpaid orders past their payment window (coupons released, pending subscriptions failed)
 *  2. move subscriptions past their end date into grace, then to expired (or cancelled at period end)
 *  3. issue renewal orders for auto-renewing subscriptions whose next billing date is within the lead time
 *
 * Every step is idempotent: running it twice in a row changes nothing the second time.
 */
final class BillingMaintenanceService
{
    public function __construct(
        private readonly AuditLogService $audit,
        private readonly OrderService $orders,
        private readonly SubscriptionService $subscriptions,
        private readonly Settings $settings,
        private readonly ?PaymentService $payments = null,
        private readonly ?RenewalService $renewals = null
    ) {
    }

    /**
     * Payments first: an open payment past its window is expired (or reconciled with its provider), which then
     * lets its order expire.
     *
     * @return array{payments_expired: int, orders_expired: int, grace: int, expired: int, cancelled: int, renewals_issued: int}
     */
    public function run(string $actorType = AuditLogService::ACTOR_SYSTEM, ?int $actorId = null): array
    {
        $payments  = $this->payments?->expireDue() ?? 0;
        $expired   = $this->orders->expireDue();
        $lifecycle = $this->subscriptions->processLifecycle($this->settings->graceDays);
        $issued    = $this->issueDueRenewals();

        $result = [
            'payments_expired' => $payments,
            'orders_expired'  => $expired,
            'grace'           => $lifecycle['grace'],
            'expired'         => $lifecycle['expired'],
            'cancelled'       => $lifecycle['cancelled'],
            'renewals_issued' => $issued,
        ];

        $this->audit->record('billing.maintenance', 'system', null, $actorType, $actorId, null, $result);

        return $result;
    }

    /** Issues one renewal order per due auto-renewing subscription that has none open (RenewalService). */
    public function issueDueRenewals(int $limit = 500): int
    {
        return $this->renewals?->issueOrders($limit)['issued'] ?? 0;
    }
}
