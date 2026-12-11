<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class NotificationController extends BaseController
{
    /** Puts a failed, abandoned or skipped notification back in the queue (sent by the next "Send notifications" run). */
    public function requeue(): void
    {
        $this->checkToken();
        $this->setRedirect(Route::_('index.php?option=com_jsm&view=notifications', false));

        $user = $this->app->getIdentity();

        if (!$user->authorise((string) Acl::actionFor('notification.requeue'), 'com_jsm')) {
            $this->setMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        $id = $this->input->post->getInt('id');

        try {
            $services = Services::get();
            $services->notifications()->requeue($id);
            $services->auditLog()->record('notification.requeue', 'notification', $id, AuditLogService::ACTOR_ADMIN, (int) $user->id);
            $this->setMessage(Text::_('COM_JSM_NOTIFICATION_REQUEUED'));
        } catch (NotFoundException | StateConflictException $e) {
            $this->setMessage(Text::_($e->getMessage()), 'error');
        }
    }
}
