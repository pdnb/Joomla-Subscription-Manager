<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\ContentPreview;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\ResourceType;
use Jsm\Component\Jsm\Administrator\Domain\RestrictionMode;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Administrator management of access rules (articles, categories, menu items, modules) and of the plan mapping in
 * #__jsm_plan_access that goes with them. One rule per resource; every change is audited.
 */
final class AccessRuleService
{
    public const MAX_MESSAGE = 2000;

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx
    ) {
    }

    public function get(int $id): object
    {
        $query = $this->db->createQuery()
            ->select('*')
            ->from($this->db->quoteName('#__jsm_access_rules'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $row = $this->db->setQuery($query)->loadObject();

        if (!$row) {
            throw new NotFoundException('COM_JSM_ERROR_RULE_NOT_FOUND');
        }

        $row->plan_ids = $this->planIds((string) $row->resource_type, (int) $row->resource_id);

        return $row;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> validated column values plus plan_ids
     * @throws ValidationException
     */
    public function normalise(array $input): array
    {
        $errors = [];
        $type   = ResourceType::tryFrom((string) ($input['resource_type'] ?? ''));

        if ($type === null || !$type->usesRules()) {
            $errors['resource_type'] = 'COM_JSM_ERROR_RULE_TYPE';
        }

        $resourceId = (int) ($input['resource_id'] ?? 0);

        if ($type !== null && $type->usesRules() && ($resourceId <= 0 || !$this->resourceExists($type, $resourceId))) {
            $errors['resource_id'] = 'COM_JSM_ERROR_RULE_RESOURCE';
        }

        $mode = RestrictionMode::tryFrom((string) ($input['restriction_mode'] ?? ''));

        if ($type !== null && ($mode === null || !\in_array($mode, $type->allowedModes(), true))) {
            $errors['restriction_mode'] = 'COM_JSM_ERROR_RULE_MODE';
        }

        $preview = (int) ($input['preview_length'] ?? 0);

        if ($preview < 0 || $preview > ContentPreview::MAX_LENGTH) {
            $errors['preview_length'] = 'COM_JSM_ERROR_RULE_PREVIEW_LENGTH';
        }

        $message = trim(str_replace("\r\n", "\n", (string) ($input['message'] ?? '')));

        if (mb_strlen($message) > self::MAX_MESSAGE) {
            $errors['message'] = 'COM_JSM_ERROR_RULE_MESSAGE';
        }

        $redirect = trim((string) ($input['redirect_url'] ?? ''));

        if ($redirect !== '' && !self::isLocalUrl($redirect)) {
            $errors['redirect_url'] = 'COM_JSM_ERROR_RULE_REDIRECT';
        }

        $state = (int) ($input['state'] ?? 1);

        if (!\in_array($state, [0, 1, 2, -2], true)) {
            $errors['state'] = 'COM_JSM_ERROR_STATE_INVALID';
        }

        $plans = array_values(array_unique(array_filter(array_map('intval', (array) ($input['plan_ids'] ?? [])), static fn (int $id): bool => $id > 0)));
        sort($plans);

        if ($plans !== [] && \count($plans) !== $this->countPlans($plans)) {
            $errors['plan_ids'] = 'COM_JSM_ERROR_RULE_PLANS';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        /** @var ResourceType $type */
        /** @var RestrictionMode $mode */
        return [
            'title'            => mb_substr(trim((string) ($input['title'] ?? '')), 0, 255),
            'resource_type'    => $type->value,
            'resource_id'      => $resourceId,
            'restriction_mode' => $mode->value,
            'preview_length'   => $mode === RestrictionMode::Preview ? $preview : 0,
            'message'          => $message,
            'redirect_url'     => $redirect,
            'state'            => $state,
            'plan_ids'         => $plans,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @throws ValidationException|NotFoundException
     */
    public function save(array $input, int $actorId, int $id = 0): int
    {
        $data = $this->normalise($input);

        return $this->tx->run(function () use ($data, $actorId, $id): int {
            $old = $id ? (array) $this->get($id) : null;

            if ($old !== null) {
                $this->tx->lock('#__jsm_access_rules', $id);
            }

            $existing = $this->ruleFor((string) $data['resource_type'], (int) $data['resource_id']);

            if ($existing !== null && $existing !== $id) {
                throw new ValidationException(['resource_id' => 'COM_JSM_ERROR_RULE_DUPLICATE']);
            }

            $plans = $data['plan_ids'];
            unset($data['plan_ids']);

            $now = $this->clock->now()->format(DateRange::DB_FORMAT);
            $row = (object) $data;
            $row->modified    = $now;
            $row->modified_by = $actorId;

            if ($id) {
                $row->id = $id;
                $this->db->updateObject('#__jsm_access_rules', $row, 'id', true);
                $this->replacePlans((string) $old['resource_type'], (int) $old['resource_id'], []);
            } else {
                $row->created    = $now;
                $row->created_by = $actorId;
                $this->db->insertObject('#__jsm_access_rules', $row, 'id');
                $id = (int) $row->id;
            }

            $this->replacePlans((string) $data['resource_type'], (int) $data['resource_id'], $plans);

            $new = $data + ['plan_ids' => $plans];
            $this->audit->record(
                $old ? 'access_rule.update' : 'access_rule.create',
                'access_rule',
                $id,
                AuditLogService::ACTOR_ADMIN,
                $actorId,
                $old ? array_intersect_key($old, $new) : null,
                $new
            );

            return $id;
        });
    }

    /** Removes the rule and its plan mapping: the resource becomes public again. */
    public function delete(int $id, int $actorId): void
    {
        $this->tx->run(function () use ($id, $actorId): void {
            $old = (array) $this->get($id);
            $this->replacePlans((string) $old['resource_type'], (int) $old['resource_id'], []);

            $query = $this->db->createQuery()
                ->delete($this->db->quoteName('#__jsm_access_rules'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER);
            $this->db->setQuery($query)->execute();

            $this->audit->record('access_rule.delete', 'access_rule', $id, AuditLogService::ACTOR_ADMIN, $actorId, $old, null);
        });
    }

    /** @return list<int> */
    public function planIds(string $type, int $resourceId): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('plan_id'))
            ->from($this->db->quoteName('#__jsm_plan_access'))
            ->where($this->db->quoteName('resource_type') . ' = :type')
            ->where($this->db->quoteName('resource_id') . ' = :id')
            ->order($this->db->quoteName('plan_id'))
            ->bind(':type', $type)
            ->bind(':id', $resourceId, ParameterType::INTEGER);

        return array_values(array_map('intval', $this->db->setQuery($query)->loadColumn()));
    }

    /**
     * Replaces the plans mapped to a resource. Also used for downloads.
     *
     * @param list<int> $planIds
     */
    public function replacePlans(string $type, int $resourceId, array $planIds): void
    {
        $query = $this->db->createQuery()
            ->delete($this->db->quoteName('#__jsm_plan_access'))
            ->where($this->db->quoteName('resource_type') . ' = :type')
            ->where($this->db->quoteName('resource_id') . ' = :id')
            ->bind(':type', $type)
            ->bind(':id', $resourceId, ParameterType::INTEGER);
        $this->db->setQuery($query)->execute();

        $now = $this->clock->now()->format(DateRange::DB_FORMAT);

        foreach ($planIds as $planId) {
            $row = (object) ['plan_id' => $planId, 'resource_type' => $type, 'resource_id' => $resourceId, 'created' => $now];
            $this->db->insertObject('#__jsm_plan_access', $row);
        }
    }

    public function resourceExists(ResourceType $type, int $id): bool
    {
        $query = $this->db->createQuery()->select('1')->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);

        switch ($type) {
            case ResourceType::Article:
                $query->from($this->db->quoteName('#__content'));
                break;
            case ResourceType::Category:
                $query->from($this->db->quoteName('#__categories'))->where($this->db->quoteName('extension') . ' = ' . $this->db->quote('com_content'));
                break;
            case ResourceType::Menu:
                $query->from($this->db->quoteName('#__menu'))->where($this->db->quoteName('client_id') . ' = 0')->where($this->db->quoteName('id') . ' > 1');
                break;
            case ResourceType::Module:
                $query->from($this->db->quoteName('#__modules'))->where($this->db->quoteName('client_id') . ' = 0');
                break;
            case ResourceType::Download:
                $query->from($this->db->quoteName('#__jsm_downloads'));
                break;
        }

        return (bool) $this->db->setQuery($query)->loadResult();
    }

    /**
     * A redirect target must stay on this site: a root-relative path or a Joomla "index.php?..." URL.
     * Anything with a scheme, a protocol-relative "//" or a backslash is refused (open-redirect protection).
     */
    public static function isLocalUrl(string $url): bool
    {
        if (\strlen($url) > 500 || preg_match('/[\x00-\x20\\\\]/', $url) || str_starts_with($url, '//')) {
            return false;
        }

        return (bool) preg_match('#^(/[^/]|/$|index\.php(\?|$))#', $url) && !preg_match('#^[a-z][a-z0-9+.-]*:#i', $url);
    }

    private function ruleFor(string $type, int $resourceId): ?int
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName('#__jsm_access_rules'))
            ->where($this->db->quoteName('resource_type') . ' = :type')
            ->where($this->db->quoteName('resource_id') . ' = :id')
            ->bind(':type', $type)
            ->bind(':id', $resourceId, ParameterType::INTEGER);
        $id = $this->db->setQuery($query)->loadResult();

        return $id ? (int) $id : null;
    }

    /** @param list<int> $ids */
    private function countPlans(array $ids): int
    {
        $query = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__jsm_plans'))
            ->whereIn($this->db->quoteName('id'), $ids);

        return (int) $this->db->setQuery($query)->loadResult();
    }
}
