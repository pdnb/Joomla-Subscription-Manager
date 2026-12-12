<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Paymentresult;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Jsm\Component\Jsm\Site\View\MemberPage;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Where a hosted checkout returns the payer. The return URL proves nothing: for an open provider payment this
 * page asks the provider server-to-server (the same verification the webhook triggers), then shows the stored
 * status. Query parameters other than the payment number are never trusted.
 */
class HtmlView extends MemberPage
{
    protected object $payment;

    protected bool $cancelledByPayer = false;

    protected bool $donation = false;

    public function display($tpl = null): void
    {
        $this->prepare('paymentresult', 'COM_JSM_PAYMENT_RESULT_TITLE');
        $payments = Services::get()->payments();
        $input    = $this->app->getInput();

        try {
            $number  = $input->getString('number', '');
            $payment = $number !== '' ? $payments->findByNumber($number) : $payments->get($input->getInt('id'));

            if ($payment === null || (int) $payment->user_id !== $this->buyer->userId) {
                throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');
            }
        } catch (NotFoundException) {
            throw new \RuntimeException(Text::_('COM_JSM_ERROR_PAYMENT_NOT_FOUND'), 404);
        }

        if ($payment->status === 'pending' && !$payments->isManual($payment)) {
            try {
                $payments->reconcile((int) $payment->id, AuditLogService::ACTOR_SYSTEM, null);
            } catch (GatewayException $e) {
                Log::add('JSM: payment ' . $payment->payment_number . ' could not be verified: ' . $e->getMessage(), Log::WARNING, 'jsm');
            }

            $payment = $payments->get((int) $payment->id);
        }

        $this->donation         = Services::get()->orders()->get((int) $payment->order_id)->order_type === OrderType::Donation->value;
        $this->payment          = $payment;
        $this->cancelledByPayer = $input->getInt('cancelled') === 1 && $payment->status === 'pending';

        parent::display($tpl);
    }
}
