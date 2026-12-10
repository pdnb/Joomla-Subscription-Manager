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

/** @var \Jsm\Component\Jsm\Administrator\View\Payments\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('table.columns')->useScript('multiselect');

$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
$date      = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC5')) : '—';
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=payments'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></div>
        <?php else : ?>
            <table class="table" id="paymentList">
                <caption class="visually-hidden">
                    <?php echo Text::_('COM_JSM_PAYMENTS_TABLE_CAPTION'); ?>,
                    <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                    <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                </caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_PAYMENT', 'p.payment_number', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_NAME', 'u.name', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_JSM_HEADING_METHOD'); ?></th>
                        <th scope="col" class="text-end"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_AMOUNT', 'p.amount', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="text-center"><?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 'p.status', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-lg-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_DATE', 'p.created', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="w-3 d-none d-md-table-cell"><?php echo HTMLHelper::_('searchtools.sort', 'JGRID_HEADING_ID', 'p.id', $listDirn, $listOrder); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $i => $item) : ?>
                    <tr class="row<?php echo $i % 2; ?>">
                        <th scope="row">
                            <a href="<?php echo Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $item->id); ?>"><?php echo $this->escape((string) $item->payment_number); ?></a>
                            <div class="small text-muted"><?php echo $this->escape((string) $item->order_number); ?></div>
                        </th>
                        <td><?php echo $this->escape($item->name ?? Text::_('COM_JSM_USER_MISSING')); ?><div class="small text-muted"><?php echo $this->escape((string) $item->email); ?></div></td>
                        <td class="d-none d-md-table-cell">
                            <?php echo $this->escape((string) ($item->method_title ?: $item->provider)); ?>
                            <?php if ($item->slip_path) : ?><span class="badge bg-light text-dark"><?php echo Text::_('COM_JSM_SLIP'); ?></span><?php endif; ?>
                        </td>
                        <td class="text-end">
                            <?php echo JsmHtml::money((string) $item->amount, (string) $item->currency); ?>
                            <?php if ((float) $item->refunded_amount > 0) : ?><div class="small text-muted">−<?php echo JsmHtml::money((string) $item->refunded_amount, (string) $item->currency); ?></div><?php endif; ?>
                        </td>
                        <td class="text-center"><?php echo JsmHtml::statusBadge((string) $item->status, Text::_('COM_JSM_PAYMENT_STATUS_' . strtoupper((string) $item->status))); ?></td>
                        <td class="d-none d-lg-table-cell"><?php echo $date($item->paid_at ?: $item->created); ?></td>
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
