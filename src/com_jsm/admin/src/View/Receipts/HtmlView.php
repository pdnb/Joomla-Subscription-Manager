<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Receipts;

use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\View\ListView;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Issued receipts; each can be downloaded and e-mailed to the member again. */
class HtmlView extends ListView
{
    protected bool $canResend = false;

    protected function addToolbar(Toolbar $toolbar): void
    {
        $this->canResend = $this->getCurrentUser()->authorise((string) Acl::actionFor('receipt.resend'), 'com_jsm');

        ToolbarHelper::title(Text::_('COM_JSM_RECEIPTS_TITLE'), 'file-alt');
        $this->addPreferences($toolbar);
    }
}
