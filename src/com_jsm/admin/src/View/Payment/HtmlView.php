<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Payment;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Jsm\Component\Jsm\Administrator\Service\PaymentService;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Payment detail: amounts, provider references, slip, verification, transactions, notifications and audit trail. */
class HtmlView extends BaseHtmlView
{
    protected object $payment;

    protected object $order;

    protected ?object $customer = null;

    protected ?object $method = null;

    protected ?object $verifier = null;

    protected ?object $receipt = null;

    /** @var list<object> */
    protected array $transactions = [];

    /** @var list<object> */
    protected array $events = [];

    /** @var list<object> */
    protected array $audit = [];

    /** @var list<string> payment numbers of other payments with the same slip file */
    protected array $duplicateSlips = [];

    /** @var array<string, string> */
    protected array $instructions = [];

    protected bool $manual = true;

    protected bool $canVerify = false;

    protected bool $canReconcile = false;

    protected bool $canRefund = false;

    /** The refund was made outside JSM (manual method, or a provider without a refund API) and is only recorded. */
    protected bool $recordRefund = true;

    protected string $remaining = '0.00';

    public function display($tpl = null): void
    {
        $services = Services::get();
        $payments = $services->payments();
        $db       = $services->db();
        $id       = Factory::getApplication()->getInput()->getInt('id');
        $user     = $this->getCurrentUser();

        try {
            $this->payment = $payments->get($id);
            $this->order   = $services->orders()->get((int) $this->payment->order_id);
        } catch (NotFoundException) {
            throw new GenericDataException(Text::_('COM_JSM_ERROR_PAYMENT_NOT_FOUND'), 404);
        }

        $this->receipt      = $services->receipts()->byPayments([$id])[$id] ?? null;
        $this->customer     = $this->user((int) $this->payment->user_id);
        $this->verifier     = $this->payment->verified_by ? $this->user((int) $this->payment->verified_by) : null;
        $this->transactions = $payments->transactions($id);
        $this->events       = $payments->webhookEvents($id);
        $this->instructions = PaymentService::instructions($this->payment);
        $this->manual       = $payments->isManual($this->payment);

        try {
            $this->method = $payments->method((int) $this->payment->payment_method_id);
        } catch (NotFoundException) {
            $this->method = null;
        }

        $this->audit = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['a.action', 'a.actor_type', 'a.new_values', 'a.created', 'u.name']))
                ->from($db->quoteName('#__jsm_audit_logs', 'a'))
                ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('a.actor_id'))
                ->where([$db->quoteName('a.entity_type') . ' = ' . $db->quote('payment'), $db->quoteName('a.entity_id') . ' = :id'])
                ->bind(':id', $id, ParameterType::INTEGER)
                ->order($db->quoteName('a.id'))
        )->loadObjectList();

        if ($this->payment->slip_sha256) {
            $sha                  = (string) $this->payment->slip_sha256;
            $this->duplicateSlips = $db->setQuery(
                $db->createQuery()->select($db->quoteName('payment_number'))->from($db->quoteName('#__jsm_payments'))
                    ->where([$db->quoteName('slip_sha256') . ' = :sha', $db->quoteName('id') . ' <> :id'])
                    ->bind(':sha', $sha)->bind(':id', $id, ParameterType::INTEGER)
            )->loadColumn();
        }

        $status            = PaymentStatus::from((string) $this->payment->status);
        $gateway           = $payments->registry()->get((string) $this->payment->provider);
        $this->canVerify   = $this->manual && \in_array($status->value, PaymentStatus::awaitingValues(), true)
            && $user->authorise('jsm.payment.approve', 'com_jsm');
        $this->canReconcile = !$this->manual && $gateway !== null && $status === PaymentStatus::Pending
            && $user->authorise('jsm.payment.approve', 'com_jsm');

        if ($status->isRevenueRecognised()) {
            $remaining       = $services->refunds()->remaining($this->payment);
            $this->remaining = $remaining->toDecimal();
            $this->recordRefund = !($gateway?->capabilities()->refunds ?? false);
            $this->canRefund    = $remaining->compare(Money::zero((string) $this->payment->currency)) > 0
                && ($this->manual || $gateway !== null)
                && $user->authorise('jsm.payment.refund', 'com_jsm');
        }

        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');

        ToolbarHelper::title(Text::sprintf('COM_JSM_PAYMENT_DETAIL', $this->payment->payment_number), 'credit');
        $toolbar = ToolbarFor::document($this->getDocument());
        $toolbar->linkButton('back', 'JTOOLBAR_BACK')->url(Route::_('index.php?option=com_jsm&view=payments'))->icon('icon-arrow-left');
        $toolbar->linkButton('order', 'COM_JSM_VIEW_ORDER')->url(Route::_('index.php?option=com_jsm&view=order&id=' . (int) $this->order->id))->icon('icon-cart');

        parent::display($tpl);
    }

    private function user(int $id): ?object
    {
        $db = Services::get()->db();

        return $db->setQuery(
            $db->createQuery()->select($db->quoteName(['id', 'name', 'email']))->from($db->quoteName('#__users'))
                ->where($db->quoteName('id') . ' = :uid')->bind(':uid', $id, ParameterType::INTEGER)
        )->loadObject() ?: null;
    }
}
