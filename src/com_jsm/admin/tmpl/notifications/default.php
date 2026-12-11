<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Notifications\HtmlView $this */
$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
$date      = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC5')) : '—';
$related   = static fn (object $n): string => match ((string) $n->related_type) {
    'subscription' => 'index.php?option=com_jsm&view=subscription&id=' . (int) $n->related_id,
    'order'        => 'index.php?option=com_jsm&view=order&id=' . (int) $n->related_id,
    'payment'      => 'index.php?option=com_jsm&view=payment&id=' . (int) $n->related_id,
    default        => '',
};
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=notifications'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <p class="text-muted"><?php echo Text::_('COM_JSM_NOTIFICATIONS_INTRO'); ?></p>
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></div>
        <?php else : ?>
            <table class="table" id="notificationList">
                <caption class="visually-hidden"><?php echo Text::_('COM_JSM_NOTIFICATIONS_TITLE'); ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_EVENT', 'n.event', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_RECIPIENT'); ?></th>
                        <th scope="col" class="text-center"><?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 'n.status', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_DATE', 'n.created', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_SENT', 'n.sent_at', $listDirn, $listOrder); ?></th>
                        <?php if ($this->canManage) : ?><th scope="col"><span class="visually-hidden"><?php echo Text::_('COM_JSM_HEADING_ACTIONS'); ?></span></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $item) : ?>
                    <tr>
                        <th scope="row">
                            <?php echo Text::_('COM_JSM_MAIL_' . strtoupper((string) $item->event) . '_TITLE'); ?>
                            <?php $link = $related($item); ?>
                            <?php if ($link !== '') : ?>
                                <div class="small"><a href="<?php echo Route::_($link); ?>"><?php echo $this->escape(Text::_('COM_JSM_RELATED_' . strtoupper((string) $item->related_type)) . ' #' . (int) $item->related_id); ?></a></div>
                            <?php endif; ?>
                        </th>
                        <td>
                            <?php echo $this->escape((string) $item->recipient); ?>
                            <div class="small text-muted"><?php echo $this->escape(trim((string) $item->user_name . ' · ' . (string) $item->language, ' ·')); ?></div>
                        </td>
                        <td class="text-center">
                            <?php echo JsmHtml::statusBadge((string) $item->status, Text::_('COM_JSM_NOTIFICATION_STATUS_' . strtoupper((string) $item->status))); ?>
                            <?php if ((int) $item->attempts > 0) : ?><div class="small text-muted"><?php echo Text::sprintf('COM_JSM_WEBHOOK_ATTEMPTS', (int) $item->attempts); ?></div><?php endif; ?>
                            <?php if ($item->status === 'failed' && $item->next_attempt_at) : ?><div class="small text-muted"><?php echo Text::sprintf('COM_JSM_NOTIFICATION_NEXT_ATTEMPT', $date($item->next_attempt_at)); ?></div><?php endif; ?>
                            <?php if ($item->last_error) : ?><div class="small text-danger"><?php echo $this->escape((string) $item->last_error); ?></div><?php endif; ?>
                        </td>
                        <td><?php echo $date($item->created); ?></td>
                        <td><?php echo $date($item->sent_at); ?></td>
                        <?php if ($this->canManage) : ?>
                            <td>
                                <?php if (\in_array($item->status, ['failed', 'abandoned', 'skipped'], true) && filter_var((string) $item->recipient, FILTER_VALIDATE_EMAIL)) : ?>
                                    <button type="submit" class="btn btn-sm btn-outline-secondary" form="requeue-<?php echo (int) $item->id; ?>"><?php echo Text::_('COM_JSM_NOTIFICATION_REQUEUE'); ?></button>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php echo $this->pagination->getListFooter(); ?>
        <?php endif; ?>
        <?php echo $this->filterForm->renderControlFields(); ?>
    </div>
</form>
<?php if ($this->canManage) : ?>
    <?php foreach ($this->items as $item) : ?>
        <?php if (\in_array($item->status, ['failed', 'abandoned', 'skipped'], true)) : ?>
            <form id="requeue-<?php echo (int) $item->id; ?>" action="<?php echo Route::_('index.php?option=com_jsm&task=notification.requeue'); ?>" method="post" class="d-none">
                <input type="hidden" name="id" value="<?php echo (int) $item->id; ?>">
                <?php echo HTMLHelper::_('form.token'); ?>
            </form>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>
