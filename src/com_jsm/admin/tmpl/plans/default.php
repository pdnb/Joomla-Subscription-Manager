<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Domain\BillingTerms;
use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Plans\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('table.columns')->useScript('multiselect');

$user      = $this->getCurrentUser();
$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
$canEdit   = $user->authorise('core.edit', 'com_jsm');
$canChange = $user->authorise('core.edit.state', 'com_jsm');
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=plans'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info">
                <span class="icon-info-circle" aria-hidden="true"></span>
                <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
            </div>
        <?php else : ?>
            <table class="table" id="planList">
                <caption class="visually-hidden">
                    <?php echo Text::_('COM_JSM_PLANS_TABLE_CAPTION'); ?>,
                    <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                    <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                </caption>
                <thead>
                    <tr>
                        <td class="w-1 text-center"><?php echo HTMLHelper::_('grid.checkall'); ?></td>
                        <th scope="col" class="w-1 text-center"><?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 'p.state', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'JGLOBAL_TITLE', 'p.title', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_FIELD_PLAN_TYPE', 'p.plan_type', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="text-end"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_FIELD_PRICE', 'p.price', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="text-center d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_SUBSCRIBERS', 'subscriber_count', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-lg-table-cell"><?php echo Text::_('JGRID_HEADING_ACCESS'); ?></th>
                        <th scope="col" class="w-5 d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'JGRID_HEADING_ORDERING', 'p.ordering', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="w-3 d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'JGRID_HEADING_ID', 'p.id', $listDirn, $listOrder); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $i => $item) :
                    $canCheckin = $user->authorise('core.manage', 'com_checkin') || empty($item->checked_out) || (int) $item->checked_out === (int) $user->id;
                    [$termsKey, $termsArgs] = BillingTerms::describe($item);
                    ?>
                    <tr class="row<?php echo $i % 2; ?>">
                        <td class="text-center"><?php echo HTMLHelper::_('grid.id', $i, (int) $item->id, false, 'cid', 'cb', $item->title); ?></td>
                        <td class="text-center"><?php echo HTMLHelper::_('jgrid.published', (int) $item->state, $i, 'plans.', $canChange && $canCheckin); ?></td>
                        <th scope="row" class="has-context">
                            <?php if (!empty($item->checked_out)) : ?>
                                <?php echo HTMLHelper::_('jgrid.checkedout', $i, (string) $item->editor, $item->checked_out_time, 'plans.', $canCheckin); ?>
                            <?php endif; ?>
                            <?php if ($canEdit) : ?>
                                <a href="<?php echo Route::_('index.php?option=com_jsm&task=plan.edit&id=' . (int) $item->id); ?>"><?php echo $this->escape($item->title); ?></a>
                            <?php else : ?>
                                <?php echo $this->escape($item->title); ?>
                            <?php endif; ?>
                            <div class="small text-muted">
                                <?php echo Text::sprintf('JGLOBAL_LIST_ALIAS', $this->escape($item->alias)); ?>
                                <?php if ($item->category_title) : ?>
                                    &middot; <?php echo Text::_('JCATEGORY'); ?>: <?php echo $this->escape($item->category_title); ?>
                                <?php endif; ?>
                            </div>
                        </th>
                        <td class="d-none d-md-table-cell">
                            <span class="badge bg-secondary"><?php echo Text::_('COM_JSM_PLAN_TYPE_' . strtoupper($item->plan_type)); ?></span>
                            <div class="small"><?php echo $this->escape(Text::sprintf($termsKey, ...$termsArgs)); ?></div>
                            <?php if (($fe = JsmHtml::fixedEnd($item)) !== '') : ?><div class="small text-muted"><?php echo $fe; ?></div><?php endif; ?>
                        </td>
                        <td class="text-end"><?php echo JsmHtml::money((string) $item->price, (string) $item->currency); ?></td>
                        <td class="text-center d-none d-md-table-cell"><?php echo (int) $item->subscriber_count; ?></td>
                        <td class="d-none d-lg-table-cell"><?php echo $this->escape((string) $item->access_level); ?></td>
                        <td class="d-none d-md-table-cell"><?php echo (int) $item->ordering; ?></td>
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
