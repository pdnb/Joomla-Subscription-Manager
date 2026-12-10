<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\Gateway\Gateway;

use Jsm\Component\Jsm\Administrator\Payment\HttpClient;
use Jsm\Component\Jsm\Administrator\Payment\JoomlaHttpClient;
use Jsm\Component\Jsm\Administrator\Payment\PaymentGatewayInterface;

/**
 * Picks the provider adapter configured in the plugin. Only providers whose API has been implemented from
 * their official documentation are listed; adding one means a new adapter class here (see PAYMENT_INTEGRATION.md).
 */
final class GatewayFactory
{
    public const PROVIDERS = ['stripe' => StripeCheckoutGateway::class];

    /** @param array<string, mixed> $params */
    public static function create(array $params, ?HttpClient $http = null): PaymentGatewayInterface
    {
        $http ??= new JoomlaHttpClient();

        return match ((string) ($params['provider'] ?? 'stripe')) {
            'stripe' => new StripeCheckoutGateway($params, $http),
            default  => new UnconfiguredGateway((string) ($params['provider'] ?? '')),
        };
    }
}
