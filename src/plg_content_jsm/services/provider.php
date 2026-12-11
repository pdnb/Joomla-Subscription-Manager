<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Jsm\Plugin\Content\Jsm\Extension\Jsm;
use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            $container->lazy(Jsm::class, function (Container $container) {
                $plugin = new Jsm((array) PluginHelper::getPlugin('content', 'jsm'));
                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            })
        );
    }
};
