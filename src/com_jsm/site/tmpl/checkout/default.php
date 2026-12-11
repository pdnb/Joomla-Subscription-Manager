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
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Site\View\Checkout\HtmlView $this */
$q    = $this->quote;
$plan = $q['plan'];
$m    = static fn ($money): string => JsmHtml::money($money->toDecimal(), $money->currency);
[$termsKey, $termsArgs] = BillingTerms::describe($plan);
$canAutoRenew = (int) $plan->allow_auto_renew === 1 && $q['terms']->isRecurring();
?>
<div class="com-jsm jsm-checkout">
    <?php if ($this->params?->get('show_page_heading', 1)) : ?>
        <h1><?php echo $this->escape($this->heading('COM_JSM_CHECKOUT_TITLE')); ?></h1>
    <?php endif; ?>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h4"><?php echo $this->escape($plan->title); ?></h2>
            <p class="text-muted mb-2"><?php echo $this->escape(Text::sprintf($termsKey, ...$termsArgs)); ?></p>
            <?php if (($fe = JsmHtml::fixedEnd($plan)) !== '') : ?><p class="small text-muted mb-2"><?php echo $fe; ?></p><?php endif; ?>
            <?php if ($q['ends_on'] !== null) : ?><p class="fw-semibold mb-2"><?php echo Text::sprintf('COM_JSM_CHECKOUT_ENDS_ON', HTMLHelper::date($q['ends_on']->format('Y-m-d H:i:s'), Text::_('DATE_FORMAT_LC3'))); ?></p><?php endif; ?>
            <table class="table mb-0">
                <caption class="visually-hidden"><?php echo Text::_('COM_JSM_ORDER_SUMMARY'); ?></caption>
                <tbody>
                    <tr><th scope="row"><?php echo Text::_('COM_JSM_SUBTOTAL'); ?></th><td class="text-end"><?php echo $m($q['subtotal']); ?></td></tr>
                    <?php if ($q['trial_days'] > 0) : ?>
                        <tr><th scope="row"><?php echo Text::plural('COM_JSM_TRIAL_DAYS_N', $q['trial_days']); ?></th><td class="text-end">−<?php echo $m($q['discount']); ?></td></tr>
                    <?php elseif (!$q['discount']->isZero()) : ?>
                        <tr><th scope="row"><?php echo Text::_('COM_JSM_HEADING_DISCOUNT'); ?> (<?php echo $this->escape(strtoupper($this->coupon)); ?>)</th><td class="text-end">−<?php echo $m($q['discount']); ?></td></tr>
                    <?php endif; ?>
                    <tr class="fw-bold"><th scope="row"><?php echo Text::_('COM_JSM_TOTAL_DUE_NOW'); ?></th><td class="text-end"><?php echo $m($q['total']); ?></td></tr>
                </tbody>
            </table>
            <?php if ($q['trial_days'] > 0) : ?>
                <p class="small text-muted mt-2 mb-0"><?php echo Text::sprintf('COM_JSM_TRIAL_THEN_PRICE', $m($q['subtotal'])); ?></p>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($q['trial_days'] === 0 && !$q['subtotal']->isZero()) : ?>
        <form action="<?php echo Route::_('index.php?option=com_jsm&view=checkout'); ?>" method="get" class="row g-2 align-items-end mb-3">
            <div class="col-auto">
                <label for="jsm-coupon" class="form-label"><?php echo Text::_('COM_JSM_FIELD_COUPON_CODE'); ?></label>
                <input type="text" id="jsm-coupon" name="coupon" class="form-control<?php echo $this->couponError ? ' is-invalid' : ''; ?>" maxlength="64"
                       value="<?php echo $this->escape($this->coupon); ?>" autocomplete="off"<?php echo $this->couponError ? ' aria-describedby="jsm-coupon-error"' : ''; ?>>
                <?php if ($this->couponError) : ?>
                    <div id="jsm-coupon-error" class="invalid-feedback"><?php echo $this->escape($this->couponError); ?></div>
                <?php endif; ?>
            </div>
            <div class="col-auto"><button type="submit" class="btn btn-outline-secondary"><?php echo Text::_('COM_JSM_APPLY_COUPON'); ?></button></div>
            <input type="hidden" name="option" value="com_jsm">
            <input type="hidden" name="view" value="checkout">
            <input type="hidden" name="plan_id" value="<?php echo (int) $plan->id; ?>">
        </form>
    <?php endif; ?>

    <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post">
        <?php if ($canAutoRenew) : ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="auto_renew" value="1" id="jsm-auto-renew" checked>
                <label class="form-check-label" for="jsm-auto-renew"><?php echo Text::_('COM_JSM_CHECKOUT_AUTO_RENEW'); ?></label>
            </div>
        <?php endif; ?>
        <p class="small text-muted"><?php echo Text::_($q['total']->isZero() ? 'COM_JSM_CHECKOUT_FREE_NOTE' : 'COM_JSM_CHECKOUT_PAYMENT_NOTE'); ?></p>
        <button type="submit" class="btn btn-primary"><?php echo Text::_($q['total']->isZero() ? 'COM_JSM_CHECKOUT_START' : 'COM_JSM_CHECKOUT_PLACE_ORDER'); ?></button>
        <a class="btn btn-link" href="<?php echo Route::_('index.php?option=com_jsm&view=plans'); ?>"><?php echo Text::_('COM_JSM_BACK_TO_PLANS'); ?></a>
        <input type="hidden" name="task" value="checkout.place">
        <input type="hidden" name="plan_id" value="<?php echo (int) $plan->id; ?>">
        <input type="hidden" name="coupon_code" value="<?php echo $this->couponError ? '' : $this->escape($this->coupon); ?>">
        <?php echo HTMLHelper::_('form.token'); ?>
    </form>
</div>
