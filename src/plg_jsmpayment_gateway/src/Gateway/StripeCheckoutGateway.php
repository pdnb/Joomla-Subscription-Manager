<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\Gateway\Gateway;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Payment\GatewayCapabilities;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\HttpClient;
use Jsm\Component\Jsm\Administrator\Payment\PaymentContext;
use Jsm\Component\Jsm\Administrator\Payment\PaymentGatewayInterface;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\RefundRequest;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Payment\VerificationResult;
use Jsm\Component\Jsm\Administrator\Payment\WebhookEvent;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRejectedException;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;

/**
 * Stripe Checkout (hosted payment page), implemented from Stripe's API reference with plain HTTPS:
 *
 * - POST /v1/checkout/sessions (form-encoded, mode=payment, one price_data line item, client_reference_id,
 *   metadata, expires_at 30 min - 24 h) with an Idempotency-Key header; the payer is redirected to session.url.
 * - GET /v1/checkout/sessions/{id}: status open|complete|expired, payment_status paid|unpaid|no_payment_required,
 *   amount_total (smallest unit), currency (lower case), client_reference_id, payment_intent, livemode.
 * - POST /v1/refunds with payment_intent and amount; refund status pending|requires_action|succeeded|failed|canceled.
 * - Webhooks: "Stripe-Signature: t=...,v1=..." where v1 = hex HMAC-SHA256(endpoint secret, t + "." + raw body);
 *   any v1 may match (secret rolling), v0 is ignored, and the timestamp must be within 5 minutes.
 *
 * Card data never touches this site: the payer enters it on Stripe's page. Only the session id, PaymentIntent
 * id and sanitised status fields are stored.
 */
final class StripeCheckoutGateway implements PaymentGatewayInterface
{
    public const API = 'https://api.stripe.com/v1';

    /** Webhook timestamp tolerance (Stripe libraries' default). */
    public const TOLERANCE_SECONDS = 300;

    /**
     * JSM amounts have two decimals, so only two-decimal currencies are offered (Stripe's zero- and three-decimal
     * currencies use other smallest units).
     */
    public const CURRENCIES = ['THB', 'USD', 'EUR', 'GBP', 'SGD', 'AUD', 'CAD', 'NZD', 'HKD', 'MYR', 'CHF', 'DKK', 'NOK', 'SEK'];

    private const PAYMENT_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    /** @param array<string, mixed> $params plugin parameters */
    public function __construct(private readonly array $params, private readonly HttpClient $http)
    {
    }

    public function getName(): string
    {
        return 'gateway';
    }

    public function capabilities(): GatewayCapabilities
    {
        return new GatewayCapabilities(false, true, false, true, false, $this->currencies());
    }

    public function configurationErrors(): array
    {
        $errors = [];
        $key    = $this->secretKey();
        $live   = $this->isLive();

        if (!preg_match($live ? '/^(sk|rk)_live_[A-Za-z0-9]+$/' : '/^(sk|rk)_test_[A-Za-z0-9]+$/', $key)) {
            $errors[] = 'PLG_JSMPAYMENT_GATEWAY_ERR_SECRET_KEY';
        }

        if (!preg_match('/^whsec_[A-Za-z0-9]+$/', $this->webhookSecret())) {
            $errors[] = 'PLG_JSMPAYMENT_GATEWAY_ERR_WEBHOOK_SECRET';
        }

        if ($this->currencies() === []) {
            $errors[] = 'PLG_JSMPAYMENT_GATEWAY_ERR_CURRENCIES';
        }

        return $errors;
    }

    public function createPayment(PaymentContext $payment): PaymentInstruction
    {
        $this->assertConfigured();

        if ($payment->returnUrl === null || $payment->cancelUrl === null) {
            throw new GatewayException('Return and cancel URLs are required');
        }

        // Stripe accepts 30 minutes to 24 hours.
        $minutes = max(30, min(1440, (int) ($this->params['session_minutes'] ?? 60)));
        $expires = $payment->now->modify('+' . $minutes . ' minutes');

        if ($expires > $payment->latestExpiry) {
            $expires = $payment->latestExpiry;
        }

        $fields = [
            'mode'                => 'payment',
            'line_items'          => [[
                'price_data' => [
                    'currency'     => strtolower($payment->amount->currency),
                    'unit_amount'  => $payment->amount->minor,
                    'product_data' => ['name' => mb_substr($payment->description, 0, 250)],
                ],
                'quantity'   => 1,
            ]],
            'success_url'         => $payment->returnUrl,
            'cancel_url'          => $payment->cancelUrl,
            'client_reference_id' => $payment->paymentNumber,
            'metadata'            => ['payment_number' => $payment->paymentNumber, 'order_number' => $payment->orderNumber],
            'payment_intent_data' => ['metadata' => ['payment_number' => $payment->paymentNumber, 'order_number' => $payment->orderNumber]],
            'expires_at'          => $expires->getTimestamp(),
        ];

        if ($payment->payerEmail !== null && filter_var($payment->payerEmail, FILTER_VALIDATE_EMAIL)) {
            $fields['customer_email'] = $payment->payerEmail;
        }

        $types = $this->paymentMethodTypes();

        if ($types !== []) {
            $fields['allowed_payment_method_types'] = $types;
        }

        $session = $this->call('POST', '/checkout/sessions', $fields, $payment->idempotencyKey);
        $id      = (string) ($session['id'] ?? '');
        $url     = (string) ($session['url'] ?? '');

        if (!preg_match('/^cs_[A-Za-z0-9_]+$/', $id) || !str_starts_with($url, 'https://')) {
            throw new GatewayException('Stripe returned an unexpected Checkout Session');
        }

        $this->assertMode($session);

        return new PaymentInstruction(
            PaymentInstruction::REDIRECT,
            $id,
            $url,
            isset($session['expires_at']) ? (new \DateTimeImmutable('@' . (int) $session['expires_at'])) : $expires,
            [],
            self::summary($session)
        );
    }

    public function verifyPayment(PaymentContext $payment): VerificationResult
    {
        $this->assertConfigured();

        $id = (string) $payment->providerReference;

        if (!preg_match('/^cs_[A-Za-z0-9_]+$/', $id)) {
            throw new GatewayException('Payment has no Checkout Session id');
        }

        $session = $this->call('GET', '/checkout/sessions/' . $id);
        $this->assertMode($session);

        $status        = (string) ($session['status'] ?? '');
        $paymentStatus = (string) ($session['payment_status'] ?? '');
        $amount        = isset($session['amount_total'], $session['currency']) && \is_int($session['amount_total'])
            ? Money::ofMinor($session['amount_total'], strtoupper((string) $session['currency']))
            : null;
        $intent = \is_string($session['payment_intent'] ?? null) ? $session['payment_intent'] : null;

        $outcome = match (true) {
            $paymentStatus === 'paid'                => VerificationOutcome::Paid,
            $status === 'expired'                    => VerificationOutcome::Expired,
            $paymentStatus === 'no_payment_required' => VerificationOutcome::Failed,
            default                                  => VerificationOutcome::Pending,
        };

        return new VerificationResult(
            $outcome,
            (string) ($session['id'] ?? ''),
            $amount,
            $intent,
            \is_string($session['client_reference_id'] ?? null) ? $session['client_reference_id'] : null,
            self::summary($session),
            $outcome === VerificationOutcome::Failed ? 'Stripe reported no payment required' : null,
            $status === 'open' && \is_string($session['url'] ?? null) ? $session['url'] : null
        );
    }

    public function handleWebhook(WebhookRequest $request): WebhookEvent
    {
        if ($this->configurationErrors() !== []) {
            throw new WebhookRejectedException('gateway not configured');
        }

        self::verifySignature($request->rawBody, (string) $request->header('Stripe-Signature'), $this->webhookSecret(), $request->receivedAt->getTimestamp());

        $event = json_decode($request->rawBody, true);

        if (!\is_array($event) || !\is_string($event['id'] ?? null) || !\is_string($event['type'] ?? null) || !\is_array($event['data']['object'] ?? null)) {
            throw new WebhookRejectedException('malformed event');
        }

        if (($event['livemode'] ?? null) !== $this->isLive()) {
            throw new WebhookRejectedException('event mode does not match the configured mode');
        }

        $object = $event['data']['object'];
        $type   = $event['type'];

        if (\in_array($type, self::PAYMENT_EVENTS, true) && \is_string($object['id'] ?? null)) {
            return new WebhookEvent($event['id'], $type, WebhookEvent::KIND_PAYMENT, $object['id']);
        }

        if (str_starts_with($type, 'refund.') && ($object['object'] ?? null) === 'refund' && \is_string($object['id'] ?? null)) {
            return new WebhookEvent($event['id'], $type, WebhookEvent::KIND_REFUND, $object['id'], self::refundResult($object));
        }

        return new WebhookEvent($event['id'], $type, WebhookEvent::KIND_IGNORED);
    }

    public function refund(RefundRequest $refund): RefundResult
    {
        $this->assertConfigured();

        if ($refund->chargeReference === null || !preg_match('/^pi_[A-Za-z0-9_]+$/', $refund->chargeReference)) {
            throw new GatewayException('No Stripe PaymentIntent recorded for this payment');
        }

        $result = $this->call('POST', '/refunds', [
            'payment_intent' => $refund->chargeReference,
            'amount'         => $refund->amount->minor,
            'reason'         => 'requested_by_customer',
            'metadata'       => ['payment_number' => $refund->paymentNumber, 'jsm_transaction' => (string) $refund->transactionId],
        ], $refund->idempotencyKey);

        return self::refundResult($result);
    }

    /**
     * Verifies a Stripe-Signature header against the raw body.
     *
     * @throws WebhookRejectedException
     */
    public static function verifySignature(string $rawBody, string $header, string $secret, int $now, int $tolerance = self::TOLERANCE_SECONDS): void
    {
        $timestamp  = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (\count($pair) !== 2) {
                continue;
            }

            if ($pair[0] === 't' && ctype_digit($pair[1])) {
                $timestamp = (int) $pair[1];
            } elseif ($pair[0] === 'v1') {
                $signatures[] = $pair[1];
            }
        }

        if ($timestamp === null || $signatures === [] || $secret === '') {
            throw new WebhookRejectedException('missing signature');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        $valid    = false;

        foreach ($signatures as $signature) {
            $valid = hash_equals($expected, $signature) || $valid;
        }

        if (!$valid) {
            throw new WebhookRejectedException('invalid signature');
        }

        if ($tolerance <= 0 || abs($now - $timestamp) > $tolerance) {
            throw new WebhookRejectedException('timestamp outside tolerance');
        }
    }

    /** @param array<string, mixed> $refund */
    private static function refundResult(array $refund): RefundResult
    {
        $status = match ((string) ($refund['status'] ?? '')) {
            'succeeded'                  => RefundResult::SUCCEEDED,
            'failed', 'canceled'         => RefundResult::FAILED,
            default                      => RefundResult::PENDING,
        };

        $amount = \is_int($refund['amount'] ?? null) && \is_string($refund['currency'] ?? null)
            ? Money::ofMinor($refund['amount'], strtoupper($refund['currency']))
            : null;

        return new RefundResult(
            $status,
            \is_string($refund['id'] ?? null) ? $refund['id'] : null,
            $amount,
            array_intersect_key($refund, array_flip(['id', 'object', 'status', 'amount', 'currency', 'payment_intent', 'failure_reason', 'pending_reason'])),
            \is_string($refund['failure_reason'] ?? null) ? $refund['failure_reason'] : null
        );
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, array $fields = [], ?string $idempotencyKey = null): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->secretKey(),
            'Accept'        => 'application/json',
        ];

        $version = trim((string) ($this->params['api_version'] ?? ''));

        if ($version !== '' && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}(\.[a-z]+)?$/', $version)) {
            $headers['Stripe-Version'] = $version;
        }

        $body = null;

        if ($method === 'POST') {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $body                    = http_build_query($fields, '', '&', PHP_QUERY_RFC1738);

            if ($idempotencyKey !== null) {
                $headers['Idempotency-Key'] = mb_substr($idempotencyKey, 0, 255);
            }
        }

        $response = $this->http->request($method, self::API . $path, $headers, $body);
        $data     = json_decode($response['body'], true);

        if (!\is_array($data)) {
            throw new GatewayException('Stripe returned HTTP ' . $response['status'] . ' without JSON');
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $message = \is_array($data['error'] ?? null) ? (string) ($data['error']['message'] ?? $data['error']['type'] ?? '') : '';

            throw new GatewayException('Stripe HTTP ' . $response['status'] . ($message !== '' ? ': ' . mb_substr($message, 0, 300) : ''));
        }

        return $data;
    }

    /** @param array<string, mixed> $object */
    private function assertMode(array $object): void
    {
        if (\array_key_exists('livemode', $object) && $object['livemode'] !== $this->isLive()) {
            throw new GatewayException('Stripe object mode does not match the configured mode');
        }
    }

    private function assertConfigured(): void
    {
        if ($this->configurationErrors() !== []) {
            throw new GatewayException('Payment gateway is not configured');
        }
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed> stored fields only (no customer details)
     */
    private static function summary(array $session): array
    {
        return array_intersect_key($session, array_flip(['id', 'object', 'status', 'payment_status', 'amount_total', 'currency', 'client_reference_id', 'payment_intent', 'livemode', 'expires_at']));
    }

    private function isLive(): bool
    {
        return ($this->params['mode'] ?? 'test') === 'live';
    }

    private function secretKey(): string
    {
        return trim((string) ($this->params['secret_key'] ?? ''));
    }

    private function webhookSecret(): string
    {
        return trim((string) ($this->params['webhook_secret'] ?? ''));
    }

    /** @return list<string> */
    private function currencies(): array
    {
        $configured = array_map(static fn (string $c): string => strtoupper(trim($c)), explode(',', (string) ($this->params['currencies'] ?? 'THB')));

        return array_values(array_intersect($configured, self::CURRENCIES));
    }

    /** @return list<string> */
    private function paymentMethodTypes(): array
    {
        $types = array_map('trim', explode(',', strtolower((string) ($this->params['payment_method_types'] ?? ''))));

        return array_values(array_filter($types, static fn (string $t): bool => (bool) preg_match('/^[a-z_]{2,40}$/', $t)));
    }
}
