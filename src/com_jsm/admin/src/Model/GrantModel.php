<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Model;

use Jsm\Component\Jsm\Administrator\Helper\Services;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Model\FormModel;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** The "Grant membership" form. Saving is done by GrantController through CheckoutService::adminGrant(). */
class GrantModel extends FormModel
{
    /**
     * @param array<string,mixed> $data
     */
    public function getForm($data = [], $loadData = true): Form|false
    {
        return $this->loadForm('com_jsm.grant', 'grant', ['control' => 'jform', 'load_data' => $loadData]);
    }

    /** @return array<string,mixed> what staff typed before a refused save, or the user chosen on the way in */
    protected function loadFormData(): array
    {
        $app  = Factory::getApplication();
        $data = $app instanceof CMSApplication ? $app->getUserState('com_jsm.grant.data', []) : [];

        if (\is_array($data) && $data !== []) {
            return $data;
        }

        $userId = $app->getInput()->getInt('user_id');

        return ['mode' => 'offline'] + ($userId > 0 ? ['user_id' => $userId] : []);
    }

    /** @return list<object> the user's subscriptions, so staff can see whether granting renews one */
    public function getSubscriptions(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $db = Services::get()->db();

        return $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['s.id', 's.status', 's.end_date', 'p.title'], ['id', 'status', 'end_date', 'plan_title']))
                ->from($db->quoteName('#__jsm_subscriptions', 's'))
                ->join('INNER', $db->quoteName('#__jsm_plans', 'p'), $db->quoteName('p.id') . ' = ' . $db->quoteName('s.plan_id'))
                ->where($db->quoteName('s.user_id') . ' = :uid')
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->order($db->quoteName('s.id') . ' DESC')
        )->loadObjectList();
    }
}
