<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/** @var \Jsm\Component\Jsm\Site\View\Downloads\HtmlView $this */
$token = Session::getFormToken();
?>
<div class="com-jsm jsm-downloads">
    <?php if ($this->params?->get('show_page_heading', 1)) : ?>
        <h1><?php echo $this->escape($this->heading('COM_JSM_DOWNLOADS')); ?></h1>
    <?php endif; ?>
    <p><a href="<?php echo Route::_('index.php?option=com_jsm&view=member'); ?>">&larr; <?php echo Text::_('COM_JSM_MEMBER_DASHBOARD'); ?></a></p>

    <?php if ($this->downloads === []) : ?>
        <p class="text-muted"><?php echo Text::_('COM_JSM_NO_DOWNLOADS'); ?></p>
    <?php else : ?>
        <ul class="list-unstyled">
        <?php foreach ($this->downloads as $d) : ?>
            <li class="card mb-3">
                <div class="card-body">
                    <h2 class="h5 card-title"><?php echo $this->escape((string) $d->title); ?></h2>
                    <?php if (trim((string) $d->description) !== '') : ?>
                        <div class="card-text"><?php echo HTMLHelper::_('content.prepare', (string) $d->description, '', 'com_jsm.download'); ?></div>
                    <?php endif; ?>
                    <p class="small text-muted mb-2">
                        <?php echo $this->escape((string) $d->original_name); ?> · <?php echo HTMLHelper::_('number.bytes', (int) $d->file_size); ?>
                        <?php if ($d->download_limit !== null) : ?>
                            · <?php echo Text::sprintf('COM_JSM_DOWNLOADS_REMAINING', (int) $d->remaining, (int) $d->download_limit); ?>
                        <?php endif; ?>
                    </p>
                    <?php if ($d->accessible && !$d->limitReached) : ?>
                        <a class="btn btn-primary" rel="nofollow" href="<?php echo Route::_('index.php?option=com_jsm&task=download.file&token=' . rawurlencode((string) $d->file_token) . '&' . $token . '=1'); ?>">
                            <span class="icon-download" aria-hidden="true"></span> <?php echo Text::_('COM_JSM_DOWNLOAD'); ?>
                        </a>
                    <?php elseif ($d->accessible) : ?>
                        <p class="mb-0 text-warning"><?php echo Text::_('COM_JSM_ERROR_DOWNLOAD_LIMIT_REACHED'); ?></p>
                    <?php else : ?>
                        <p class="mb-0">
                            <?php echo $d->plans !== [] ? Text::sprintf('COM_JSM_DOWNLOADS_REQUIRES', $this->escape(implode(', ', $d->plans))) : Text::_('COM_JSM_DOWNLOADS_UNAVAILABLE'); ?>
                            <a href="<?php echo Route::_('index.php?option=com_jsm&view=plans'); ?>"><?php echo Text::_('COM_JSM_ACCESS_VIEW_PLANS'); ?></a>
                        </p>
                    <?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
