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

/** @var \Jsm\Component\Jsm\Site\View\Change\HtmlView $this */
$s = $this->subscription;
$p = $this->preview;
$m = static fn ($money): string => JsmHtml::money($money->toDecimal(), $money->currency);
?>
<div class="com-jsm jsm-change-plan">
    <h1><?php echo $this->escape($this->heading('COM_JSM_CHANGE_PLAN_TITLE')); ?></h1>

    <?php if ($this->error) : ?>
        <div class="alert alert-warning" role="alert"><?php echo $this->escape($this->error); ?></div>
    <?php endif; ?>

    <?php if ($p !== null) : ?>
        <div class="card mb-3">
            <div class="card-body">
                <h2 class="h5"><?php echo Text::sprintf('COM_JSM_CHANGE_FROM_TO', $this->escape((string) $p['current']->title), $this->escape((string) $p['plan']->title)); ?></h2>
                <?php if ($p['direction'] === 'upgrade') : ?>
                    <p><?php echo Text::sprintf('COM_JSM_UPGRADE_EXPLAIN', $m($p['terms']->price), $m($p['credit']), $m($p['total'])); ?></p>
                <?php else : ?>
                    <p><?php echo Text::_('COM_JSM_DOWNGRADE_EXPLAIN'); ?></p>
                <?php endif; ?>
                <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post">
                    <button type="submit" class="btn btn-primary"><?php echo Text::_($p['direction'] === 'upgrade' ? 'COM_JSM_CONFIRM_UPGRADE' : 'COM_JSM_CONFIRM_DOWNGRADE'); ?></button>
                    <input type="hidden" name="task" value="subscription.changePlan">
                    <input type="hidden" name="id" value="<?php echo (int) $s->id; ?>">
                    <input type="hidden" name="plan_id" value="<?php echo (int) $p['plan']->id; ?>">
                    <?php echo HTMLHelper::_('form.token'); ?>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <h2 class="h5"><?php echo Text::_('COM_JSM_CHOOSE_NEW_PLAN'); ?></h2>
    <?php if ($this->plans === []) : ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_NO_OTHER_PLANS'); ?></p>
    <?php else : ?>
        <ul class="list-group mb-3">
            <?php foreach ($this->plans as $plan) : ?>
                <?php [$termsKey, $termsArgs] = BillingTerms::describe($plan); ?>
                <li class="list-group-item d-flex justify-content-between align-items-center">
                    <span><strong><?php echo $this->escape((string) $plan->title); ?></strong>
                        <span class="small text-muted"><?php echo JsmHtml::money((string) $plan->price, (string) $plan->currency); ?> · <?php echo $this->escape(Text::sprintf($termsKey, ...$termsArgs)); ?><?php if (($fe = JsmHtml::fixedEnd($plan)) !== '') : ?> · <?php echo $fe; ?><?php endif; ?></span></span>
                    <a class="btn btn-sm btn-outline-primary" href="<?php echo Route::_('index.php?option=com_jsm&view=change&id=' . (int) $s->id . '&plan_id=' . (int) $plan->id); ?>"><?php echo Text::_('COM_JSM_SEE_PRICE'); ?></a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <a href="<?php echo Route::_('index.php?option=com_jsm&view=member'); ?>">&larr; <?php echo Text::_('COM_JSM_MEMBER_DASHBOARD'); ?></a>
</div>
