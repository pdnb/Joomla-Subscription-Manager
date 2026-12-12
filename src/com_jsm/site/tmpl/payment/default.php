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

/** @var \Jsm\Component\Jsm\Site\View\Payment\HtmlView $this */
$p    = $this->payment;
$i    = $this->instructions;
$date = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC2')) : '–';
$form = Route::_('index.php?option=com_jsm');
?>
<div class="com-jsm jsm-payment">
    <h1><?php echo Text::sprintf('COM_JSM_PAYMENT_HEADING', $this->escape((string) $p->payment_number)); ?></h1>
    <p>
        <?php echo JsmHtml::statusBadge((string) $p->status, Text::_('COM_JSM_PAYMENT_STATUS_' . strtoupper((string) $p->status))); ?>
        <span class="text-muted"><?php echo $this->escape((string) ($this->method->title ?? '')); ?> · <?php echo Text::_('COM_JSM_HEADING_ORDER'); ?>
            <a href="<?php echo Route::_('index.php?option=com_jsm&view=order&id=' . (int) $this->order->id); ?>"><?php echo $this->escape((string) $this->order->order_number); ?></a></span>
    </p>
    <p class="fs-4 fw-bold"><?php echo JsmHtml::money((string) $p->amount, (string) $p->currency); ?></p>

    <?php if ($p->status === 'pending_verification') : ?>
        <div class="alert alert-info" role="status"><?php echo Text::_($this->order->order_type === 'donation' ? 'COM_JSM_DONATION_UNDER_REVIEW' : 'COM_JSM_PAYMENT_UNDER_REVIEW'); ?></div>
    <?php elseif ($p->status === 'succeeded' || $p->status === 'partially_refunded') : ?>
        <div class="alert alert-success" role="status"><?php echo Text::_('COM_JSM_PAYMENT_DONE'); ?></div>
    <?php elseif ($p->status === 'rejected' || $p->status === 'failed') : ?>
        <div class="alert alert-danger" role="status">
            <?php echo Text::_('COM_JSM_PAYMENT_NOT_ACCEPTED'); ?>
            <?php if (trim((string) $p->failure_reason) !== '') : ?><div class="small"><?php echo $this->escape((string) $p->failure_reason); ?></div><?php endif; ?>
        </div>
    <?php elseif ($p->status === 'pending' && !$this->open) : ?>
        <div class="alert alert-warning" role="status"><?php echo Text::_('COM_JSM_PAYMENT_WINDOW_CLOSED'); ?></div>
    <?php endif; ?>

    <?php if ($this->receipt !== null) : ?>
        <p><a class="btn btn-primary" target="_blank" rel="noopener noreferrer" href="<?php echo Route::_('index.php?option=com_jsm&task=receipt.download&id=' . (int) $this->receipt->id . '&' . Session::getFormToken() . '=1'); ?>"><?php echo Text::_('COM_JSM_RECEIPT_DOWNLOAD'); ?></a>
            <span class="text-muted small"><?php echo Text::sprintf('COM_JSM_RECEIPT_NUMBER', $this->escape((string) $this->receipt->receipt_number)); ?></span></p>
    <?php endif; ?>

    <?php if ($this->open && $this->type === 'qr') : ?>
        <div class="card mb-3">
            <div class="card-body text-center">
                <?php if ($this->windowOpen) : ?>
                    <h2 class="h5"><?php echo Text::_('COM_JSM_PAY_PROMPTPAY_SCAN'); ?></h2>
                    <div class="jsm-qr mx-auto my-3" style="max-width:280px" data-jsm-qr="<?php echo $this->escape($i['qr_payload'] ?? ''); ?>" data-jsm-qr-alt="<?php echo $this->escape(Text::_('COM_JSM_PAY_PROMPTPAY_QR_ALT')); ?>"></div>
                    <p class="mb-1"><?php echo Text::_('COM_JSM_PAY_ACCOUNT_NAME'); ?>: <strong><?php echo $this->escape($i['account_name'] ?? ''); ?></strong></p>
                    <p class="small text-muted"><?php echo Text::sprintf('COM_JSM_PAY_QR_EXPIRES', $date($p->expires_at)); ?></p>
                <?php else : ?>
                    <p class="mb-0"><?php echo Text::_('COM_JSM_PAY_QR_EXPIRED'); ?></p>
                <?php endif; ?>
            </div>
        </div>
    <?php elseif ($this->open && $this->type === 'instructions') : ?>
        <div class="card mb-3">
            <div class="card-body">
                <h2 class="h5"><?php echo Text::_('COM_JSM_PAY_TRANSFER_TO'); ?></h2>
                <dl class="row mb-0">
                    <?php foreach (['bank_name', 'branch', 'account_name', 'account_number'] as $key) : ?>
                        <?php if (isset($i[$key])) : ?>
                            <dt class="col-sm-4"><?php echo Text::_('COM_JSM_PAY_' . strtoupper($key)); ?></dt><dd class="col-sm-8"><?php echo $this->escape($i[$key]); ?></dd>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <dt class="col-sm-4"><?php echo Text::_('COM_JSM_PAY_REFERENCE'); ?></dt><dd class="col-sm-8"><code><?php echo $this->escape((string) $p->payment_number); ?></code></dd>
                    <dt class="col-sm-4"><?php echo Text::_('COM_JSM_PAYMENT_EXPIRES'); ?></dt><dd class="col-sm-8"><?php echo $date($p->expires_at); ?></dd>
                </dl>
                <?php if (isset($i['instructions'])) : ?><p class="mt-2 mb-0"><?php echo nl2br($this->escape($i['instructions'])); ?></p><?php endif; ?>
            </div>
        </div>
    <?php elseif ($this->open && !$this->manual) : ?>
        <form action="<?php echo $form; ?>" method="post" class="mb-3">
            <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_JSM_PAYMENT_CONTINUE'); ?></button>
            <input type="hidden" name="task" value="payment.resume">
            <input type="hidden" name="id" value="<?php echo (int) $p->id; ?>">
            <?php echo HTMLHelper::_('form.token'); ?>
        </form>
    <?php endif; ?>

    <?php if ($this->canUpload) : ?>
        <form action="<?php echo $form; ?>" method="post" enctype="multipart/form-data" class="card mb-3">
            <div class="card-body">
                <h2 class="h5"><label for="slip"><?php echo Text::_('COM_JSM_PAYMENT_UPLOAD_SLIP'); ?></label></h2>
                <p class="small text-muted"><?php echo Text::sprintf('COM_JSM_PAYMENT_UPLOAD_SLIP_HELP', $this->maxKb); ?></p>
                <input type="file" name="slip" id="slip" class="form-control mb-2" accept="image/jpeg,image/png,application/pdf" required>
                <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_JSM_PAYMENT_SUBMIT_SLIP'); ?></button>
                <input type="hidden" name="task" value="payment.slip">
                <input type="hidden" name="id" value="<?php echo (int) $p->id; ?>">
                <?php echo HTMLHelper::_('form.token'); ?>
            </div>
        </form>
        <form action="<?php echo $form; ?>" method="post" class="mb-3">
            <button type="submit" class="btn btn-outline-secondary btn-sm"><?php echo Text::_('COM_JSM_PAYMENT_CHOOSE_OTHER'); ?></button>
            <input type="hidden" name="task" value="payment.cancel">
            <input type="hidden" name="id" value="<?php echo (int) $p->id; ?>">
            <?php echo HTMLHelper::_('form.token'); ?>
        </form>
    <?php endif; ?>

    <a class="btn btn-link" href="<?php echo Route::_('index.php?option=com_jsm&view=payments'); ?>"><?php echo Text::_('COM_JSM_MY_PAYMENTS'); ?></a>
</div>
