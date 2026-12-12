<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Order;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Site\View\MemberPage;
use Joomla\CMS\Language\Text;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** One of the member's own orders. Another member's order id is a 404, never a 403 (no existence oracle). */
class HtmlView extends MemberPage
{
    protected object $order;

    /** The plan line; null for a donation. */
    protected ?object $item = null;

    protected bool $canCancel = false;

    /** @var list<object> payment methods the member may choose (pending order with an amount due) */
    protected array $methods = [];

    /** @var list<object> */
    protected array $payments = [];

    /** @var array<int, object> receipt (id, number) by payment id */
    protected array $receipts = [];

    /** An open payment (awaiting payer action or verification) the member should continue with. */
    protected ?object $openPayment = null;

    public function display($tpl = null): void
    {
        $this->prepare('order', 'COM_JSM_ORDER_TITLE');
        $orders = Services::get()->orders();
        $id     = $this->app->getInput()->getInt('id');

        try {
            $this->order = $orders->getForUser($id, $this->buyer->userId);
            $this->item  = $this->order->order_type === OrderType::Donation->value ? null : $orders->item($id);
        } catch (NotFoundException) {
            throw new \RuntimeException(Text::_('COM_JSM_ERROR_ORDER_NOT_FOUND'), 404);
        }

        $this->canCancel = $this->order->status === 'pending' && !$orders->hasPaymentInFlight($id);
        $this->payments  = $orders->payments($id);
        $this->receipts  = Services::get()->receipts()->byPayments(array_map(static fn (object $p): int => (int) $p->id, $this->payments));

        foreach ($this->payments as $payment) {
            if (\in_array($payment->status, PaymentStatus::awaitingValues(), true)) {
                $this->openPayment = $payment;
            }
        }

        if ($this->order->status === 'pending' && !Money::of((string) $this->order->total, (string) $this->order->currency)->isZero()
            && ($this->openPayment === null || $this->openPayment->status === PaymentStatus::Pending->value)) {
            $this->methods = Services::get()->payments()->availableMethods($this->order);
        }

        parent::display($tpl);
    }
}
