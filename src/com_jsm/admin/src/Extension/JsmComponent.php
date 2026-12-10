<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Extension;

use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Joomla\CMS\Categories\CategoryServiceInterface;
use Joomla\CMS\Categories\CategoryServiceTrait;
use Joomla\CMS\Component\Router\RouterServiceInterface;
use Joomla\CMS\Component\Router\RouterServiceTrait;
use Joomla\CMS\Extension\MVCComponent;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * JSM component. Exposes business services to controllers, models and plugins via
 * Factory::getApplication()->bootComponent('com_jsm')->getServices().
 */
class JsmComponent extends MVCComponent implements CategoryServiceInterface, RouterServiceInterface
{
    use CategoryServiceTrait;
    use RouterServiceTrait;

    private ?ServiceFactory $services = null;

    public function setServiceFactory(ServiceFactory $services): void
    {
        $this->services = $services;
    }

    public function getServices(): ServiceFactory
    {
        if ($this->services === null) {
            throw new \RuntimeException('JSM service factory not initialised');
        }

        return $this->services;
    }

    /** Plan categories live in com_categories (extension=com_jsm); plans table holds catid. */
    protected function getTableNameForSection(?string $section = null): string
    {
        return 'jsm_plans';
    }

    protected function getStateColumnForSection(?string $section = null): string
    {
        return 'state';
    }
}
