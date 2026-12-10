<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Payments;

use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Site\View\MemberPage;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** The logged-in member's payment history. */
class HtmlView extends MemberPage
{
    /** @var list<object> */
    protected array $payments = [];

    public function display($tpl = null): void
    {
        $this->prepare('payments', 'COM_JSM_MY_PAYMENTS');
        $this->payments = Services::get()->payments()->listForUser($this->buyer->userId);

        parent::display($tpl);
    }
}
