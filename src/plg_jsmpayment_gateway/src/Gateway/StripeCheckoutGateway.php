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
use Jsm\Component\Jsm\Administrator\Payment\ChargeResult;
use Jsm\Component\Jsm\Administrator\Payment\ChargeStatus;
use Jsm\Component\Jsm\Administrator\Payment\RecurringGatewayInterface;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Payment\SavedMethodCharge;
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
 * - Saving for automatic renewal (option "Save payment methods"): the session also gets
 *   payment_intent_data[setup_future_usage]=off_session and customer_creation=always; after payment the session
 *   (GET with expand[]=payment_intent) gives `customer` and payment_intent.payment_method. JSM stores only
 *   "<customer id>|<payment method id>".
 * - Renewal charge: POST /v1/payment_intents with amount, currency, customer, payment_method, off_session=true,
 *   confirm=true, metadata and an Idempotency-Key (Stripe replays the first answer for a repeated key). Status
 *   succeeded|processing|requires_action|…; a decline is HTTP 4xx with error.type=card_error, error.code
 *   (card_declined, authentication_required, …), error.decline_code and error.payment_intent.
 * - GET /v1/payment_intents/{id} verifies renewal charges; webhooks payment_intent.succeeded / payment_failed /
 *   processing / canceled trigger that check.
 * - Webhooks: "Stripe-Signature: t=...,v1=..." where v1 = hex HMAC-SHA256(endpoint secret, t + "." + raw body);
 *   any v1 may match (secret rolling), v0 is ignored, and the timestamp must be within 5 minutes.
 *
 * Card data never touches this site: the payer enters it on Stripe's page. Only the session id, PaymentIntent
 * id and sanitised status fields are stored.
 */
final class StripeCheckoutGateway implements PaymentGatewayInterface, RecurringGatewayInterface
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
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'payment_intent.processing',
        'payment_intent.canceled',
    ];

    /**
     * Decline codes after which retrying the same card cannot help (docs.stripe.com/declines/codes: the card is
     * expired, lost, stolen, closed, unsupported or flagged). Other declines (insufficient_funds, generic_decline,
     * do_not_honor, processing_error, issuer_not_available, …) are retried on the configured schedule.
     */
    private const PERMANENT_CODES = [
        'expired_card', 'incorrect_number', 'invalid_number', 'invalid_account', 'lost_card', 'stolen_card', 'pickup_card',
        'restricted_card', 'fraudulent', 'merchant_blacklist', 'card_not_supported', 'currency_not_supported',
        'new_account_information_available', 'revocation_of_all_authorizations', 'revocation_of_authorization',
        'stop_payment_order', 'transaction_not_allowed', 'security_violation', 'authentication_required',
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
        return new GatewayCapabilities(false, true, $this->savesMethods(), true, false, $this->currencies());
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

        if ($payment->saveForRenewal && $this->savesMethods()) {
            $fields['payment_intent_data']['setup_future_usage'] = 'off_session';
            $fields['customer_creation']                         = 'always';
        }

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

        if (preg_match('/^pi_[A-Za-z0-9_]+$/', $id)) {
            return $this->verifyIntent($id);
        }

        if (!preg_match('/^cs_[A-Za-z0-9_]+$/', $id)) {
            throw new GatewayException('Payment has no Checkout Session id');
        }

        $session = $this->call('GET', '/checkout/sessions/' . $id . ($this->savesMethods() ? '?expand%5B%5D=payment_intent' : ''));
        $this->assertMode($session);
        $expanded = \is_array($session['payment_intent'] ?? null) ? $session['payment_intent'] : null;

        if ($expanded !== null) {
            $session['payment_intent'] = \is_string($expanded['id'] ?? null) ? $expanded['id'] : null;
        }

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
            $status === 'open' && \is_string($session['url'] ?? null) ? $session['url'] : null,
            $outcome === VerificationOutcome::Paid ? self::savedReference($session['customer'] ?? null, $expanded['payment_method'] ?? null) : null
        );
    }

    public function chargeSaved(SavedMethodCharge $charge): ChargeResult
    {
        $this->assertConfigured();

        if (!$this->savesMethods()) {
            throw new GatewayException('Saving payment methods is not enabled');
        }

        $parts = explode('|', $charge->savedMethodReference);

        if (\count($parts) !== 2 || self::savedReference($parts[0], $parts[1]) === null) {
            return new ChargeResult(ChargeStatus::Failed, null, null, null, false, 'invalid_saved_method', 'Stored payment method reference is invalid');
        }

        $response = $this->request('POST', '/payment_intents', [
            'amount'         => $charge->amount->minor,
            'currency'       => strtolower($charge->amount->currency),
            'customer'       => $parts[0],
            'payment_method' => $parts[1],
            'off_session'    => 'true',
            'confirm'        => 'true',
            'description'    => mb_substr($charge->description, 0, 250),
            'metadata'       => ['payment_number' => $charge->paymentNumber, 'order_number' => $charge->orderNumber, 'jsm_renewal' => '1'],
        ], $charge->idempotencyKey);
        $data = $response['data'];

        if ($response['status'] >= 200 && $response['status'] < 300) {
            $this->assertMode($data);

            return self::chargeFromIntent($data);
        }

        $error = \is_array($data['error'] ?? null) ? $data['error'] : [];

        // Declines and authentication requests are answers about the card; anything else has an unknown outcome.
        if (($error['type'] ?? null) !== 'card_error') {
            throw new GatewayException('Stripe HTTP ' . $response['status'] . (\is_string($error['message'] ?? null) ? ': ' . mb_substr($error['message'], 0, 300) : ''));
        }

        $intent  = \is_array($error['payment_intent'] ?? null) ? $error['payment_intent'] : [];
        $code    = \is_string($error['decline_code'] ?? null) ? $error['decline_code'] : (\is_string($error['code'] ?? null) ? $error['code'] : 'card_error');
        $action  = $code === 'authentication_required' || ($error['code'] ?? null) === 'authentication_required' || ($intent['status'] ?? null) === 'requires_action';
        $summary = array_intersect_key($error, array_flip(['type', 'code', 'decline_code', 'message']));

        if ($intent !== []) {
            $summary['payment_intent'] = self::intentSummary($intent);
        }

        return new ChargeResult(
            $action ? ChargeStatus::RequiresAction : ChargeStatus::Failed,
            \is_string($intent['id'] ?? null) ? $intent['id'] : null,
            null,
            $charge->paymentNumber,
            !$action && !\in_array($code, self::PERMANENT_CODES, true) && !\in_array($error['code'] ?? null, self::PERMANENT_CODES, true),
            mb_substr($code, 0, 64),
            \is_string($error['message'] ?? null) ? mb_substr($error['message'], 0, 300) : null,
            $summary
        );
    }

    /** A renewal charge made with chargeSaved(), checked again by its PaymentIntent id. */
    private function verifyIntent(string $id): VerificationResult
    {
        $intent = $this->call('GET', '/payment_intents/' . $id);
        $this->assertMode($intent);
        $charge = self::chargeFromIntent($intent);

        $outcome = match (true) {
            $charge->status === ChargeStatus::Succeeded                     => VerificationOutcome::Paid,
            ($intent['status'] ?? null) === 'canceled'                      => VerificationOutcome::Failed,
            ($intent['status'] ?? null) === 'requires_payment_method'       => VerificationOutcome::Failed,
            default                                                         => VerificationOutcome::Pending,
        };

        return new VerificationResult(
            $outcome,
            (string) ($intent['id'] ?? ''),
            $charge->amount,
            (string) ($intent['id'] ?? ''),
            $charge->clientReference,
            self::intentSummary($intent),
            $outcome === VerificationOutcome::Failed ? 'Stripe reported the renewal charge ' . (string) ($intent['status'] ?? 'failed') : null
        );
    }

    /** @param array<string, mixed> $intent */
    private static function chargeFromIntent(array $intent): ChargeResult
    {
        $status = (string) ($intent['status'] ?? '');
        $amount = $status === 'succeeded' && \is_int($intent['amount_received'] ?? null) && \is_string($intent['currency'] ?? null)
            ? Money::ofMinor($intent['amount_received'], strtoupper($intent['currency']))
            : null;
        $client = \is_array($intent['metadata'] ?? null) && \is_string($intent['metadata']['payment_number'] ?? null) ? $intent['metadata']['payment_number'] : null;

        $mapped = match ($status) {
            'succeeded'       => ChargeStatus::Succeeded,
            'processing'      => ChargeStatus::Processing,
            'requires_action' => ChargeStatus::RequiresAction,
            default           => ChargeStatus::Failed,
        };

        return new ChargeResult(
            $mapped,
            \is_string($intent['id'] ?? null) ? $intent['id'] : null,
            $amount,
            $client,
            false,
            $mapped === ChargeStatus::Failed ? mb_substr('intent_' . ($status ?: 'unknown'), 0, 64) : null,
            null,
            self::intentSummary($intent)
        );
    }

    /**
     * @param array<string, mixed> $intent
     * @return array<string, mixed>
     */
    private static function intentSummary(array $intent): array
    {
        return array_intersect_key($intent, array_flip(['id', 'object', 'status', 'amount', 'amount_received', 'currency', 'livemode', 'latest_charge']));
    }

    /** "<customer>|<payment method>" when both look like Stripe ids, else null. */
    private static function savedReference(mixed $customer, mixed $method): ?string
    {
        $id = '/^[a-z]{2,8}_[A-Za-z0-9]{6,80}$/';

        if (!\is_string($customer) || !\is_string($method) || !preg_match($id, $customer) || !preg_match($id, $method)) {
            return null;
        }

        return $customer . '|' . $method;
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
            $client = ($object['object'] ?? null) === 'payment_intent' && \is_array($object['metadata'] ?? null) && \is_string($object['metadata']['payment_number'] ?? null)
                ? $object['metadata']['payment_number']
                : null;

            return new WebhookEvent($event['id'], $type, WebhookEvent::KIND_PAYMENT, $object['id'], null, $client);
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
        $response = $this->request($method, $path, $fields, $idempotencyKey);
        $data     = $response['data'];

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $message = \is_array($data['error'] ?? null) ? (string) ($data['error']['message'] ?? $data['error']['type'] ?? '') : '';

            throw new GatewayException('Stripe HTTP ' . $response['status'] . ($message !== '' ? ': ' . mb_substr($message, 0, 300) : ''));
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{status: int, data: array<string, mixed>}
     */
    private function request(string $method, string $path, array $fields = [], ?string $idempotencyKey = null): array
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

        return ['status' => (int) $response['status'], 'data' => $data];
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

    private function savesMethods(): bool
    {
        return (int) ($this->params['save_payment_methods'] ?? 0) === 1;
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
