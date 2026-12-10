<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Helper;

use Jsm\Component\Jsm\Administrator\Extension\JsmComponent;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Joomla\CMS\Factory;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Resolves the component's ServiceFactory from MVC classes. */
final class Services
{
    public static function get(): ServiceFactory
    {
        $component = Factory::getApplication()->bootComponent('com_jsm');

        if (!$component instanceof JsmComponent) {
            throw new \RuntimeException('com_jsm component not available');
        }

        return $component->getServices();
    }
}
