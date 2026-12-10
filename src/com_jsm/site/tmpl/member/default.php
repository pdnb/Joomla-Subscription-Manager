<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;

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
                </tr></thead>
                <tbody>
                <?php foreach ($o['subscriptions'] as $s) : ?>
                    <tr>
                        <td><?php echo $esc($s->plan_title); ?></td>
                        <td><?php echo JsmHtml::statusBadge((string) $s->status); ?></td>
                        <td><?php echo $s->start_date ? HTMLHelper::_('date', $s->start_date, Text::_('DATE_FORMAT_LC4')) : '&ndash;'; ?></td>
                        <td><?php echo $s->end_date ? HTMLHelper::_('date', $s->end_date, Text::_('DATE_FORMAT_LC4')) : Text::_('COM_JSM_LIFETIME'); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
