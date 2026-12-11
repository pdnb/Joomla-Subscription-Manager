<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Controller;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Service\Buyer;
use Jsm\Component\Jsm\Site\Helper\CurrentBuyer;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Member payment actions. Only identifiers are read from the request (order id, method name, payment id);
 * the amount, currency and status always come from the server. Every task requires a login and a form token,
 * and acts only on the member's own order or payment (anything else is "not found").
 */
class PaymentController extends BaseController
{
    /** Starts paying an order with the chosen method; hosted checkouts redirect to the provider. */
    public function start(): void
    {
        $orderId = $this->input->post->getInt('order_id');

        $this->act('index.php?option=com_jsm&view=order&id=' . $orderId, function (Buyer $buyer) use ($orderId): void {
            $email    = (string) ($this->app->getIdentity()->email ?? '');
            $method   = $this->input->post->getCmd('method', '');
            $payments = Services::get()->payments();
            // A provider that posts the payer back cross-site gets the public bounce task (see ReturnController).
            $bounce   = $payments->registry()->get($method)?->capabilities()->postReturn ?? false;
            $result   = $payments->start(
                $orderId,
                $buyer->userId,
                $method,
                static fn (string $number): array => [
                    self::absolute($bounce
                        ? 'index.php?option=com_jsm&task=return.receive&number=' . rawurlencode($number)
                        : 'index.php?option=com_jsm&view=paymentresult&number=' . rawurlencode($number)),
                    self::absolute('index.php?option=com_jsm&view=paymentresult&cancelled=1&number=' . rawurlencode($number)),
                ],
                $email !== '' ? $email : null
            );

            $instruction = $result['instruction'];

            if ($instruction?->type === PaymentInstruction::REDIRECT && $instruction->redirectUrl !== null) {
                $this->setRedirect($instruction->redirectUrl);

                return;
            }

            $this->setRedirect(Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $result['payment']->id, false));
        });
    }

    /** Continues an open hosted checkout (fresh URL from the provider). */
    public function resume(): void
    {
        $id = $this->input->post->getInt('id');

        $this->act('index.php?option=com_jsm&view=payment&id=' . $id, function (Buyer $buyer) use ($id): void {
            $url = Services::get()->payments()->resumeUrl($id, $buyer->userId);

            if ($url !== null) {
                $this->setRedirect($url);

                return;
            }

            $this->setRedirect(Route::_('index.php?option=com_jsm&view=paymentresult&id=' . $id, false));
        });
    }

    /** Abandons a manual payment that has no slip yet. */
    public function cancel(): void
    {
        $id = $this->input->post->getInt('id');

        $this->act('index.php?option=com_jsm&view=payment&id=' . $id, function (Buyer $buyer) use ($id): void {
            $payments = Services::get()->payments();
            $orderId  = (int) $payments->getForUser($id, $buyer->userId)->order_id;
            $payments->cancelByUser($id, $buyer->userId);
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=order&id=' . $orderId, false), Text::_('COM_JSM_PAYMENT_CANCELLED'));
        });
    }

    /** Uploads transfer evidence; the payment then waits for a payment officer. */
    public function slip(): void
    {
        $id = $this->input->post->getInt('id');

        $this->act('index.php?option=com_jsm&view=payment&id=' . $id, function (Buyer $buyer) use ($id): void {
            $file = $this->input->files->get('slip', [], 'raw');

            if (!\is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $code = \is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;

                throw new ValidationException(['slip' => \in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'COM_JSM_ERROR_SLIP_SIZE' : 'COM_JSM_ERROR_SLIP_UPLOAD']);
            }

            $tmp = (string) ($file['tmp_name'] ?? '');

            Services::get()->payments()->submitSlip($id, $buyer->userId, $tmp, (string) ($file['name'] ?? 'slip'), $tmp !== '' && is_uploaded_file($tmp));
            $this->setMessage(Text::_('COM_JSM_PAYMENT_SLIP_RECEIVED'));
        });
    }

    /** @param \Closure(Buyer): void $operation */
    private function act(string $errorUrl, \Closure $operation): void
    {
        $this->checkToken();

        $buyer = CurrentBuyer::from($this->app);

        if ($buyer === null) {
            $this->setRedirect(Route::_('index.php?option=com_users&view=login', false), Text::_('COM_JSM_LOGIN_REQUIRED'), 'notice');

            return;
        }

        $this->setRedirect(Route::_($errorUrl, false));

        try {
            $operation($buyer);
        } catch (NotFoundException $e) {
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=payments', false), Text::_($e->getMessage()), 'error');
        } catch (ValidationException $e) {
            $this->setRedirect(Route::_($errorUrl, false), implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');
        } catch (StateConflictException $e) {
            $this->setRedirect(Route::_($errorUrl, false), Text::_($e->getMessage()), 'error');
        } catch (\RuntimeException) {
            // Storage misconfiguration and similar: never leak paths to the member.
            $this->setRedirect(Route::_($errorUrl, false), Text::_('COM_JSM_ERROR_PAYMENT_GENERIC'), 'error');
        }
    }

    private static function absolute(string $url): string
    {
        return Route::_($url, false, Route::TLS_IGNORE, true) ?: rtrim(Uri::root(), '/') . '/' . $url;
    }
}
