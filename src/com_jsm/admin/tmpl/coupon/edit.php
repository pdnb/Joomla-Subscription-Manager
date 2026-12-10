<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Coupon\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('keepalive')->useScript('form.validate');
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&layout=edit&id=' . (int) $this->item->id); ?>" method="post" name="adminForm" id="coupon-form" class="form-validate"
      aria-label="<?php echo Text::_((int) $this->item->id === 0 ? 'COM_JSM_COUPON_NEW' : 'COM_JSM_COUPON_EDIT', true); ?>">
    <?php if ((int) ($this->item->usage_count ?? 0) > 0) : ?>
        <div class="alert alert-info">
            <span class="icon-info-circle" aria-hidden="true"></span>
            <?php echo Text::sprintf('COM_JSM_COUPON_IN_USE_NOTICE', (int) $this->item->usage_count); ?>
        </div>
    <?php endif; ?>
    <div class="main-card p-3">
        <div class="row">
            <div class="col-lg-6">
                <fieldset class="options-form">
                    <legend><?php echo Text::_('COM_JSM_FIELDSET_DETAILS'); ?></legend>
                    <?php echo $this->form->renderFieldset('details'); ?>
                </fieldset>
            </div>
            <div class="col-lg-6">
                <fieldset class="options-form">
                    <legend><?php echo Text::_('COM_JSM_FIELDSET_COUPON_LIMITS'); ?></legend>
                    <?php echo $this->form->renderFieldset('limits'); ?>
                </fieldset>
                <?php echo $this->form->renderFieldset('publishing'); ?>
            </div>
        </div>
    </div>
    <?php echo $this->form->renderControlFields(); ?>
</form>
