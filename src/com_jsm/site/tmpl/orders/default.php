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

/** @var \Jsm\Component\Jsm\Site\View\Orders\HtmlView $this */
?>
<div class="com-jsm jsm-orders">
    <?php if ($this->params?->get('show_page_heading', 1)) : ?>
        <h1><?php echo $this->escape($this->heading('COM_JSM_MY_ORDERS')); ?></h1>
    <?php endif; ?>
    <p><a href="<?php echo Route::_('index.php?option=com_jsm&view=member'); ?>">&larr; <?php echo Text::_('COM_JSM_MEMBER_DASHBOARD'); ?></a></p>

    <?php if ($this->orders === []) : ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_NO_ORDERS'); ?></p>
    <?php else : ?>
        <div class="table-responsive">
            <table class="table">
                <caption class="visually-hidden"><?php echo Text::_('COM_JSM_MY_ORDERS'); ?></caption>
                <thead><tr>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ORDER'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_PLAN'); ?></th>
                    <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_HEADING_TOTAL'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_STATUS'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($this->orders as $o) : ?>
                    <tr>
                        <th scope="row"><a href="<?php echo Route::_('index.php?option=com_jsm&view=order&id=' . (int) $o->id); ?>"><?php echo $this->escape((string) $o->order_number); ?></a></th>
                        <td><?php echo $this->escape((string) $o->plan_title); ?> <span class="small text-muted"><?php echo Text::_('COM_JSM_ORDER_TYPE_' . strtoupper((string) $o->order_type)); ?></span></td>
                        <td class="text-end"><?php echo JsmHtml::money((string) $o->total, (string) $o->currency); ?></td>
                        <td><?php echo JsmHtml::statusBadge((string) $o->status, Text::_('COM_JSM_ORDER_STATUS_' . strtoupper((string) $o->status))); ?></td>
                        <td><?php echo HTMLHelper::_('date', $o->created, Text::_('DATE_FORMAT_LC4')); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
