<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\Gateway\Extension;

use Jsm\Component\Jsm\Administrator\Payment\CollectGatewaysEvent;
use Jsm\Plugin\JsmPayment\Gateway\Gateway\GatewayFactory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Offers the configurable online payment gateway to JSM. Its settings live in this plugin's parameters, never in the component. */
final class Gateway extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    /** @return array<string, string> */
    public static function getSubscribedEvents(): array
    {
        return [CollectGatewaysEvent::NAME => 'onJsmPaymentGateways'];
    }

    public function onJsmPaymentGateways(CollectGatewaysEvent $event): void
    {
        $event->addGateway(GatewayFactory::create($this->params->toArray()));
    }
}
