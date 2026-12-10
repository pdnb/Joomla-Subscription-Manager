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

/** @var \Jsm\Component\Jsm\Administrator\View\Members\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('table.columns')->useScript('multiselect');

$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=members'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info">
                <span class="icon-info-circle" aria-hidden="true"></span>
                <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
            </div>
        <?php else : ?>
            <table class="table" id="memberList">
                <caption class="visually-hidden">
                    <?php echo Text::_('COM_JSM_MEMBERS_TABLE_CAPTION'); ?>,
                    <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                    <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                </caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_NAME', 'u.name', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'JGLOBAL_EMAIL', 'u.email', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="text-center"><?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 'm.status', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="text-center d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_ACTIVE_SUBSCRIPTIONS', 'active_count', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-lg-table-cell"><?php echo Text::_('COM_JSM_FIELD_COMPANY'); ?></th>
                        <th scope="col" class="d-none d-lg-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_JOINED', 'm.created', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="w-3 d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'JGRID_HEADING_ID', 'm.id', $listDirn, $listOrder); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $i => $item) : ?>
                    <tr class="row<?php echo $i % 2; ?>">
                        <th scope="row">
                            <a href="<?php echo Route::_('index.php?option=com_jsm&view=member&id=' . (int) $item->id); ?>">
                                <?php echo $this->escape($item->name ?? Text::_('COM_JSM_USER_MISSING')); ?>
                            </a>
                            <div class="small text-muted"><?php echo $this->escape((string) $item->username); ?></div>
                        </th>
                        <td class="d-none d-md-table-cell"><?php echo $this->escape((string) $item->email); ?></td>
                        <td class="text-center"><?php echo JsmHtml::statusBadge((string) $item->status, Text::_('COM_JSM_MEMBER_STATUS_' . strtoupper((string) $item->status))); ?></td>
                        <td class="text-center d-none d-md-table-cell"><?php echo (int) $item->active_count; ?></td>
                        <td class="d-none d-lg-table-cell"><?php echo $this->escape((string) $item->company); ?></td>
                        <td class="d-none d-lg-table-cell"><?php echo HTMLHelper::_('date', $item->created, Text::_('DATE_FORMAT_LC4')); ?></td>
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
