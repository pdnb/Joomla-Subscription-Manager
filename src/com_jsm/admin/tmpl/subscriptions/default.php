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

/** @var \Jsm\Component\Jsm\Administrator\View\Subscriptions\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('table.columns')->useScript('multiselect');

$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
$date      = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC4')) : '—';
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=subscriptions'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></div>
        <?php else : ?>
            <table class="table" id="subscriptionList">
                <caption class="visually-hidden">
                    <?php echo Text::_('COM_JSM_SUBSCRIPTIONS_TABLE_CAPTION'); ?>,
                    <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                    <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                </caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_NAME', 'u.name', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_PLAN', 'p.title', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="text-center"><?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 's.status', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_JSM_HEADING_START'); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_END', 's.end_date', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-lg-table-cell"><?php echo Text::_('COM_JSM_FIELD_AUTO_RENEW'); ?></th>
                        <th scope="col" class="w-3 d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'JGRID_HEADING_ID', 's.id', $listDirn, $listOrder); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $i => $item) : ?>
                    <tr class="row<?php echo $i % 2; ?>">
                        <th scope="row">
                            <a href="<?php echo Route::_('index.php?option=com_jsm&view=subscription&id=' . (int) $item->id); ?>"><?php echo $this->escape($item->name ?? Text::_('COM_JSM_USER_MISSING')); ?></a>
                            <div class="small text-muted"><?php echo $this->escape((string) $item->email); ?></div>
                        </th>
                        <td>
                            <?php echo $this->escape((string) $item->plan_title); ?>
                            <?php if ($item->pending_plan_id) : ?><span class="badge bg-info"><?php echo Text::_('COM_JSM_CHANGE_SCHEDULED'); ?></span><?php endif; ?>
                        </td>
                        <td class="text-center">
                            <?php echo JsmHtml::statusBadge((string) $item->status, Text::_('COM_JSM_SUBSCRIPTION_STATUS_' . strtoupper((string) $item->status))); ?>
                            <?php if ((int) $item->cancel_at_period_end === 1) : ?><div class="small text-muted"><?php echo Text::_('COM_JSM_CANCELS_AT_PERIOD_END'); ?></div><?php endif; ?>
                        </td>
                        <td class="d-none d-md-table-cell"><?php echo $date($item->start_date); ?></td>
                        <td>
                            <?php echo $item->end_date ? $date($item->end_date) : ($item->start_date ? Text::_('COM_JSM_LIFETIME') : '—'); ?>
                            <?php if ($item->status === 'grace') : ?><div class="small text-warning"><?php echo Text::sprintf('COM_JSM_GRACE_UNTIL', $date($item->grace_end)); ?></div><?php endif; ?>
                        </td>
                        <td class="d-none d-lg-table-cell"><?php echo Text::_('COM_JSM_AUTORENEW_' . strtoupper((string) $item->auto_renew_status)); ?></td>
                        <td class="d-none d-md-table-cell"><?php echo (int) $item->id; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php echo $this->pagination->getListFooter(); ?>
        <?php endif; ?>
        <?php echo $this->filterForm->renderControlFields(); ?>
    </div>
</form>
