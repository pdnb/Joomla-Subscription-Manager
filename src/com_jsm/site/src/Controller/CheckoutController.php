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
use Jsm\Component\Jsm\Site\Helper\CurrentBuyer;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class CheckoutController extends BaseController
{
    /**
     * Places the order. Price, plan terms and discount are computed on the server from the plan id and the
     * coupon code only; amounts in the POST body are ignored. The subscription stays pending until a
     * verified payment (or a zero total) fulfils the order.
     */
    public function place(): void
    {
        $this->checkToken();

        $planId = $this->input->post->getInt('plan_id');
        $coupon = trim($this->input->post->getString('coupon_code', ''));
        $back   = Route::_('index.php?option=com_jsm&view=checkout&plan_id=' . $planId . ($coupon !== '' ? '&coupon=' . rawurlencode($coupon) : ''), false);
        $buyer  = CurrentBuyer::from($this->app);

        if ($buyer === null) {
            // Back to this plan's checkout after logging in (or registering, which the form preselects).
            if ($this->app instanceof CMSApplication) {
                $this->app->setUserState('com_jsm.signup_plan', $planId);
            }
            $return = base64_encode(Route::_('index.php?option=com_jsm&view=checkout&plan_id=' . $planId, false, Route::TLS_IGNORE, true));
            $this->setRedirect(Route::_('index.php?option=com_users&view=login&return=' . urlencode($return), false), Text::_('COM_JSM_LOGIN_REQUIRED'), 'notice');

            return;
        }

        try {
            $orderId = Services::get()->checkout()->placeOrder($buyer, $planId, $coupon, $this->input->post->getInt('auto_renew', 0) === 1);
        } catch (ValidationException $e) {
            $this->setRedirect($back, implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');

            return;
        } catch (NotFoundException $e) {
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=plans', false), Text::_('COM_JSM_ERROR_PLAN_NOT_FOUND'), 'error');

            return;
        } catch (StateConflictException $e) {
            $this->setRedirect($back, Text::_($e->getMessage()), 'error');

            return;
        }

        $this->setRedirect(Route::_('index.php?option=com_jsm&view=order&id=' . $orderId, false), Text::_('COM_JSM_ORDER_PLACED'));
    }
}
