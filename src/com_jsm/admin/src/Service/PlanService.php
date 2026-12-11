<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\PlanDefinition;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Plan administration. Historical prices live in #__jsm_order_items snapshots, so editing a plan never
 * rewrites history; plans referenced by orders or subscriptions can be unpublished/archived but not deleted.
 */
final class PlanService
{
    /** Columns whose changes are written to the audit log. */
    private const AUDITED = ['title', 'plan_type', 'price', 'currency', 'interval_unit', 'interval_count', 'duration_days', 'trial_days', 'is_lifetime', 'fixed_end_month', 'fixed_end_day', 'grace_days', 'allow_auto_renew', 'state', 'access'];

    private readonly TransactionRunner $tx;

    /**
     * @param TransactionRunner|null $tx the request's shared runner, so a save can join an outer transaction
     *                                   (plan + user group mapping); a private one when omitted
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly string $defaultCurrency,
        ?TransactionRunner $tx = null
    ) {
        $this->tx = $tx ?? new TransactionRunner($db);
    }

    /**
     * Creates or updates a plan and replaces its feature list, atomically (joins an open transaction).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException|NotFoundException
     */
    public function save(array $input, int $actorId): int
    {
        $id     = (int) ($input['id'] ?? 0);
        $now    = $this->clock->now();
        $record = PlanDefinition::normalise($input, $this->defaultCurrency, $now);
        $old    = $id > 0 ? $this->find($id) : null;

        if ($id > 0 && $old === null) {
            throw new NotFoundException('COM_JSM_ERROR_PLAN_NOT_FOUND');
        }

        if ($this->aliasTaken($record['alias'], $id)) {
            throw new ValidationException(['alias' => 'COM_JSM_ERROR_PLAN_ALIAS_TAKEN']);
        }

        $features = $record['features'];
        unset($record['features']);
        $stamp = $now->format(DateRange::DB_FORMAT);

        return $this->tx->run(function () use ($record, $stamp, $actorId, $id, $old, $features): int {
            $row = (object) $record;
            $row->modified    = $stamp;
            $row->modified_by = $actorId;

            if ($id === 0) {
                $row->created    = $stamp;
                $row->created_by = $actorId;
                $this->db->insertObject('#__jsm_plans', $row, 'id');
                $id = (int) $row->id;
            } else {
                $row->id = $id;
                $this->db->updateObject('#__jsm_plans', $row, 'id', true);
            }

            $this->replaceFeatures($id, $features);

            $oldAudit = $old === null ? null : array_intersect_key((array) $old, array_flip(self::AUDITED));
            $newAudit = array_intersect_key($record, array_flip(self::AUDITED));

            if ($oldAudit === null || self::changed($oldAudit, $newAudit) !== []) {
                $this->audit->record(
                    $old === null ? 'plan.create' : 'plan.update',
                    'plan',
                    $id,
                    AuditLogService::ACTOR_ADMIN,
                    $actorId,
                    $oldAudit === null ? null : array_intersect_key($oldAudit, self::changed($oldAudit, $newAudit)),
                    $oldAudit === null ? $newAudit : self::changed($oldAudit, $newAudit)
                );
            }

            return $id;
        });
    }

    public function find(int $id): ?object
    {
        $row = $this->db->setQuery(
            $this->db->createQuery()
                ->select('*')
                ->from($this->db->quoteName('#__jsm_plans'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadObject();

        return $row ?: null;
    }

    /** @return list<object> */
    public function getFeatures(int $planId): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'title', 'description', 'ordering']))
                ->from($this->db->quoteName('#__jsm_plan_features'))
                ->where($this->db->quoteName('plan_id') . ' = :id')
                ->order($this->db->quoteName('ordering') . ' ASC, ' . $this->db->quoteName('id') . ' ASC')
                ->bind(':id', $planId, ParameterType::INTEGER)
        )->loadObjectList();
    }

    /**
     * Counts history that references the plan. Any non-zero value blocks deletion.
     *
     * @return array{order_items: int, subscriptions: int}
     */
    public function usage(int $planId): array
    {
        $count = function (string $table) use ($planId): int {
            return (int) $this->db->setQuery(
                $this->db->createQuery()
                    ->select('COUNT(*)')
                    ->from($this->db->quoteName($table))
                    ->where($this->db->quoteName('plan_id') . ' = :id')
                    ->bind(':id', $planId, ParameterType::INTEGER)
            )->loadResult();
        };

        // A scheduled downgrade (pending_plan_id) also holds the plan.
        $scheduled = (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__jsm_subscriptions'))
                ->where($this->db->quoteName('pending_plan_id') . ' = :id' . ' AND ' . $this->db->quoteName('plan_id') . ' <> :id2')
                ->bind(':id', $planId, ParameterType::INTEGER)
                ->bind(':id2', $planId, ParameterType::INTEGER)
        )->loadResult();

        return ['order_items' => $count('#__jsm_order_items'), 'subscriptions' => $count('#__jsm_subscriptions') + $scheduled];
    }

    /**
     * Deletes a plan only when no order item or subscription references it.
     *
     * @throws StateConflictException|NotFoundException
     */
    public function delete(int $planId, int $actorId): void
    {
        $this->db->transactionStart();

        try {
            // Lock the plan row so no order can reference it between the check and the delete.
            // (Bound parameters do not survive string concatenation, so the id is an int literal.)
            $plan = $this->db->setQuery(
                $this->db->createQuery()
                    ->select('*')
                    ->from($this->db->quoteName('#__jsm_plans'))
                    ->where($this->db->quoteName('id') . ' = ' . (int) $planId)
                    . ' FOR UPDATE'
            )->loadObject();

            if (!$plan) {
                throw new NotFoundException('COM_JSM_ERROR_PLAN_NOT_FOUND');
            }

            $usage = $this->usage($planId);

            if ($usage['order_items'] > 0 || $usage['subscriptions'] > 0) {
                throw new StateConflictException('COM_JSM_ERROR_PLAN_IN_USE');
            }

            $this->db->setQuery(
                $this->db->createQuery()
                    ->delete($this->db->quoteName('#__jsm_plans'))
                    ->where($this->db->quoteName('id') . ' = :id')
                    ->bind(':id', $planId, ParameterType::INTEGER)
            )->execute();

            $this->audit->record('plan.delete', 'plan', $planId, AuditLogService::ACTOR_ADMIN, $actorId, array_intersect_key((array) $plan, array_flip(self::AUDITED)));
            $this->db->transactionCommit();
        } catch (\Throwable $e) {
            $this->db->transactionRollback();
            throw $e;
        }
    }

    /** Records publish / unpublish / archive / trash in the audit log. */
    public function recordStateChange(int $planId, int $state, int $actorId): void
    {
        $this->audit->record('plan.state', 'plan', $planId, AuditLogService::ACTOR_ADMIN, $actorId, null, ['state' => $state]);
    }

    private function aliasTaken(string $alias, int $excludeId): bool
    {
        return (int) $this->db->setQuery(
            $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__jsm_plans'))
                ->where($this->db->quoteName('alias') . ' = :alias')
                ->where($this->db->quoteName('id') . ' <> :id')
                ->bind(':alias', $alias)
                ->bind(':id', $excludeId, ParameterType::INTEGER)
        )->loadResult() > 0;
    }

    /** @param list<array{title: string, description: string}> $features */
    private function replaceFeatures(int $planId, array $features): void
    {
        $this->db->setQuery(
            $this->db->createQuery()
                ->delete($this->db->quoteName('#__jsm_plan_features'))
                ->where($this->db->quoteName('plan_id') . ' = :id')
                ->bind(':id', $planId, ParameterType::INTEGER)
        )->execute();

        foreach ($features as $i => $feature) {
            $row = (object) [
                'plan_id'     => $planId,
                'title'       => $feature['title'],
                'description' => $feature['description'],
                'ordering'    => $i + 1,
                'state'       => 1,
            ];
            $this->db->insertObject('#__jsm_plan_features', $row);
        }
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return array<string, mixed> new values of keys that changed
     */
    private static function changed(array $old, array $new): array
    {
        $diff = [];

        foreach ($new as $key => $value) {
            $before = $old[$key] ?? null;

            if ((string) $before !== (string) $value || ($before === null) !== ($value === null)) {
                $diff[$key] = $value;
            }
        }

        return $diff;
    }
}
