<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Download\HtmlView $this */
$this->getDocument()->getWebAssetManager()->useScript('keepalive')->useScript('form.validate');
$item = $this->item;
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&layout=edit&id=' . (int) $item->id); ?>" method="post" name="adminForm" id="download-form" class="form-validate" enctype="multipart/form-data"
      aria-label="<?php echo Text::_((int) $item->id === 0 ? 'COM_JSM_DOWNLOAD_NEW' : 'COM_JSM_DOWNLOAD_EDIT', true); ?>">
    <div class="main-card p-3">
        <div class="row">
            <div class="col-lg-7">
                <fieldset class="options-form">
                    <legend><?php echo Text::_('COM_JSM_FIELDSET_DETAILS'); ?></legend>
                    <?php if ((int) $item->id > 0) : ?>
                        <p class="mb-3">
                            <strong><?php echo Text::_('COM_JSM_DOWNLOAD_CURRENT_FILE'); ?>:</strong>
                            <?php echo $this->escape((string) $item->original_name); ?> (<?php echo HTMLHelper::_('number.bytes', (int) $item->file_size); ?>, <?php echo $this->escape((string) $item->mime_type); ?>)
                            <br><span class="small text-muted">SHA-256 <code><?php echo $this->escape((string) $item->sha256); ?></code></span>
                        </p>
                    <?php endif; ?>
                    <?php echo $this->form->renderFieldset('details'); ?>
                </fieldset>
            </div>
            <div class="col-lg-5">
                <fieldset class="options-form">
                    <legend><?php echo Text::_('COM_JSM_FIELDSET_DOWNLOAD_ACCESS'); ?></legend>
                    <?php echo $this->form->renderFieldset('access'); ?>
                </fieldset>
                <div class="alert alert-info small"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('COM_JSM_DOWNLOAD_HELP'); ?></div>
            </div>
        </div>
        <?php if ($this->logs !== []) : ?>
            <h2 class="h4 mt-3"><?php echo Text::_('COM_JSM_DOWNLOAD_LOG'); ?></h2>
            <div class="table-responsive">
                <table class="table table-sm">
                    <caption class="visually-hidden"><?php echo Text::_('COM_JSM_DOWNLOAD_LOG'); ?></caption>
                    <thead><tr>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_DATE'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_MEMBER'); ?></th>
                        <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_IP'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($this->logs as $log) : ?>
                        <tr>
                            <td><?php echo HTMLHelper::_('date', $log->created, Text::_('DATE_FORMAT_LC5')); ?></td>
                            <td><?php echo $this->escape((string) ($log->name ?? '')); ?> <span class="small text-muted">#<?php echo (int) $log->user_id; ?></span></td>
                            <td><?php echo Text::_('COM_JSM_DOWNLOAD_LOG_' . strtoupper((string) $log->status)); ?><?php echo $log->reason ? ' <span class="small text-muted">(' . $this->escape((string) $log->reason) . ')</span>' : ''; ?></td>
                            <td><?php echo $this->escape((string) $log->ip_address); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php echo $this->form->renderControlFields(); ?>
</form>
