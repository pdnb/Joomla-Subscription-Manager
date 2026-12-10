<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Model;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Member edit model. Members are never deleted or "published" (financial history depends on them);
 * status changes go through MemberController::suspend / reactivate.
 */
class MemberModel extends AdminModel
{
    /** @var string */
    public $typeAlias = 'com_jsm.member';

    /** @var string */
    protected $text_prefix = 'COM_JSM_MEMBER';

    /**
     * @param array<string,mixed> $data
     */
    public function getForm($data = [], $loadData = true): Form|false
    {
        $form = $this->loadForm('com_jsm.member', 'member', ['control' => 'jform', 'load_data' => $loadData]);

        // The Joomla account link is fixed once the member exists.
        if ((int) ($this->getState($this->getName() . '.id') ?: Factory::getApplication()->getInput()->getInt('id')) > 0) {
            $form->setFieldAttribute('user_id', 'readonly', 'true');
            $form->setFieldAttribute('user_id', 'required', 'false');
            $form->setFieldAttribute('user_id', 'validate', '');
        }

        return $form;
    }

    /** @return array<string,mixed>|object */
    protected function loadFormData(): array|object
    {
        $app  = Factory::getApplication();
        $data = $app instanceof CMSApplication ? $app->getUserState('com_jsm.edit.member.data', []) : [];

        return empty($data) ? ($this->getItem() ?: []) : $data;
    }

    /** @return array{member: object, user: ?object, subscriptions: list<object>, history: list<object>, payments: list<object>}|null */
    public function getDetail(int $id): ?array
    {
        try {
            return Services::get()->members()->getDetail($id);
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * @param array<string,mixed> $data
     */
    public function save($data): bool
    {
        $service = Services::get()->members();
        $actor   = (int) $this->getCurrentUser()->id;
        $id      = (int) ($data['id'] ?? 0);

        try {
            if ($id > 0) {
                $service->adminUpdate($id, $data, $actor);
            } else {
                $id = $service->adminCreate((int) ($data['user_id'] ?? 0), $data, $actor);
            }
        } catch (ValidationException $e) {
            $this->setError(implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)));

            return false;
        } catch (NotFoundException $e) {
            $this->setError(Text::_($e->getMessage()));

            return false;
        }

        $this->setState($this->getName() . '.id', $id);
        $this->setState($this->getName() . '.new', (int) ($data['id'] ?? 0) === 0);

        return true;
    }

    /**
     * @param array<int|string> $pks
     */
    public function delete(&$pks): bool
    {
        $this->setError(Text::_('COM_JSM_ERROR_MEMBER_DELETE_NOT_SUPPORTED'));

        return false;
    }

    /**
     * @param array<mixed> $pks
     */
    public function publish(&$pks, $value = 1): bool
    {
        $this->setError(Text::_('COM_JSM_ERROR_MEMBER_PUBLISH_NOT_SUPPORTED'));

        return false;
    }
}
