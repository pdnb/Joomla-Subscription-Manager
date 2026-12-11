<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Accessrules\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('table.columns')->useScript('multiselect');

$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
$canState  = $this->getCurrentUser()->authorise('core.edit.state', 'com_jsm');
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=accessrules'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <div class="alert alert-info"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('COM_JSM_ACCESSRULES_INTRO'); ?></div>
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></div>
        <?php else : ?>
            <table class="table" id="ruleList">
                <caption class="visually-hidden">
                    <?php echo Text::_('COM_JSM_ACCESSRULES_TABLE_CAPTION'); ?>,
                    <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                    <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                </caption>
                <thead>
                    <tr>
                        <td class="w-1 text-center"><?php echo HTMLHelper::_('grid.checkall'); ?></td>
                        <th scope="col" class="w-1 text-center"><?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 'r.state', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_RESOURCE', 'r.resource_type', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_FIELD_RESTRICTION_MODE'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_FIELD_RULE_PLANS'); ?></th>
                        <th scope="col" class="w-3 d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'JGRID_HEADING_ID', 'r.id', $listDirn, $listOrder); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $i => $item) : ?>
                    <?php $label = (string) ($item->resource_title ?? '') !== '' ? (string) $item->resource_title : Text::sprintf('COM_JSM_RESOURCE_MISSING', (int) $item->resource_id); ?>
                    <tr class="row<?php echo $i % 2; ?>">
                        <td class="text-center"><?php echo HTMLHelper::_('grid.id', $i, (int) $item->id, false, 'cid', 'cb', $label); ?></td>
                        <td class="text-center"><?php echo HTMLHelper::_('jgrid.published', (int) $item->state, $i, 'accessrules.', $canState); ?></td>
                        <th scope="row">
                            <span class="badge bg-secondary"><?php echo Text::_('COM_JSM_RESOURCE_' . strtoupper((string) $item->resource_type)); ?></span>
                            <a href="<?php echo Route::_('index.php?option=com_jsm&task=accessrule.edit&id=' . (int) $item->id); ?>"><?php echo $this->escape($label); ?></a>
                            <span class="small text-muted">#<?php echo (int) $item->resource_id; ?></span>
                            <?php if ((string) $item->title !== '') : ?><div class="small text-muted"><?php echo $this->escape((string) $item->title); ?></div><?php endif; ?>
                        </th>
                        <td>
                            <?php echo Text::_('COM_JSM_MODE_' . strtoupper((string) $item->restriction_mode)); ?>
                            <?php if ((string) $item->redirect_url !== '') : ?><div class="small text-muted"><?php echo Text::_('COM_JSM_FIELD_REDIRECT_URL'); ?>: <code><?php echo $this->escape((string) $item->redirect_url); ?></code></div><?php endif; ?>
                        </td>
                        <td><?php echo $item->plan_titles !== null ? $this->escape((string) $item->plan_titles) : '<span class="text-warning">' . Text::_('COM_JSM_RULE_NO_PLANS') . '</span>'; ?></td>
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
