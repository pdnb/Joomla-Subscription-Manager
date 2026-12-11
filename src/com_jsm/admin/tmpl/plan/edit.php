<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Plan\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('keepalive')->useScript('form.validate')->useStyle('com_jsm.admin');

$usage = $this->item->usage ?? ['order_items' => 0, 'subscriptions' => 0];
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&layout=edit&id=' . (int) $this->item->id); ?>" method="post" name="adminForm" id="plan-form" class="form-validate"
      aria-label="<?php echo Text::_((int) $this->item->id === 0 ? 'COM_JSM_PLAN_NEW' : 'COM_JSM_PLAN_EDIT', true); ?>">
    <?php echo LayoutHelper::render('joomla.edit.title_alias', $this); ?>

    <?php if ($usage['order_items'] > 0 || $usage['subscriptions'] > 0) : ?>
        <div class="alert alert-info">
            <span class="icon-info-circle" aria-hidden="true"></span>
            <?php echo Text::sprintf('COM_JSM_PLAN_IN_USE_NOTICE', (int) $usage['order_items'], (int) $usage['subscriptions']); ?>
        </div>
    <?php endif; ?>

    <div class="main-card">
        <?php echo HTMLHelper::_('uitab.startTabSet', 'planTab', ['active' => 'details', 'recall' => true, 'breakpoint' => 768]); ?>

        <?php echo HTMLHelper::_('uitab.addTab', 'planTab', 'details', Text::_('COM_JSM_FIELDSET_DETAILS')); ?>
        <div class="row">
            <div class="col-lg-9">
                <fieldset class="options-form">
                    <legend><?php echo Text::_('COM_JSM_FIELDSET_BILLING'); ?></legend>
                    <?php echo $this->form->renderFieldset('billing'); ?>
                </fieldset>
                <?php echo $this->form->renderField('description'); ?>
            </div>
            <div class="col-lg-3">
                <?php echo $this->form->renderFieldset('global'); ?>
            </div>
        </div>
        <?php echo HTMLHelper::_('uitab.endTab'); ?>

        <?php echo HTMLHelper::_('uitab.addTab', 'planTab', 'features', Text::_('COM_JSM_FIELDSET_FEATURES')); ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_FIELD_FEATURES_DESC'); ?></p>
        <?php echo $this->form->renderField('features'); ?>
        <?php echo HTMLHelper::_('uitab.endTab'); ?>

        <?php echo HTMLHelper::_('uitab.addTab', 'planTab', 'usergroups', Text::_('COM_JSM_FIELDSET_USERGROUPS')); ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_FIELD_PLAN_USERGROUPS_DESC'); ?></p>
        <?php echo $this->form->renderField('usergroups'); ?>
        <?php echo HTMLHelper::_('uitab.endTab'); ?>

        <?php echo HTMLHelper::_('uitab.endTabSet'); ?>
    </div>
    <?php echo $this->form->renderControlFields(); ?>
</form>
