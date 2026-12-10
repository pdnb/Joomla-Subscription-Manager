<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Paymentmethods\HtmlView $this */
$form = Route::_('index.php?option=com_jsm');
?>
<div class="jsm-payment-methods">
    <p class="text-muted"><?php echo Text::_('COM_JSM_PAYMENT_METHODS_INTRO'); ?></p>
    <?php foreach ($this->methods as $method) : ?>
        <?php $pluginId = $this->pluginIds[(string) $method->plugin] ?? 0; ?>
        <div class="card mb-3">
            <div class="card-header d-flex flex-wrap align-items-center gap-2">
                <h2 class="h5 mb-0 me-auto"><?php echo $this->escape((string) $method->title); ?> <span class="small text-muted">(<?php echo $this->escape((string) $method->plugin); ?>)</span></h2>
                <?php if ((int) $method->state === 1) : ?>
                    <span class="badge bg-success"><?php echo Text::_('JPUBLISHED'); ?></span>
                <?php else : ?>
                    <span class="badge bg-secondary"><?php echo Text::_('JUNPUBLISHED'); ?></span>
                <?php endif; ?>
                <span class="badge bg-light text-dark"><?php echo Text::_($method->manual ? 'COM_JSM_PAYMENT_MANUAL' : 'COM_JSM_PAYMENT_AUTOMATIC'); ?></span>
            </div>
            <div class="card-body">
                <?php if ($method->configuration_errors !== []) : ?>
                    <div class="alert alert-warning small mb-3">
                        <?php foreach ($method->configuration_errors as $error) : ?><div><?php echo Text::_($error); ?></div><?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if (!$method->manual) : ?>
                    <p class="small mb-3">
                        <?php echo Text::_('COM_JSM_WEBHOOK_URL'); ?>:
                        <code class="user-select-all"><?php echo $this->escape($this->webhookBase . $method->plugin); ?></code>
                    </p>
                <?php endif; ?>

                <?php if ($this->canEdit) : ?>
                    <form action="<?php echo $form; ?>" method="post" class="row g-2 mb-2">
                        <div class="col-md-4">
                            <label class="form-label" for="title-<?php echo (int) $method->id; ?>"><?php echo Text::_('JGLOBAL_TITLE'); ?></label>
                            <input type="text" class="form-control" name="title" id="title-<?php echo (int) $method->id; ?>" value="<?php echo $this->escape((string) $method->title); ?>" required maxlength="255">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="desc-<?php echo (int) $method->id; ?>"><?php echo Text::_('JGLOBAL_DESCRIPTION'); ?></label>
                            <input type="text" class="form-control" name="description" id="desc-<?php echo (int) $method->id; ?>" value="<?php echo $this->escape((string) $method->description); ?>" maxlength="1000">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label" for="ord-<?php echo (int) $method->id; ?>"><?php echo Text::_('JFIELD_ORDERING_LABEL'); ?></label>
                            <input type="number" class="form-control" name="ordering" id="ord-<?php echo (int) $method->id; ?>" value="<?php echo (int) $method->ordering; ?>">
                        </div>
                        <div class="col-12">
                            <button type="submit" name="task" value="paymentmethod.save" class="btn btn-primary btn-sm"><?php echo Text::_('JSAVE'); ?></button>
                        </div>
                        <input type="hidden" name="id" value="<?php echo (int) $method->id; ?>">
                        <?php echo HTMLHelper::_('form.token'); ?>
                    </form>
                <?php endif; ?>

                <div class="d-flex gap-2">
                    <?php if ($this->canEditState) : ?>
                        <form action="<?php echo $form; ?>" method="post">
                            <?php if ((int) $method->state === 1) : ?>
                                <button type="submit" name="task" value="paymentmethod.unpublish" class="btn btn-outline-secondary btn-sm"><?php echo Text::_('JTOOLBAR_UNPUBLISH'); ?></button>
                            <?php else : ?>
                                <button type="submit" name="task" value="paymentmethod.publish" class="btn btn-outline-success btn-sm"><?php echo Text::_('JTOOLBAR_PUBLISH'); ?></button>
                            <?php endif; ?>
                            <input type="hidden" name="id" value="<?php echo (int) $method->id; ?>">
                            <?php echo HTMLHelper::_('form.token'); ?>
                        </form>
                    <?php endif; ?>
                    <?php if ($this->canConfigure && $pluginId > 0) : ?>
                        <a class="btn btn-outline-primary btn-sm" href="<?php echo Route::_('index.php?option=com_plugins&task=plugin.edit&extension_id=' . $pluginId); ?>"><?php echo Text::_('COM_JSM_PAYMENT_METHOD_CONFIGURE'); ?></a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
