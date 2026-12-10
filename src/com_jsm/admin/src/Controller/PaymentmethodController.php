<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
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
 * Display settings of payment methods. Provider credentials are edited in the plugin manager only; a method
 * can be published only when its plugin is enabled and reports no configuration errors.
 */
class PaymentmethodController extends BaseController
{
    public function publish(): void
    {
        $this->act('paymentmethod.publish', function (int $id, int $userId): void {
            Services::get()->payments()->setMethodState($id, true, $userId);
            $this->setMessage(Text::_('COM_JSM_PAYMENT_METHOD_PUBLISHED'));
        });
    }

    public function unpublish(): void
    {
        $this->act('paymentmethod.unpublish', function (int $id, int $userId): void {
            Services::get()->payments()->setMethodState($id, false, $userId);
            $this->setMessage(Text::_('COM_JSM_PAYMENT_METHOD_UNPUBLISHED'));
        });
    }

    public function save(): void
    {
        $this->act('paymentmethod.save', function (int $id, int $userId): void {
            Services::get()->payments()->saveMethod(
                $id,
                $this->input->post->getString('title', ''),
                $this->input->post->getString('description', ''),
                $this->input->post->getInt('ordering', 0),
                $userId
            );
            $this->setMessage(Text::_('COM_JSM_PAYMENT_METHOD_SAVED'));
        });
    }

    /** @param \Closure(int, int): void $operation */
    private function act(string $task, \Closure $operation): void
    {
        $this->checkToken();
        $this->setRedirect(Route::_('index.php?option=com_jsm&view=paymentmethods', false));

        $user = $this->app->getIdentity();

        if (!$user->authorise((string) Acl::actionFor($task), 'com_jsm')) {
            $this->setMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        try {
            $operation($this->input->getInt('id'), (int) $user->id);
        } catch (ValidationException $e) {
            $this->setMessage(implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');
        } catch (NotFoundException $e) {
            $this->setMessage(Text::_($e->getMessage()), 'error');
        }
    }
}
