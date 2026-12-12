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
use Joomla\CMS\Session\Session;

/** @var \Jsm\Component\Jsm\Administrator\View\Receipts\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('table.columns')->useScript('multiselect');

$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
$day       = static function (?string $v): string {
    $time = $v ? strtotime($v) : false;

    return $time === false ? '—' : date('d-m-Y', $time);
};
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=receipts'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <p class="text-muted"><?php echo Text::_('COM_JSM_RECEIPTS_INTRO'); ?></p>
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></div>
        <?php else : ?>
            <table class="table" id="receiptList">
                <caption class="visually-hidden">
                    <?php echo Text::_('COM_JSM_RECEIPTS_TABLE_CAPTION'); ?>,
                    <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                    <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                </caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_RECEIPT', 'r.receipt_number', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_DATE', 'r.issued_on', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_NAME', 'r.payer_name', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-lg-table-cell"><?php echo Text::_('COM_JSM_HEADING_DESCRIPTION'); ?></th>
                        <th scope="col" class="text-end"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_AMOUNT', 'r.amount', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="d-none d-md-table-cell"><?php echo Text::_('COM_JSM_HEADING_SOURCE'); ?></th>
                        <th scope="col"><span class="visually-hidden"><?php echo Text::_('COM_JSM_HEADING_ACTIONS'); ?></span></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $i => $item) : ?>
                    <tr class="row<?php echo $i % 2; ?>">
                        <th scope="row">
                            <?php echo $this->escape((string) $item->receipt_number); ?>
                            <div class="small text-muted fw-normal"><?php echo Text::_('COM_JSM_RECEIPT_SERIES_' . strtoupper((string) $item->series)); ?></div>
                            <?php if (\in_array((string) $item->payment_status, ['refunded', 'partially_refunded'], true)) : ?>
                                <div><?php echo JsmHtml::statusBadge((string) $item->payment_status, Text::_('COM_JSM_PAYMENT_STATUS_' . strtoupper((string) $item->payment_status))); ?></div>
                            <?php endif; ?>
                        </th>
                        <td><?php echo $day((string) $item->issued_on); ?></td>
                        <td><?php echo $this->escape((string) $item->payer_name); ?><div class="small text-muted"><?php echo $this->escape((string) $item->payer_email); ?></div></td>
                        <td class="d-none d-lg-table-cell">
                            <?php echo $this->escape((string) $item->description); ?>
                            <div class="small text-muted">
                                <?php if ($item->payment_id) : ?><a href="<?php echo Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $item->payment_id); ?>"><?php echo $this->escape((string) $item->payment_number); ?></a> · <?php endif; ?>
                                <a href="<?php echo Route::_('index.php?option=com_jsm&view=order&id=' . (int) $item->order_id); ?>"><?php echo $this->escape((string) $item->order_number); ?></a>
                            </div>
                        </td>
                        <td class="text-end"><?php echo JsmHtml::money((string) $item->amount, (string) $item->currency); ?></td>
                        <td class="d-none d-md-table-cell">
                            <?php echo Text::_('COM_JSM_RECEIPT_SOURCE_' . strtoupper((string) $item->source)); ?>
                            <?php if ($item->emailed_at) : ?><div class="small text-muted"><?php echo Text::sprintf('COM_JSM_RECEIPT_EMAILED', $day((string) $item->emailed_at)); ?></div><?php endif; ?>
                        </td>
                        <td class="text-nowrap">
                            <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener noreferrer"
                               href="<?php echo Route::_('index.php?option=com_jsm&task=receipt.download&id=' . (int) $item->id . '&' . Session::getFormToken() . '=1'); ?>"><?php echo Text::_('COM_JSM_RECEIPT_DOWNLOAD'); ?></a>
                            <?php if ($this->canResend) : ?>
                                <button type="submit" class="btn btn-sm btn-outline-secondary" form="resend-<?php echo (int) $item->id; ?>"><?php echo Text::_('COM_JSM_RECEIPT_RESEND'); ?></button>
                            <?php endif; ?>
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
<?php if ($this->canResend) : ?>
    <?php foreach ($this->items as $item) : ?>
        <form id="resend-<?php echo (int) $item->id; ?>" action="<?php echo Route::_('index.php?option=com_jsm&task=receipt.resend'); ?>" method="post" class="d-none">
            <input type="hidden" name="id" value="<?php echo (int) $item->id; ?>">
            <?php echo HTMLHelper::_('form.token'); ?>
        </form>
    <?php endforeach; ?>
<?php endif; ?>
