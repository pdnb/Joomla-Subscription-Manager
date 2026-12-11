<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Downloads;

use Jsm\Component\Jsm\Administrator\Access\AccessGate;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Site\View\MemberPage;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Protected Downloads: every published download, with a download button for those the member's plans include. */
class HtmlView extends MemberPage
{
    /** @var list<object> */
    protected array $downloads = [];

    public function display($tpl = null): void
    {
        $this->prepare('downloads', 'COM_JSM_DOWNLOADS');
        $this->downloads = Services::get()->downloads()->listForUser($this->buyer->userId, AccessGate::canBypass($this->app->getIdentity()));

        parent::display($tpl);
    }
}
