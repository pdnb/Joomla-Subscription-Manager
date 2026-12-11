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

    /** @var array<int, object> receipt (id, number) by payment id */
    protected array $receipts = [];

    public function display($tpl = null): void
    {
        $this->prepare('payments', 'COM_JSM_MY_PAYMENTS');
        $services       = Services::get();
        $this->payments = $services->payments()->listForUser($this->buyer->userId);
        $this->receipts = $services->receipts()->byPayments(array_map(static fn (object $p): int => (int) $p->id, $this->payments));

        parent::display($tpl);
    }
}
