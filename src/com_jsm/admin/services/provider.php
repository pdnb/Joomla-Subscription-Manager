<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Domain\SystemClock;
use Jsm\Component\Jsm\Administrator\Extension\JsmComponent;
use Jsm\Component\Jsm\Administrator\Payment\GatewayRegistry;
use Jsm\Component\Jsm\Administrator\Payment\PluginGatewayLoader;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use Joomla\CMS\Categories\CategoryFactoryInterface;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Dispatcher\ComponentDispatcherFactoryInterface;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Extension\Service\Provider\CategoryFactory;
use Joomla\CMS\Extension\Service\Provider\ComponentDispatcherFactory;
use Joomla\CMS\Extension\Service\Provider\MVCFactory;
use Joomla\CMS\Extension\Service\Provider\RouterFactory;
use Joomla\CMS\Component\Router\RouterFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->registerServiceProvider(new CategoryFactory('\\Jsm\\Component\\Jsm'));
        $container->registerServiceProvider(new MVCFactory('\\Jsm\\Component\\Jsm'));
        $container->registerServiceProvider(new ComponentDispatcherFactory('\\Jsm\\Component\\Jsm'));
        $container->registerServiceProvider(new RouterFactory('\\Jsm\\Component\\Jsm'));

        $container->set(
            ServiceFactory::class,
            static fn (Container $c) => new ServiceFactory(
                $c->get(DatabaseInterface::class),
                new SystemClock(),
                static fn (): Settings => Settings::fromParams(ComponentHelper::getParams('com_jsm')),
                static fn (): GatewayRegistry => PluginGatewayLoader::load(),
                \defined('JPATH_ROOT') ? JPATH_ROOT : null
            )
        );

        $container->set(
            ComponentInterface::class,
            static function (Container $container) {
                $component = new JsmComponent($container->get(ComponentDispatcherFactoryInterface::class));
                $component->setMVCFactory($container->get(MVCFactoryInterface::class));
                $component->setCategoryFactory($container->get(CategoryFactoryInterface::class));
                $component->setRouterFactory($container->get(RouterFactoryInterface::class));
                $component->setServiceFactory($container->get(ServiceFactory::class));

                return $component;
            }
        );
    }
};
