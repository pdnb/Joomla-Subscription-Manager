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

/** @var \Jsm\Component\Jsm\Administrator\View\Coupons\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('table.columns')->useScript('multiselect');

$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
$canState  = $this->getCurrentUser()->authorise('core.edit.state', 'com_jsm');
$date      = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC4')) : '—';
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=coupons'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></div>
        <?php else : ?>
            <table class="table" id="couponList">
                <caption class="visually-hidden">
                    <?php echo Text::_('COM_JSM_COUPONS_TABLE_CAPTION'); ?>,
                    <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                    <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                </caption>
                <thead>
                    <tr>
                        <td class="w-1 text-center"><?php echo HTMLHelper::_('grid.checkall'); ?></td>
                        <th scope="col" class="w-1 text-center"><?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 'c.state', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_FIELD_COUPON_CODE', 'c.code', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_FIELD_DISCOUNT_VALUE'); ?></th>
                        <th scope="col" class="text-center"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_USES', 'c.usage_count', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_VALID', 'c.ends_at', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="w-3 d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'JGRID_HEADING_ID', 'c.id', $listDirn, $listOrder); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $i => $item) : ?>
                    <?php $value = rtrim(rtrim((string) $item->discount_value, '0'), '.'); ?>
                    <tr class="row<?php echo $i % 2; ?>">
                        <td class="text-center"><?php echo HTMLHelper::_('grid.id', $i, (int) $item->id, false, 'cid', 'cb', (string) $item->code); ?></td>
                        <td class="text-center"><?php echo HTMLHelper::_('jgrid.published', (int) $item->state, $i, 'coupons.', $canState); ?></td>
                        <th scope="row">
                            <a href="<?php echo Route::_('index.php?option=com_jsm&task=coupon.edit&id=' . (int) $item->id); ?>"><code><?php echo $this->escape((string) $item->code); ?></code></a>
                            <div class="small text-muted"><?php echo $this->escape((string) $item->title); ?></div>
                        </th>
                        <td><?php echo $item->discount_type === 'percent' ? $this->escape($value) . '%' : $this->escape($value . ' ' . $item->currency); ?></td>
                        <td class="text-center"><?php echo (int) $item->usage_count; ?><?php echo $item->usage_limit !== null ? ' / ' . (int) $item->usage_limit : ''; ?></td>
                        <td class="d-none d-md-table-cell"><?php echo $date($item->starts_at); ?> – <?php echo $date($item->ends_at); ?></td>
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
