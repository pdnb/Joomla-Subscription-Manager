<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

use Joomla\Event\Event;

/** Dispatched as "onJsmPaymentGateways"; each enabled jsmpayment plugin adds its gateway. */
final class CollectGatewaysEvent extends Event
{
    public const NAME = 'onJsmPaymentGateways';

    /** @var array<string, PaymentGatewayInterface> */
    private array $gateways = [];

    public function __construct()
    {
        parent::__construct(self::NAME);
    }

    public function addGateway(PaymentGatewayInterface $gateway): void
    {
        $this->gateways[$gateway->getName()] = $gateway;
    }

    /** @return array<string, PaymentGatewayInterface> */
    public function gateways(): array
    {
        return $this->gateways;
    }
}
