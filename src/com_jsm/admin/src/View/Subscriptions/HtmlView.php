<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Subscriptions;

use Jsm\Component\Jsm\Administrator\View\ListView;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class HtmlView extends ListView
{
    protected function addToolbar(Toolbar $toolbar): void
    {
        ToolbarHelper::title(Text::_('COM_JSM_SUBSCRIPTIONS_TITLE'), 'refresh');

        if ($this->getCurrentUser()->authorise('jsm.subscription.manage', 'com_jsm')) {
            $toolbar->standardButton('refresh', 'COM_JSM_TOOLBAR_RUN_MAINTENANCE', 'subscriptions.maintenance')->icon('icon-refresh')->listCheck(false);
        }

        $user = $this->getCurrentUser();

        if ($user->authorise('jsm.subscription.manage', 'com_jsm') || $user->authorise('jsm.payment.approve', 'com_jsm')) {
            $toolbar->linkButton('grant', 'COM_JSM_TOOLBAR_GRANT')->url(Route::_('index.php?option=com_jsm&view=grant'))->icon('icon-plus');
        }

        $this->addPreferences($toolbar);
    }
}
