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

/** @var \Jsm\Component\Jsm\Administrator\View\Grant\HtmlView $this */
$date = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC5')) : '—';
$this->getDocument()->getWebAssetManager()->useScript('showon');
?>
<div id="j-main-container" class="j-main-container jsm-grant">
    <p class="text-muted"><?php echo Text::_('COM_JSM_GRANT_INTRO'); ?></p>

    <form action="<?php echo Route::_('index.php?option=com_jsm&task=grant.save'); ?>" method="post" name="adminForm" id="grant-form" class="form-validate">
        <div class="row">
            <div class="col-lg-6">
                <div class="card mb-3">
                    <div class="card-body">
                        <?php echo $this->form->renderFieldset('grant'); ?>
                        <p class="small text-muted mb-0"><?php echo Text::_('COM_JSM_GRANT_HELP'); ?></p>
                    </div>
                </div>
                <input type="hidden" name="task" value="grant.save">
                <?php echo HTMLHelper::_('form.token'); ?>
                <button type="submit" class="btn btn-primary"><span class="icon-check" aria-hidden="true"></span> <?php echo Text::_('COM_JSM_GRANT_SUBMIT'); ?></button>
            </div>

            <?php if ($this->subscriptions !== []) : ?>
                <div class="col-lg-6">
                    <div class="card mb-3">
                        <div class="card-header"><h2 class="h5 mb-0"><?php echo Text::_('COM_JSM_GRANT_CURRENT'); ?></h2></div>
                        <table class="table mb-0">
                            <caption class="visually-hidden"><?php echo Text::_('COM_JSM_GRANT_CURRENT'); ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_PLAN'); ?></th>
                                    <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                                    <th scope="col"><?php echo Text::_('COM_JSM_END_DATE'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($this->subscriptions as $sub) : ?>
                                <tr>
                                    <th scope="row"><a href="<?php echo Route::_('index.php?option=com_jsm&view=subscription&id=' . (int) $sub->id); ?>"><?php echo $this->escape((string) $sub->plan_title); ?></a></th>
                                    <td><?php echo JsmHtml::statusBadge((string) $sub->status, Text::_('COM_JSM_SUBSCRIPTION_STATUS_' . strtoupper((string) $sub->status))); ?></td>
                                    <td><?php echo $date($sub->end_date); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="small text-muted"><?php echo Text::_('COM_JSM_GRANT_RENEWAL_NOTE'); ?></p>
                </div>
            <?php endif; ?>
        </div>
    </form>
</div>
