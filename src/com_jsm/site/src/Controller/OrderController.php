<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Controller;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Site\Helper\CurrentBuyer;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class OrderController extends BaseController
{
    /** The owner cancels their own unpaid order (not one with a payment awaiting verification). */
    public function cancel(): void
    {
        $this->checkToken();

        $id    = $this->input->post->getInt('id');
        $buyer = CurrentBuyer::from($this->app);

        if ($buyer === null) {
            $this->setRedirect(Route::_('index.php?option=com_users&view=login', false), Text::_('COM_JSM_LOGIN_REQUIRED'), 'notice');

            return;
        }

        try {
            Services::get()->orders()->cancelByUser($id, $buyer->userId);
        } catch (NotFoundException) {
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=orders', false), Text::_('COM_JSM_ERROR_ORDER_NOT_FOUND'), 'error');

            return;
        } catch (StateConflictException $e) {
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=order&id=' . $id, false), Text::_($e->getMessage()), 'error');

            return;
        }

        $this->setRedirect(Route::_('index.php?option=com_jsm&view=orders', false), Text::_('COM_JSM_ORDER_CANCELLED'));
    }
}
