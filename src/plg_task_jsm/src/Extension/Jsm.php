<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\Task\Jsm\Extension;

use Jsm\Component\Jsm\Administrator\Extension\JsmComponent;
use Jsm\Component\Jsm\Administrator\Service\TaskRunner;
use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Joomla Scheduled Tasks for JSM (System → Scheduled Tasks → New Task → "JSM - …").
 *
 * Follows the Joomla 6 core task plugins (plg_task_rotatelogs): TaskPluginTrait advertises the routines in
 * TASKS_MAP (onTaskOptionsList), adds the per-routine form (onContentPrepareForm) and calls the mapped method
 * with ExecuteTaskEvent, which must return a Status code (onExecuteTask).
 *
 * The work itself is the component's AutomationService: every routine is locked against parallel runs, recorded
 * in #__jsm_task_runs and idempotent, so a schedule that fires twice or a manual "Run" changes nothing twice.
 */
final class Jsm extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    private const TASKS_MAP = [
        'jsm.subscriptions.expire' => ['langConstPrefix' => 'PLG_TASK_JSM_EXPIRE', 'method' => 'runRoutine', 'form' => 'jsmBatch'],
        'jsm.subscriptions.grace'  => ['langConstPrefix' => 'PLG_TASK_JSM_GRACE', 'method' => 'runRoutine', 'form' => 'jsmBatch'],
        'jsm.renewals.reminders'   => ['langConstPrefix' => 'PLG_TASK_JSM_REMINDERS', 'method' => 'runRoutine', 'form' => 'jsmBatch'],
        'jsm.renewals.orders'      => ['langConstPrefix' => 'PLG_TASK_JSM_ORDERS', 'method' => 'runRoutine', 'form' => 'jsmBatch'],
        'jsm.renewals.charge'      => ['langConstPrefix' => 'PLG_TASK_JSM_CHARGE', 'method' => 'runRoutine', 'form' => 'jsmBatch'],
        'jsm.payments.cleanup'     => ['langConstPrefix' => 'PLG_TASK_JSM_CLEANUP', 'method' => 'runRoutine', 'form' => 'jsmBatch'],
        'jsm.notifications.send'   => ['langConstPrefix' => 'PLG_TASK_JSM_SEND', 'method' => 'runRoutine', 'form' => 'jsmBatch'],
        'jsm.notifications.retry'  => ['langConstPrefix' => 'PLG_TASK_JSM_RETRY', 'method' => 'runRoutine', 'form' => 'jsmBatch'],
        'jsm.users.groups'         => ['langConstPrefix' => 'PLG_TASK_JSM_GROUPS', 'method' => 'runRoutine', 'form' => 'jsmBatch'],
    ];

    /** @var bool */
    protected $autoloadLanguage = true;

    /** @return array<string, string> */
    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    /** Called by TaskPluginTrait::standardRoutineHandler() for every routine in TASKS_MAP. */
    public function runRoutine(ExecuteTaskEvent $event): int
    {
        if (!\array_key_exists($event->getRoutineId(), self::TASKS_MAP)) {
            return Status::NO_ROUTINE;
        }

        $component = $this->getApplication()->bootComponent('com_jsm');

        if (!$component instanceof JsmComponent) {
            $this->logTask('JSM component is not installed or not enabled', 'error');

            return Status::KNOCKOUT;
        }

        $params  = $event->getArgument('params');
        $batch   = \is_object($params) ? (int) ($params->batch_size ?? 0) : 0;
        $trigger = $this->getApplication() instanceof ConsoleApplication ? 'cli' : 'scheduler';
        $result  = $component->getServices()->automation()->run($event->getRoutineId(), $batch > 0 ? $batch : null, $trigger);

        $this->logTask(\sprintf(
            '%s %s (run #%d): %s',
            $event->getRoutineId(),
            $result['status'],
            $result['run_id'],
            $result['error'] ?? (json_encode($result['summary']) ?: '{}')
        ), $result['status'] === TaskRunner::FAILED ? 'error' : 'info');

        // Skipped means another run of the same routine holds the lock: that one does the work.
        return $result['status'] === TaskRunner::FAILED ? Status::KNOCKOUT : Status::OK;
    }
}
