<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Accessrule\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('keepalive')->useScript('form.validate');
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&layout=edit&id=' . (int) $this->item->id); ?>" method="post" name="adminForm" id="accessrule-form" class="form-validate"
      aria-label="<?php echo Text::_((int) $this->item->id === 0 ? 'COM_JSM_ACCESSRULE_NEW' : 'COM_JSM_ACCESSRULE_EDIT', true); ?>">
    <div class="main-card p-3">
        <div class="row">
            <div class="col-lg-6">
                <fieldset class="options-form">
                    <legend><?php echo Text::_('COM_JSM_FIELDSET_PROTECTED_RESOURCE'); ?></legend>
                    <?php echo $this->form->renderFieldset('details'); ?>
                </fieldset>
            </div>
            <div class="col-lg-6">
                <fieldset class="options-form">
                    <legend><?php echo Text::_('COM_JSM_FIELDSET_RESTRICTION'); ?></legend>
                    <?php echo $this->form->renderFieldset('restriction'); ?>
                </fieldset>
                <div class="alert alert-info small"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('COM_JSM_ACCESSRULE_HELP'); ?></div>
            </div>
        </div>
    </div>
    <?php echo $this->form->renderControlFields(); ?>
</form>
