<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Service\PaymentService;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\Application\WebApplicationInterface;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Payment officer and refund actions. Every task checks its ACL action (Acl::TASKS) and the form token, and
 * every change is written to the audit log by the services. There is no task that sets a status directly.
 */
class PaymentController extends BaseController
{
    /** Confirms a manual payment after the officer re-enters the amount received. */
    public function approve(): void
    {
        $this->act('payment.approve', function (int $id, int $userId): void {
            $outcome = Services::get()->payments()->approve(
                $id,
                $userId,
                $this->input->post->getString('note', ''),
                $this->input->post->getString('amount_received', '')
            );

            $this->setMessage(Text::_($outcome === PaymentService::UNAPPLIED ? 'COM_JSM_PAYMENT_APPROVED_UNAPPLIED' : 'COM_JSM_PAYMENT_APPROVED'), $outcome === PaymentService::UNAPPLIED ? 'warning' : 'message');
        });
    }

    public function reject(): void
    {
        $this->act('payment.reject', function (int $id, int $userId): void {
            Services::get()->payments()->reject($id, $userId, $this->input->post->getString('note', ''));
            $this->setMessage(Text::_('COM_JSM_PAYMENT_REJECTED'));
        });
    }

    /** Asks the provider for the current status of a hosted-checkout payment. */
    public function reconcile(): void
    {
        $this->act('payment.reconcile', function (int $id, int $userId): void {
            $outcome = Services::get()->payments()->reconcile($id, 'admin', $userId);
            $this->setMessage(Text::_('COM_JSM_PAYMENT_RECONCILED_' . strtoupper($outcome)));
        });
    }

    public function refund(): void
    {
        $this->act('payment.refund', function (int $id, int $userId): void {
            $status = Services::get()->refunds()->refund(
                $id,
                $userId,
                $this->input->post->getString('amount', ''),
                $this->input->post->getString('reason', ''),
                $this->input->post->getString('external_reference', '')
            );

            $this->setMessage(Text::_('COM_JSM_REFUND_' . strtoupper($status)), $status === RefundResult::FAILED ? 'error' : 'message');
        });
    }

    /**
     * Streams a payment slip from private storage to an authorised payment officer. The file is sent with its
     * detected type, as an attachment for PDFs, and with nosniff / sandbox headers.
     */
    public function slip(): void
    {
        $id   = $this->input->getInt('id');
        $user = $this->app->getIdentity();

        if (!$this->checkToken('get', false) || !$user->authorise((string) Acl::actionFor('payment.slip'), 'com_jsm')) {
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=payment&id=' . $id, false), Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        $payments = Services::get()->payments();

        try {
            $payment = $payments->get($id);
            $path    = $payment->slip_path ? $payments->storage()->absolute((string) $payment->slip_path) : '';
        } catch (NotFoundException | \InvalidArgumentException | \RuntimeException) {
            $path = '';
        }

        if ($path === '' || !is_file($path)) {
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=payment&id=' . $id, false), Text::_('COM_JSM_ERROR_SLIP_MISSING'), 'error');

            return;
        }

        $mime = (string) $payment->slip_mime;
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $payment->payment_number) . '.' . pathinfo($path, PATHINFO_EXTENSION);

        Services::get()->auditLog()->record('payment.slip_viewed', 'payment', $id, 'admin', (int) $user->id);

        $app = $this->app;

        if (!$app instanceof WebApplicationInterface) {
            return;
        }

        $app->setHeader('Content-Type', $mime, true);
        $app->setHeader('Content-Length', (string) filesize($path), true);
        $app->setHeader('Content-Disposition', ($mime === 'application/pdf' ? 'attachment' : 'inline') . '; filename="' . $name . '"', true);
        $app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $app->setHeader('Content-Security-Policy', "default-src 'none'; sandbox", true);
        $app->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $app->sendHeaders();
        readfile($path);
        $app->close();
    }

    /** @param \Closure(int, int): void $operation */
    private function act(string $task, \Closure $operation): void
    {
        $this->checkToken();

        $id   = $this->input->getInt('id');
        $user = $this->app->getIdentity();
        $this->setRedirect(Route::_('index.php?option=com_jsm&view=payment&id=' . $id, false));

        if (!$user->authorise((string) Acl::actionFor($task), 'com_jsm')) {
            $this->setMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        try {
            $operation($id, (int) $user->id);
        } catch (ValidationException $e) {
            $this->setMessage(implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');
        } catch (StateConflictException | NotFoundException $e) {
            $this->setMessage(Text::_($e->getMessage()), 'error');
        } catch (GatewayException) {
            $this->setMessage(Text::_('COM_JSM_ERROR_PAYMENT_PROVIDER'), 'error');
        }
    }
}
