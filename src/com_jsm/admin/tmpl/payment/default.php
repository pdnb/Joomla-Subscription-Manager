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

/** @var \Jsm\Component\Jsm\Administrator\View\Payment\HtmlView $this */
$p    = $this->payment;
$date = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC5')) : '—';
$m    = static fn (string $v): string => JsmHtml::money($v, (string) $p->currency);
$st   = static fn (string $prefix, ?string $v): string => JsmHtml::statusBadge((string) $v, Text::_($prefix . strtoupper((string) $v)));
$form = Route::_('index.php?option=com_jsm');
?>
<div class="jsm-payment-detail">
    <div class="row">
        <div class="col-lg-5">
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo $this->escape((string) $p->payment_number); ?></h2></div>
                <dl class="card-body row mb-0">
                    <dt class="col-5"><?php echo Text::_('JSTATUS'); ?></dt><dd class="col-7"><?php echo $st('COM_JSM_PAYMENT_STATUS_', $p->status); ?></dd>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_HEADING_AMOUNT'); ?></dt><dd class="col-7 fw-bold"><?php echo $m((string) $p->amount); ?></dd>
                    <?php if ((float) $p->refunded_amount > 0) : ?>
                        <dt class="col-5"><?php echo Text::_('COM_JSM_REFUNDED'); ?></dt><dd class="col-7"><?php echo $m((string) $p->refunded_amount); ?></dd>
                    <?php endif; ?>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_HEADING_METHOD'); ?></dt>
                    <dd class="col-7"><?php echo $this->escape((string) ($this->method->title ?? $p->provider)); ?> <span class="small text-muted">(<?php echo Text::_($this->manual ? 'COM_JSM_PAYMENT_MANUAL' : 'COM_JSM_PAYMENT_AUTOMATIC'); ?>)</span></dd>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_HEADING_ORDER'); ?></dt>
                    <dd class="col-7"><a href="<?php echo Route::_('index.php?option=com_jsm&view=order&id=' . (int) $this->order->id); ?>"><?php echo $this->escape((string) $this->order->order_number); ?></a> <?php echo $st('COM_JSM_ORDER_STATUS_', $this->order->status); ?></dd>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_HEADING_NAME'); ?></dt>
                    <dd class="col-7"><?php echo $this->customer ? $this->escape($this->customer->name) . '<div class="small">' . $this->escape($this->customer->email) . '</div>' : Text::_('COM_JSM_USER_MISSING'); ?></dd>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_PROVIDER_REFERENCE'); ?></dt><dd class="col-7"><code class="small"><?php echo $this->escape((string) ($p->provider_reference ?? '—')); ?></code></dd>
                    <dt class="col-5"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></dt><dd class="col-7"><?php echo $date($p->created); ?></dd>
                    <?php if ($p->expires_at && in_array($p->status, ['pending', 'pending_verification'], true)) : ?>
                        <dt class="col-5"><?php echo Text::_('COM_JSM_PAYMENT_EXPIRES'); ?></dt><dd class="col-7"><?php echo $date($p->expires_at); ?></dd>
                    <?php endif; ?>
                    <?php if ($p->paid_at) : ?><dt class="col-5"><?php echo Text::_('COM_JSM_PAID_AT'); ?></dt><dd class="col-7"><?php echo $date($p->paid_at); ?></dd><?php endif; ?>
                    <?php if ($p->verified_at) : ?>
                        <dt class="col-5"><?php echo Text::_('COM_JSM_VERIFIED_BY'); ?></dt>
                        <dd class="col-7"><?php echo $this->escape((string) ($this->verifier->name ?? '#' . (int) $p->verified_by)); ?><div class="small"><?php echo $date($p->verified_at); ?></div></dd>
                    <?php endif; ?>
                    <?php if (trim((string) $p->verification_note) !== '') : ?>
                        <dt class="col-5"><?php echo Text::_('COM_JSM_VERIFICATION_NOTE'); ?></dt><dd class="col-7"><?php echo nl2br($this->escape((string) $p->verification_note)); ?></dd>
                    <?php endif; ?>
                    <?php if ($p->failure_reason) : ?>
                        <dt class="col-5"><?php echo Text::_('COM_JSM_FAILURE_REASON'); ?></dt><dd class="col-7"><?php echo $this->escape((string) $p->failure_reason); ?></dd>
                    <?php endif; ?>
                </dl>
            </div>

            <?php if ($this->receipt !== null) : ?>
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_RECEIPT'); ?></h2></div>
                    <div class="card-body">
                        <p class="mb-2"><?php echo Text::_('COM_JSM_HEADING_RECEIPT'); ?> <strong><?php echo $this->escape((string) $this->receipt->receipt_number); ?></strong></p>
                        <a class="btn btn-secondary btn-sm" target="_blank" rel="noopener noreferrer"
                           href="<?php echo Route::_('index.php?option=com_jsm&task=receipt.download&id=' . (int) $this->receipt->id . '&' . Session::getFormToken() . '=1'); ?>"><?php echo Text::_('COM_JSM_RECEIPT_DOWNLOAD'); ?></a>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($p->slip_path) : ?>
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_SLIP'); ?></h2></div>
                    <div class="card-body">
                        <p class="mb-1"><?php echo $this->escape((string) $p->slip_original_name); ?> <span class="small text-muted"><?php echo $this->escape((string) $p->slip_mime); ?></span></p>
                        <p class="small text-muted mb-2">SHA-256 <code><?php echo $this->escape(substr((string) $p->slip_sha256, 0, 16)); ?>…</code></p>
                        <?php if ($this->duplicateSlips !== []) : ?>
                            <div class="alert alert-danger small"><?php echo Text::sprintf('COM_JSM_SLIP_DUPLICATE', $this->escape(implode(', ', $this->duplicateSlips))); ?></div>
                        <?php endif; ?>
                        <?php if ($this->getCurrentUser()->authorise('jsm.payment.approve', 'com_jsm')) : ?>
                            <a class="btn btn-secondary btn-sm" target="_blank" rel="noopener noreferrer"
                               href="<?php echo Route::_('index.php?option=com_jsm&task=payment.slip&id=' . (int) $p->id . '&' . Session::getFormToken() . '=1'); ?>"><?php echo Text::_('COM_JSM_SLIP_VIEW'); ?></a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($this->instructions !== []) : ?>
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_PAYMENT_INSTRUCTIONS_SHOWN'); ?></h2></div>
                    <dl class="card-body row mb-0 small">
                        <?php foreach ($this->instructions as $key => $value) : ?>
                            <dt class="col-5"><?php echo Text::_('COM_JSM_PAY_' . strtoupper($key)); ?></dt><dd class="col-7 text-break"><?php echo $this->escape($value); ?></dd>
                        <?php endforeach; ?>
                    </dl>
                </div>
            <?php endif; ?>
        </div>

        <div class="col-lg-7">
            <?php if ($this->canVerify) : ?>
                <div class="card mb-3 border-warning">
                    <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_PAYMENT_VERIFY'); ?></h2></div>
                    <div class="card-body">
                        <p class="small"><?php echo Text::sprintf('COM_JSM_PAYMENT_VERIFY_HELP', $m((string) $p->amount)); ?></p>
                        <form action="<?php echo $form; ?>" method="post" class="mb-3">
                            <div class="row g-2">
                                <div class="col-md-4">
                                    <label for="amount_received" class="form-label"><?php echo Text::_('COM_JSM_AMOUNT_RECEIVED'); ?> (<?php echo $this->escape((string) $p->currency); ?>)</label>
                                    <input type="text" inputmode="decimal" name="amount_received" id="amount_received" class="form-control" required pattern="\d{1,13}(\.\d{1,2})?" autocomplete="off">
                                </div>
                                <div class="col-md-8">
                                    <label for="approve_note" class="form-label"><?php echo Text::_('COM_JSM_VERIFICATION_NOTE'); ?></label>
                                    <input type="text" name="note" id="approve_note" class="form-control" maxlength="1000">
                                </div>
                            </div>
                            <button type="submit" name="task" value="payment.approve" class="btn btn-success mt-2"><?php echo Text::_('COM_JSM_ACTION_APPROVE_PAYMENT'); ?></button>
                            <input type="hidden" name="id" value="<?php echo (int) $p->id; ?>">
                            <?php echo HTMLHelper::_('form.token'); ?>
                        </form>
                        <form action="<?php echo $form; ?>" method="post">
                            <label for="reject_note" class="form-label"><?php echo Text::_('COM_JSM_REJECT_REASON'); ?></label>
                            <input type="text" name="note" id="reject_note" class="form-control mb-2" maxlength="1000" required>
                            <button type="submit" name="task" value="payment.reject" class="btn btn-danger"><?php echo Text::_('COM_JSM_ACTION_REJECT_PAYMENT'); ?></button>
                            <input type="hidden" name="id" value="<?php echo (int) $p->id; ?>">
                            <?php echo HTMLHelper::_('form.token'); ?>
                        </form>
                    </div>
                </div>
            <?php elseif (!$this->manual && in_array($p->status, ['pending', 'pending_verification'], true)) : ?>
                <div class="alert alert-info"><?php echo Text::_('COM_JSM_PAYMENT_PROVIDER_CONFIRMS'); ?></div>
            <?php endif; ?>

            <?php if ($this->canReconcile) : ?>
                <form action="<?php echo $form; ?>" method="post" class="mb-3">
                    <button type="submit" name="task" value="payment.reconcile" class="btn btn-secondary"><?php echo Text::_('COM_JSM_ACTION_RECONCILE'); ?></button>
                    <input type="hidden" name="id" value="<?php echo (int) $p->id; ?>">
                    <?php echo HTMLHelper::_('form.token'); ?>
                </form>
            <?php endif; ?>

            <?php if ($this->canRefund) : ?>
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_($this->recordRefund ? 'COM_JSM_REFUND_RECORD' : 'COM_JSM_REFUND_ISSUE'); ?></h2></div>
                    <form action="<?php echo $form; ?>" method="post" class="card-body">
                        <p class="small"><?php echo Text::sprintf($this->recordRefund ? ($this->manual ? 'COM_JSM_REFUND_RECORD_HELP' : 'COM_JSM_REFUND_RECORD_PROVIDER_HELP') : 'COM_JSM_REFUND_ISSUE_HELP', $m($this->remaining)); ?></p>
                        <div class="row g-2">
                            <div class="col-md-4">
                                <label for="refund_amount" class="form-label"><?php echo Text::_('COM_JSM_HEADING_AMOUNT'); ?></label>
                                <input type="text" inputmode="decimal" name="amount" id="refund_amount" class="form-control" required value="<?php echo $this->escape($this->remaining); ?>" pattern="\d{1,13}(\.\d{1,2})?">
                            </div>
                            <div class="col-md-8">
                                <label for="refund_reason" class="form-label"><?php echo Text::_('COM_JSM_HEADING_REASON'); ?></label>
                                <input type="text" name="reason" id="refund_reason" class="form-control" required maxlength="500">
                            </div>
                            <?php if ($this->recordRefund) : ?>
                                <div class="col-12">
                                    <label for="external_reference" class="form-label"><?php echo Text::_('COM_JSM_REFUND_EXTERNAL_REFERENCE'); ?></label>
                                    <input type="text" name="external_reference" id="external_reference" class="form-control" maxlength="191"<?php echo $this->manual ? '' : ' required'; ?>>
                                </div>
                            <?php endif; ?>
                        </div>
                        <p class="small text-muted mt-2 mb-2"><?php echo Text::_('COM_JSM_REFUND_SUBSCRIPTION_NOTE'); ?></p>
                        <button type="submit" name="task" value="payment.refund" class="btn btn-warning"><?php echo Text::_($this->recordRefund ? 'COM_JSM_REFUND_RECORD' : 'COM_JSM_REFUND_ISSUE'); ?></button>
                        <input type="hidden" name="id" value="<?php echo (int) $p->id; ?>">
                        <?php echo HTMLHelper::_('form.token'); ?>
                    </form>
                </div>
            <?php endif; ?>

            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_TRANSACTIONS'); ?></h2></div>
                <?php if ($this->transactions === []) : ?>
                    <p class="card-body text-muted mb-0"><?php echo Text::_('COM_JSM_NONE_YET'); ?></p>
                <?php else : ?>
                    <table class="table mb-0">
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_TYPE'); ?></th>
                            <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_HEADING_AMOUNT'); ?></th>
                            <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_PROVIDER_REFERENCE'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($this->transactions as $t) : ?>
                            <tr>
                                <td><?php echo JsmHtml::statusBadge((string) $t->type, Text::_('COM_JSM_TRANSACTION_' . strtoupper((string) $t->type))); ?></td>
                                <td class="text-end"><?php echo JsmHtml::money((string) $t->amount, (string) $t->currency); ?></td>
                                <td><?php echo JsmHtml::statusBadge((string) $t->status, Text::_('COM_JSM_TRANSACTION_STATUS_' . strtoupper((string) $t->status))); ?></td>
                                <td><code class="small"><?php echo $this->escape((string) ($t->provider_reference ?? '—')); ?></code><?php if ($t->note) : ?><div class="small"><?php echo $this->escape((string) $t->note); ?></div><?php endif; ?></td>
                                <td class="small"><?php echo $date($t->created); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <?php if ($this->events !== []) : ?>
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_WEBHOOKS_TITLE'); ?></h2></div>
                    <table class="table mb-0 small">
                        <tbody>
                        <?php foreach ($this->events as $e) : ?>
                            <tr>
                                <td><code><?php echo $this->escape((string) $e->event_id); ?></code><div><?php echo $this->escape((string) $e->event_type); ?></div></td>
                                <td><?php echo JsmHtml::statusBadge((string) $e->status, Text::_('COM_JSM_WEBHOOK_STATUS_' . strtoupper((string) $e->status))); ?></td>
                                <td><?php echo $date($e->received_at); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_AUDIT_TRAIL'); ?></h2></div>
                <ul class="list-group list-group-flush small">
                    <?php foreach ($this->audit as $a) : ?>
                        <li class="list-group-item">
                            <strong><?php echo $this->escape((string) $a->action); ?></strong>
                            · <?php echo $this->escape((string) ($a->name ?? $a->actor_type)); ?>
                            · <?php echo $date($a->created); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </div>
</div>
