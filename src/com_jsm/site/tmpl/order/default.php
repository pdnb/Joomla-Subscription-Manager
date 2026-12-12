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
use Joomla\CMS\Session\Session;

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
            <tr><th scope="row"><?php echo $i === null ? Text::_('COM_JSM_ORDER_TYPE_DONATION') : $this->escape((string) $i->plan_title); ?></th>
                <td class="text-end"><?php echo $m((string) ($i->unit_price ?? $o->subtotal)); ?></td></tr>
            <?php if ((float) $o->discount_total > 0) : ?>
                <tr><th scope="row"><?php echo Text::_('COM_JSM_HEADING_DISCOUNT'); ?><?php echo $o->coupon_code ? ' (' . $this->escape((string) $o->coupon_code) . ')' : ''; ?><?php echo (int) ($i->trial_days ?? 0) > 0 ? ' · ' . Text::plural('COM_JSM_TRIAL_DAYS_N', (int) $i->trial_days) : ''; ?></th>
                    <td class="text-end">−<?php echo $m((string) $o->discount_total); ?></td></tr>
            <?php endif; ?>
            <tr class="fw-bold"><th scope="row"><?php echo Text::_('COM_JSM_HEADING_TOTAL'); ?></th><td class="text-end"><?php echo $m((string) $o->total); ?></td></tr>
        </tbody>
    </table>

    <?php if ($this->openPayment !== null) : ?>
        <div class="alert alert-warning" role="status">
            <?php echo Text::_($this->openPayment->status === 'pending_verification'
                ? ($i === null ? 'COM_JSM_DONATION_UNDER_REVIEW' : 'COM_JSM_PAYMENT_UNDER_REVIEW')
                : 'COM_JSM_PAYMENT_OPEN'); ?>
            <a class="alert-link" href="<?php echo Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $this->openPayment->id); ?>"><?php echo Text::_('COM_JSM_PAYMENT_CONTINUE'); ?></a>
        </div>
    <?php endif; ?>

    <?php if ($this->methods !== []) : ?>
        <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post" class="card mb-3">
            <fieldset class="card-body">
                <legend class="h5"><?php echo Text::_('COM_JSM_PAYMENT_CHOOSE_METHOD'); ?></legend>
                <?php foreach ($this->methods as $n => $method) : ?>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="method" id="method-<?php echo (int) $method->id; ?>" value="<?php echo $this->escape((string) $method->plugin); ?>" <?php echo $n === 0 ? 'checked' : ''; ?> required>
                        <label class="form-check-label" for="method-<?php echo (int) $method->id; ?>">
                            <strong><?php echo $this->escape((string) $method->title); ?></strong>
                            <?php if (trim((string) $method->description) !== '') : ?><span class="d-block small text-muted"><?php echo $this->escape((string) $method->description); ?></span><?php endif; ?>
                        </label>
                    </div>
                <?php endforeach; ?>
                <button type="submit" class="btn btn-primary"><?php echo Text::sprintf('COM_JSM_PAYMENT_PAY_AMOUNT', $m((string) $o->total)); ?></button>
                <input type="hidden" name="task" value="payment.start">
                <input type="hidden" name="order_id" value="<?php echo (int) $o->id; ?>">
                <?php echo HTMLHelper::_('form.token'); ?>
            </fieldset>
        </form>
    <?php elseif ($o->status === 'pending' && $this->openPayment === null && (float) $o->total > 0) : ?>
        <div class="alert alert-secondary"><?php echo Text::_('COM_JSM_PAYMENT_NO_METHODS'); ?></div>
    <?php endif; ?>

    <?php if ($this->payments !== []) : ?>
        <h2 class="h5"><?php echo Text::_('COM_JSM_MEMBER_PAYMENTS'); ?></h2>
        <ul class="list-unstyled">
            <?php foreach ($this->payments as $p) : ?>
                <li><a href="<?php echo Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $p->id); ?>"><?php echo $this->escape((string) $p->payment_number); ?></a>
                    <?php echo JsmHtml::statusBadge((string) $p->status, Text::_('COM_JSM_PAYMENT_STATUS_' . strtoupper((string) $p->status))); ?>
                    <span class="text-muted small"><?php echo $date($p->paid_at ?: $p->created); ?></span>
                    <?php if (isset($this->receipts[(int) $p->id])) : ?>
                        <a class="btn btn-sm btn-outline-primary ms-2" target="_blank" rel="noopener noreferrer" href="<?php echo Route::_('index.php?option=com_jsm&task=receipt.download&id=' . (int) $this->receipts[(int) $p->id]->id . '&' . Session::getFormToken() . '=1'); ?>"><?php echo Text::_('COM_JSM_RECEIPT_DOWNLOAD'); ?></a>
                    <?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($this->canCancel) : ?>
        <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post" class="d-inline">
            <button type="submit" class="btn btn-outline-danger"><?php echo Text::_('COM_JSM_ACTION_CANCEL_ORDER'); ?></button>
            <input type="hidden" name="task" value="order.cancel">
            <input type="hidden" name="id" value="<?php echo (int) $o->id; ?>">
            <?php echo HTMLHelper::_('form.token'); ?>
        </form>
    <?php endif; ?>
    <?php if ($i === null) : ?>
        <a class="btn btn-link" href="<?php echo Route::_('index.php?option=com_jsm&view=payments'); ?>"><?php echo Text::_('COM_JSM_MY_PAYMENTS'); ?></a>
    <?php else : ?>
        <a class="btn btn-link" href="<?php echo Route::_('index.php?option=com_jsm&view=orders'); ?>"><?php echo Text::_('COM_JSM_MY_ORDERS'); ?></a>
    <?php endif; ?>
</div>
