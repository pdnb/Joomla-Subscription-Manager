<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

/**
 * Contract every jsmpayment plugin implements. Gateways talk to providers; they never change JSM data.
 * PaymentService owns state: it trusts a gateway's answer only after checking reference, amount and currency.
 *
 * - createPayment(): prepare the payer's next step (hosted-checkout redirect, transfer instructions, QR).
 * - verifyPayment(): ask the provider for the authoritative status. Manual methods return Manual.
 * - handleWebhook(): authenticate a provider notification (signature, timestamp) and parse it. It must throw
 *   WebhookRejectedException for anything not proven authentic.
 * - refund(): ask the provider to refund. Manual methods throw GatewayException (refunds are recorded offline).
 */
interface PaymentGatewayInterface
{
    /** The plugin element, e.g. "bank"; equals #__jsm_payment_methods.plugin and #__jsm_payments.provider. */
    public function getName(): string;

    public function capabilities(): GatewayCapabilities;

    /** @return list<string> language keys describing missing configuration; empty when ready to take payments */
    public function configurationErrors(): array;

    /** @throws GatewayException */
    public function createPayment(PaymentContext $payment): PaymentInstruction;

    /** @throws GatewayException */
    public function verifyPayment(PaymentContext $payment): VerificationResult;

    /** @throws WebhookRejectedException|GatewayException */
    public function handleWebhook(WebhookRequest $request): WebhookEvent;

    /** @throws GatewayException */
    public function refund(RefundRequest $refund): RefundResult;
}
