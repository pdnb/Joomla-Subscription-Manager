<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\ResourceType;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;

/**
 * Builds the searchable admin list queries. Kept out of the ListModels so they can be
 * exercised against a real database in integration tests.
 */
final class ListQueries
{
    public const PLAN_ORDERING   = ['p.id', 'p.title', 'p.plan_type', 'p.price', 'p.state', 'p.ordering', 'subscriber_count'];
    public const MEMBER_ORDERING = ['m.id', 'u.name', 'u.username', 'u.email', 'm.status', 'm.created', 'active_count'];
    public const SUBSCRIPTION_ORDERING = ['s.id', 'u.name', 'p.title', 's.status', 's.end_date', 's.created'];
    public const ORDER_ORDERING = ['o.id', 'o.order_number', 'u.name', 'o.status', 'o.total', 'o.created', 'o.paid_at'];
    public const COUPON_ORDERING = ['c.id', 'c.code', 'c.state', 'c.usage_count', 'c.ends_at'];
    public const PAYMENT_ORDERING = ['p.id', 'p.payment_number', 'u.name', 'p.status', 'p.amount', 'p.created', 'p.paid_at'];
    public const RULE_ORDERING = ['r.id', 'r.title', 'r.resource_type', 'r.state'];
    public const DOWNLOAD_ORDERING = ['d.id', 'd.title', 'd.ordering', 'd.state', 'downloads'];
    public const WEBHOOK_ORDERING = ['w.id', 'w.provider', 'w.status', 'w.received_at'];
    public const NOTIFICATION_ORDERING = ['n.id', 'n.event', 'n.status', 'n.created', 'n.sent_at'];
    public const RECEIPT_ORDERING = ['r.id', 'r.receipt_number', 'r.seq', 'r.issued_on', 'r.payer_name', 'r.amount'];
    public const DONATION_ORDERING = ['d.id', 'd.created', 'd.donor_name', 'd.amount', 'o.status'];

    /**
     * @param array{search?: string, state?: string|int|null, plan_type?: string, category_id?: int|string, ordering?: string, direction?: string} $f
     */
    public static function plans(DatabaseInterface $db, array $f): QueryInterface
    {
        $entitled = SubscriptionStatus::entitledValues();
        $countSub = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__jsm_subscriptions', 's'))
            ->where($db->quoteName('s.plan_id') . ' = ' . $db->quoteName('p.id'))
            ->where($db->quoteName('s.status') . ' IN (' . implode(',', array_map([$db, 'quote'], $entitled)) . ')');

        $q = $db->createQuery()
            ->select($db->quoteName([
                'p.id', 'p.title', 'p.alias', 'p.plan_type', 'p.price', 'p.currency', 'p.interval_unit', 'p.interval_count',
                'p.duration_days', 'p.is_lifetime', 'p.state', 'p.ordering', 'p.access', 'p.language', 'p.catid',
                'p.checked_out', 'p.checked_out_time', 'p.fixed_end_month', 'p.fixed_end_day',
            ]))
            ->select('(' . $countSub . ') AS ' . $db->quoteName('subscriber_count'))
            ->select($db->quoteName(['c.title', 'uc.name', 'ag.title'], ['category_title', 'editor', 'access_level']))
            ->from($db->quoteName('#__jsm_plans', 'p'))
            ->join('LEFT', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('p.catid'))
            ->join('LEFT', $db->quoteName('#__users', 'uc'), $db->quoteName('uc.id') . ' = ' . $db->quoteName('p.checked_out'))
            ->join('LEFT', $db->quoteName('#__viewlevels', 'ag'), $db->quoteName('ag.id') . ' = ' . $db->quoteName('p.access'));

        $state = $f['state'] ?? '';

        if (is_numeric($state)) {
            $state = (int) $state;
            $q->where($db->quoteName('p.state') . ' = :state')->bind(':state', $state, ParameterType::INTEGER);
        } elseif ($state !== '*') {
            $q->whereIn($db->quoteName('p.state'), [0, 1]);
        }

        if (!empty($f['plan_type'])) {
            $type = (string) $f['plan_type'];
            $q->where($db->quoteName('p.plan_type') . ' = :type')->bind(':type', $type);
        }

        if (!empty($f['category_id'])) {
            $cat = (int) $f['category_id'];
            $q->where($db->quoteName('p.catid') . ' = :cat')->bind(':cat', $cat, ParameterType::INTEGER);
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            if (stripos($search, 'id:') === 0) {
                $id = (int) substr($search, 3);
                $q->where($db->quoteName('p.id') . ' = :sid')->bind(':sid', $id, ParameterType::INTEGER);
            } else {
                $like = '%' . str_replace(' ', '%', $search) . '%';
                $q->where('(' . $db->quoteName('p.title') . ' LIKE :s1 OR ' . $db->quoteName('p.alias') . ' LIKE :s2)')
                    ->bind(':s1', $like)
                    ->bind(':s2', $like);
            }
        }

        return $q->order(self::orderClause($db, $f, self::PLAN_ORDERING, 'p.ordering'));
    }

    /**
     * @param array{search?: string, status?: string, subscription?: string, ordering?: string, direction?: string} $f
     */
    public static function members(DatabaseInterface $db, array $f): QueryInterface
    {
        $entitled = SubscriptionStatus::entitledValues();
        $countSub = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__jsm_subscriptions', 's'))
            ->where($db->quoteName('s.member_id') . ' = ' . $db->quoteName('m.id'))
            ->where($db->quoteName('s.status') . ' IN (' . implode(',', array_map([$db, 'quote'], $entitled)) . ')');

        $q = $db->createQuery()
            ->select($db->quoteName(['m.id', 'm.user_id', 'm.status', 'm.phone', 'm.company', 'm.created', 'm.suspended_at']))
            ->select($db->quoteName(['u.name', 'u.username', 'u.email', 'u.block'], ['name', 'username', 'email', 'blocked']))
            ->select('(' . $countSub . ') AS ' . $db->quoteName('active_count'))
            ->from($db->quoteName('#__jsm_members', 'm'))
            ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('m.user_id'));

        if (!empty($f['status'])) {
            $status = (string) $f['status'];
            $q->where($db->quoteName('m.status') . ' = :status')->bind(':status', $status);
        }

        if (($f['subscription'] ?? '') === 'active') {
            $q->having($db->quoteName('active_count') . ' > 0');
        } elseif (($f['subscription'] ?? '') === 'none') {
            $q->having($db->quoteName('active_count') . ' = 0');
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            if (stripos($search, 'id:') === 0) {
                $id = (int) substr($search, 3);
                $q->where($db->quoteName('m.id') . ' = :sid')->bind(':sid', $id, ParameterType::INTEGER);
            } else {
                $like = '%' . str_replace(' ', '%', $search) . '%';
                $q->where('(' . implode(' OR ', [
                    $db->quoteName('u.name') . ' LIKE :s1',
                    $db->quoteName('u.username') . ' LIKE :s2',
                    $db->quoteName('u.email') . ' LIKE :s3',
                    $db->quoteName('m.phone') . ' LIKE :s4',
                    $db->quoteName('m.company') . ' LIKE :s5',
                ]) . ')');

                foreach (['s1', 's2', 's3', 's4', 's5'] as $p) {
                    $q->bind(':' . $p, $like);
                }
            }
        }

        return $q->order(self::orderClause($db, $f, self::MEMBER_ORDERING, 'm.id'));
    }

    /**
     * @param array{search?: string, status?: string, plan_id?: int|string, auto_renew?: string, expiring?: string, ordering?: string, direction?: string} $f
     */
    public static function subscriptions(DatabaseInterface $db, array $f, ?\DateTimeImmutable $now = null): QueryInterface
    {
        $q = $db->createQuery()
            ->select($db->quoteName([
                's.id', 's.user_id', 's.member_id', 's.plan_id', 's.pending_plan_id', 's.status', 's.auto_renew_status', 's.start_date',
                's.end_date', 's.grace_end', 's.next_billing_at', 's.cancel_at_period_end', 's.renewal_count', 's.created',
            ]))
            ->select($db->quoteName(['u.name', 'u.email', 'p.title'], ['name', 'email', 'plan_title']))
            ->from($db->quoteName('#__jsm_subscriptions', 's'))
            ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('s.user_id'))
            ->join('INNER', $db->quoteName('#__jsm_plans', 'p'), $db->quoteName('p.id') . ' = ' . $db->quoteName('s.plan_id'));

        if (!empty($f['status'])) {
            $status = (string) $f['status'];
            $q->where($db->quoteName('s.status') . ' = :status')->bind(':status', $status);
        }

        if (!empty($f['plan_id'])) {
            $planId = (int) $f['plan_id'];
            $q->where($db->quoteName('s.plan_id') . ' = :plan')->bind(':plan', $planId, ParameterType::INTEGER);
        }

        if (!empty($f['auto_renew'])) {
            $auto = (string) $f['auto_renew'];
            $q->where($db->quoteName('s.auto_renew_status') . ' = :auto')->bind(':auto', $auto);
        }

        if (!empty($f['expiring']) && ctype_digit((string) $f['expiring'])) {
            $from  = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $until = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+' . (int) $f['expiring'] . ' days')->format('Y-m-d H:i:s');
            $q->where($db->quoteName('s.status') . " IN ('active', 'grace')")
                ->where($db->quoteName('s.end_date') . ' >= :efrom')
                ->where($db->quoteName('s.end_date') . ' < :euntil')
                ->bind(':efrom', $from)
                ->bind(':euntil', $until);
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            if (stripos($search, 'id:') === 0) {
                $id = (int) substr($search, 3);
                $q->where($db->quoteName('s.id') . ' = :sid')->bind(':sid', $id, ParameterType::INTEGER);
            } else {
                $like = '%' . str_replace(' ', '%', $search) . '%';
                $q->where('(' . $db->quoteName('u.name') . ' LIKE :s1 OR ' . $db->quoteName('u.email') . ' LIKE :s2 OR ' . $db->quoteName('p.title') . ' LIKE :s3)')
                    ->bind(':s1', $like)->bind(':s2', $like)->bind(':s3', $like);
            }
        }

        return $q->order(self::orderClause($db, $f, self::SUBSCRIPTION_ORDERING, 's.id'));
    }

    /**
     * @param array{search?: string, status?: string, order_type?: string, ordering?: string, direction?: string} $f
     */
    public static function orders(DatabaseInterface $db, array $f): QueryInterface
    {
        $q = $db->createQuery()
            ->select($db->quoteName([
                'o.id', 'o.order_number', 'o.user_id', 'o.subscription_id', 'o.order_type', 'o.status', 'o.subtotal', 'o.discount_total',
                'o.total', 'o.currency', 'o.coupon_code', 'o.expires_at', 'o.paid_at', 'o.created',
            ]))
            ->select($db->quoteName(['u.name', 'u.email', 'i.plan_title'], ['name', 'email', 'plan_title']))
            ->from($db->quoteName('#__jsm_orders', 'o'))
            ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('o.user_id'))
            ->join('LEFT', $db->quoteName('#__jsm_order_items', 'i'), $db->quoteName('i.order_id') . ' = ' . $db->quoteName('o.id'));

        if (!empty($f['status'])) {
            $status = (string) $f['status'];
            $q->where($db->quoteName('o.status') . ' = :status')->bind(':status', $status);
        }

        if (!empty($f['order_type'])) {
            $type = (string) $f['order_type'];
            $q->where($db->quoteName('o.order_type') . ' = :otype')->bind(':otype', $type);
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            if (stripos($search, 'id:') === 0) {
                $id = (int) substr($search, 3);
                $q->where($db->quoteName('o.id') . ' = :sid')->bind(':sid', $id, ParameterType::INTEGER);
            } else {
                $like = '%' . str_replace(' ', '%', $search) . '%';
                $q->where('(' . implode(' OR ', [
                    $db->quoteName('o.order_number') . ' LIKE :s1',
                    $db->quoteName('u.name') . ' LIKE :s2',
                    $db->quoteName('u.email') . ' LIKE :s3',
                    $db->quoteName('o.coupon_code') . ' LIKE :s4',
                ]) . ')')->bind(':s1', $like)->bind(':s2', $like)->bind(':s3', $like)->bind(':s4', $like);
            }
        }

        return $q->order(self::orderClause($db, $f, self::ORDER_ORDERING, 'o.id'));
    }

    /**
     * @param array{search?: string, status?: string, provider?: string, ordering?: string, direction?: string} $f
     */
    public static function payments(DatabaseInterface $db, array $f): QueryInterface
    {
        $q = $db->createQuery()
            ->select($db->quoteName([
                'p.id', 'p.payment_number', 'p.order_id', 'p.user_id', 'p.provider', 'p.provider_reference', 'p.amount',
                'p.refunded_amount', 'p.currency', 'p.status', 'p.slip_path', 'p.paid_at', 'p.expires_at', 'p.created',
            ]))
            ->select($db->quoteName(['u.name', 'u.email', 'o.order_number', 'm.title'], ['name', 'email', 'order_number', 'method_title']))
            ->from($db->quoteName('#__jsm_payments', 'p'))
            ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('p.user_id'))
            ->join('LEFT', $db->quoteName('#__jsm_orders', 'o'), $db->quoteName('o.id') . ' = ' . $db->quoteName('p.order_id'))
            ->join('LEFT', $db->quoteName('#__jsm_payment_methods', 'm'), $db->quoteName('m.id') . ' = ' . $db->quoteName('p.payment_method_id'));

        if (!empty($f['status'])) {
            $status = (string) $f['status'];
            $q->where($db->quoteName('p.status') . ' = :status')->bind(':status', $status);
        }

        if (!empty($f['provider'])) {
            $provider = (string) $f['provider'];
            $q->where($db->quoteName('p.provider') . ' = :provider')->bind(':provider', $provider);
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            if (stripos($search, 'id:') === 0) {
                $id = (int) substr($search, 3);
                $q->where($db->quoteName('p.id') . ' = :sid')->bind(':sid', $id, ParameterType::INTEGER);
            } else {
                $like = '%' . str_replace(' ', '%', $search) . '%';
                $q->where('(' . implode(' OR ', [
                    $db->quoteName('p.payment_number') . ' LIKE :s1',
                    $db->quoteName('p.provider_reference') . ' LIKE :s2',
                    $db->quoteName('o.order_number') . ' LIKE :s3',
                    $db->quoteName('u.name') . ' LIKE :s4',
                    $db->quoteName('u.email') . ' LIKE :s5',
                ]) . ')')->bind(':s1', $like)->bind(':s2', $like)->bind(':s3', $like)->bind(':s4', $like)->bind(':s5', $like);
            }
        }

        return $q->order(self::orderClause($db, $f, self::PAYMENT_ORDERING, 'p.id'));
    }

    /**
     * Provider notifications, without payloads (those stay in the database for investigation).
     *
     * @param array{search?: string, status?: string, provider?: string, ordering?: string, direction?: string} $f
     */
    public static function webhookEvents(DatabaseInterface $db, array $f): QueryInterface
    {
        $q = $db->createQuery()
            ->select($db->quoteName([
                'w.id', 'w.provider', 'w.event_id', 'w.event_type', 'w.signature_valid', 'w.status', 'w.error',
                'w.payment_id', 'w.attempts', 'w.received_at', 'w.processed_at',
            ]))
            ->select($db->quoteName('p.payment_number'))
            ->from($db->quoteName('#__jsm_webhook_events', 'w'))
            ->join('LEFT', $db->quoteName('#__jsm_payments', 'p'), $db->quoteName('p.id') . ' = ' . $db->quoteName('w.payment_id'));

        if (!empty($f['status'])) {
            $status = (string) $f['status'];
            $q->where($db->quoteName('w.status') . ' = :status')->bind(':status', $status);
        }

        if (!empty($f['provider'])) {
            $provider = (string) $f['provider'];
            $q->where($db->quoteName('w.provider') . ' = :provider')->bind(':provider', $provider);
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            $like = '%' . $search . '%';
            $q->where('(' . $db->quoteName('w.event_id') . ' LIKE :s1 OR ' . $db->quoteName('w.event_type') . ' LIKE :s2)')
                ->bind(':s1', $like)->bind(':s2', $like);
        }

        return $q->order(self::orderClause($db, $f, self::WEBHOOK_ORDERING, 'w.id'));
    }

    /**
     * Notification history: every queued e-mail with its delivery status. Data (tag values) is not selected here.
     *
     * @param array{search?: string, status?: string, event?: string, ordering?: string, direction?: string} $f
     */
    public static function notifications(DatabaseInterface $db, array $f): QueryInterface
    {
        $q = $db->createQuery()
            ->select($db->quoteName([
                'n.id', 'n.user_id', 'n.event', 'n.template_id', 'n.language', 'n.recipient', 'n.status', 'n.attempts',
                'n.last_error', 'n.next_attempt_at', 'n.sent_at', 'n.related_type', 'n.related_id', 'n.created',
            ]))
            ->select($db->quoteName('u.name', 'user_name'))
            ->from($db->quoteName('#__jsm_notifications', 'n'))
            ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('n.user_id'));

        if (!empty($f['status'])) {
            $status = (string) $f['status'];
            $q->where($db->quoteName('n.status') . ' = :status')->bind(':status', $status);
        }

        if (!empty($f['event'])) {
            $event = (string) $f['event'];
            $q->where($db->quoteName('n.event') . ' = :event')->bind(':event', $event);
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            $like = '%' . $search . '%';
            $q->where('(' . $db->quoteName('n.recipient') . ' LIKE :s1 OR ' . $db->quoteName('u.name') . ' LIKE :s2)')
                ->bind(':s1', $like)->bind(':s2', $like);
        }

        return $q->order(self::orderClause($db, $f, self::NOTIFICATION_ORDERING, 'n.id'));
    }

    /**
     * Receipts with the status of the payment they were issued for. The date filters are inclusive Y-m-d bounds
     * on the issue date.
     *
     * @param array{search?: string, source?: string, series?: string, date_from?: string, date_to?: string, ordering?: string, direction?: string} $f
     */
    public static function receipts(DatabaseInterface $db, array $f): QueryInterface
    {
        $q = $db->createQuery()
            ->select($db->quoteName([
                'r.id', 'r.receipt_number', 'r.seq', 'r.series', 'r.payment_id', 'r.order_id', 'r.user_id', 'r.issued_on', 'r.source',
                'r.payer_name', 'r.payer_email', 'r.description', 'r.amount', 'r.currency', 'r.emailed_at',
            ]))
            ->select($db->quoteName(['p.status', 'p.payment_number', 'o.order_number'], ['payment_status', 'payment_number', 'order_number']))
            ->from($db->quoteName('#__jsm_receipts', 'r'))
            ->join('LEFT', $db->quoteName('#__jsm_payments', 'p'), $db->quoteName('p.id') . ' = ' . $db->quoteName('r.payment_id'))
            ->join('LEFT', $db->quoteName('#__jsm_orders', 'o'), $db->quoteName('o.id') . ' = ' . $db->quoteName('r.order_id'));

        if (!empty($f['source'])) {
            $source = (string) $f['source'];
            $q->where($db->quoteName('r.source') . ' = :source')->bind(':source', $source);
        }

        if (!empty($f['series'])) {
            $series = (string) $f['series'];
            $q->where($db->quoteName('r.series') . ' = :series')->bind(':series', $series);
        }

        $bounds = [];

        foreach (['date_from' => '>=', 'date_to' => '<='] as $key => $op) {
            $date = trim((string) ($f[$key] ?? ''));

            if (preg_match('/^\\d{4}-\\d{2}-\\d{2}/', $date) === 1) {
                $bounds[$key] = substr($date, 0, 10); // bound by reference: one variable per placeholder
                $q->where($db->quoteName('r.issued_on') . ' ' . $op . ' :' . $key)->bind(':' . $key, $bounds[$key]);
            }
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            $like = '%' . str_replace(' ', '%', $search) . '%';
            $q->where('(' . implode(' OR ', [
                $db->quoteName('r.receipt_number') . ' LIKE :s1',
                $db->quoteName('r.payer_name') . ' LIKE :s2',
                $db->quoteName('r.payer_email') . ' LIKE :s3',
                $db->quoteName('r.description') . ' LIKE :s4',
            ]) . ')')->bind(':s1', $like)->bind(':s2', $like)->bind(':s3', $like)->bind(':s4', $like);
        }

        return $q->order(self::orderClause($db, $f, self::RECEIPT_ORDERING, 'r.id'));
    }

    /**
     * Donations with their order, applied payment and receipt. The date filters are inclusive days in $zone.
     *
     * @param array{search?: string, status?: string, date_from?: string, date_to?: string, ordering?: string, direction?: string} $f
     */
    public static function donations(DatabaseInterface $db, array $f, \DateTimeZone $zone): QueryInterface
    {
        $q = $db->createQuery()
            ->select($db->quoteName([
                'd.id', 'd.order_id', 'd.user_id', 'd.payment_id', 'd.donor_name', 'd.donor_country', 'd.tax_id', 'd.address',
                'd.amount', 'd.currency', 'd.created',
            ]))
            ->select($db->quoteName(
                ['u.email', 'o.order_number', 'o.status', 'p.status', 'p.provider', 'm.title', 'r.id', 'r.receipt_number'],
                ['email', 'order_number', 'order_status', 'payment_status', 'provider', 'method_title', 'receipt_id', 'receipt_number']
            ));
        self::donationFilter($db, $q, $f, $zone);

        return $q->order(self::orderClause($db, $f, self::DONATION_ORDERING, 'd.id'));
    }

    /**
     * Totals of the filtered donations that were paid: per currency, their number and amount less refunds.
     *
     * @param array{search?: string, status?: string, date_from?: string, date_to?: string} $f
     */
    public static function donationSums(DatabaseInterface $db, array $f, \DateTimeZone $zone): QueryInterface
    {
        $q = $db->createQuery()
            ->select($db->quoteName('d.currency'))
            ->select('COUNT(*) AS ' . $db->quoteName('donations'))
            ->select('SUM(' . $db->quoteName('p.amount') . ' - ' . $db->quoteName('p.refunded_amount') . ') AS ' . $db->quoteName('net'));
        self::donationFilter($db, $q, $f, $zone);

        return $q->where($db->quoteName('d.payment_id') . ' IS NOT NULL')
            ->group($db->quoteName('d.currency'))
            ->order($db->quoteName('d.currency'));
    }

    /**
     * @param array{search?: string, status?: string, date_from?: string, date_to?: string} $f
     */
    private static function donationFilter(DatabaseInterface $db, QueryInterface $q, array $f, \DateTimeZone $zone): void
    {
        $q->from($db->quoteName('#__jsm_donations', 'd'))
            ->join('INNER', $db->quoteName('#__jsm_orders', 'o'), $db->quoteName('o.id') . ' = ' . $db->quoteName('d.order_id'))
            ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('d.user_id'))
            ->join('LEFT', $db->quoteName('#__jsm_payments', 'p'), $db->quoteName('p.id') . ' = ' . $db->quoteName('d.payment_id'))
            ->join('LEFT', $db->quoteName('#__jsm_payment_methods', 'm'), $db->quoteName('m.id') . ' = ' . $db->quoteName('p.payment_method_id'))
            ->join('LEFT', $db->quoteName('#__jsm_receipts', 'r'), $db->quoteName('r.payment_id') . ' = ' . $db->quoteName('d.payment_id'));

        if (!empty($f['status'])) {
            $status = (string) $f['status'];
            $q->where($db->quoteName('o.status') . ' = :status')->bind(':status', $status);
        }

        $utc    = new \DateTimeZone('UTC');
        $bounds = [];

        foreach (['date_from' => '>=', 'date_to' => '<'] as $key => $op) {
            $date = substr(trim((string) ($f[$key] ?? '')), 0, 10);

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1) {
                $day          = new \DateTimeImmutable($date, $zone);
                $day          = $key === 'date_to' ? $day->modify('+1 day') : $day;
                $bounds[$key] = $day->setTimezone($utc)->format('Y-m-d H:i:s'); // bound by reference: one variable per placeholder
                $q->where($db->quoteName('d.created') . ' ' . $op . ' :' . $key)->bind(':' . $key, $bounds[$key]);
            }
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            $like = '%' . str_replace(' ', '%', $search) . '%';
            $q->where('(' . implode(' OR ', [
                $db->quoteName('d.donor_name') . ' LIKE :s1',
                $db->quoteName('u.email') . ' LIKE :s2',
                $db->quoteName('d.tax_id') . ' LIKE :s3',
                $db->quoteName('r.receipt_number') . ' LIKE :s4',
                $db->quoteName('o.order_number') . ' LIKE :s5',
            ]) . ')')->bind(':s1', $like)->bind(':s2', $like)->bind(':s3', $like)->bind(':s4', $like)->bind(':s5', $like);
        }
    }

    /**
     * @param array{search?: string, state?: string|int|null, ordering?: string, direction?: string} $f
     */
    public static function coupons(DatabaseInterface $db, array $f): QueryInterface
    {
        $q = $db->createQuery()
            ->select($db->quoteName([
                'c.id', 'c.code', 'c.title', 'c.discount_type', 'c.discount_value', 'c.currency', 'c.starts_at', 'c.ends_at',
                'c.usage_limit', 'c.usage_count', 'c.per_member_limit', 'c.state', 'c.created',
            ]))
            ->from($db->quoteName('#__jsm_coupons', 'c'));

        $state = $f['state'] ?? '';

        if (is_numeric($state)) {
            $state = (int) $state;
            $q->where($db->quoteName('c.state') . ' = :state')->bind(':state', $state, ParameterType::INTEGER);
        } elseif ($state !== '*') {
            $q->where($db->quoteName('c.state') . ' IN (0, 1)');
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            $like = '%' . str_replace(' ', '%', $search) . '%';
            $q->where('(' . $db->quoteName('c.code') . ' LIKE :s1 OR ' . $db->quoteName('c.title') . ' LIKE :s2)')
                ->bind(':s1', $like)->bind(':s2', $like);
        }

        return $q->order(self::orderClause($db, $f, self::COUPON_ORDERING, 'c.id'));
    }

    /**
     * Access rules with the title of the protected resource and the plans that unlock it.
     *
     * @param array<string, string> $f
     */
    public static function accessRules(DatabaseInterface $db, array $f): QueryInterface
    {
        $plans = $db->createQuery()
            ->select('GROUP_CONCAT(' . $db->quoteName('p.title') . ' ORDER BY ' . $db->quoteName('p.title') . " SEPARATOR ', ')")
            ->from($db->quoteName('#__jsm_plan_access', 'pa'))
            ->join('INNER', $db->quoteName('#__jsm_plans', 'p'), $db->quoteName('p.id') . ' = ' . $db->quoteName('pa.plan_id'))
            ->where($db->quoteName('pa.resource_type') . ' = ' . $db->quoteName('r.resource_type'))
            ->where($db->quoteName('pa.resource_id') . ' = ' . $db->quoteName('r.resource_id'));

        $q = $db->createQuery()
            ->select($db->quoteName([
                'r.id', 'r.title', 'r.resource_type', 'r.resource_id', 'r.restriction_mode', 'r.preview_length', 'r.redirect_url', 'r.state', 'r.modified',
            ]))
            ->select(
                'COALESCE(' . $db->quoteName('a.title') . ', ' . $db->quoteName('c.title') . ', ' . $db->quoteName('m.title') . ', '
                . $db->quoteName('mo.title') . ') AS ' . $db->quoteName('resource_title')
            )
            ->select('(' . $plans . ') AS ' . $db->quoteName('plan_titles'))
            ->from($db->quoteName('#__jsm_access_rules', 'r'))
            ->join('LEFT', $db->quoteName('#__content', 'a'), $db->quoteName('r.resource_type') . " = 'article' AND " . $db->quoteName('a.id') . ' = ' . $db->quoteName('r.resource_id'))
            ->join('LEFT', $db->quoteName('#__categories', 'c'), $db->quoteName('r.resource_type') . " = 'category' AND " . $db->quoteName('c.id') . ' = ' . $db->quoteName('r.resource_id'))
            ->join('LEFT', $db->quoteName('#__menu', 'm'), $db->quoteName('r.resource_type') . " = 'menu' AND " . $db->quoteName('m.id') . ' = ' . $db->quoteName('r.resource_id'))
            ->join('LEFT', $db->quoteName('#__modules', 'mo'), $db->quoteName('r.resource_type') . " = 'module' AND " . $db->quoteName('mo.id') . ' = ' . $db->quoteName('r.resource_id'));

        $state = $f['state'] ?? '';

        if (is_numeric($state)) {
            $state = (int) $state;
            $q->where($db->quoteName('r.state') . ' = :state')->bind(':state', $state, ParameterType::INTEGER);
        } elseif ($state !== '*') {
            $q->where($db->quoteName('r.state') . ' IN (0, 1)');
        }

        $type = (string) ($f['resource_type'] ?? '');

        if (\in_array($type, ResourceType::ruleValues(), true)) {
            $q->where($db->quoteName('r.resource_type') . ' = :type')->bind(':type', $type);
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            $like = '%' . str_replace(' ', '%', $search) . '%';
            $q->where(
                '(' . $db->quoteName('r.title') . ' LIKE :s1 OR ' . $db->quoteName('a.title') . ' LIKE :s2 OR ' . $db->quoteName('c.title') . ' LIKE :s3 OR '
                . $db->quoteName('m.title') . ' LIKE :s4 OR ' . $db->quoteName('mo.title') . ' LIKE :s5)'
            )->bind([':s1', ':s2', ':s3', ':s4', ':s5'], $like);
        }

        return $q->order(self::orderClause($db, $f, self::RULE_ORDERING, 'r.id'));
    }

    /**
     * Protected downloads with how often each was served.
     *
     * @param array<string, string> $f
     */
    public static function downloads(DatabaseInterface $db, array $f): QueryInterface
    {
        $served = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__jsm_download_logs', 'l'))
            ->where($db->quoteName('l.download_id') . ' = ' . $db->quoteName('d.id'))
            ->where($db->quoteName('l.status') . " = 'served'");

        $plans = $db->createQuery()
            ->select('GROUP_CONCAT(' . $db->quoteName('p.title') . ' ORDER BY ' . $db->quoteName('p.title') . " SEPARATOR ', ')")
            ->from($db->quoteName('#__jsm_plan_access', 'pa'))
            ->join('INNER', $db->quoteName('#__jsm_plans', 'p'), $db->quoteName('p.id') . ' = ' . $db->quoteName('pa.plan_id'))
            ->where($db->quoteName('pa.resource_type') . " = 'download'")
            ->where($db->quoteName('pa.resource_id') . ' = ' . $db->quoteName('d.id'));

        $q = $db->createQuery()
            ->select($db->quoteName([
                'd.id', 'd.title', 'd.original_name', 'd.file_size', 'd.download_limit', 'd.state', 'd.ordering', 'd.modified',
            ]))
            ->select('(' . $served . ') AS ' . $db->quoteName('downloads'))
            ->select('(' . $plans . ') AS ' . $db->quoteName('plan_titles'))
            ->from($db->quoteName('#__jsm_downloads', 'd'));

        $state = $f['state'] ?? '';

        if (is_numeric($state)) {
            $state = (int) $state;
            $q->where($db->quoteName('d.state') . ' = :state')->bind(':state', $state, ParameterType::INTEGER);
        } elseif ($state !== '*') {
            $q->where($db->quoteName('d.state') . ' IN (0, 1)');
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            $like = '%' . str_replace(' ', '%', $search) . '%';
            $q->where('(' . $db->quoteName('d.title') . ' LIKE :s1 OR ' . $db->quoteName('d.original_name') . ' LIKE :s2)')->bind([':s1', ':s2'], $like);
        }

        return $q->order(self::orderClause($db, $f, self::DOWNLOAD_ORDERING, 'd.ordering'));
    }

    /**
     * Whitelisted ORDER BY: column and direction come only from fixed lists.
     *
     * @param array<string, mixed> $f
     * @param list<string>         $allowed
     */
    private static function orderClause(DatabaseInterface $db, array $f, array $allowed, string $default): string
    {
        $col = \in_array($f['ordering'] ?? '', $allowed, true) ? (string) $f['ordering'] : $default;
        $dir = strtoupper((string) ($f['direction'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';

        return $db->quoteName($col) . ' ' . $dir;
    }
}
