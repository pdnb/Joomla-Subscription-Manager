<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\TwoCTwoP\Gateway;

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
 * 2C2P Payment Gateway (PGW) Redirect API, implemented from developer.2c2p.com with plain HTTPS:
 *
 * - Requests and answers are JSON {"payload": "<JWT>"}; the JWT is HS256-signed with the merchant secret key.
 * - POST /payment/<version>/paymentToken with merchantID, invoiceNo (alphanumeric, at most 20 characters for QR
 *   payments), description, amount, currencyCode, frontendReturnUrl, backendReturnUrl, optional paymentChannel,
 *   locale and userDefined1-5. The answer carries respCode ("0000" = token created), webPaymentUrl and paymentToken;
 *   the payer is redirected to webPaymentUrl. paymentExpiry is not sent, because the docs give no timezone for it:
 *   2C2P's default window of 20 minutes applies.
 * - POST /payment/<version>/paymentInquiry with merchantID and invoiceNo gives the transaction status: respCode,
 *   amount, currencyCode, tranRef, referenceNo, approvalCode, channelCode, transactionDateTime, userDefined1-5.
 * - The backend notification (backendReturnUrl) is a POST of {"payload": "<JWT>"} with the same fields; it only
 *   triggers an inquiry, its own data is never applied.
 * - The frontend return is a cross-site form POST (paymentResponse, base64 JSON, unsigned). JSM ignores its body
 *   and sends the payer through the public return bounce (capability postReturn).
 *
 * 2C2P refunds use a separate Payment Maintenance API signed with certificates. JSM does not call it: the refund is
 * made in the 2C2P merchant portal and recorded in JSM with its reference. Card data never touches this site.
 */
final class TwoCTwoPGateway implements PaymentGatewayInterface
{
    public const NAME = 'twoctwop';

    public const HOSTS = ['sandbox' => 'https://sandbox-pgw.2c2p.com', 'production' => 'https://pgw.2c2p.com'];

    public const VERSIONS = ['4.3', '4.5'];

    /** JSM amounts have two decimals, so only two-decimal currencies 2C2P processes are offered. */
    public const CURRENCIES = ['THB', 'USD', 'EUR', 'GBP', 'SGD', 'MYR', 'PHP', 'HKD', 'AUD', 'NZD', 'CAD', 'CHF', 'CNY'];

    /** 2C2P's default payment window when paymentExpiry is not sent. */
    public const WINDOW_MINUTES = 20;

    /** Time after the window before an unpaid or declined payment is closed (late bank and QR confirmations). */
    public const GRACE_MINUTES = 15;

    public const CHANNELS = ['CC', 'IPP', 'APM', 'QR', 'GCARD', 'PPP', 'DPAY', 'IMBANK', 'WEBPAY', 'EWALLET', 'OTCTR', 'SSM'];

    private const PENDING = ['0001', '2001', '0004', '1001'];

    private const CANCELLED = ['0003', '4080'];

    private const EXPIRED = ['5009'];

    /** System errors: the status is unknown, so the check is retried later. */
    private const UNKNOWN = ['0999'];

    /** @param array<string, mixed> $params plugin parameters */
    public function __construct(private readonly array $params, private readonly HttpClient $http, private readonly ?string $notifyUrl = null)
    {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function capabilities(): GatewayCapabilities
    {
        return new GatewayCapabilities(false, false, false, true, false, $this->currencies(), true);
    }

    public function configurationErrors(): array
    {
        $errors = [];

        if (!preg_match('/^[A-Za-z0-9]{1,25}$/', $this->merchantId())) {
            $errors[] = 'PLG_JSMPAYMENT_TWOCTWOP_ERR_MERCHANT_ID';
        }

        if (\strlen($this->secretKey()) < 16) {
            $errors[] = 'PLG_JSMPAYMENT_TWOCTWOP_ERR_SECRET_KEY';
        }

        if ($this->currencies() === []) {
            $errors[] = 'PLG_JSMPAYMENT_TWOCTWOP_ERR_CURRENCIES';
        }

        return $errors;
    }

    /**
     * The 2C2P invoice number of a JSM payment number: "<prefix>-P261211-AB12CD34" becomes "P261211AB12CD34".
     * 2C2P takes letters and digits only (at most 20 for QR payments); the prefix is dropped to fit.
     */
    public static function invoiceNo(string $paymentNumber): string
    {
        $pos     = strrpos($paymentNumber, '-P');
        $tail    = $pos === false ? $paymentNumber : substr($paymentNumber, $pos + 1);
        $invoice = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $tail));

        return substr($invoice, -20);
    }

    public function createPayment(PaymentContext $payment): PaymentInstruction
    {
        $this->assertConfigured();

        if ($payment->returnUrl === null) {
            throw new GatewayException('A return URL is required');
        }

        $invoice = self::invoiceNo($payment->paymentNumber);
        $request = [
            'merchantID'        => $this->merchantId(),
            'invoiceNo'         => $invoice,
            'description'       => self::description($payment->description),
            'amount'            => (float) $payment->amount->toDecimal(),
            'currencyCode'      => $payment->amount->currency,
            'frontendReturnUrl' => $payment->returnUrl,
            'userDefined1'      => mb_substr($payment->paymentNumber, 0, 150),
            'userDefined2'      => mb_substr($payment->orderNumber, 0, 150),
        ];

        if ($this->notifyUrl !== null) {
            $request['backendReturnUrl'] = $this->notifyUrl;
        }

        $channels = $this->channels();

        if ($channels !== []) {
            $request['paymentChannel'] = $channels;
        }

        $locale = (string) ($this->params['locale'] ?? '');

        if (\in_array($locale, ['th', 'en'], true)) {
            $request['locale'] = $locale;
        }

        $answer = $this->call('paymentToken', $request);
        $code   = (string) ($answer['respCode'] ?? '');
        $url    = (string) ($answer['webPaymentUrl'] ?? '');

        if ($code !== '0000') {
            throw new GatewayException('2C2P paymentToken respCode ' . $code . ': ' . mb_substr((string) ($answer['respDesc'] ?? ''), 0, 200));
        }

        if (!str_starts_with($url, 'https://')) {
            throw new GatewayException('2C2P returned no HTTPS payment URL');
        }

        $expires = $payment->now->modify('+' . self::WINDOW_MINUTES . ' minutes');

        return new PaymentInstruction(
            PaymentInstruction::REDIRECT,
            $invoice,
            $url,
            $expires < $payment->latestExpiry ? $expires : $payment->latestExpiry,
            [],
            ['respCode' => $code, 'respDesc' => (string) ($answer['respDesc'] ?? ''), 'invoiceNo' => $invoice]
        );
    }

    public function verifyPayment(PaymentContext $payment): VerificationResult
    {
        $this->assertConfigured();

        $invoice = self::invoiceNo($payment->paymentNumber);

        if ($payment->providerReference === null || !hash_equals($invoice, $payment->providerReference)) {
            throw new GatewayException('Payment has no matching 2C2P invoice number');
        }

        $answer = $this->call('paymentInquiry', ['merchantID' => $this->merchantId(), 'invoiceNo' => $invoice]);
        $code   = (string) ($answer['respCode'] ?? '');

        if ($code === '' || \in_array($code, self::UNKNOWN, true)) {
            throw new GatewayException('2C2P inquiry gave no status (respCode ' . ($code ?: 'none') . ')');
        }

        if (isset($answer['merchantID']) && (string) $answer['merchantID'] !== $this->merchantId()) {
            throw new GatewayException('2C2P inquiry answered for another merchant');
        }

        if (isset($answer['invoiceNo']) && (string) $answer['invoiceNo'] !== $invoice) {
            throw new GatewayException('2C2P inquiry answered for another invoice');
        }

        $open    = $payment->expiresAt === null || $payment->now < $payment->expiresAt->modify('+' . self::GRACE_MINUTES . ' minutes');
        $outcome = match (true) {
            $code === '0000'                           => VerificationOutcome::Paid,
            \in_array($code, self::PENDING, true)      => VerificationOutcome::Pending,
            \in_array($code, self::CANCELLED, true)    => VerificationOutcome::Failed,
            \in_array($code, self::EXPIRED, true)      => VerificationOutcome::Expired,
            // Not paid yet, declined or unknown: the payer may still try again on 2C2P's page until the window ends.
            $open                                      => VerificationOutcome::Pending,
            $code === '2002'                           => VerificationOutcome::Expired,
            default                                    => VerificationOutcome::Failed,
        };

        $paid = $outcome === VerificationOutcome::Paid;

        return new VerificationResult(
            $outcome,
            $invoice,
            $paid ? self::amount($answer['amount'] ?? null, (string) ($answer['currencyCode'] ?? '')) : null,
            \is_string($answer['tranRef'] ?? null) && $answer['tranRef'] !== '' ? mb_substr($answer['tranRef'], 0, 191) : null,
            $payment->paymentNumber,
            self::summary($answer),
            \in_array($outcome, [VerificationOutcome::Failed, VerificationOutcome::Expired], true)
                ? mb_substr('2C2P ' . $code . ': ' . (string) ($answer['respDesc'] ?? ''), 0, 300)
                : null,
            $outcome === VerificationOutcome::Pending ? $payment->redirectUrl : null
        );
    }

    public function handleWebhook(WebhookRequest $request): WebhookEvent
    {
        if ($this->configurationErrors() !== []) {
            throw new WebhookRejectedException('gateway not configured');
        }

        $body = json_decode($request->rawBody, true);

        if (!\is_array($body) || !\is_string($body['payload'] ?? null)) {
            throw new WebhookRejectedException('malformed notification');
        }

        try {
            $data = Jwt::decode($body['payload'], $this->secretKey());
        } catch (\UnexpectedValueException $e) {
            throw new WebhookRejectedException('payload rejected: ' . $e->getMessage());
        }

        if ((string) ($data['merchantID'] ?? '') !== $this->merchantId()) {
            throw new WebhookRejectedException('notification for another merchant');
        }

        $invoice = (string) ($data['invoiceNo'] ?? '');

        if (!preg_match('/^[A-Za-z0-9]{1,50}$/', $invoice)) {
            throw new WebhookRejectedException('notification without a valid invoice number');
        }

        $code = (string) ($data['respCode'] ?? '');
        $id   = hash('sha256', $invoice . '|' . $code . '|' . (string) ($data['tranRef'] ?? ''));

        $client = \is_string($data['userDefined1'] ?? null) && $data['userDefined1'] !== '' ? mb_substr($data['userDefined1'], 0, 64) : null;

        return new WebhookEvent($id, 'payment.' . (preg_match('/^[0-9]{4}$/', $code) ? $code : 'unknown'), WebhookEvent::KIND_PAYMENT, $invoice, null, $client);
    }

    public function refund(RefundRequest $refund): RefundResult
    {
        throw new GatewayException('2C2P refunds are made in the merchant portal and recorded in JSM');
    }

    /**
     * An exact amount from 2C2P's decimal (number or string, up to five decimals) or null when it does not fit
     * two decimals, so a mismatch is reported instead of being rounded away.
     */
    public static function amount(mixed $value, string $currency): ?Money
    {
        if (\is_int($value)) {
            $value = (string) $value;
        } elseif (\is_float($value)) {
            $value = sprintf('%.5F', $value);
        }

        if (!\is_string($value) || !preg_match('/^(\d{1,13})(?:\.(\d{1,5}))?$/', trim($value), $m)) {
            return null;
        }

        $fraction = str_pad($m[2] ?? '', 5, '0');

        if (substr($fraction, 2) !== '000' || !preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }

        try {
            return Money::of($m[1] . '.' . substr($fraction, 0, 2), $currency);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** At most 250 characters after HTML encoding, as 2C2P requires. */
    private static function description(string $text): string
    {
        $text = trim($text) !== '' ? trim($text) : 'Subscription';

        for ($length = 250; $length > 0; $length -= 10) {
            $encoded = htmlspecialchars(mb_substr($text, 0, $length), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (mb_strlen($encoded) <= 250) {
                return $encoded;
            }
        }

        return 'Subscription';
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed> the verified answer payload
     */
    private function call(string $endpoint, array $request): array
    {
        $response = $this->http->request(
            'POST',
            $this->base() . '/' . $endpoint,
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            json_encode(['payload' => Jwt::encode($request, $this->secretKey())], JSON_THROW_ON_ERROR)
        );

        if ((int) $response['status'] < 200 || (int) $response['status'] >= 300) {
            throw new GatewayException('2C2P HTTP ' . (int) $response['status']);
        }

        $body = json_decode((string) $response['body'], true);

        if (!\is_array($body)) {
            throw new GatewayException('2C2P answered without JSON');
        }

        // Errors before authentication (bad merchant, malformed request) come back unsigned.
        if (!\is_string($body['payload'] ?? null)) {
            throw new GatewayException('2C2P error ' . mb_substr((string) ($body['respCode'] ?? '?'), 0, 10) . ': ' . mb_substr((string) ($body['respDesc'] ?? ''), 0, 200));
        }

        try {
            return Jwt::decode($body['payload'], $this->secretKey());
        } catch (\UnexpectedValueException $e) {
            throw new GatewayException('2C2P answer could not be verified: ' . $e->getMessage());
        }
    }

    private function base(): string
    {
        $version = (string) ($this->params['api_version'] ?? '4.3');

        return self::HOSTS[$this->isProduction() ? 'production' : 'sandbox'] . '/payment/'
            . (\in_array($version, self::VERSIONS, true) ? $version : '4.3');
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, mixed> stored fields only (no card or payer details)
     */
    private static function summary(array $answer): array
    {
        return array_intersect_key($answer, array_flip([
            'invoiceNo', 'amount', 'currencyCode', 'tranRef', 'referenceNo', 'approvalCode', 'channelCode', 'agentCode',
            'transactionDateTime', 'respCode', 'respDesc',
        ]));
    }

    private function assertConfigured(): void
    {
        if ($this->configurationErrors() !== []) {
            throw new GatewayException('2C2P is not configured');
        }
    }

    private function isProduction(): bool
    {
        return ($this->params['mode'] ?? 'sandbox') === 'production';
    }

    private function merchantId(): string
    {
        return trim((string) ($this->params['merchant_id'] ?? ''));
    }

    private function secretKey(): string
    {
        return trim((string) ($this->params['secret_key'] ?? ''));
    }

    /** @return list<string> */
    private function currencies(): array
    {
        $configured = array_map(static fn (string $c): string => strtoupper(trim($c)), explode(',', (string) ($this->params['currencies'] ?? 'THB')));

        return array_values(array_intersect($configured, self::CURRENCIES));
    }

    /** @return list<string> */
    private function channels(): array
    {
        $channels = array_map(static fn (string $c): string => strtoupper(trim($c)), explode(',', (string) ($this->params['payment_channels'] ?? '')));

        return array_values(array_unique(array_intersect($channels, self::CHANNELS)));
    }
}
