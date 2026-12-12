<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Jsm\Component\Jsm\Administrator\Domain\MemberProfile;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Member\HtmlView $this */
$m    = $this->detail['member'];
$u    = $this->detail['user'];
$date = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC5')) : '—';
$st   = static fn (string $prefix, ?string $v): string => JsmHtml::statusBadge((string) $v, Text::_($prefix . strtoupper((string) $v)));
?>
<div class="jsm-member-detail">
    <div class="row">
        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_MEMBER_ACCOUNT'); ?></h2></div>
                <div class="card-body">
                    <?php if ($u) : ?>
                        <p class="h5 mb-1"><?php echo $this->escape($u->name); ?></p>
                        <p class="mb-1"><?php echo $this->escape($u->username); ?> &middot; <?php echo $this->escape($u->email); ?></p>
                        <?php if ((int) $u->block === 1) : ?>
                            <span class="badge bg-danger"><?php echo Text::_('COM_JSM_USER_BLOCKED'); ?></span>
                        <?php endif; ?>
                        <p class="small text-muted mb-0"><?php echo Text::_('COM_JSM_USER_REGISTERED'); ?>: <?php echo $date($u->registerDate); ?></p>
                        <?php if ($this->getCurrentUser()->authorise('core.manage', 'com_users')) : ?>
                            <a class="small" href="<?php echo Route::_('index.php?option=com_users&task=user.edit&id=' . (int) $u->id); ?>"><?php echo Text::_('COM_JSM_EDIT_JOOMLA_USER'); ?></a>
                        <?php endif; ?>
                    <?php else : ?>
                        <p class="text-muted"><?php echo Text::sprintf('COM_JSM_USER_DELETED_NOTE', (int) $m->user_id); ?></p>
                    <?php endif; ?>
                    <hr>
                    <p class="mb-1"><?php echo Text::_('JSTATUS'); ?>: <?php echo $st('COM_JSM_MEMBER_STATUS_', $m->status); ?></p>
                    <?php if ($m->status === 'suspended') : ?>
                        <p class="small mb-0"><?php echo Text::_('COM_JSM_SUSPENDED_AT'); ?>: <?php echo $date($m->suspended_at); ?></p>
                        <p class="small"><?php echo Text::_('COM_JSM_SUSPEND_REASON'); ?>: <?php echo $this->escape((string) $m->suspend_reason); ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($this->canManage && $m->status !== 'user_deleted') : ?>
                <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post" class="card mb-3">
                    <div class="card-body">
                        <?php if ($m->status === 'active') : ?>
                            <label for="suspend_reason" class="form-label"><?php echo Text::_('COM_JSM_SUSPEND_REASON'); ?></label>
                            <textarea name="suspend_reason" id="suspend_reason" class="form-control mb-2" rows="2" maxlength="500" required></textarea>
                            <p class="small text-muted"><?php echo Text::_('COM_JSM_SUSPEND_HELP'); ?></p>
                            <button type="submit" name="task" value="member.suspend" class="btn btn-danger"><?php echo Text::_('COM_JSM_ACTION_SUSPEND'); ?></button>
                        <?php else : ?>
                            <button type="submit" name="task" value="member.reactivate" class="btn btn-success"><?php echo Text::_('COM_JSM_ACTION_REACTIVATE'); ?></button>
                        <?php endif; ?>
                        <input type="hidden" name="id" value="<?php echo (int) $m->id; ?>">
                        <?php echo HTMLHelper::_('form.token'); ?>
                    </div>
                </form>
            <?php endif; ?>

            <?php if ($m->status === 'active' && ($this->getCurrentUser()->authorise('jsm.subscription.manage', 'com_jsm') || $this->getCurrentUser()->authorise('jsm.payment.approve', 'com_jsm'))) : ?>
                <p><a class="btn btn-outline-primary" href="<?php echo Route::_('index.php?option=com_jsm&view=grant&user_id=' . (int) $m->user_id); ?>"><span class="icon-plus" aria-hidden="true"></span> <?php echo Text::_('COM_JSM_TOOLBAR_GRANT'); ?></a></p>
            <?php endif; ?>

            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_FIELDSET_BILLING_PROFILE'); ?></h2></div>
                <dl class="card-body row mb-0">
                    <?php foreach (MemberProfile::FIELDS as $f) : ?>
                        <dt class="col-5"><?php echo Text::_('COM_JSM_FIELD_' . strtoupper($f)); ?></dt>
                        <dd class="col-7"><?php echo nl2br($this->escape((string) ($m->$f ?? '')), false) ?: '—'; ?></dd>
                    <?php endforeach; ?>
                </dl>
            </div>
            <?php if (trim((string) $m->notes) !== '') : ?>
                <div class="card mb-3">
                    <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_FIELD_NOTES'); ?></h2></div>
                    <div class="card-body"><?php echo nl2br($this->escape((string) $m->notes), false); ?></div>
                </div>
            <?php endif; ?>
        </div>

        <div class="col-lg-8">
            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_MEMBER_SUBSCRIPTIONS'); ?></h2></div>
                <?php if ($this->detail['subscriptions'] === []) : ?>
                    <p class="card-body text-muted mb-0"><?php echo Text::_('COM_JSM_NONE_YET'); ?></p>
                <?php else : ?>
                    <table class="table mb-0">
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_PLAN'); ?></th>
                            <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_START'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_END'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($this->detail['subscriptions'] as $s) : ?>
                            <tr>
                                <td><?php echo $this->escape($s->plan_title); ?> <span class="small text-muted">#<?php echo (int) $s->id; ?></span></td>
                                <td><?php echo $st('COM_JSM_SUBSCRIPTION_STATUS_', $s->status); ?></td>
                                <td><?php echo $date($s->start_date); ?></td>
                                <td><?php echo $s->end_date ? $date($s->end_date) : Text::_('COM_JSM_LIFETIME'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_MEMBER_PAYMENTS'); ?></h2></div>
                <?php if ($this->detail['payments'] === []) : ?>
                    <p class="card-body text-muted mb-0"><?php echo Text::_('COM_JSM_NONE_YET'); ?></p>
                <?php else : ?>
                    <table class="table mb-0">
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_PAYMENT'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ORDER'); ?></th>
                            <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_HEADING_AMOUNT'); ?></th>
                            <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($this->detail['payments'] as $p) : ?>
                            <tr>
                                <td><?php echo $this->escape((string) $p->payment_number); ?> <span class="small text-muted"><?php echo $this->escape((string) ($p->method_title ?: $p->provider)); ?></span></td>
                                <td><?php echo $this->escape((string) $p->order_number); ?></td>
                                <td class="text-end"><?php echo JsmHtml::money((string) $p->amount, (string) $p->currency); ?></td>
                                <td><?php echo $st('COM_JSM_PAYMENT_STATUS_', $p->status); ?></td>
                                <td><?php echo $date($p->paid_at ?: $p->created); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <div class="card mb-3">
                <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_MEMBER_HISTORY'); ?></h2></div>
                <?php if ($this->detail['history'] === []) : ?>
                    <p class="card-body text-muted mb-0"><?php echo Text::_('COM_JSM_NONE_YET'); ?></p>
                <?php else : ?>
                    <table class="table table-sm mb-0">
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ACTION'); ?></th>
                            <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_HEADING_REASON'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($this->detail['history'] as $h) : ?>
                            <tr>
                                <td><?php echo $date($h->created); ?></td>
                                <td><?php echo $this->escape((string) $h->action); ?> <span class="small text-muted">#<?php echo (int) $h->subscription_id; ?></span></td>
                                <td><?php echo $this->escape(trim($h->from_status . ' → ' . $h->to_status, ' →')); ?></td>
                                <td><?php echo $this->escape((string) $h->reason); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
