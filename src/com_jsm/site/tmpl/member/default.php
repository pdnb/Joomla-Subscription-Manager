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

/** @var \Jsm\Component\Jsm\Site\View\Member\HtmlView $this */
$o   = $this->overview;
$esc = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$showHeading = (bool) $this->params?->get('show_page_heading', 1);
$heading     = (string) ($this->params?->get('page_heading') ?: Text::_('COM_JSM_MEMBER_DASHBOARD'));
?>
<div class="com-jsm jsm-member">
    <?php if ($showHeading) : ?>
        <h1><?php echo $esc($heading); ?></h1>
    <?php endif; ?>

    <div class="alert <?php echo $o['entitled'] ? 'alert-success' : 'alert-secondary'; ?>" role="status">
        <?php echo Text::_($o['entitled'] ? 'COM_JSM_MEMBERSHIP_ACTIVE' : 'COM_JSM_MEMBERSHIP_NONE'); ?>
        <?php if ($o['member'] !== null && $o['member']->status === 'suspended') : ?>
            <br><?php echo Text::_('COM_JSM_MEMBERSHIP_SUSPENDED'); ?>
        <?php endif; ?>
    </div>

    <nav class="jsm-member-nav mb-3" aria-label="<?php echo Text::_('COM_JSM_MEMBER_NAV', true); ?>">
        <a class="btn btn-outline-secondary btn-sm" href="<?php echo Route::_('index.php?option=com_jsm&view=profile'); ?>"><?php echo Text::_('COM_JSM_PROFILE_TITLE'); ?></a>
        <a class="btn btn-outline-secondary btn-sm" href="<?php echo Route::_('index.php?option=com_jsm&view=orders'); ?>"><?php echo Text::_('COM_JSM_MY_ORDERS'); ?></a>
        <a class="btn btn-outline-secondary btn-sm" href="<?php echo Route::_('index.php?option=com_jsm&view=downloads'); ?>"><?php echo Text::_('COM_JSM_DOWNLOADS'); ?></a>
        <a class="btn btn-outline-secondary btn-sm" href="<?php echo Route::_('index.php?option=com_jsm&view=plans'); ?>"><?php echo Text::_('COM_JSM_PLANS_PAGE_TITLE'); ?></a>
    </nav>

    <h2 class="h4"><?php echo Text::_('COM_JSM_MY_SUBSCRIPTIONS'); ?></h2>
    <?php if ($o['subscriptions'] === []) : ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_NO_SUBSCRIPTIONS'); ?></p>
    <?php else : ?>
        <div class="table-responsive">
            <table class="table">
                <caption class="visually-hidden"><?php echo Text::_('COM_JSM_MY_SUBSCRIPTIONS'); ?></caption>
                <thead><tr>
                    <th scope="col"><?php echo Text::_('COM_JSM_PLAN'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_STATUS'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_START_DATE'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_END_DATE'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_ACTIONS'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($o['subscriptions'] as $s) : ?>
                    <tr>
                        <td><?php echo $esc($s->plan_title); ?></td>
                        <td><?php echo JsmHtml::statusBadge((string) $s->status, Text::_('COM_JSM_SUBSCRIPTION_STATUS_' . strtoupper((string) $s->status))); ?></td>
                        <td><?php echo $s->start_date ? HTMLHelper::_('date', $s->start_date, Text::_('DATE_FORMAT_LC4')) : '&ndash;'; ?></td>
                        <td>
                            <?php echo $s->end_date ? HTMLHelper::_('date', $s->end_date, Text::_('DATE_FORMAT_LC4')) : ($s->start_date ? Text::_('COM_JSM_LIFETIME') : '&ndash;'); ?>
                            <?php if ($s->status === 'grace' && $s->grace_end) : ?><div class="small text-warning"><?php echo Text::sprintf('COM_JSM_GRACE_UNTIL', HTMLHelper::_('date', $s->grace_end, Text::_('DATE_FORMAT_LC4'))); ?></div><?php endif; ?>
                            <?php if ((int) $s->cancel_at_period_end === 1) : ?><div class="small text-muted"><?php echo Text::_('COM_JSM_CANCELS_AT_PERIOD_END'); ?></div><?php endif; ?>
                            <?php if ($s->pending_plan_title) : ?><div class="small text-info"><?php echo Text::sprintf('COM_JSM_CHANGES_TO_AT_RENEWAL', $esc($s->pending_plan_title)); ?></div><?php endif; ?>
                            <?php if ($s->auto_renew_status === 'active' && $s->next_billing_at) : ?><div class="small text-muted"><?php echo Text::sprintf('COM_JSM_RENEWS_ON', HTMLHelper::_('date', $s->next_billing_at, Text::_('DATE_FORMAT_LC4'))); ?></div><?php endif; ?>
                        </td>
                        <td><?php $this->row = $s; echo $this->loadTemplate('actions'); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
