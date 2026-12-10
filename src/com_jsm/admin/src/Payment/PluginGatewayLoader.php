<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Builds the gateway registry from the enabled plugins of the "jsmpayment" group: each plugin answers the
 * onJsmPaymentGateways event with its gateway. Disabled or uninstalled plugins contribute nothing.
 */
final class PluginGatewayLoader
{
    public static function load(): GatewayRegistry
    {
        $dispatcher = Factory::getApplication()->getDispatcher();
        PluginHelper::importPlugin('jsmpayment', null, true, $dispatcher);

        $event = new CollectGatewaysEvent();
        $dispatcher->dispatch(CollectGatewaysEvent::NAME, $event);

        return new GatewayRegistry($event->gateways());
    }
}
