<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\PromptPay\Gateway;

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

/**
 * PromptPay QR in documented manual verification mode.
 *
 * The QR is generated locally from the merchant's PromptPay id (mobile number, national/tax ID or e-wallet id)
 * with the exact amount due. A PromptPay id alone gives the merchant no API to learn that a transfer arrived,
 * so generating or scanning the QR never confirms anything: the payer uploads the transfer slip and a payment
 * officer approves it after checking the account. For automatic confirmation, use the Gateway plugin with a
 * provider that supports PromptPay (for example Stripe Checkout with PromptPay enabled).
 *
 * The QR is shown until the configured expiry; it carries no expiry itself, so the officer still checks that
 * the amount and date on the slip match the payment.
 */
final class PromptPayGateway implements PaymentGatewayInterface
{
    public const NAME = 'promptpay';

    /** @param array<string, mixed> $params plugin parameters */
    public function __construct(private readonly array $params)
    {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function capabilities(): GatewayCapabilities
    {
        return new GatewayCapabilities(true, false, false, false, true, ['THB']);
    }

    public function configurationErrors(): array
    {
        try {
            PromptPayPayload::digits((string) ($this->params['proxy_type'] ?? ''), (string) ($this->params['proxy_id'] ?? ''));
        } catch (\InvalidArgumentException) {
            return ['PLG_JSMPAYMENT_PROMPTPAY_ERR_PROXY'];
        }

        return trim((string) ($this->params['account_name'] ?? '')) === '' ? ['PLG_JSMPAYMENT_PROMPTPAY_ERR_ACCOUNT_NAME'] : [];
    }

    public function createPayment(PaymentContext $payment): PaymentInstruction
    {
        if ($this->configurationErrors() !== []) {
            throw new GatewayException('PromptPay is not configured');
        }

        try {
            $payload = PromptPayPayload::build((string) $this->params['proxy_type'], (string) $this->params['proxy_id'], $payment->amount);
        } catch (\InvalidArgumentException $e) {
            throw new GatewayException($e->getMessage());
        }

        $minutes = max(5, min(1440, (int) ($this->params['qr_expiry_minutes'] ?? 30)));

        return new PaymentInstruction(
            PaymentInstruction::QR,
            null,
            null,
            $payment->now->modify('+' . $minutes . ' minutes'),
            [
                'qr_payload'   => $payload,
                'account_name' => trim((string) $this->params['account_name']),
                'amount'       => $payment->amount->toDecimal(),
                'currency'     => $payment->amount->currency,
                'reference'    => $payment->paymentNumber,
            ]
        );
    }

    public function verifyPayment(PaymentContext $payment): VerificationResult
    {
        return VerificationResult::manual();
    }

    public function handleWebhook(WebhookRequest $request): WebhookEvent
    {
        throw new WebhookRejectedException('PromptPay manual mode has no provider notifications');
    }

    public function refund(RefundRequest $refund): RefundResult
    {
        throw new GatewayException('PromptPay refunds are made outside JSM and recorded by an administrator');
    }
}
