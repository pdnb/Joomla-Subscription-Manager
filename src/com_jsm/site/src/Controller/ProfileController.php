<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Controller;

use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class ProfileController extends BaseController
{
    /**
     * Saves the logged-in user's billing profile. Only whitelisted profile fields are read from the
     * request (MemberProfile::FIELDS); user_id, status, notes etc. in the POST body are ignored.
     */
    public function save(): void
    {
        $this->checkToken();

        $user   = $this->app->getIdentity();
        $return = Route::_('index.php?option=com_jsm&view=profile', false);

        if ($user === null || $user->guest) {
            $this->setRedirect(Route::_('index.php?option=com_users&view=login', false), Text::_('COM_JSM_LOGIN_REQUIRED'), 'notice');

            return;
        }

        $data = (array) $this->input->post->get('jform', [], 'array');

        try {
            Services::get()->members()->updateOwnProfile((int) $user->id, $data);
        } catch (ValidationException $e) {
            $this->rememberInput($data);
            $this->setRedirect($return, implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');

            return;
        } catch (StateConflictException $e) {
            $this->setRedirect($return, Text::_($e->getMessage()), 'error');

            return;
        }

        $this->rememberInput(null);
        $this->setRedirect($return, Text::_('COM_JSM_PROFILE_SAVED'));
    }

    /** @param array<string,mixed>|null $data */
    private function rememberInput(?array $data): void
    {
        if ($this->app instanceof CMSApplication) {
            $this->app->setUserState('com_jsm.edit.profile.data', $data);
        }
    }
}
