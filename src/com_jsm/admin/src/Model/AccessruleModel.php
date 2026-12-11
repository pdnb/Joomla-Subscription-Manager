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
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Access rule edit model. Saving and deleting go through AccessRuleService (validation, plan mapping, audit). */
class AccessruleModel extends AdminModel
{
    /** Form field holding the resource id for each resource type. */
    public const RESOURCE_FIELDS = ['article' => 'article_id', 'category' => 'category_id', 'menu' => 'menu_id', 'module' => 'module_id'];

    /** @var string */
    public $typeAlias = 'com_jsm.accessrule';

    /** @var string */
    protected $text_prefix = 'COM_JSM_ACCESSRULE';

    /**
     * @param array<string,mixed> $data
     */
    public function getForm($data = [], $loadData = true): Form|false
    {
        return $this->loadForm('com_jsm.accessrule', 'accessrule', ['control' => 'jform', 'load_data' => $loadData]);
    }

    /** @return array<string,mixed>|object */
    protected function loadFormData(): array|object
    {
        $app  = Factory::getApplication();
        $data = $app instanceof CMSApplication ? $app->getUserState('com_jsm.edit.accessrule.data', []) : [];

        if (empty($data)) {
            $data = $this->getItem() ?: [];

            if (\is_object($data) && (int) ($data->id ?? 0) > 0) {
                $field = self::RESOURCE_FIELDS[(string) $data->resource_type] ?? null;

                if ($field !== null) {
                    $data->{$field} = (int) $data->resource_id;
                }

                $data->plan_ids = Services::get()->accessRules()->planIds((string) $data->resource_type, (int) $data->resource_id);
            }
        }

        $this->preprocessData('com_jsm.accessrule', $data);

        return $data;
    }

    /**
     * @param array<string,mixed> $data
     */
    public function save($data): bool
    {
        $field               = self::RESOURCE_FIELDS[(string) ($data['resource_type'] ?? '')] ?? null;
        $data['resource_id'] = $field !== null ? (int) ($data[$field] ?? 0) : 0;

        try {
            $id = Services::get()->accessRules()->save($data, (int) $this->getCurrentUser()->id, (int) ($data['id'] ?? 0));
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
     * @param array<int|string> $pks
     */
    public function delete(&$pks): bool
    {
        $user    = $this->getCurrentUser();
        $deleted = [];

        foreach ((array) $pks as $pk) {
            if (!$user->authorise('core.delete', 'com_jsm')) {
                Factory::getApplication()->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_DELETE_NOT_PERMITTED'), 'error');
                continue;
            }

            try {
                Services::get()->accessRules()->delete((int) $pk, (int) $user->id);
                $deleted[] = (int) $pk;
            } catch (NotFoundException) {
                continue;
            }
        }

        $pks = $deleted;

        return $deleted !== [];
    }

    /**
     * @param array<mixed> $pks
     */
    public function publish(&$pks, $value = 1): bool
    {
        $result = parent::publish($pks, $value);

        if ($result) {
            foreach ((array) $pks as $pk) {
                Services::get()->auditLog()->record('access_rule.state', 'access_rule', (int) $pk, AuditLogService::ACTOR_ADMIN, (int) $this->getCurrentUser()->id, null, ['state' => (int) $value]);
            }
        }

        return $result;
    }
}
