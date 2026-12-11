<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Automation\HtmlView $this */
$date    = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC5')) : '—';
$label   = static fn (string $routine): string => Text::_('COM_JSM_ROUTINE_' . strtoupper(str_replace(['jsm.', '.'], ['', '_'], $routine)));
$summary = static function (?string $json): string {
    $data = json_decode((string) $json, true);

    if (!\is_array($data) || $data === []) {
        return '—';
    }

    $parts = [];

    foreach ($data as $key => $value) {
        $parts[] = $key . ': ' . (\is_scalar($value) ? (string) $value : '…');
    }

    return implode(', ', $parts);
};
$scheduledTypes = array_map(static fn (object $t): string => (string) $t->type, $this->scheduled);
?>
<div id="j-main-container" class="j-main-container">
    <p class="text-muted"><?php echo Text::_('COM_JSM_AUTOMATION_INTRO'); ?></p>

    <?php if (!$this->pluginEnabled) : ?>
        <div class="alert alert-warning"><span class="icon-warning" aria-hidden="true"></span> <?php echo Text::_('COM_JSM_AUTOMATION_PLUGIN_DISABLED'); ?></div>
    <?php endif; ?>

    <table class="table">
        <caption><?php echo Text::_('COM_JSM_AUTOMATION_ROUTINES'); ?></caption>
        <thead>
            <tr>
                <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ROUTINE'); ?></th>
                <th scope="col"><?php echo Text::_('COM_JSM_HEADING_SCHEDULED'); ?></th>
                <th scope="col"><?php echo Text::_('COM_JSM_HEADING_LAST_RUN'); ?></th>
                <th scope="col"><?php echo Text::_('COM_JSM_HEADING_RESULT'); ?></th>
                <?php if ($this->canRun) : ?><th scope="col"><span class="visually-hidden"><?php echo Text::_('COM_JSM_HEADING_ACTIONS'); ?></span></th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach (array_keys($this->routines) as $routine) : ?>
            <?php $run = $this->lastRuns[$routine] ?? null; ?>
            <tr>
                <th scope="row"><?php echo $label($routine); ?><div class="small text-muted"><code><?php echo $this->escape($routine); ?></code></div></th>
                <td>
                    <?php if (\in_array($routine, $scheduledTypes, true)) : ?>
                        <?php foreach ($this->scheduled as $task) : ?>
                            <?php if ($task->type === $routine) : ?>
                                <div><?php echo $this->escape((string) $task->title); ?> <?php echo (int) $task->state === 1 ? '' : '<span class="badge bg-secondary">' . Text::_('JUNPUBLISHED') . '</span>'; ?></div>
                                <div class="small text-muted"><?php echo Text::sprintf('COM_JSM_AUTOMATION_NEXT', $date($task->next_execution)); ?></div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <span class="badge bg-warning text-dark"><?php echo Text::_('COM_JSM_AUTOMATION_NOT_SCHEDULED'); ?></span>
                    <?php endif; ?>
                </td>
                <td><?php echo $run ? $date($run->started) . '<div class="small text-muted">' . $this->escape((string) $run->trigger_source) . '</div>' : '—'; ?></td>
                <td>
                    <?php if ($run) : ?>
                        <?php echo JsmHtml::statusBadge((string) $run->status, Text::_('COM_JSM_RUN_STATUS_' . strtoupper((string) $run->status))); ?>
                        <div class="small"><?php echo $this->escape($run->error ? (string) $run->error : $summary($run->summary)); ?></div>
                    <?php else : ?>—<?php endif; ?>
                </td>
                <?php if ($this->canRun) : ?>
                    <td>
                        <form action="<?php echo Route::_('index.php?option=com_jsm&task=automation.run'); ?>" method="post">
                            <input type="hidden" name="routine" value="<?php echo $this->escape($routine); ?>">
                            <?php echo HTMLHelper::_('form.token'); ?>
                            <button type="submit" class="btn btn-sm btn-outline-primary"><?php echo Text::_('COM_JSM_AUTOMATION_RUN_NOW'); ?></button>
                        </form>
                    </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <h2 class="h4 mt-4"><?php echo Text::_('COM_JSM_AUTOMATION_ATTEMPTS'); ?></h2>
    <?php if ($this->attempts === []) : ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_AUTOMATION_NO_ATTEMPTS'); ?></p>
    <?php else : ?>
        <table class="table table-sm">
            <caption class="visually-hidden"><?php echo Text::_('COM_JSM_AUTOMATION_ATTEMPTS'); ?></caption>
            <thead>
                <tr>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_SUBSCRIPTION'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ORDER'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ATTEMPT'); ?></th>
                    <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($this->attempts as $a) : ?>
                <tr>
                    <td><a href="<?php echo Route::_('index.php?option=com_jsm&view=subscription&id=' . (int) $a->subscription_id); ?>">#<?php echo (int) $a->subscription_id; ?></a></td>
                    <td><a href="<?php echo Route::_('index.php?option=com_jsm&view=order&id=' . (int) $a->order_id); ?>"><?php echo $this->escape((string) $a->order_number); ?></a></td>
                    <td><?php echo (int) $a->attempt_no; ?> · <?php echo $this->escape((string) $a->provider); ?></td>
                    <td>
                        <?php echo JsmHtml::statusBadge((string) $a->status, Text::_('COM_JSM_CHARGE_STATUS_' . strtoupper((string) $a->status))); ?>
                        <?php if ($a->error_code || $a->message) : ?><div class="small"><?php echo $this->escape(trim((string) $a->error_code . ' ' . (string) $a->message)); ?></div><?php endif; ?>
                    </td>
                    <td><?php echo $date($a->modified); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h2 class="h4 mt-4"><?php echo Text::_('COM_JSM_AUTOMATION_RECENT'); ?></h2>
    <table class="table table-sm">
        <caption class="visually-hidden"><?php echo Text::_('COM_JSM_AUTOMATION_RECENT'); ?></caption>
        <thead>
            <tr>
                <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ROUTINE'); ?></th>
                <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                <th scope="col"><?php echo Text::_('COM_JSM_HEADING_RESULT'); ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($this->recentRuns as $run) : ?>
            <tr>
                <td><?php echo $label((string) $run->routine); ?> <span class="small text-muted">(<?php echo $this->escape((string) $run->trigger_source); ?>)</span></td>
                <td><?php echo $date($run->started); ?></td>
                <td><?php echo JsmHtml::statusBadge((string) $run->status, Text::_('COM_JSM_RUN_STATUS_' . strtoupper((string) $run->status))); ?> <span class="small"><?php echo $this->escape($run->error ? (string) $run->error : $summary($run->summary)); ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
