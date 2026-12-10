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
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * There is deliberately no "mark as paid" task: orders become paid only through a verified payment (Phase 4).
 */
class OrderController extends BaseController
{
    public function cancel(): void
    {
        $this->checkToken();

        $id     = $this->input->getInt('id');
        $return = Route::_('index.php?option=com_jsm&view=order&id=' . $id, false);
        $user   = $this->app->getIdentity();

        if (!$user->authorise((string) Acl::actionFor('order.cancel'), 'com_jsm')) {
            $this->setRedirect($return, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        try {
            Services::get()->orders()->cancelByAdmin($id, (int) $user->id, $this->input->post->getString('reason', ''));
            $this->setRedirect($return, Text::_('COM_JSM_ORDER_CANCELLED'));
        } catch (StateConflictException | NotFoundException $e) {
            $this->setRedirect($return, Text::_($e->getMessage()), 'error');
        }
    }
}
