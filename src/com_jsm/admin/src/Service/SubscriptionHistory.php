<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Append-only lifecycle log (#__jsm_subscription_history). UNIQUE(payment_id, action) makes a payment able to
 * trigger a given action once only, which is the last line of defence against double activation.
 */
final class SubscriptionHistory
{
    public const CREATE           = 'create';
    public const ACTIVATE         = 'activate';
    public const RENEW            = 'renew';
    public const UPGRADE          = 'upgrade';
    public const DOWNGRADE        = 'downgrade';
    public const CHANGE_SCHEDULED = 'change_scheduled';
    public const CHANGE_CLEARED   = 'change_cleared';
    public const CANCEL           = 'cancel';
    public const CANCEL_SCHEDULED = 'cancel_scheduled';
    public const CANCEL_UNDONE    = 'cancel_undone';
    public const AUTO_RENEW       = 'auto_renew';
    public const SUSPEND          = 'suspend';
    public const RESUME           = 'resume';
    public const GRACE            = 'grace';
    public const EXPIRE           = 'expire';
    public const FAIL             = 'fail';
    public const RENEWAL_FAILED   = 'renewal_failed';

    /** Actions that can change plan entitlement even when the status stays the same. */
    private const ENTITLEMENT_ACTIONS = [self::ACTIVATE, self::RENEW, self::UPGRADE, self::DOWNGRADE];

    /**
     * @param UserGroupSync|null $groups when set, Joomla user groups are re-synced after every entitlement change,
     *                                   inside the transaction of the operation that recorded it
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly ?UserGroupSync $groups = null
    ) {
    }

    /**
     * @param array{from_plan_id?: ?int, to_plan_id?: ?int, end_date_before?: ?string, end_date_after?: ?string,
     *              order_id?: ?int, payment_id?: ?int, reason?: ?string} $context
     */
    public function record(
        int $subscriptionId,
        string $action,
        ?string $fromStatus,
        string $toStatus,
        string $actorType,
        ?int $actorId,
        array $context = []
    ): void {
        $row = (object) [
            'subscription_id' => $subscriptionId,
            'action'          => $action,
            'from_status'     => $fromStatus,
            'to_status'       => $toStatus,
            'from_plan_id'    => $context['from_plan_id'] ?? null,
            'to_plan_id'      => $context['to_plan_id'] ?? null,
            'end_date_before' => $context['end_date_before'] ?? null,
            'end_date_after'  => $context['end_date_after'] ?? null,
            'order_id'        => $context['order_id'] ?? null,
            'payment_id'      => $context['payment_id'] ?? null,
            'reason'          => isset($context['reason']) ? mb_substr((string) $context['reason'], 0, 500) : null,
            'actor_type'      => $actorType,
            'actor_id'        => $actorId,
            'created'         => $this->clock->now()->format(DateRange::DB_FORMAT),
        ];

        $this->db->insertObject('#__jsm_subscription_history', $row);

        // Every status transition is recorded here, after the subscription row was updated: one choke point.
        if ($this->groups !== null && ($fromStatus !== $toStatus || \in_array($action, self::ENTITLEMENT_ACTIONS, true))) {
            $userId = (int) $this->db->setQuery(
                $this->db->createQuery()
                    ->select($this->db->quoteName('user_id'))
                    ->from($this->db->quoteName('#__jsm_subscriptions'))
                    ->where($this->db->quoteName('id') . ' = :sid')
                    ->bind(':sid', $subscriptionId, ParameterType::INTEGER)
            )->loadResult();

            if ($userId > 0) {
                $this->groups->syncUser($userId, $actorType, $actorId);
            }
        }
    }
}
