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

/** @var \Jsm\Component\Jsm\Administrator\View\Subscription\HtmlView $this */
$s    = $this->detail['subscription'];
$u    = $this->detail['user'];
$date = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC5')) : '—';
$st   = static fn (string $prefix, ?string $v): string => JsmHtml::statusBadge((string) $v, Text::_($prefix . strtoupper((string) $v)));
$row  = static fn (string $label, string $html): string => '<dt class="col-5">' . Text::_($label) . '</dt><dd class="col-7">' . $html . '</dd>';
?>
<div class="jsm-subscription-detail">
    <div class="row">
        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_SUBSCRIPTION'); ?> #<?php echo (int) $s->id; ?></h2></div>
                <dl class="card-body row mb-0">
                    <?php echo $row('COM_JSM_HEADING_NAME', $u ? $this->escape($u->name) . '<div class="small">' . $this->escape($u->email) . '</div>' : Text::_('COM_JSM_USER_MISSING')); ?>
                    <?php echo $row('COM_JSM_HEADING_PLAN', $this->escape((string) ($this->detail['plan']->title ?? '#' . $s->plan_id))); ?>
                    <?php if ($this->detail['pending_plan']) : ?>
                        <?php echo $row('COM_JSM_NEXT_PLAN', $this->escape((string) $this->detail['pending_plan']->title) . ' <span class="small text-muted">' . Text::_('COM_JSM_FROM_NEXT_RENEWAL') . '</span>'); ?>
                    <?php endif; ?>
                    <?php echo $row('JSTATUS', $st('COM_JSM_SUBSCRIPTION_STATUS_', $s->status)); ?>
                    <?php echo $row('COM_JSM_HEADING_START', $date($s->start_date)); ?>
                    <?php echo $row('COM_JSM_HEADING_END', $s->end_date ? $date($s->end_date) : ($s->start_date ? Text::_('COM_JSM_LIFETIME') : '—')); ?>
                    <?php if ($s->trial_end) : ?><?php echo $row('COM_JSM_TRIAL_END', $date($s->trial_end)); ?><?php endif; ?>
                    <?php if ($s->grace_end) : ?><?php echo $row('COM_JSM_GRACE_END', $date($s->grace_end)); ?><?php endif; ?>
                    <?php echo $row('COM_JSM_FIELD_AUTO_RENEW', Text::_('COM_JSM_AUTORENEW_' . strtoupper((string) $s->auto_renew_status))); ?>
                    <?php if ($s->auto_renew_status === 'active') : ?><?php echo $row('COM_JSM_RENEWAL_MODE', Text::_('COM_JSM_RENEWAL_MODE_' . strtoupper($this->renewalMode))); ?><?php endif; ?>
                    <?php if ($s->next_billing_at) : ?><?php echo $row('COM_JSM_NEXT_BILLING', $date($s->next_billing_at)); ?><?php endif; ?>
                    <?php if ((int) $s->cancel_at_period_end === 1) : ?><?php echo $row('COM_JSM_CANCELLATION', Text::_('COM_JSM_CANCELS_AT_PERIOD_END')); ?><?php endif; ?>
                    <?php echo $row('COM_JSM_RENEWALS', (string) (int) $s->renewal_count); ?>
                    <?php if ((int) $s->renewal_attempts > 0) : ?><?php echo $row('COM_JSM_FAILED_RENEWAL_ATTEMPTS', (string) (int) $s->renewal_attempts); ?><?php endif; ?>
                </dl>
                <?php if ($u) : ?>
                    <div class="card-footer small"><a href="<?php echo Route::_('index.php?option=com_jsm&view=member&id=' . (int) $s->member_id); ?>"><?php echo Text::_('COM_JSM_VIEW_MEMBER'); ?></a></div>
                <?php endif; ?>
            </div>

            <?php if ($this->canManage && \in_array($s->status, ['pending', 'active', 'grace', 'expired', 'suspended'], true)) : ?>
                <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post" class="card mb-3">
                    <div class="card-body">
                        <label for="reason" class="form-label"><?php echo Text::_('COM_JSM_HEADING_REASON'); ?></label>
                        <textarea name="reason" id="reason" class="form-control mb-2" rows="2" maxlength="500"></textarea>
                        <p class="small text-muted"><?php echo Text::_('COM_JSM_SUBSCRIPTION_ACTION_HELP'); ?></p>
                        <div class="d-flex flex-wrap gap-2">
                            <?php if (\in_array($s->status, ['active', 'grace'], true)) : ?>
                                <button type="submit" name="task" value="subscription.suspend" class="btn btn-warning"><?php echo Text::_('COM_JSM_ACTION_SUSPEND_SUBSCRIPTION'); ?></button>
                            <?php endif; ?>
                            <?php if ($s->status === 'suspended') : ?>
                                <button type="submit" name="task" value="subscription.resume" class="btn btn-success"><?php echo Text::_('COM_JSM_ACTION_RESUME'); ?></button>
                            <?php endif; ?>
                            <button type="submit" name="task" value="subscription.cancel" class="btn btn-danger"
                                    onclick="return confirm(<?php echo $this->escape(json_encode(Text::_('COM_JSM_CONFIRM_CANCEL_SUBSCRIPTION'))); ?>);"><?php echo Text::_('COM_JSM_ACTION_CANCEL_NOW'); ?></button>
                        </div>
                        <input type="hidden" name="id" value="<?php echo (int) $s->id; ?>">
                        <input type="hidden" name="version" value="<?php echo (int) $s->version; ?>">
                        <?php echo HTMLHelper::_('form.token'); ?>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <div class="col-lg-8">
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_ORDERS_TITLE'); ?></h2></div>
                <?php if ($this->detail['orders'] === []) : ?>
                    <p class="card-body text-muted mb-0"><?php echo Text::_('COM_JSM_NONE_YET'); ?></p>
                <?php else : ?>
                    <table class="table mb-0">
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ORDER'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_FIELD_ORDER_TYPE'); ?></th>
                            <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_HEADING_TOTAL'); ?></th>
                            <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($this->detail['orders'] as $o) : ?>
                            <tr>
                                <td><a href="<?php echo Route::_('index.php?option=com_jsm&view=order&id=' . (int) $o->id); ?>"><?php echo $this->escape((string) $o->order_number); ?></a></td>
                                <td><?php echo Text::_('COM_JSM_ORDER_TYPE_' . strtoupper((string) $o->order_type)); ?></td>
                                <td class="text-end"><?php echo JsmHtml::money((string) $o->total, (string) $o->currency); ?></td>
                                <td><?php echo $st('COM_JSM_ORDER_STATUS_', $o->status); ?></td>
                                <td><?php echo $date($o->paid_at ?: $o->created); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <?php if ($this->attempts !== []) : ?>
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_AUTOMATION_ATTEMPTS'); ?></h2></div>
                    <table class="table table-sm mb-0">
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ATTEMPT'); ?></th>
                            <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DETAILS'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($this->attempts as $a) : ?>
                            <tr>
                                <td><?php echo $date($a->created); ?></td>
                                <td><?php echo (int) $a->attempt_no; ?> · <?php echo $this->escape((string) ($a->method_title ?: $a->provider)); ?></td>
                                <td><?php echo JsmHtml::statusBadge((string) $a->status, Text::_('COM_JSM_CHARGE_STATUS_' . strtoupper((string) $a->status))); ?></td>
                                <td class="small"><?php echo $this->escape(trim((string) $a->error_code . ' ' . (string) $a->message)); ?><?php if ($a->provider_reference) : ?> <code><?php echo $this->escape((string) $a->provider_reference); ?></code><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($this->notifications !== []) : ?>
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_NOTIFICATIONS_TITLE'); ?></h2></div>
                    <table class="table table-sm mb-0">
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_EVENT'); ?></th>
                            <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($this->notifications as $n) : ?>
                            <tr>
                                <td><?php echo $date($n->created); ?></td>
                                <td><?php echo Text::_('COM_JSM_MAIL_' . strtoupper((string) $n->event) . '_TITLE'); ?></td>
                                <td><?php echo JsmHtml::statusBadge((string) $n->status, Text::_('COM_JSM_NOTIFICATION_STATUS_' . strtoupper((string) $n->status))); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_MEMBER_HISTORY'); ?></h2></div>
                <table class="table table-sm mb-0">
                    <thead><tr>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ACTION'); ?></th>
                        <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DETAILS'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($this->detail['history'] as $h) : ?>
                        <tr>
                            <td><?php echo $date($h->created); ?></td>
                            <td><?php echo Text::_('COM_JSM_HISTORY_' . strtoupper((string) $h->action)); ?>
                                <div class="small text-muted"><?php echo Text::_('COM_JSM_ACTOR_' . strtoupper((string) $h->actor_type)); ?><?php echo $h->actor_id ? ' #' . (int) $h->actor_id : ''; ?></div></td>
                            <td><?php echo $this->escape(trim($h->from_status . ' → ' . $h->to_status, ' →')); ?></td>
                            <td class="small">
                                <?php if ($h->to_plan_title && $h->from_plan_title) : ?><div><?php echo $this->escape($h->from_plan_title . ' → ' . $h->to_plan_title); ?></div><?php endif; ?>
                                <?php if ($h->end_date_after) : ?><div><?php echo Text::_('COM_JSM_HEADING_END'); ?>: <?php echo $date($h->end_date_before); ?> → <?php echo $date($h->end_date_after); ?></div><?php endif; ?>
                                <?php if ($h->reason) : ?><div><?php echo $this->escape((string) $h->reason); ?></div><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
