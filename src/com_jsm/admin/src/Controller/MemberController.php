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
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class MemberController extends FormController
{
    /** @var string */
    protected $text_prefix = 'COM_JSM_MEMBER';

    /** @param array<string,mixed> $data */
    protected function allowAdd($data = []): bool
    {
        return $this->can('member.add');
    }

    /** @param array<string,mixed> $data */
    protected function allowEdit($data = [], $key = 'id'): bool
    {
        return $this->can('member.edit');
    }

    /** @param array<string,mixed> $data */
    protected function allowSave($data, $key = 'id'): bool
    {
        return $this->can('member.save');
    }

    public function suspend(): void
    {
        $this->changeStatus('member.suspend');
    }

    public function reactivate(): void
    {
        $this->changeStatus('member.reactivate');
    }

    private function changeStatus(string $task): void
    {
        $this->checkToken();

        $id     = $this->input->getInt('id');
        $return = Route::_('index.php?option=com_jsm&view=member&id=' . $id, false);

        if (!$this->can($task)) {
            $this->setRedirect($return, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        $service = Services::get()->members();
        $actor   = (int) $this->app->getIdentity()->id;

        try {
            if ($task === 'member.suspend') {
                $service->suspend($id, $this->input->post->getString('suspend_reason', ''), $actor);
                $this->setRedirect($return, Text::_('COM_JSM_MEMBER_SUSPENDED'));
            } else {
                $service->reactivate($id, $actor);
                $this->setRedirect($return, Text::_('COM_JSM_MEMBER_REACTIVATED'));
            }
        } catch (ValidationException $e) {
            $this->setRedirect($return, implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)), 'error');
        } catch (StateConflictException | NotFoundException $e) {
            $this->setRedirect($return, Text::_($e->getMessage()), 'error');
        }
    }

    private function can(string $task): bool
    {
        $action = Acl::actionFor($task);

        return $action !== null && $this->app->getIdentity()->authorise($action, 'com_jsm');
    }
}
