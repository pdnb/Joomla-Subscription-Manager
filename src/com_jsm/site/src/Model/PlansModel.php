<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Model;

use Jsm\Component\Jsm\Administrator\Helper\Services;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Public plan catalogue: published plans the viewer's access levels and language allow. */
class PlansModel extends BaseDatabaseModel
{
    /** @return list<object> */
    public function getPlans(int $categoryId = 0): array
    {
        $app = Factory::getApplication();

        return Services::get()->planCatalog()->listPublished(
            array_values(array_map('intval', $app->getIdentity()->getAuthorisedViewLevels())),
            Multilanguage::isEnabled() ? $app->getLanguage()->getTag() : null,
            $categoryId > 0 ? $categoryId : null
        );
    }
}
