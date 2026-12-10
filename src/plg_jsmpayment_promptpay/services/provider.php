<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Jsm\Plugin\JsmPayment\PromptPay\Extension\PromptPay;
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
            $container->lazy(PromptPay::class, function (Container $container) {
                $plugin = new PromptPay((array) PluginHelper::getPlugin('jsmpayment', 'promptpay'));
                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            })
        );
    }
};
