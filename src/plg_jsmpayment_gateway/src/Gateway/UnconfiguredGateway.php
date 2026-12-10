<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\Gateway\Gateway;

use Jsm\Component\Jsm\Administrator\Payment\GatewayCapabilities;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\PaymentContext;
use Jsm\Component\Jsm\Administrator\Payment\PaymentGatewayInterface;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\RefundRequest;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Payment\VerificationResult;
use Jsm\Component\Jsm\Administrator\Payment\WebhookEvent;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRejectedException;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;

/** Stands in for an unknown provider setting: never usable, never confirms anything. */
final class UnconfiguredGateway implements PaymentGatewayInterface
{
    public function __construct(private readonly string $provider)
    {
    }

    public function getName(): string
    {
        return 'gateway';
    }

    public function capabilities(): GatewayCapabilities
    {
        return new GatewayCapabilities(false, false, false, true, false, []);
    }

    public function configurationErrors(): array
    {
        return ['PLG_JSMPAYMENT_GATEWAY_ERR_PROVIDER'];
    }

    public function createPayment(PaymentContext $payment): PaymentInstruction
    {
        throw new GatewayException('Unknown payment provider ' . $this->provider);
    }

    public function verifyPayment(PaymentContext $payment): VerificationResult
    {
        throw new GatewayException('Unknown payment provider ' . $this->provider);
    }

    public function handleWebhook(WebhookRequest $request): WebhookEvent
    {
        throw new WebhookRejectedException('Unknown payment provider');
    }

    public function refund(RefundRequest $refund): RefundResult
    {
        throw new GatewayException('Unknown payment provider ' . $this->provider);
    }
}
