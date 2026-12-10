<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Site\View\Order\HtmlView $this */
$o    = $this->order;
$i    = $this->item;
$m    = static fn (string $v): string => JsmHtml::money($v, (string) $o->currency);
$date = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC2')) : '–';
?>
<div class="com-jsm jsm-order">
    <h1><?php echo Text::sprintf('COM_JSM_ORDER_HEADING', $this->escape((string) $o->order_number)); ?></h1>
    <p><?php echo JsmHtml::statusBadge((string) $o->status, Text::_('COM_JSM_ORDER_STATUS_' . strtoupper((string) $o->status))); ?>
        <span class="text-muted"><?php echo Text::_('COM_JSM_ORDER_TYPE_' . strtoupper((string) $o->order_type)); ?> · <?php echo $date($o->created); ?></span></p>

    <?php if ($o->status === 'pending') : ?>
        <div class="alert alert-info" role="status">
            <?php echo Text::sprintf('COM_JSM_ORDER_AWAITING_PAYMENT', $date($o->expires_at)); ?>
        </div>
    <?php elseif ($o->status === 'paid') : ?>
        <div class="alert alert-success" role="status"><?php echo Text::_('COM_JSM_ORDER_PAID_NOTE'); ?></div>
    <?php endif; ?>

    <table class="table">
        <caption class="visually-hidden"><?php echo Text::_('COM_JSM_ORDER_SUMMARY'); ?></caption>
        <tbody>
            <tr><th scope="row"><?php echo $this->escape((string) $i->plan_title); ?></th><td class="text-end"><?php echo $m((string) $i->unit_price); ?></td></tr>
            <?php if ((float) $o->discount_total > 0) : ?>
                <tr><th scope="row"><?php echo Text::_('COM_JSM_HEADING_DISCOUNT'); ?><?php echo $o->coupon_code ? ' (' . $this->escape((string) $o->coupon_code) . ')' : ''; ?><?php echo (int) $i->trial_days > 0 ? ' · ' . Text::plural('COM_JSM_TRIAL_DAYS_N', (int) $i->trial_days) : ''; ?></th>
                    <td class="text-end">−<?php echo $m((string) $o->discount_total); ?></td></tr>
            <?php endif; ?>
            <tr class="fw-bold"><th scope="row"><?php echo Text::_('COM_JSM_HEADING_TOTAL'); ?></th><td class="text-end"><?php echo $m((string) $o->total); ?></td></tr>
        </tbody>
    </table>

    <?php if ($this->canCancel) : ?>
        <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post" class="d-inline">
            <button type="submit" class="btn btn-outline-danger"><?php echo Text::_('COM_JSM_ACTION_CANCEL_ORDER'); ?></button>
            <input type="hidden" name="task" value="order.cancel">
            <input type="hidden" name="id" value="<?php echo (int) $o->id; ?>">
            <?php echo HTMLHelper::_('form.token'); ?>
        </form>
    <?php endif; ?>
    <a class="btn btn-link" href="<?php echo Route::_('index.php?option=com_jsm&view=orders'); ?>"><?php echo Text::_('COM_JSM_MY_ORDERS'); ?></a>
</div>
