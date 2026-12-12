<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Domain\Countries;
use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/** @var \Jsm\Component\Jsm\Administrator\View\Donations\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('table.columns')->useScript('multiselect');

$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=donations'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <?php if ($this->warning !== null) : ?>
            <div class="alert alert-warning"><span class="icon-exclamation-triangle" aria-hidden="true"></span> <?php echo Text::_($this->warning); ?></div>
        <?php endif; ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_DONATIONS_INTRO'); ?></p>
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></div>
        <?php else : ?>
            <p class="fw-bold">
                <?php if ($this->sums === []) : ?>
                    <?php echo Text::_('COM_JSM_DONATIONS_NONE_PAID'); ?>
                <?php endif; ?>
                <?php foreach ($this->sums as $sum) : ?>
                    <?php echo Text::sprintf('COM_JSM_DONATIONS_TOTAL', (int) $sum->donations, JsmHtml::money((string) $sum->net, (string) $sum->currency)); ?>
                <?php endforeach; ?>
            </p>
            <table class="table" id="donationList">
                <caption class="visually-hidden">
                    <?php echo Text::_('COM_JSM_DONATIONS_TABLE_CAPTION'); ?>,
                    <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                    <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                </caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_DATE', 'd.created', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_DONOR', 'd.donor_name', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_JSM_HEADING_COUNTRY'); ?></th>
                        <th scope="col" class="d-none d-lg-table-cell"><?php echo Text::_('COM_JSM_HEADING_TAX_ID'); ?></th>
                        <th scope="col" class="text-end"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_AMOUNT', 'd.amount', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="text-center"><?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 'o.status', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_JSM_HEADING_METHOD'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_RECEIPT'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $i => $item) : ?>
                    <tr class="row<?php echo $i % 2; ?>">
                        <td>
                            <?php echo HTMLHelper::_('date', $item->created, Text::_('DATE_FORMAT_LC4')); ?>
                            <div class="small"><a href="<?php echo Route::_('index.php?option=com_jsm&view=order&id=' . (int) $item->order_id); ?>"><?php echo $this->escape((string) $item->order_number); ?></a></div>
                        </td>
                        <th scope="row"><?php echo $this->escape((string) $item->donor_name); ?><div class="small text-muted fw-normal"><?php echo $this->escape((string) $item->email); ?></div></th>
                        <td class="d-none d-md-table-cell"><?php echo $this->escape(Countries::name((string) $item->donor_country)); ?></td>
                        <td class="d-none d-lg-table-cell"><?php echo $this->escape((string) $item->tax_id) ?: '—'; ?></td>
                        <td class="text-end"><?php echo JsmHtml::money((string) $item->amount, (string) $item->currency); ?></td>
                        <td class="text-center">
                            <?php echo JsmHtml::statusBadge((string) $item->order_status, Text::_('COM_JSM_ORDER_STATUS_' . strtoupper((string) $item->order_status))); ?>
                            <?php if (\in_array((string) $item->payment_status, ['refunded', 'partially_refunded'], true)) : ?>
                                <div><?php echo JsmHtml::statusBadge((string) $item->payment_status, Text::_('COM_JSM_PAYMENT_STATUS_' . strtoupper((string) $item->payment_status))); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="d-none d-md-table-cell"><?php echo $this->escape((string) ($item->method_title ?: $item->provider)) ?: '—'; ?></td>
                        <td class="text-nowrap">
                            <?php if ($item->receipt_id) : ?>
                                <a target="_blank" rel="noopener noreferrer" href="<?php echo Route::_('index.php?option=com_jsm&task=receipt.download&id=' . (int) $item->receipt_id . '&' . Session::getFormToken() . '=1'); ?>"><?php echo $this->escape((string) $item->receipt_number); ?></a>
                            <?php else : ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php echo $this->pagination->getListFooter(); ?>
        <?php endif; ?>
        <?php echo $this->filterForm->renderControlFields(); ?>
    </div>
</form>
