<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Model;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class PlanModel extends BaseDatabaseModel
{
    /** @return object|null null when the plan does not exist or is not visible to this viewer */
    public function getPlan(int $id): ?object
    {
        $app = Factory::getApplication();

        try {
            return Services::get()->planCatalog()->getPublished(
                $id,
                array_values(array_map('intval', $app->getIdentity()->getAuthorisedViewLevels())),
                Multilanguage::isEnabled() ? $app->getLanguage()->getTag() : null
            );
        } catch (NotFoundException) {
            return null;
        }
    }
}
