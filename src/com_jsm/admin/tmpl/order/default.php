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
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/** @var \Jsm\Component\Jsm\Administrator\View\Order\HtmlView $this */
$o    = $this->order;
$i    = $this->item;
$date = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC5')) : '—';
$st   = static fn (string $prefix, ?string $v): string => JsmHtml::statusBadge((string) $v, Text::_($prefix . strtoupper((string) $v)));
$m    = static fn (string $v): string => JsmHtml::money($v, (string) $o->currency);
?>
<div class="jsm-order-detail">
    <div class="row">
        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo $this->escape((string) $o->order_number); ?></h2></div>
                <dl class="card-body row mb-0">
                    <dt class="col-5"><?php echo Text::_('JSTATUS'); ?></dt><dd class="col-7"><?php echo $st('COM_JSM_ORDER_STATUS_', $o->status); ?></dd>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_FIELD_ORDER_TYPE'); ?></dt><dd class="col-7"><?php echo Text::_('COM_JSM_ORDER_TYPE_' . strtoupper((string) $o->order_type)); ?></dd>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_HEADING_NAME'); ?></dt>
                    <dd class="col-7"><?php echo $this->customer ? $this->escape($this->customer->name) . '<div class="small">' . $this->escape($this->customer->email) . '</div>' : Text::_('COM_JSM_USER_MISSING'); ?></dd>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></dt><dd class="col-7"><?php echo $date($o->created); ?></dd>
                    <?php if ($o->status === 'pending') : ?>
                        <dt class="col-5"><?php echo Text::_('COM_JSM_PAY_BY'); ?></dt><dd class="col-7"><?php echo $date($o->expires_at); ?></dd>
                    <?php endif; ?>
                    <?php if ($o->paid_at) : ?><dt class="col-5"><?php echo Text::_('COM_JSM_PAID_AT'); ?></dt><dd class="col-7"><?php echo $date($o->paid_at); ?></dd><?php endif; ?>
                    <?php if ($o->cancelled_at) : ?><dt class="col-5"><?php echo Text::_('COM_JSM_CANCELLED_AT'); ?></dt><dd class="col-7"><?php echo $date($o->cancelled_at); ?></dd><?php endif; ?>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_IP_ADDRESS'); ?></dt><dd class="col-7"><?php echo $this->escape((string) $o->ip_address) ?: '—'; ?></dd>
                </dl>
                <?php if ($o->subscription_id) : ?>
                    <div class="card-footer small"><a href="<?php echo Route::_('index.php?option=com_jsm&view=subscription&id=' . (int) $o->subscription_id); ?>"><?php echo Text::_('COM_JSM_VIEW_SUBSCRIPTION'); ?></a></div>
                <?php endif; ?>
            </div>

            <?php if ($this->canCancel) : ?>
                <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post" class="card mb-3">
                    <div class="card-body">
                        <label for="reason" class="form-label"><?php echo Text::_('COM_JSM_HEADING_REASON'); ?></label>
                        <input type="text" name="reason" id="reason" class="form-control mb-2" maxlength="500">
                        <button type="submit" name="task" value="order.cancel" class="btn btn-danger"><?php echo Text::_('COM_JSM_ACTION_CANCEL_ORDER'); ?></button>
                        <input type="hidden" name="id" value="<?php echo (int) $o->id; ?>">
                        <?php echo HTMLHelper::_('form.token'); ?>
                    </div>
                </form>
            <?php endif; ?>
            <?php if ($o->status === 'pending') : ?>
                <p class="small text-muted"><?php echo Text::_('COM_JSM_ORDER_PAID_ONLY_BY_PAYMENT'); ?></p>
            <?php endif; ?>
        </div>

        <div class="col-lg-8">
            <?php if ($this->donation !== null) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_ORDER_TYPE_DONATION'); ?></h2></div>
                <dl class="card-body row mb-0">
                    <dt class="col-sm-3"><?php echo Text::_('COM_JSM_HEADING_TOTAL'); ?></dt><dd class="col-sm-9 fw-bold"><?php echo $m((string) $o->total); ?></dd>
                    <dt class="col-sm-3"><?php echo Text::_('COM_JSM_HEADING_DONOR'); ?></dt><dd class="col-sm-9"><?php echo $this->escape((string) $this->donation->donor_name); ?></dd>
                    <dt class="col-sm-3"><?php echo Text::_('COM_JSM_HEADING_COUNTRY'); ?></dt><dd class="col-sm-9"><?php echo $this->escape(Countries::name((string) $this->donation->donor_country)); ?></dd>
                    <dt class="col-sm-3"><?php echo Text::_('COM_JSM_HEADING_TAX_ID'); ?></dt><dd class="col-sm-9"><?php echo $this->escape((string) $this->donation->tax_id) ?: '—'; ?></dd>
                    <dt class="col-sm-3"><?php echo Text::_('COM_JSM_HEADING_ADDRESS'); ?></dt><dd class="col-sm-9"><?php echo nl2br($this->escape((string) $this->donation->address)); ?></dd>
                </dl>
            </div>
            <?php elseif ($i !== null) : ?>
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_ORDER_ITEM_SNAPSHOT'); ?></h2></div>
                <table class="table mb-0">
                    <thead><tr>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_PLAN'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_TERMS'); ?></th>
                        <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_FIELD_PRICE'); ?></th>
                        <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_HEADING_DISCOUNT'); ?></th>
                        <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_HEADING_TOTAL'); ?></th>
                    </tr></thead>
                    <tbody>
                        <tr>
                            <td><?php echo $this->escape((string) $i->plan_title); ?> <span class="small text-muted">#<?php echo (int) $i->plan_id; ?></span></td>
                            <td class="small">
                                <?php echo Text::_('COM_JSM_PLAN_TYPE_' . strtoupper((string) $i->plan_type)); ?>
                                <?php if ($i->interval_unit) : ?> · <?php echo (int) $i->interval_count; ?> × <?php echo Text::_('COM_JSM_UNIT_' . strtoupper((string) $i->interval_unit)); ?><?php endif; ?>
                                <?php if ($i->duration_days) : ?> · <?php echo Text::plural('COM_JSM_N_DAYS', (int) $i->duration_days); ?><?php endif; ?>
                                <?php if ((int) $i->trial_days > 0) : ?> · <?php echo Text::sprintf('COM_JSM_TRIAL_N_DAYS', (int) $i->trial_days); ?><?php endif; ?>
                            </td>
                            <td class="text-end"><?php echo $m((string) $i->unit_price); ?></td>
                            <td class="text-end"><?php echo $m((string) $i->discount); ?></td>
                            <td class="text-end"><?php echo $m((string) $i->total); ?></td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr><th scope="row" colspan="4" class="text-end"><?php echo Text::_('COM_JSM_SUBTOTAL'); ?></th><td class="text-end"><?php echo $m((string) $o->subtotal); ?></td></tr>
                        <tr>
                            <th scope="row" colspan="4" class="text-end"><?php echo Text::_('COM_JSM_HEADING_DISCOUNT'); ?><?php echo $o->coupon_code ? ' (' . $this->escape((string) $o->coupon_code) . ')' : ''; ?></th>
                            <td class="text-end">−<?php echo $m((string) $o->discount_total); ?></td>
                        </tr>
                        <tr><th scope="row" colspan="4" class="text-end"><?php echo Text::_('COM_JSM_HEADING_TOTAL'); ?></th><td class="text-end fw-bold"><?php echo $m((string) $o->total); ?></td></tr>
                    </tfoot>
                </table>
                <?php if (trim((string) $o->notes) !== '') : ?><p class="card-footer small mb-0"><?php echo $this->escape((string) $o->notes); ?></p><?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_MEMBER_PAYMENTS'); ?></h2></div>
                <?php if ($this->payments === []) : ?>
                    <p class="card-body text-muted mb-0"><?php echo Text::_('COM_JSM_NONE_YET'); ?></p>
                <?php else : ?>
                    <table class="table mb-0">
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_PAYMENT'); ?></th>
                            <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_HEADING_AMOUNT'); ?></th>
                            <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_RECEIPT'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($this->payments as $p) : ?>
                            <tr>
                                <td><a href="<?php echo Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $p->id); ?>"><?php echo $this->escape((string) $p->payment_number); ?></a> <span class="small text-muted"><?php echo $this->escape((string) ($p->method_title ?: $p->provider)); ?></span></td>
                                <td class="text-end"><?php echo JsmHtml::money((string) $p->amount, (string) $p->currency); ?></td>
                                <td><?php echo $st('COM_JSM_PAYMENT_STATUS_', $p->status); ?></td>
                                <td><?php echo $date($p->paid_at ?: $p->created); ?></td>
                                <td>
                                    <?php if (isset($this->receipts[(int) $p->id])) : ?>
                                        <a target="_blank" rel="noopener noreferrer" href="<?php echo Route::_('index.php?option=com_jsm&task=receipt.download&id=' . (int) $this->receipts[(int) $p->id]->id . '&' . Session::getFormToken() . '=1'); ?>"><?php echo $this->escape((string) $this->receipts[(int) $p->id]->receipt_number); ?></a>
                                    <?php else : ?>—<?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
