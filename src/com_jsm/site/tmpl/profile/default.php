<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Site\View\Profile\HtmlView $this */
$heading = (string) ($this->params?->get('page_heading') ?: Text::_('COM_JSM_PROFILE_TITLE'));
?>
<div class="com-jsm jsm-profile">
    <?php if ($this->params?->get('show_page_heading', 1)) : ?>
        <h1><?php echo $this->escape($heading); ?></h1>
    <?php endif; ?>

    <p class="text-muted">
        <?php echo Text::_('COM_JSM_PROFILE_ACCOUNT_NOTE'); ?>
        <a href="<?php echo Route::_('index.php?option=com_users&view=profile'); ?>"><?php echo Text::_('COM_JSM_PROFILE_ACCOUNT_LINK'); ?></a>
    </p>

    <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post" class="form-validate" id="jsm-profile-form">
        <fieldset>
            <legend class="visually-hidden"><?php echo Text::_('COM_JSM_FIELDSET_BILLING_PROFILE'); ?></legend>
            <?php echo $this->form->renderFieldset('profile'); ?>
        </fieldset>
        <button type="submit" class="btn btn-primary validate"><?php echo Text::_('JSAVE'); ?></button>
        <a class="btn btn-link" href="<?php echo Route::_('index.php?option=com_jsm&view=member'); ?>"><?php echo Text::_('JCANCEL'); ?></a>
        <input type="hidden" name="task" value="profile.save">
        <?php echo HTMLHelper::_('form.token'); ?>
    </form>
</div>
