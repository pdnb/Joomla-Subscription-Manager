<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\AutoRenewStatus;
use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Joomla\Database\DatabaseInterface;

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
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly OrderService $orders,
        private readonly SubscriptionService $subscriptions,
        private readonly CheckoutService $checkout,
        private readonly Settings $settings,
        private readonly ?PaymentService $payments = null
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

    /** Issues one renewal order per due auto-renewing subscription that has none open. */
    public function issueDueRenewals(int $limit = 500): int
    {
        $horizon = $this->clock->now()->modify('+' . $this->settings->renewalLeadDays . ' days')->format(DateRange::DB_FORMAT);
        $pending = OrderStatus::Pending->value;
        $active  = AutoRenewStatus::Active->value;

        $ids = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('s.id'))
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->where([
                    $this->db->quoteName('s.auto_renew_status') . ' = :active',
                    $this->db->quoteName('s.status') . " IN ('active', 'grace')",
                    $this->db->quoteName('s.cancel_at_period_end') . ' = 0',
                    $this->db->quoteName('s.next_billing_at') . ' <= :horizon',
                    'NOT EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__jsm_orders', 'o') . ' WHERE '
                        . $this->db->quoteName('o.subscription_id') . ' = ' . $this->db->quoteName('s.id') . ' AND '
                        . $this->db->quoteName('o.status') . ' = :pending AND '
                        . $this->db->quoteName('o.order_type') . " IN ('renewal', 'downgrade'))",
                ])
                ->bind(':active', $active)
                ->bind(':horizon', $horizon)
                ->bind(':pending', $pending)
                ->order($this->db->quoteName('s.next_billing_at'))
                ->setLimit($limit)
        )->loadColumn();

        $count = 0;

        foreach ($ids as $id) {
            try {
                $this->checkout->issueRenewalOrder((int) $id);
                $count++;
            } catch (StateConflictException | NotFoundException) {
                // Member suspended, plan retired, or changed concurrently: skipped, retried next run.
            }
        }

        return $count;
    }
}
