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
use Jsm\Component\Jsm\Administrator\Service\DonationInput;
use Jsm\Component\Jsm\Site\Helper\CheckoutUrls;
use Jsm\Component\Jsm\Site\Helper\CurrentBuyer;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class DonationController extends BaseController
{
    /** Form values kept for one redisplay after a refused submission. */
    public const STATE = 'com_jsm.donate.data';

    /**
     * Records the donation and sends the donor to pay it. Every value is validated by DonationService; the payment
     * amount is the total of the order it creates.
     */
    public function submit(): void
    {
        $this->checkToken();

        $app   = $this->app;
        $buyer = CurrentBuyer::from($app);

        if (!$app instanceof CMSApplication || $buyer === null) {
            $this->setRedirect(Route::_('index.php?option=com_users&view=login', false), Text::_('COM_JSM_LOGIN_REQUIRED_DONATE'), 'notice');

            return;
        }

        $post = $this->input->post;
        $data = [
            'amount'  => trim($post->getString('amount', '')),
            'name'    => $post->getString('name', ''),
            'country' => $post->getCmd('country', ''),
            'tax_id'  => $post->getString('tax_id', ''),
            'address' => $post->getString('address', ''),
            'method'  => $post->getCmd('method', ''),
        ];
        $back = Route::_('index.php?option=com_jsm&view=donate', false);

        try {
            $orderId = Services::get()->donations()->place($buyer, new DonationInput(
                $data['amount'],
                $data['name'],
                $data['country'],
                $data['tax_id'],
                $data['address'],
                $data['method']
            ));
        } catch (ValidationException $e) {
            $app->setUserState(self::STATE, $data);
            $this->setRedirect($back, implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');

            return;
        } catch (StateConflictException $e) {
            $app->setUserState(self::STATE, $data);
            $this->setRedirect($back, Text::_($e->getMessage()), 'error');

            return;
        }

        $app->setUserState(self::STATE, null);
        // The donation is recorded: if starting the payment fails, the donor retries from the order page.
        $order = Route::_('index.php?option=com_jsm&view=order&id=' . $orderId, false);

        try {
            $payments = Services::get()->payments();
            $email    = (string) ($app->getIdentity()->email ?? '');
            $result   = $payments->start(
                $orderId,
                $buyer->userId,
                $data['method'],
                CheckoutUrls::forPayment($payments->registry()->get($data['method'])?->capabilities()->postReturn ?? false),
                $email !== '' ? $email : null
            );
        } catch (ValidationException $e) {
            $this->setRedirect($order, implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');

            return;
        } catch (NotFoundException | StateConflictException $e) {
            $this->setRedirect($order, Text::_($e->getMessage()), 'error');

            return;
        } catch (\RuntimeException) {
            // Storage misconfiguration and similar: never leak paths to the donor.
            $this->setRedirect($order, Text::_('COM_JSM_ERROR_PAYMENT_GENERIC'), 'error');

            return;
        }

        $instruction = $result['instruction'];

        if ($instruction?->type === PaymentInstruction::REDIRECT && $instruction->redirectUrl !== null) {
            $this->setRedirect($instruction->redirectUrl);

            return;
        }

        $this->setRedirect(Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $result['payment']->id, false));
    }
}
