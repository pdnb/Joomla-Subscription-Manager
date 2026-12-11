<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Model;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Service\PlanService;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Plan edit model. Persistence is delegated to PlanService; this class adapts it to Joomla's
 * FormController / AdminController workflow (forms, check-out, publish).
 */
class PlanModel extends AdminModel
{
    /** @var string */
    public $typeAlias = 'com_jsm.plan';

    /** @var string */
    protected $text_prefix = 'COM_JSM_PLAN';

    /**
     * @param array<string,mixed> $data
     */
    public function getForm($data = [], $loadData = true): Form|false
    {
        return $this->loadForm('com_jsm.plan', 'plan', ['control' => 'jform', 'load_data' => $loadData]);
    }

    /** @return array<string,mixed>|object */
    protected function loadFormData(): array|object
    {
        $app  = Factory::getApplication();
        $data = $app instanceof CMSApplication ? $app->getUserState('com_jsm.edit.plan.data', []) : [];

        if (empty($data)) {
            $data = $this->getItem() ?: [];
        }

        $this->preprocessData('com_jsm.plan', $data);

        return $data;
    }

    public function getItem($pk = null): object|false
    {
        $item = parent::getItem($pk);

        if ($item && (int) $item->id > 0) {
            $service        = $this->service();
            $item->features = array_map(
                static fn (object $f): array => ['title' => $f->title, 'description' => $f->description],
                $service->getFeatures((int) $item->id)
            );
            $item->usage      = $service->usage((int) $item->id);
            $item->usergroups = Services::get()->userGroups()->planGroups((int) $item->id);
        }

        return $item;
    }

    /**
     * @param array<string,mixed> $data
     */
    public function save($data): bool
    {
        if (Factory::getApplication()->getInput()->get('task') === 'save2copy') {
            $data['title'] = trim((string) ($data['title'] ?? '')) . ' (' . Text::_('COM_JSM_COPY') . ')';
            $data['alias'] = '';
            $data['state'] = 0;
        }

        $groups = array_values(array_unique(array_filter(
            array_map('intval', (array) ($data['usergroups'] ?? [])),
            static fn (int $g): bool => $g !== 0
        )));
        sort($groups);

        try {
            $id = $this->service()->save($data, (int) $this->getCurrentUser()->id);

            // Same request, once the plan row exists (a new plan has no id before). A rejected group leaves the
            // plan saved and its previous group mapping unchanged; reconcile only when the mapping changed.
            $sync = Services::get()->userGroups();

            if ($sync->planGroups($id) !== $groups) {
                $sync->setPlanGroups($id, $groups);
                $sync->reconcileAll();
            }
        } catch (ValidationException $e) {
            $this->setError(implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)));

            return false;
        } catch (NotFoundException $e) {
            $this->setError(Text::_($e->getMessage()));

            return false;
        }

        $this->setState($this->getName() . '.id', $id);
        $this->setState($this->getName() . '.new', empty($data['id']));

        return true;
    }

    /**
     * Deletes only plans that no order or subscription references (history is preserved).
     *
     * @param array<int|string> $pks
     */
    public function delete(&$pks): bool
    {
        $user    = $this->getCurrentUser();
        $app     = Factory::getApplication();
        $deleted = [];

        foreach ((array) $pks as $pk) {
            $pk = (int) $pk;

            if (!$user->authorise('core.delete', 'com_jsm')) {
                $app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_DELETE_NOT_PERMITTED'), 'error');
                continue;
            }

            try {
                $this->service()->delete($pk, (int) $user->id);
                $deleted[] = $pk;
            } catch (StateConflictException | NotFoundException $e) {
                $app->enqueueMessage(Text::sprintf('COM_JSM_PLAN_NOT_DELETED', $pk, Text::_($e->getMessage())), 'warning');
            }
        }

        $pks = $deleted;

        if ($deleted === []) {
            $this->setError(Text::_('COM_JSM_ERROR_NO_PLANS_DELETED'));

            return false;
        }

        return true;
    }

    /**
     * @param array<mixed> $pks
     */
    public function publish(&$pks, $value = 1): bool
    {
        $result = parent::publish($pks, $value);

        if ($result) {
            foreach ((array) $pks as $pk) {
                $this->service()->recordStateChange((int) $pk, (int) $value, (int) $this->getCurrentUser()->id);
            }
        }

        return $result;
    }

    private function service(): PlanService
    {
        return Services::get()->plans();
    }
}
