<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Site\View\Paymentresult\HtmlView $this */
$p = $this->payment;

[$class, $key] = match (true) {
    $this->cancelledByPayer                                         => ['alert-secondary', 'COM_JSM_PAYMENT_RESULT_CANCELLED'],
    in_array($p->status, ['succeeded', 'partially_refunded'], true) => ['alert-success', 'COM_JSM_PAYMENT_RESULT_SUCCEEDED'],
    $p->status === 'pending_verification'                           => ['alert-info', $this->donation ? 'COM_JSM_DONATION_UNDER_REVIEW' : 'COM_JSM_PAYMENT_UNDER_REVIEW'],
    $p->status === 'pending'                                        => ['alert-info', 'COM_JSM_PAYMENT_RESULT_PROCESSING'],
    default                                                         => ['alert-danger', 'COM_JSM_PAYMENT_RESULT_FAILED'],
};
?>
<div class="com-jsm jsm-payment-result">
    <h1><?php echo Text::_('COM_JSM_PAYMENT_RESULT_TITLE'); ?></h1>
    <div class="alert <?php echo $class; ?>" role="status"><?php echo Text::_($key); ?></div>
    <p>
        <?php echo $this->escape((string) $p->payment_number); ?> ·
        <?php echo JsmHtml::money((string) $p->amount, (string) $p->currency); ?> ·
        <?php echo JsmHtml::statusBadge((string) $p->status, Text::_('COM_JSM_PAYMENT_STATUS_' . strtoupper((string) $p->status))); ?>
    </p>
    <a class="btn btn-primary" href="<?php echo Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $p->id); ?>"><?php echo Text::_('COM_JSM_PAYMENT_VIEW'); ?></a>
    <a class="btn btn-link" href="<?php echo Route::_('index.php?option=com_jsm&view=order&id=' . (int) $p->order_id); ?>"><?php echo Text::_('COM_JSM_VIEW_ORDER'); ?></a>
    <a class="btn btn-link" href="<?php echo Route::_('index.php?option=com_jsm&view=member'); ?>"><?php echo Text::_('COM_JSM_MEMBER_DASHBOARD'); ?></a>
</div>
