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

/**
 * Runs one maintenance routine at a time and records it.
 *
 * - Mutual exclusion: a MySQL named lock (GET_LOCK, released on disconnect even if PHP dies) per routine. A second
 *   start while one runs (two cron entries, the lazy scheduler and the CLI at once) is recorded as 'skipped'.
 * - History: one #__jsm_task_runs row per start with status, JSON counts and the error, shown in Automation.
 * - Runs that changed something or failed are also written to the audit log.
 */
final class TaskRunner
{
    public const OK      = 'ok';
    public const FAILED  = 'failed';
    public const SKIPPED = 'skipped';
    public const RUNNING = 'running';

    /** Run history kept this long. */
    public const KEEP_DAYS = 90;

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit
    ) {
    }

    /**
     * @param \Closure(): array<string, int> $work
     * @return array{run_id: int, status: string, summary: array<string, int|string>, error: ?string}
     */
    public function run(string $routine, string $trigger, \Closure $work): array
    {
        $lock = 'jsm.' . substr(preg_replace('/[^a-z0-9._-]/', '', strtolower($routine)) ?? '', 0, 59);

        if ((int) $this->db->setQuery('SELECT GET_LOCK(' . $this->db->quote($lock) . ', 0)')->loadResult() !== 1) {
            $id = $this->insert($routine, $trigger, self::SKIPPED, ['reason' => 'already running'], null, true);

            return ['run_id' => $id, 'status' => self::SKIPPED, 'summary' => ['reason' => 'already running'], 'error' => null];
        }

        $id = $this->insert($routine, $trigger, self::RUNNING, [], null, false);

        try {
            $summary = $work();
            $status  = self::OK;
            $error   = null;
        } catch (\Throwable $e) {
            $summary = [];
            $status  = self::FAILED;
            $error   = mb_substr((new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage(), 0, 1000);
        } finally {
            $this->db->setQuery('SELECT RELEASE_LOCK(' . $this->db->quote($lock) . ')')->execute();
        }

        $row = (object) [
            'id'       => $id,
            'status'   => $status,
            'summary'  => json_encode($summary, JSON_THROW_ON_ERROR),
            'error'    => $error,
            'finished' => $this->now(),
        ];
        $this->db->updateObject('#__jsm_task_runs', $row, 'id', true);

        if ($status === self::FAILED || array_sum(array_filter($summary, 'is_int')) > 0) {
            $this->audit->record('task.' . $status, 'task_run', $id, AuditLogService::ACTOR_SYSTEM, null, null, ['routine' => $routine, 'trigger' => $trigger, 'summary' => $summary, 'error' => $error]);
        }

        return ['run_id' => $id, 'status' => $status, 'summary' => $summary, 'error' => $error];
    }

    /** @return array<string, object> the latest run per routine */
    public function lastRuns(): array
    {
        $rows = $this->db->setQuery(
            $this->db->createQuery()->select('r.*')->from($this->db->quoteName('#__jsm_task_runs', 'r'))
                ->where($this->db->quoteName('r.id') . ' IN (SELECT MAX(' . $this->db->quoteName('id') . ') FROM ' . $this->db->quoteName('#__jsm_task_runs') . ' GROUP BY ' . $this->db->quoteName('routine') . ')')
        )->loadObjectList();
        $out = [];

        foreach ($rows as $row) {
            $out[(string) $row->routine] = $row;
        }

        return $out;
    }

    /** @return list<object> */
    public function recent(int $limit = 50): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_task_runs'))
                ->order($this->db->quoteName('id') . ' DESC')->setLimit($limit)
        )->loadObjectList();
    }

    /** Deletes run history older than KEEP_DAYS (the audit log keeps what mattered). */
    public function prune(): int
    {
        $before = $this->clock->now()->modify('-' . self::KEEP_DAYS . ' days')->format(DateRange::DB_FORMAT);
        $this->db->setQuery(
            $this->db->createQuery()->delete($this->db->quoteName('#__jsm_task_runs'))
                ->where($this->db->quoteName('started') . ' < :before')->bind(':before', $before)
        )->execute();

        return $this->db->getAffectedRows();
    }

    /** @param array<string, int|string> $summary */
    private function insert(string $routine, string $trigger, string $status, array $summary, ?string $error, bool $finished): int
    {
        $now = $this->now();
        $row = (object) [
            'routine'        => mb_substr($routine, 0, 64),
            'trigger_source' => \in_array($trigger, ['scheduler', 'admin', 'cli'], true) ? $trigger : 'scheduler',
            'status'         => $status,
            'summary'        => json_encode($summary, JSON_THROW_ON_ERROR),
            'error'          => $error,
            'started'        => $now,
            'finished'       => $finished ? $now : null,
        ];
        $this->db->insertObject('#__jsm_task_runs', $row, 'id');

        return (int) $row->id;
    }

    private function now(): string
    {
        return $this->clock->now()->format(DateRange::DB_FORMAT);
    }
}
