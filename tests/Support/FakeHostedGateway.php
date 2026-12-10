<?php

declare(strict_types=1);

namespace Jsm\Tests\Support;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Payment\GatewayCapabilities;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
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
 * A provider-confirmed (hosted checkout) gateway whose answers the test scripts. Webhooks are "signed" with
 * an X-Test-Signature header equal to HMAC-SHA256("secret", body).
 */
final class FakeHostedGateway implements PaymentGatewayInterface
{
    public const NAME = 'gateway';

    /** What verifyPayment reports: outcome plus optional overrides. */
    public VerificationOutcome $outcome = VerificationOutcome::Pending;
    public ?Money $reportedAmount       = null;
    public ?string $reportedReference   = null;
    public ?string $reportedClient      = null;
    public ?RefundResult $refundAnswer  = null;
    public bool $unreachable            = false;

    /** @var list<RefundRequest> */
    public array $refundRequests = [];

    private int $sessions = 0;

    public function getName(): string
    {
        return self::NAME;
    }

    public function capabilities(): GatewayCapabilities
    {
        return new GatewayCapabilities(false, true, false, true, false, ['THB']);
    }

    public function configurationErrors(): array
    {
        return [];
    }

    public function createPayment(PaymentContext $payment): PaymentInstruction
    {
        if ($this->unreachable) {
            throw new GatewayException('connection refused');
        }

        $id = 'cs_test_' . (++$this->sessions) . '_' . $payment->paymentId;

        return new PaymentInstruction(PaymentInstruction::REDIRECT, $id, 'https://pay.example.test/' . $id, $payment->now->modify('+1 hour'));
    }

    public function verifyPayment(PaymentContext $payment): VerificationResult
    {
        if ($this->unreachable) {
            throw new GatewayException('connection refused');
        }

        return new VerificationResult(
            $this->outcome,
            $this->reportedReference ?? $payment->providerReference,
            $this->reportedAmount ?? $payment->amount,
            'pi_' . $payment->paymentId,
            $this->reportedClient ?? $payment->paymentNumber,
            ['status' => $this->outcome->value],
            null,
            $this->outcome === VerificationOutcome::Pending ? 'https://pay.example.test/resume' : null
        );
    }

    public function handleWebhook(WebhookRequest $request): WebhookEvent
    {
        if (!hash_equals(hash_hmac('sha256', $request->rawBody, 'secret'), (string) $request->header('X-Test-Signature'))) {
            throw new WebhookRejectedException('invalid signature');
        }

        $data = json_decode($request->rawBody, true, 8, JSON_THROW_ON_ERROR);

        if ($data['kind'] === WebhookEvent::KIND_REFUND) {
            return new WebhookEvent($data['id'], 'refund.updated', WebhookEvent::KIND_REFUND, $data['ref'], new RefundResult($data['status'], $data['ref'], Money::of($data['amount'], 'THB')));
        }

        return new WebhookEvent($data['id'], 'payment', $data['kind'], $data['ref'] ?? null);
    }

    public function refund(RefundRequest $refund): RefundResult
    {
        $this->refundRequests[] = $refund;

        return $this->refundAnswer ?? new RefundResult(RefundResult::PENDING, 're_' . $refund->transactionId, $refund->amount);
    }

    /** @param array<string, string> $data */
    public static function signed(array $data, \DateTimeImmutable $now): WebhookRequest
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR);

        return new WebhookRequest($body, ['X-Test-Signature' => hash_hmac('sha256', $body, 'secret'), 'User-Agent' => 'test'], $now);
    }
}
