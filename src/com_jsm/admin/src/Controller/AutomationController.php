<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Service\TaskRunner;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class AutomationController extends BaseController
{
    /** Runs one routine now, exactly as the scheduler would (same lock, same record). */
    public function run(): void
    {
        $this->checkToken();
        $this->setRedirect(Route::_('index.php?option=com_jsm&view=automation', false));

        $user = $this->app->getIdentity();

        if (!$user->authorise((string) Acl::actionFor('automation.run'), 'com_jsm')) {
            $this->setMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        try {
            $result = Services::get()->automation()->run($this->input->post->getCmd('routine', ''), null, 'admin');
        } catch (ValidationException) {
            $this->setMessage(Text::_('COM_JSM_ERROR_ROUTINE_UNKNOWN'), 'error');

            return;
        }

        $this->setMessage(
            Text::sprintf('COM_JSM_AUTOMATION_RAN', Text::_('COM_JSM_RUN_STATUS_' . strtoupper($result['status']))),
            $result['status'] === TaskRunner::FAILED ? 'error' : 'message'
        );
    }
}
