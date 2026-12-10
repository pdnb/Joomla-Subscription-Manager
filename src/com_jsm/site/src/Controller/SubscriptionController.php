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
use Jsm\Component\Jsm\Administrator\Service\Buyer;
use Jsm\Component\Jsm\Site\Helper\CurrentBuyer;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Member self-service on their own subscriptions. Every task is POST + CSRF token, and every service call is
 * scoped to the session user: another member's subscription id behaves as not found.
 */
class SubscriptionController extends BaseController
{
    public function renew(): void
    {
        $this->act(function (Buyer $buyer, int $id): string {
            $orderId = Services::get()->checkout()->renew($buyer, $id);
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=order&id=' . $orderId, false), Text::_('COM_JSM_RENEWAL_ORDER_READY'));

            return '';
        });
    }

    public function cancel(): void
    {
        $this->act(static function (Buyer $buyer, int $id): string {
            Services::get()->subscriptions()->cancelAtPeriodEnd($id, $buyer->userId);

            return 'COM_JSM_SUBSCRIPTION_CANCEL_SCHEDULED';
        });
    }

    public function undoCancel(): void
    {
        $this->act(static function (Buyer $buyer, int $id): string {
            Services::get()->subscriptions()->undoCancel($id, $buyer->userId);

            return 'COM_JSM_SUBSCRIPTION_CANCEL_UNDONE';
        });
    }

    public function autoRenew(): void
    {
        $on = $this->input->post->getInt('on', 0) === 1;

        $this->act(static function (Buyer $buyer, int $id) use ($on): string {
            Services::get()->subscriptions()->setAutoRenew($id, $buyer->userId, $on);

            return $on ? 'COM_JSM_AUTO_RENEW_ON' : 'COM_JSM_AUTO_RENEW_OFF';
        });
    }

    public function changePlan(): void
    {
        $planId = $this->input->post->getInt('plan_id');

        $this->act(function (Buyer $buyer, int $id) use ($planId): string {
            $result = Services::get()->checkout()->changePlan($buyer, $id, $planId);

            if ($result['order_id'] !== null) {
                $this->setRedirect(Route::_('index.php?option=com_jsm&view=order&id=' . $result['order_id'], false), Text::_('COM_JSM_UPGRADE_ORDER_READY'));

                return '';
            }

            return 'COM_JSM_DOWNGRADE_SCHEDULED';
        }, 'index.php?option=com_jsm&view=change&id=%d&plan_id=' . $planId);
    }

    public function clearChange(): void
    {
        $this->act(static function (Buyer $buyer, int $id): string {
            Services::get()->subscriptions()->clearScheduledChange($id, $buyer->userId);

            return 'COM_JSM_SCHEDULED_CHANGE_WITHDRAWN';
        });
    }

    /**
     * @param callable(Buyer, int): string $action returns a success message key, or '' when it set its own redirect
     */
    private function act(callable $action, string $errorUrl = 'index.php?option=com_jsm&view=member'): void
    {
        $this->checkToken();

        $id    = $this->input->post->getInt('id');
        $home  = Route::_('index.php?option=com_jsm&view=member', false);
        $buyer = CurrentBuyer::from($this->app);

        if ($buyer === null) {
            $this->setRedirect(Route::_('index.php?option=com_users&view=login', false), Text::_('COM_JSM_LOGIN_REQUIRED'), 'notice');

            return;
        }

        try {
            $message = $action($buyer, $id);
        } catch (NotFoundException) {
            $this->setRedirect($home, Text::_('COM_JSM_ERROR_SUBSCRIPTION_NOT_FOUND'), 'error');

            return;
        } catch (ValidationException $e) {
            $this->setRedirect(Route::_(sprintf($errorUrl, $id), false), implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');

            return;
        } catch (StateConflictException $e) {
            $this->setRedirect(Route::_(sprintf($errorUrl, $id), false), Text::_($e->getMessage()), 'error');

            return;
        }

        if ($message !== '') {
            $this->setRedirect($home, Text::_($message));
        }
    }
}
