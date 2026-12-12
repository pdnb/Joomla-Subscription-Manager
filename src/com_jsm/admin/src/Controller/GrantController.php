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
use Jsm\Component\Jsm\Administrator\Service\CheckoutService;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Staff grant a membership by hand. Requires a CSRF token and, for the chosen mode, jsm.subscription.manage
 * (complimentary) or jsm.payment.approve (offline payment). Everything else happens in CheckoutService::adminGrant().
 */
class GrantController extends BaseController
{
    public function save(): void
    {
        $this->checkToken();

        $form   = $this->input->post->get('jform', [], 'array');
        $form   = \is_array($form) ? $form : [];
        $userId = (int) ($form['user_id'] ?? 0);
        $planId = (int) ($form['plan_id'] ?? 0);
        $mode   = \is_string($form['mode'] ?? null) ? $form['mode'] : '';
        $back   = Route::_('index.php?option=com_jsm&view=grant' . ($userId > 0 ? '&user_id=' . $userId : ''), false);
        $user   = $this->app->getIdentity();
        $action = Acl::actionFor('grant.' . $mode);

        if ($action === null || !$user->authorise($action, 'com_jsm')) {
            $this->setRedirect($back, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        $text = static fn (string $key): string => \is_string($form[$key] ?? null) ? $form[$key] : '';

        try {
            $result = Services::get()->checkout()->adminGrant(
                $userId,
                $planId,
                $mode,
                (int) $user->id,
                $text('amount_received'),
                $text('reference'),
                $text('note')
            );
        } catch (ValidationException $e) {
            $this->rememberInput($form);
            $this->setRedirect($back, implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');

            return;
        } catch (StateConflictException | NotFoundException $e) {
            $this->rememberInput($form);
            $this->setRedirect($back, Text::_($e->getMessage()), 'error');

            return;
        }

        $this->rememberInput(null);
        $this->setRedirect(
            Route::_('index.php?option=com_jsm&view=subscription&id=' . $result['subscription_id'], false),
            Text::_($mode === CheckoutService::GRANT_OFFLINE ? 'COM_JSM_GRANT_DONE_OFFLINE' : 'COM_JSM_GRANT_DONE_COMPLIMENTARY')
        );
    }

    /** @param array<array-key, mixed>|null $form what staff typed, kept for the form after a refusal; null clears it */
    private function rememberInput(?array $form): void
    {
        if ($this->app instanceof CMSApplication) {
            $this->app->setUserState('com_jsm.grant.data', $form);
        }
    }
}
