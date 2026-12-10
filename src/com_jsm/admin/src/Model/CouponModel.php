<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Model;

use Jsm\Component\Jsm\Administrator\Domain\CouponRule;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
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

/** Coupon edit model. Saving and deleting go through CouponService. */
class CouponModel extends AdminModel
{
    /** @var string */
    public $typeAlias = 'com_jsm.coupon';

    /** @var string */
    protected $text_prefix = 'COM_JSM_COUPON';

    /**
     * @param array<string,mixed> $data
     */
    public function getForm($data = [], $loadData = true): Form|false
    {
        return $this->loadForm('com_jsm.coupon', 'coupon', ['control' => 'jform', 'load_data' => $loadData]);
    }

    /** @return array<string,mixed>|object */
    protected function loadFormData(): array|object
    {
        $app  = Factory::getApplication();
        $data = $app instanceof CMSApplication ? $app->getUserState('com_jsm.edit.coupon.data', []) : [];

        if (empty($data)) {
            $data = $this->getItem() ?: [];
        }

        if (\is_object($data)) {
            $data->plan_ids = CouponRule::planIds(isset($data->plan_ids) ? (string) $data->plan_ids : null);
        }

        $this->preprocessData('com_jsm.coupon', $data);

        return $data;
    }

    /**
     * @param array<string,mixed> $data
     */
    public function save($data): bool
    {
        try {
            $id = Services::get()->coupons()->save($data, (int) $this->getCurrentUser()->id, (int) ($data['id'] ?? 0));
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
     * Coupons that any order used are kept (unpublish them instead).
     *
     * @param array<int|string> $pks
     */
    public function delete(&$pks): bool
    {
        $user    = $this->getCurrentUser();
        $app     = Factory::getApplication();
        $deleted = [];

        foreach ((array) $pks as $pk) {
            if (!$user->authorise('core.delete', 'com_jsm')) {
                $app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_DELETE_NOT_PERMITTED'), 'error');
                continue;
            }

            try {
                Services::get()->coupons()->delete((int) $pk, (int) $user->id);
                $deleted[] = (int) $pk;
            } catch (StateConflictException | NotFoundException $e) {
                $app->enqueueMessage(Text::sprintf('COM_JSM_COUPON_NOT_DELETED', (int) $pk, Text::_($e->getMessage())), 'warning');
            }
        }

        $pks = $deleted;

        if ($deleted === []) {
            $this->setError(Text::_('COM_JSM_ERROR_NO_COUPONS_DELETED'));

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
                Services::get()->auditLog()->record('coupon.state', 'coupon', (int) $pk, AuditLogService::ACTOR_ADMIN, (int) $this->getCurrentUser()->id, null, ['state' => (int) $value]);
            }
        }

        return $result;
    }
}
