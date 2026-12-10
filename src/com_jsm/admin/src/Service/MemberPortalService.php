<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Read-only view of ONE member's own data for the frontend portal.
 * Every query is scoped by the authenticated user id passed in by the caller,
 * never by a request parameter (IDOR protection).
 */
final class MemberPortalService
{
    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * @return array{member: ?object, subscriptions: list<object>, entitled: bool}
     */
    public function getOverview(int $userId): array
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('An authenticated user id is required');
        }

        $member = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'status', 'created']))
                ->from($this->db->quoteName('#__jsm_members'))
                ->where($this->db->quoteName('user_id') . ' = :uid')
                ->bind(':uid', $userId, ParameterType::INTEGER)
        )->loadObject();

        $subscriptions = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(
                    [
                        's.id', 's.plan_id', 's.status', 's.auto_renew_status', 's.start_date', 's.end_date', 's.grace_end',
                        's.trial_end', 's.next_billing_at', 's.cancel_at_period_end', 's.pending_plan_id', 'p.title', 'p.plan_type',
                        'p.allow_auto_renew', 'p.is_lifetime', 'p.duration_days', 'pp.title',
                    ],
                    [
                        'id', 'plan_id', 'status', 'auto_renew_status', 'start_date', 'end_date', 'grace_end',
                        'trial_end', 'next_billing_at', 'cancel_at_period_end', 'pending_plan_id', 'plan_title', 'plan_type',
                        'allow_auto_renew', 'is_lifetime', 'duration_days', 'pending_plan_title',
                    ]
                ))
                ->select('(SELECT MIN(' . $this->db->quoteName('o.id') . ') FROM ' . $this->db->quoteName('#__jsm_orders', 'o')
                    . ' WHERE ' . $this->db->quoteName('o.subscription_id') . ' = ' . $this->db->quoteName('s.id')
                    . ' AND ' . $this->db->quoteName('o.status') . ' = ' . $this->db->quote('pending') . ') AS ' . $this->db->quoteName('open_order_id'))
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->join('INNER', $this->db->quoteName('#__jsm_plans', 'p'), $this->db->quoteName('p.id') . ' = ' . $this->db->quoteName('s.plan_id'))
                ->join('LEFT', $this->db->quoteName('#__jsm_plans', 'pp'), $this->db->quoteName('pp.id') . ' = ' . $this->db->quoteName('s.pending_plan_id'))
                ->where($this->db->quoteName('s.user_id') . ' = :uid')
                ->order($this->db->quoteName('s.created') . ' DESC, ' . $this->db->quoteName('s.id') . ' DESC')
                ->bind(':uid', $userId, ParameterType::INTEGER)
        )->loadObjectList();

        $entitled = false;

        foreach ($subscriptions as $row) {
            $status = SubscriptionStatus::tryFrom((string) $row->status);

            if ($status !== null && $status->isEntitled()) {
                $entitled = true;
            }
        }

        // A suspended member has no entitlement regardless of subscription rows.
        if ($member !== null && $member->status === 'suspended') {
            $entitled = false;
        }

        return ['member' => $member ?: null, 'subscriptions' => $subscriptions, 'entitled' => $entitled];
    }
}
