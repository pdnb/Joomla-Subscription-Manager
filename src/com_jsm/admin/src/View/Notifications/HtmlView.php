<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Notifications;

use Jsm\Component\Jsm\Administrator\View\ListView;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Notification queue and history; failed, abandoned or skipped e-mails can be queued again. */
class HtmlView extends ListView
{
    protected bool $canManage = false;

    protected function addToolbar(Toolbar $toolbar): void
    {
        $this->canManage = $this->getCurrentUser()->authorise('jsm.subscription.manage', 'com_jsm');

        ToolbarHelper::title(Text::_('COM_JSM_NOTIFICATIONS_TITLE'), 'envelope');

        if ($this->getCurrentUser()->authorise('core.manage', 'com_mails')) {
            $toolbar->linkButton('mail-templates', 'COM_JSM_TOOLBAR_MAIL_TEMPLATES')
                ->url('index.php?option=com_mails&view=templates&filter[extension]=com_jsm')->icon('icon-envelope');
        }

        $this->addPreferences($toolbar);
    }
}
