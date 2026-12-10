<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/**
 * Self-service buttons for one subscription row. The services re-check every rule; these conditions only
 * decide which buttons are worth showing.
 *
 * @var \Jsm\Component\Jsm\Site\View\Member\HtmlView $this
 */
$s         = $this->row;
$recurring = !\in_array((string) $s->plan_type, ['free', 'one_time', 'lifetime'], true) && (int) $s->is_lifetime === 0;
$renewable = (int) $s->is_lifetime === 0 && ($recurring || (int) $s->duration_days > 0);
$actions   = [];

if ($s->open_order_id) {
    echo '<a class="btn btn-sm btn-primary mb-1" href="' . Route::_('index.php?option=com_jsm&view=order&id=' . (int) $s->open_order_id) . '">' . Text::_('COM_JSM_VIEW_OPEN_ORDER') . '</a>';
}

if ($renewable && \in_array($s->status, ['active', 'grace', 'expired'], true) && !$s->open_order_id && (int) $s->cancel_at_period_end === 0) {
    $actions[] = ['subscription.renew', 'COM_JSM_ACTION_RENEW', 'btn-outline-primary', []];
}

if ($recurring && $s->status === 'active' && $s->end_date) {
    if ((int) $s->cancel_at_period_end === 1) {
        $actions[] = ['subscription.undoCancel', 'COM_JSM_ACTION_UNDO_CANCEL', 'btn-outline-success', []];
    } else {
        if ((int) $s->allow_auto_renew === 1) {
            $on        = $s->auto_renew_status === 'active';
            $actions[] = ['subscription.autoRenew', $on ? 'COM_JSM_ACTION_AUTO_RENEW_OFF' : 'COM_JSM_ACTION_AUTO_RENEW_ON', 'btn-outline-secondary', ['on' => $on ? 0 : 1]];
        }

        if ($s->pending_plan_id) {
            $actions[] = ['subscription.clearChange', 'COM_JSM_ACTION_WITHDRAW_CHANGE', 'btn-outline-secondary', []];
        }

        $actions[] = ['subscription.cancel', 'COM_JSM_ACTION_CANCEL_AT_END', 'btn-outline-danger', []];
    }
} elseif ($s->status === 'grace' && $recurring) {
    $actions[] = ['subscription.cancel', 'COM_JSM_ACTION_CANCEL_NOW_GRACE', 'btn-outline-danger', []];
}

foreach ($actions as [$task, $label, $class, $extra]) : ?>
    <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post" class="d-inline">
        <button type="submit" class="btn btn-sm <?php echo $class; ?> mb-1"<?php echo $task === 'subscription.cancel' ? ' onclick="return confirm(' . htmlspecialchars((string) json_encode(Text::_('COM_JSM_CONFIRM_CANCEL_SUBSCRIPTION')), ENT_QUOTES, 'UTF-8') . ');"' : ''; ?>><?php echo Text::_($label); ?></button>
        <input type="hidden" name="task" value="<?php echo $task; ?>">
        <input type="hidden" name="id" value="<?php echo (int) $s->id; ?>">
        <?php foreach ($extra as $k => $v) : ?><input type="hidden" name="<?php echo $k; ?>" value="<?php echo (int) $v; ?>"><?php endforeach; ?>
        <?php echo HTMLHelper::_('form.token'); ?>
    </form>
<?php endforeach;

if ($recurring && $s->status === 'active' && $s->end_date && (int) $s->cancel_at_period_end === 0) {
    echo '<a class="btn btn-sm btn-link mb-1" href="' . Route::_('index.php?option=com_jsm&view=change&id=' . (int) $s->id) . '">' . Text::_('COM_JSM_ACTION_CHANGE_PLAN') . '</a>';
}
