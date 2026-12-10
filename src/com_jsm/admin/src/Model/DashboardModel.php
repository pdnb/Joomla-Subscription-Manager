<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Model;

use Jsm\Component\Jsm\Administrator\Extension\JsmComponent;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Read-side adapter: delegates to DashboardStatsService. */
class DashboardModel extends BaseModel
{
    /** @return array<string,mixed> */
    public function getStats(): array
    {
        $app       = Factory::getApplication();
        $component = $app->bootComponent('com_jsm');

        if (!$component instanceof JsmComponent) {
            throw new \RuntimeException('com_jsm component not available');
        }

        $params   = ComponentHelper::getParams('com_jsm');
        $siteZone = new \DateTimeZone((string) $app->get('offset', 'UTC'));

        return $component->getServices()
            ->dashboardStats($siteZone)
            ->getSummary(
                max(1, (int) $params->get('dashboard_upcoming_days', 14)),
                max(1, min(50, (int) $params->get('dashboard_list_limit', 10)))
            );
    }
}
