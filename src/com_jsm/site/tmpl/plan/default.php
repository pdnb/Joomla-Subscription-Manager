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

/** @var \Jsm\Component\Jsm\Site\View\Plan\HtmlView $this */
$plan = $this->plan;
[$termsKey, $termsArgs] = BillingTerms::describe($plan);
?>
<div class="com-jsm jsm-plan">
    <h1><?php echo $this->escape($plan->title); ?></h1>

    <p class="jsm-plan-price lead">
        <?php if ($plan->plan_type === 'free' || (float) $plan->price === 0.0) : ?>
            <strong><?php echo Text::_('COM_JSM_PRICE_FREE'); ?></strong>
        <?php else : ?>
            <strong><?php echo JsmHtml::money((string) $plan->price, (string) $plan->currency); ?></strong>
        <?php endif; ?>
        <span class="text-muted"><?php echo $this->escape(Text::sprintf($termsKey, ...$termsArgs)); ?></span>
        <?php if (($fe = JsmHtml::fixedEnd($plan)) !== '') : ?><span class="d-block small text-muted"><?php echo $fe; ?></span><?php endif; ?>
    </p>

    <ul class="list-inline">
        <?php if ((int) $plan->trial_days > 0) : ?>
            <li class="list-inline-item badge bg-info text-dark"><?php echo Text::plural('COM_JSM_TRIAL_DAYS_N', (int) $plan->trial_days); ?></li>
        <?php endif; ?>
        <?php if ((int) $plan->allow_auto_renew === 1) : ?>
            <li class="list-inline-item badge bg-secondary"><?php echo Text::_('COM_JSM_AUTO_RENEW_AVAILABLE'); ?></li>
        <?php endif; ?>
    </ul>

    <?php if (trim((string) $plan->description) !== '') : ?>
        <div class="jsm-plan-description"><?php echo HTMLHelper::_('content.prepare', (string) $plan->description, '', 'com_jsm.plan'); ?></div>
    <?php endif; ?>

    <?php if ($plan->features !== []) : ?>
        <h2 class="h4"><?php echo Text::_('COM_JSM_PLAN_INCLUDES'); ?></h2>
        <ul class="jsm-feature-list">
            <?php foreach ($plan->features as $feature) : ?>
                <li>
                    <strong><?php echo $this->escape($feature->title); ?></strong>
                    <?php if ((string) $feature->description !== '') : ?>
                        <span class="d-block small text-muted"><?php echo $this->escape($feature->description); ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <p class="jsm-plan-cta">
        <a class="btn btn-primary btn-lg" href="<?php echo Route::_('index.php?option=com_jsm&view=checkout&plan_id=' . (int) $plan->id); ?>">
            <?php echo Text::_((int) $plan->trial_days > 0 ? 'COM_JSM_START_TRIAL' : 'COM_JSM_SUBSCRIBE'); ?>
        </a>
        <?php if ($this->canRegister) : ?>
            <a class="btn btn-outline-primary btn-lg jsm-register-to-subscribe" href="<?php echo Route::_('index.php?option=com_users&view=registration&plan_id=' . (int) $plan->id); ?>">
                <?php echo Text::_('COM_JSM_REGISTER_TO_SUBSCRIBE'); ?>
            </a>
        <?php endif; ?>
    </p>

    <p><a href="<?php echo Route::_('index.php?option=com_jsm&view=plans'); ?>">&larr; <?php echo Text::_('COM_JSM_BACK_TO_PLANS'); ?></a></p>
</div>
