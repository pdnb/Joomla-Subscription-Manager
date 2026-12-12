<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Read-only dashboard statistics computed from live tables.
 *
 * Revenue = SUM(amount - refunded_amount) of payments in succeeded / partially_refunded,
 * grouped by currency, dated by paid_at (UTC). See docs/ARCHITECTURE.md.
 */
final class DashboardStatsService
{
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly \DateTimeZone $siteZone
    ) {
    }

    /** @return array<string,mixed> */
    public function getSummary(int $upcomingDays = 14, int $listLimit = 10): array
    {
        $month = DateRange::monthOf($this->clock->now(), $this->siteZone);

        return [
            'totalMembers'         => $this->countMembers(),
            'activeMembers'        => $this->countActiveMembers(),
            'expiredMembers'       => $this->countExpiredMembers(),
            'pendingPayments'      => $this->countPendingPayments(),
            'totalRevenue'         => $this->revenueByCurrency(null),
            'monthlyRevenue'       => $this->revenueByCurrency($month),
            'newSubscriptions'     => $this->countNewSubscriptions($month),
            'renewals'             => $this->renewalStats($month),
            'recentTransactions'   => $this->recentTransactions($listLimit),
            'upcomingExpirations'  => $this->upcomingExpirations($upcomingDays, $listLimit),
            'period'               => $month,
        ];
    }

    public function countMembers(): int
    {
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__jsm_members'));

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /** Distinct users holding at least one entitled (active/grace) subscription. */
    public function countActiveMembers(): int
    {
        $query = $this->db->createQuery()
            ->select('COUNT(DISTINCT ' . $this->db->quoteName('user_id') . ')')
            ->from($this->db->quoteName('#__jsm_subscriptions'))
            ->whereIn($this->db->quoteName('status'), SubscriptionStatus::entitledValues(), ParameterType::STRING);

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /** Users with an expired subscription and no entitled one. */
    public function countExpiredMembers(): int
    {
        // Bound parameters of a sub-query are not merged into the outer statement,
        // so the sub-query's placeholders are bound on the outer query.
        $sub = $this->db->createQuery()
            ->select('1')
            ->from($this->db->quoteName('#__jsm_subscriptions', 's2'))
            ->where($this->db->quoteName('s2.user_id') . ' = ' . $this->db->quoteName('s.user_id'))
            ->where($this->db->quoteName('s2.status') . ' IN (:entitled_active, :entitled_grace)');

        $expired = SubscriptionStatus::Expired->value;
        $active  = SubscriptionStatus::Active->value;
        $grace   = SubscriptionStatus::Grace->value;
        $query   = $this->db->createQuery()
            ->select('COUNT(DISTINCT ' . $this->db->quoteName('s.user_id') . ')')
            ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
            ->where($this->db->quoteName('s.status') . ' = :expired')
            ->where('NOT EXISTS (' . $sub . ')')
            ->bind(':expired', $expired)
            ->bind(':entitled_active', $active)
            ->bind(':entitled_grace', $grace);

        return (int) $this->db->setQuery($query)->loadResult();
    }

    public function countPendingPayments(): int
    {
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__jsm_payments'))
            ->whereIn($this->db->quoteName('status'), PaymentStatus::awaitingValues(), ParameterType::STRING);

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /** @return array<string,string> currency => decimal string */
    public function revenueByCurrency(?DateRange $range): array
    {
        $query = $this->db->createQuery()
            ->select([
                $this->db->quoteName('currency'),
                'SUM(' . $this->db->quoteName('amount') . ' - ' . $this->db->quoteName('refunded_amount') . ') AS ' . $this->db->quoteName('total'),
            ])
            ->from($this->db->quoteName('#__jsm_payments'))
            ->whereIn($this->db->quoteName('status'), PaymentStatus::revenueValues(), ParameterType::STRING)
            // Membership revenue only, as in the reports: donations are counted apart.
            ->where('NOT EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__jsm_donations', 'd') . ' WHERE ' . $this->db->quoteName('d.order_id')
                . ' = ' . $this->db->quoteName('#__jsm_payments.order_id') . ')')
            ->group($this->db->quoteName('currency'))
            ->order($this->db->quoteName('currency'));

        if ($range !== null) {
            $start = $range->startDb();
            $end   = $range->endDb();
            $query->where($this->db->quoteName('paid_at') . ' >= :start')
                ->where($this->db->quoteName('paid_at') . ' < :end')
                ->bind(':start', $start)
                ->bind(':end', $end);
        }

        $rows   = $this->db->setQuery($query)->loadObjectList();
        $result = [];

        foreach ($rows as $row) {
            $result[(string) $row->currency] = self::normaliseDecimal((string) $row->total);
        }

        return $result;
    }

    /** Subscriptions whose access started (activated) inside the range. */
    public function countNewSubscriptions(DateRange $range): int
    {
        $start    = $range->startDb();
        $end      = $range->endDb();
        $excluded = [SubscriptionStatus::Pending->value, SubscriptionStatus::Failed->value];

        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__jsm_subscriptions'))
            ->where($this->db->quoteName('start_date') . ' >= :start')
            ->where($this->db->quoteName('start_date') . ' < :end')
            ->whereNotIn($this->db->quoteName('status'), $excluded, ParameterType::STRING)
            ->bind(':start', $start)
            ->bind(':end', $end);

        return (int) $this->db->setQuery($query)->loadResult();
    }

    /** @return array{created:int, paid:int} renewal orders created in range and how many are paid */
    public function renewalStats(DateRange $range): array
    {
        $start   = $range->startDb();
        $end     = $range->endDb();
        $renewal = OrderType::Renewal->value;
        $paid    = OrderStatus::Paid->value;

        $query = $this->db->createQuery()
            ->select([
                'COUNT(*) AS ' . $this->db->quoteName('created_count'),
                'COALESCE(SUM(CASE WHEN ' . $this->db->quoteName('status') . ' = :paid THEN 1 ELSE 0 END), 0) AS ' . $this->db->quoteName('paid_count'),
            ])
            ->from($this->db->quoteName('#__jsm_orders'))
            ->where($this->db->quoteName('order_type') . ' = :type')
            ->where($this->db->quoteName('created') . ' >= :start')
            ->where($this->db->quoteName('created') . ' < :end')
            ->bind(':paid', $paid)
            ->bind(':type', $renewal)
            ->bind(':start', $start)
            ->bind(':end', $end);

        $row = $this->db->setQuery($query)->loadObject();

        return ['created' => (int) ($row->created_count ?? 0), 'paid' => (int) ($row->paid_count ?? 0)];
    }

    /** @return list<object> */
    public function recentTransactions(int $limit): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(
                ['t.id', 't.type', 't.status', 't.amount', 't.currency', 't.provider', 't.created', 'p.payment_number', 'o.order_number', 'u.name'],
                ['id', 'type', 'status', 'amount', 'currency', 'provider', 'created', 'payment_number', 'order_number', 'user_name']
            ))
            ->from($this->db->quoteName('#__jsm_transactions', 't'))
            ->join('INNER', $this->db->quoteName('#__jsm_payments', 'p'), $this->db->quoteName('p.id') . ' = ' . $this->db->quoteName('t.payment_id'))
            ->join('INNER', $this->db->quoteName('#__jsm_orders', 'o'), $this->db->quoteName('o.id') . ' = ' . $this->db->quoteName('t.order_id'))
            ->join('LEFT', $this->db->quoteName('#__users', 'u'), $this->db->quoteName('u.id') . ' = ' . $this->db->quoteName('o.user_id'))
            ->order($this->db->quoteName('t.created') . ' DESC, ' . $this->db->quoteName('t.id') . ' DESC')
            ->setLimit(max(1, $limit));

        return $this->db->setQuery($query)->loadObjectList();
    }

    /** @return list<object> Active subscriptions ending within the next $days days. */
    public function upcomingExpirations(int $days, int $limit): array
    {
        $now    = $this->clock->now();
        $from   = $now->format(DateRange::DB_FORMAT);
        $to     = $now->modify('+' . max(1, $days) . ' days')->format(DateRange::DB_FORMAT);
        $active = SubscriptionStatus::Active->value;

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(
                ['s.id', 's.end_date', 's.auto_renew_status', 'pl.title', 'u.name', 'u.email'],
                ['id', 'end_date', 'auto_renew_status', 'plan_title', 'user_name', 'user_email']
            ))
            ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
            ->join('INNER', $this->db->quoteName('#__jsm_plans', 'pl'), $this->db->quoteName('pl.id') . ' = ' . $this->db->quoteName('s.plan_id'))
            ->join('LEFT', $this->db->quoteName('#__users', 'u'), $this->db->quoteName('u.id') . ' = ' . $this->db->quoteName('s.user_id'))
            ->where($this->db->quoteName('s.status') . ' = :active')
            ->where($this->db->quoteName('s.end_date') . ' >= :from')
            ->where($this->db->quoteName('s.end_date') . ' < :to')
            ->order($this->db->quoteName('s.end_date') . ' ASC')
            ->bind(':active', $active)
            ->bind(':from', $from)
            ->bind(':to', $to)
            ->setLimit(max(1, $limit));

        return $this->db->setQuery($query)->loadObjectList();
    }

    private static function normaliseDecimal(string $value): string
    {
        // DB returns DECIMAL sums as strings (e.g. "1500.00"); keep them as-is, never float.
        return preg_match('/^-?\d+(\.\d+)?$/', $value) ? $value : '0.00';
    }
}
