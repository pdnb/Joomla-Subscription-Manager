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
            $this->db->getQuery(true)
                ->select($this->db->quoteName(['id', 'status', 'created']))
                ->from($this->db->quoteName('#__jsm_members'))
                ->where($this->db->quoteName('user_id') . ' = :uid')
                ->bind(':uid', $userId, ParameterType::INTEGER)
        )->loadObject();

        $subscriptions = $this->db->setQuery(
            $this->db->getQuery(true)
                ->select($this->db->quoteName(
                    ['s.id', 's.status', 's.auto_renew_status', 's.start_date', 's.end_date', 's.grace_end', 'p.title'],
                    ['id', 'status', 'auto_renew_status', 'start_date', 'end_date', 'grace_end', 'plan_title']
                ))
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->join('INNER', $this->db->quoteName('#__jsm_plans', 'p'), $this->db->quoteName('p.id') . ' = ' . $this->db->quoteName('s.plan_id'))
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
