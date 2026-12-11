<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\AccessDecision;
use Jsm\Component\Jsm\Administrator\Domain\AccessDeniedException;
use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\ResourceType;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Protected downloads: administrator management and the member-side authorisation that comes before every file is
 * streamed. Files are addressed by a random 32-character token, never by path. Every attempt is logged (served,
 * denied or over the limit), and the optional per-user limit is enforced under a row lock so parallel requests
 * cannot exceed it.
 */
final class DownloadService
{
    public const LOG_SERVED = 'served';
    public const LOG_DENIED = 'denied';
    public const LOG_LIMIT  = 'limit';

    /**
     * @param \Closure(): DownloadStorage $storage
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx,
        private readonly SubscriptionAccessService $access,
        private readonly AccessRuleService $rules,
        private readonly \Closure $storage
    ) {
    }

    public function get(int $id): object
    {
        $query = $this->db->createQuery()
            ->select('*')
            ->from($this->db->quoteName('#__jsm_downloads'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $row = $this->db->setQuery($query)->loadObject();

        if (!$row) {
            throw new NotFoundException('COM_JSM_ERROR_DOWNLOAD_NOT_FOUND');
        }

        $row->plan_ids = $this->rules->planIds(ResourceType::Download->value, $id);

        return $row;
    }

    /**
     * @param array<string, mixed>                                        $input
     * @param array{tmp: string, name: string, is_upload: bool}|null $file  a new file (required when creating)
     * @throws ValidationException|NotFoundException
     */
    public function save(array $input, ?array $file, int $actorId, int $id = 0): int
    {
        $errors = [];
        $title  = trim((string) ($input['title'] ?? ''));

        if ($title === '' || mb_strlen($title) > 255) {
            $errors['title'] = 'COM_JSM_ERROR_DOWNLOAD_TITLE';
        }

        $limitRaw = trim((string) ($input['download_limit'] ?? ''));
        $limit    = $limitRaw === '' || $limitRaw === '0' ? null : (int) $limitRaw;

        if ($limit !== null && ($limit < 1 || $limit > 1000000 || !ctype_digit($limitRaw))) {
            $errors['download_limit'] = 'COM_JSM_ERROR_DOWNLOAD_LIMIT';
        }

        $state = (int) ($input['state'] ?? 1);

        if (!\in_array($state, [0, 1, 2, -2], true)) {
            $errors['state'] = 'COM_JSM_ERROR_STATE_INVALID';
        }

        $plans = array_values(array_unique(array_filter(array_map('intval', (array) ($input['plan_ids'] ?? [])), static fn (int $p): bool => $p > 0)));
        sort($plans);

        if ($id === 0 && $file === null) {
            $errors['file'] = 'COM_JSM_ERROR_DOWNLOAD_FILE_REQUIRED';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $old    = $id ? (array) $this->get($id) : null;
        $stored = $file !== null ? ($this->storage)()->store($file['tmp'], $file['name'], $file['is_upload']) : null;

        try {
            $id = $this->tx->run(function () use ($input, $title, $limit, $state, $plans, $stored, $old, $actorId, $id): int {
                $now = $this->clock->now()->format(DateRange::DB_FORMAT);
                $row = (object) [
                    'title'          => $title,
                    'description'    => mb_substr(trim((string) ($input['description'] ?? '')), 0, 20000),
                    'download_limit' => $limit,
                    'state'          => $state,
                    'ordering'       => (int) ($input['ordering'] ?? ($old['ordering'] ?? 0)),
                    'modified'       => $now,
                    'modified_by'    => $actorId,
                ];

                if ($stored !== null) {
                    $row->stored_path   = $stored['path'];
                    $row->original_name = $stored['name'];
                    $row->mime_type     = $stored['mime'];
                    $row->file_size     = $stored['size'];
                    $row->sha256        = $stored['sha256'];
                }

                if ($old !== null) {
                    $this->tx->lock('#__jsm_downloads', $id);
                    $row->id = $id;
                    $this->db->updateObject('#__jsm_downloads', $row, 'id', true);
                } else {
                    $row->file_token = bin2hex(random_bytes(16));
                    $row->created    = $now;
                    $row->created_by = $actorId;
                    $this->db->insertObject('#__jsm_downloads', $row, 'id');
                    $id = (int) $row->id;
                }

                if ($plans !== [] && \count($plans) !== (int) $this->db->setQuery(
                    $this->db->createQuery()->select('COUNT(*)')->from($this->db->quoteName('#__jsm_plans'))->whereIn($this->db->quoteName('id'), $plans)
                )->loadResult()) {
                    throw new ValidationException(['plan_ids' => 'COM_JSM_ERROR_RULE_PLANS']);
                }

                $this->rules->replacePlans(ResourceType::Download->value, $id, $plans);

                $new = (array) $row + ['plan_ids' => $plans];
                unset($new['stored_path'], $new['modified'], $new['modified_by'], $new['created'], $new['created_by'], $new['file_token']);
                $this->audit->record($old ? 'download.update' : 'download.create', 'download', $id, AuditLogService::ACTOR_ADMIN, $actorId, $old ? array_intersect_key($old, $new) : null, $new);

                return $id;
            });
        } catch (\Throwable $e) {
            if ($stored !== null) {
                ($this->storage)()->delete($stored['path']);
            }

            throw $e;
        }

        if ($stored !== null && $old !== null && (string) $old['stored_path'] !== $stored['path']) {
            ($this->storage)()->delete((string) $old['stored_path']);
        }

        $this->access->reset();

        return $id;
    }

    /** Downloads that were ever served are kept for their history: unpublish or trash them instead. */
    public function delete(int $id, int $actorId): void
    {
        $path = $this->tx->run(function () use ($id, $actorId): string {
            $old = (array) $this->get($id);
            $this->tx->lock('#__jsm_downloads', $id);

            $query = $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__jsm_download_logs'))
                ->where($this->db->quoteName('download_id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER);

            if ((int) $this->db->setQuery($query)->loadResult() > 0) {
                throw new StateConflictException('COM_JSM_ERROR_DOWNLOAD_HAS_HISTORY');
            }

            $this->rules->replacePlans(ResourceType::Download->value, $id, []);
            $query = $this->db->createQuery()
                ->delete($this->db->quoteName('#__jsm_downloads'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER);
            $this->db->setQuery($query)->execute();

            $path = (string) $old['stored_path'];
            unset($old['stored_path']);
            $this->audit->record('download.delete', 'download', $id, AuditLogService::ACTOR_ADMIN, $actorId, $old, null);

            return $path;
        });

        if ($path !== '') {
            ($this->storage)()->delete($path);
        }
    }

    /**
     * Published downloads with what this user may do with each.
     *
     * @return list<object>
     */
    public function listForUser(int $userId, bool $bypass = false): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'title', 'description', 'file_token', 'original_name', 'file_size', 'download_limit', 'modified']))
            ->from($this->db->quoteName('#__jsm_downloads'))
            ->where($this->db->quoteName('state') . ' = 1')
            ->order($this->db->quoteName('ordering') . ' ASC, ' . $this->db->quoteName('title') . ' ASC');
        $rows = $this->db->setQuery($query)->loadObjectList();

        if ($rows === []) {
            return [];
        }

        $ids    = array_map(static fn (object $r): int => (int) $r->id, $rows);
        $used   = $this->servedCounts($userId, $ids);
        $titles = $this->planTitles($ids);

        foreach ($rows as $row) {
            $decision          = $this->access->canAccessResource($userId, ResourceType::Download, (int) $row->id, $bypass);
            $row->accessible   = $decision->granted;
            $row->used         = $used[(int) $row->id] ?? 0;
            $row->remaining    = $row->download_limit === null ? null : max(0, (int) $row->download_limit - $row->used);
            $row->plans        = $titles[(int) $row->id] ?? [];
            $row->limitReached = !$bypass && $row->remaining === 0;
        }

        return $rows;
    }

    /**
     * Authorises one download and logs the attempt. Returns what the controller needs to stream the file.
     *
     * @return array{path: string, name: string, mime: string, size: int}
     * @throws NotFoundException|AccessDeniedException
     */
    public function authorize(string $token, int $userId, bool $bypass, ?string $ip = null, ?string $userAgent = null): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new NotFoundException('COM_JSM_ERROR_DOWNLOAD_NOT_FOUND');
        }

        $result = $this->tx->run(function () use ($token, $userId, $bypass, $ip, $userAgent): array {
            $query = $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName('#__jsm_downloads'))
                ->where($this->db->quoteName('file_token') . ' = :token')
                ->bind(':token', $token);
            $found = (int) $this->db->setQuery($query)->loadResult();
            $row   = $found > 0 ? $this->tx->lock('#__jsm_downloads', $found) : null;

            if (!$row || (int) $row->state !== 1) {
                return ['status' => 'missing'];
            }

            $id       = (int) $row->id;
            $decision = $this->access->canAccessResource($userId, ResourceType::Download, $id, $bypass);

            if (!$decision->granted) {
                $this->log($id, $userId, self::LOG_DENIED, $decision->reason, $ip, $userAgent);

                return ['status' => self::LOG_DENIED, 'reason' => $decision->reason];
            }

            if (!$bypass && $row->download_limit !== null && ($this->servedCounts($userId, [$id])[$id] ?? 0) >= (int) $row->download_limit) {
                $this->log($id, $userId, self::LOG_LIMIT, 'limit', $ip, $userAgent);

                return ['status' => self::LOG_LIMIT];
            }

            $this->log($id, $userId, self::LOG_SERVED, $decision->reason, $ip, $userAgent);

            return [
                'status' => self::LOG_SERVED,
                'file'   => [
                    'path' => (string) $row->stored_path,
                    'name' => (string) $row->original_name,
                    'mime' => (string) $row->mime_type,
                    'size' => (int) $row->file_size,
                ],
            ];
        });

        return match ($result['status']) {
            self::LOG_SERVED => ['path' => ($this->storage)()->absolute($result['file']['path'])] + $result['file'],
            self::LOG_LIMIT  => throw new AccessDeniedException('COM_JSM_ERROR_DOWNLOAD_LIMIT_REACHED', 'limit'),
            self::LOG_DENIED => throw new AccessDeniedException(
                $result['reason'] === AccessDecision::GUEST ? 'COM_JSM_ERROR_LOGIN_REQUIRED' : 'COM_JSM_ERROR_DOWNLOAD_NOT_ENTITLED',
                (string) $result['reason']
            ),
            default          => throw new NotFoundException('COM_JSM_ERROR_DOWNLOAD_NOT_FOUND'),
        };
    }

    /** @return list<object> the latest attempts for one download, newest first */
    public function logs(int $downloadId, int $limit = 50): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['l.id', 'l.user_id', 'l.status', 'l.reason', 'l.ip_address', 'l.created', 'u.name', 'u.username']))
            ->from($this->db->quoteName('#__jsm_download_logs', 'l'))
            ->join('LEFT', $this->db->quoteName('#__users', 'u'), $this->db->quoteName('u.id') . ' = ' . $this->db->quoteName('l.user_id'))
            ->where($this->db->quoteName('l.download_id') . ' = :id')
            ->order($this->db->quoteName('l.id') . ' DESC')
            ->setLimit($limit)
            ->bind(':id', $downloadId, ParameterType::INTEGER);

        return $this->db->setQuery($query)->loadObjectList();
    }

    /**
     * @param list<int> $ids
     * @return array<int, int> download id => times served to the user
     */
    private function servedCounts(int $userId, array $ids): array
    {
        if ($userId <= 0 || $ids === []) {
            return [];
        }

        $served = self::LOG_SERVED;
        $query  = $this->db->createQuery()
            ->select([$this->db->quoteName('download_id'), 'COUNT(*) AS ' . $this->db->quoteName('n')])
            ->from($this->db->quoteName('#__jsm_download_logs'))
            ->where($this->db->quoteName('user_id') . ' = :uid')
            ->where($this->db->quoteName('status') . ' = :served')
            ->whereIn($this->db->quoteName('download_id'), $ids)
            ->group($this->db->quoteName('download_id'))
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':served', $served);

        $counts = [];

        foreach ($this->db->setQuery($query)->loadObjectList() as $row) {
            $counts[(int) $row->download_id] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * @param list<int> $ids
     * @return array<int, list<string>>
     */
    private function planTitles(array $ids): array
    {
        $type  = ResourceType::Download->value;
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['a.resource_id', 'p.title']))
            ->from($this->db->quoteName('#__jsm_plan_access', 'a'))
            ->join('INNER', $this->db->quoteName('#__jsm_plans', 'p'), $this->db->quoteName('p.id') . ' = ' . $this->db->quoteName('a.plan_id'))
            ->where($this->db->quoteName('a.resource_type') . ' = :type')
            ->where($this->db->quoteName('p.state') . ' = 1')
            ->whereIn($this->db->quoteName('a.resource_id'), $ids)
            ->order($this->db->quoteName('p.ordering') . ', ' . $this->db->quoteName('p.title'))
            ->bind(':type', $type);

        $titles = [];

        foreach ($this->db->setQuery($query)->loadObjectList() as $row) {
            $titles[(int) $row->resource_id][] = (string) $row->title;
        }

        return $titles;
    }

    private function log(int $downloadId, int $userId, string $status, ?string $reason, ?string $ip, ?string $userAgent): void
    {
        $row = (object) [
            'download_id' => $downloadId,
            'user_id'     => max(0, $userId),
            'status'      => $status,
            'reason'      => $reason !== null ? mb_substr($reason, 0, 32) : null,
            'ip_address'  => $ip !== null ? mb_substr($ip, 0, 45) : null,
            'user_agent'  => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
            'created'     => $this->clock->now()->format(DateRange::DB_FORMAT),
        ];
        $this->db->insertObject('#__jsm_download_logs', $row);
    }
}
