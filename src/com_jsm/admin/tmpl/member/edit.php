<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Member\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('keepalive')->useScript('form.validate');
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&layout=edit&id=' . (int) $this->item->id); ?>" method="post" name="adminForm" id="member-form" class="form-validate"
      aria-label="<?php echo Text::_((int) $this->item->id === 0 ? 'COM_JSM_MEMBER_NEW' : 'COM_JSM_MEMBER_EDIT', true); ?>">
    <div class="main-card p-3">
        <div class="row">
            <div class="col-lg-6">
                <?php echo $this->form->renderFieldset('account'); ?>
                <fieldset class="options-form">
                    <legend><?php echo Text::_('COM_JSM_FIELDSET_BILLING_PROFILE'); ?></legend>
                    <?php echo $this->form->renderFieldset('profile'); ?>
                </fieldset>
            </div>
            <div class="col-lg-6">
                <fieldset class="options-form">
                    <legend><?php echo Text::_('COM_JSM_FIELDSET_ADMIN_NOTES'); ?></legend>
                    <?php echo $this->form->renderFieldset('admin'); ?>
                </fieldset>
                <p class="text-muted small"><?php echo Text::_('COM_JSM_MEMBER_EDIT_HELP'); ?></p>
            </div>
        </div>
    </div>
    <?php echo $this->form->renderControlFields(); ?>
</form>
