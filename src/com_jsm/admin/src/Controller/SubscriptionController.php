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
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Administrator lifecycle actions on one subscription. Each requires a CSRF token and jsm.subscription.manage,
 * and passes the version the administrator saw, so acting on a stale screen is refused.
 */
class SubscriptionController extends BaseController
{
    public function suspend(): void
    {
        $this->act('subscription.suspend', 'COM_JSM_SUBSCRIPTION_SUSPENDED');
    }

    public function resume(): void
    {
        $this->act('subscription.resume', 'COM_JSM_SUBSCRIPTION_RESUMED');
    }

    public function cancel(): void
    {
        $this->act('subscription.cancel', 'COM_JSM_SUBSCRIPTION_CANCELLED');
    }

    private function act(string $task, string $successKey): void
    {
        $this->checkToken();

        $id      = $this->input->getInt('id');
        $version = $this->input->post->getInt('version');
        $reason  = $this->input->post->getString('reason', '');
        $return  = Route::_('index.php?option=com_jsm&view=subscription&id=' . $id, false);
        $action  = Acl::actionFor($task);
        $user    = $this->app->getIdentity();

        if ($action === null || !$user->authorise($action, 'com_jsm')) {
            $this->setRedirect($return, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        $service = Services::get()->subscriptions();
        $actor   = (int) $user->id;

        try {
            match ($task) {
                'subscription.suspend' => $service->suspend($id, $reason, $actor, $version),
                'subscription.resume'  => $service->resume($id, $actor, $version),
                'subscription.cancel'  => $service->cancelNow($id, $reason, $actor, $version),
                default                => throw new \LogicException('Unknown task'),
            };
            $this->setRedirect($return, Text::_($successKey));
        } catch (ValidationException $e) {
            $this->setRedirect($return, implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');
        } catch (StateConflictException | NotFoundException $e) {
            $this->setRedirect($return, Text::_($e->getMessage()), 'error');
        }
    }
}
