<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Model;

use Jsm\Component\Jsm\Administrator\Helper\Services;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Model\FormModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Billing profile of the logged-in user. The user id always comes from the session. */
class ProfileModel extends FormModel
{
    /**
     * @param array<string,mixed> $data
     */
    public function getForm($data = [], $loadData = true): Form|false
    {
        return $this->loadForm('com_jsm.profile', 'profile', ['control' => 'jform', 'load_data' => $loadData]);
    }

    /** @return array<string,mixed> */
    protected function loadFormData(): array
    {
        $app  = Factory::getApplication();
        $data = $app instanceof CMSApplication ? (array) $app->getUserState('com_jsm.edit.profile.data', []) : [];

        if (empty($data)) {
            $data = Services::get()->members()->getOwnProfile((int) $app->getIdentity()->id);
        }

        return $data;
    }
}
