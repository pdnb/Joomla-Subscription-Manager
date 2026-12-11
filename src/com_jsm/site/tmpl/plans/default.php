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

/** @var \Jsm\Component\Jsm\Site\View\Plans\HtmlView $this */
$heading = (string) ($this->params?->get('page_heading') ?: Text::_('COM_JSM_PLANS_PAGE_TITLE'));
?>
<div class="com-jsm jsm-plans">
    <?php if ($this->params?->get('show_page_heading', 1)) : ?>
        <h1><?php echo $this->escape($heading); ?></h1>
    <?php endif; ?>

    <?php if ($this->plans === []) : ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_NO_PLANS_AVAILABLE'); ?></p>
    <?php else : ?>
        <div class="jsm-plan-grid">
            <?php foreach ($this->plans as $plan) :
                [$termsKey, $termsArgs] = BillingTerms::describe($plan);
                $url = Route::_('index.php?option=com_jsm&view=plan&id=' . (int) $plan->id . ':' . $plan->alias);
                $headingId = 'jsm-plan-' . (int) $plan->id;
                ?>
                <article class="jsm-plan-card card" aria-labelledby="<?php echo $headingId; ?>">
                    <div class="card-body">
                        <h2 class="h4 card-title" id="<?php echo $headingId; ?>"><?php echo $this->escape($plan->title); ?></h2>
                        <p class="jsm-plan-price">
                            <?php if ($plan->plan_type === 'free' || (float) $plan->price === 0.0) : ?>
                                <span class="jsm-price-amount"><?php echo Text::_('COM_JSM_PRICE_FREE'); ?></span>
                            <?php else : ?>
                                <span class="jsm-price-amount"><?php echo JsmHtml::money((string) $plan->price, (string) $plan->currency); ?></span>
                            <?php endif; ?>
                            <span class="jsm-price-terms d-block small text-muted"><?php echo $this->escape(Text::sprintf($termsKey, ...$termsArgs)); ?></span>
                            <?php if (($fe = JsmHtml::fixedEnd($plan)) !== '') : ?><span class="jsm-price-fixed-end d-block small text-muted"><?php echo $fe; ?></span><?php endif; ?>
                        </p>
                        <?php if ((int) $plan->trial_days > 0) : ?>
                            <p class="badge bg-info text-dark"><?php echo Text::plural('COM_JSM_TRIAL_DAYS_N', (int) $plan->trial_days); ?></p>
                        <?php endif; ?>
                        <?php if ($plan->features !== []) : ?>
                            <ul class="jsm-feature-list">
                                <?php foreach ($plan->features as $feature) : ?>
                                    <li><?php echo $this->escape($feature->title); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <div class="card-footer">
                        <a class="btn btn-outline-primary w-100" href="<?php echo $url; ?>" aria-describedby="<?php echo $headingId; ?>">
                            <?php echo Text::_('COM_JSM_VIEW_PLAN_DETAILS'); ?>
                        </a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
