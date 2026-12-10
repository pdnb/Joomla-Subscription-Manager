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

/** @var \Jsm\Component\Jsm\Site\View\Payments\HtmlView $this */
?>
<div class="com-jsm jsm-payments">
    <?php if ($this->params?->get('show_page_heading', 1)) : ?>
        <h1><?php echo $this->escape($this->heading('COM_JSM_MY_PAYMENTS')); ?></h1>
    <?php endif; ?>
    <p><a href="<?php echo Route::_('index.php?option=com_jsm&view=member'); ?>">&larr; <?php echo Text::_('COM_JSM_MEMBER_DASHBOARD'); ?></a></p>

    <?php if ($this->payments === []) : ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_NO_PAYMENTS'); ?></p>
    <?php else : ?>
        <div class="table-responsive">
            <table class="table">
                <caption class="visually-hidden"><?php echo Text::_('COM_JSM_MY_PAYMENTS'); ?></caption>
                <thead><tr>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_PAYMENT'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_ORDER'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_METHOD'); ?></th>
                    <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_HEADING_AMOUNT'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_STATUS'); ?></th>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($this->payments as $p) : ?>
                    <tr>
                        <th scope="row"><a href="<?php echo Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $p->id); ?>"><?php echo $this->escape((string) $p->payment_number); ?></a></th>
                        <td><a href="<?php echo Route::_('index.php?option=com_jsm&view=order&id=' . (int) $p->order_id); ?>"><?php echo $this->escape((string) $p->order_number); ?></a></td>
                        <td><?php echo $this->escape((string) $p->method_title); ?></td>
                        <td class="text-end">
                            <?php echo JsmHtml::money((string) $p->amount, (string) $p->currency); ?>
                            <?php if ((float) $p->refunded_amount > 0) : ?><div class="small text-muted"><?php echo Text::_('COM_JSM_REFUNDED'); ?> <?php echo JsmHtml::money((string) $p->refunded_amount, (string) $p->currency); ?></div><?php endif; ?>
                        </td>
                        <td><?php echo JsmHtml::statusBadge((string) $p->status, Text::_('COM_JSM_PAYMENT_STATUS_' . strtoupper((string) $p->status))); ?></td>
                        <td><?php echo HTMLHelper::_('date', $p->paid_at ?: $p->created, Text::_('DATE_FORMAT_LC4')); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
