<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Accessrules;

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
        $user = $this->getCurrentUser();

        ToolbarHelper::title(Text::_('COM_JSM_ACCESSRULES_TITLE'), 'lock');

        if ($user->authorise('core.create', 'com_jsm')) {
            $toolbar->addNew('accessrule.add');
        }

        if ($user->authorise('core.edit.state', 'com_jsm')) {
            $toolbar->publish('accessrules.publish')->listCheck(true);
            $toolbar->unpublish('accessrules.unpublish')->listCheck(true);
            $toolbar->archive('accessrules.archive')->listCheck(true);
            $toolbar->trash('accessrules.trash')->listCheck(true);
        }

        if ((string) $this->state?->get('filter.state') === '-2' && $user->authorise('core.delete', 'com_jsm')) {
            $toolbar->delete('accessrules.delete', 'JTOOLBAR_DELETE_FROM_TRASH')->message('JGLOBAL_CONFIRM_DELETE')->listCheck(true);
        }

        $this->addPreferences($toolbar);
    }
}
