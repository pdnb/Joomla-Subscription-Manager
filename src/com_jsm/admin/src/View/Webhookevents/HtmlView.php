<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Webhookevents;

use Jsm\Component\Jsm\Administrator\View\ListView;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class HtmlView extends ListView
{
    protected function addToolbar(Toolbar $toolbar): void
    {
        ToolbarHelper::title(Text::_('COM_JSM_WEBHOOKS_TITLE'), 'bell');
        $this->addPreferences($toolbar);
    }
}
