<?php

declare(strict_types=1);

namespace Jsm\Tests\Support;

use Jsm\Component\Jsm\Administrator\Payment\ChargeResult;
use Jsm\Component\Jsm\Administrator\Payment\ChargeStatus;
use Jsm\Component\Jsm\Administrator\Payment\GatewayCapabilities;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\PaymentContext;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\RecurringGatewayInterface;
use Jsm\Component\Jsm\Administrator\Payment\RefundRequest;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Payment\SavedMethodCharge;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Payment\VerificationResult;
use Jsm\Component\Jsm\Administrator\Payment\WebhookEvent;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;

/**
 * A hosted gateway that can save payment methods and charge them off-session; its answers are scripted.
 * Checkout payments (cs_…) verify as paid and report a saved method when the context asked to save one.
 */
final class FakeRecurringGateway implements RecurringGatewayInterface
{
    public const NAME = 'gateway';

    public bool $recurring = true;

    /** @var list<ChargeResult|\Throwable> answers to chargeSaved(), in order; the last one repeats */
    public array $answers = [];

    /** @var list<SavedMethodCharge> */
    public array $charges = [];

    /** @var list<PaymentContext> */
    public array $created = [];

    /** What verifyPayment reports for a renewal charge (pi_…). */
    public VerificationOutcome $intentOutcome = VerificationOutcome::Pending;

    public function getName(): string
    {
        return self::NAME;
    }

    public function capabilities(): GatewayCapabilities
    {
        return new GatewayCapabilities(false, true, $this->recurring, true, false, ['THB']);
    }

    public function configurationErrors(): array
    {
        return [];
    }

    public function createPayment(PaymentContext $payment): PaymentInstruction
    {
        $this->created[] = $payment;

        return new PaymentInstruction(PaymentInstruction::REDIRECT, 'cs_test_' . $payment->paymentId, 'https://pay.example.test/' . $payment->paymentId, $payment->now->modify('+1 hour'));
    }

    public function verifyPayment(PaymentContext $payment): VerificationResult
    {
        $reference = (string) $payment->providerReference;

        if (str_starts_with($reference, 'pi_')) {
            return new VerificationResult($this->intentOutcome, $reference, $payment->amount, $reference, $payment->paymentNumber, ['status' => $this->intentOutcome->value]);
        }

        $save = null;

        foreach ($this->created as $c) {
            if ($c->paymentId === $payment->paymentId && $c->saveForRenewal) {
                $save = 'cus_test0001|pm_test' . $payment->paymentId . 'xx';
            }
        }

        return new VerificationResult(VerificationOutcome::Paid, $reference, $payment->amount, 'pi_checkout_' . $payment->paymentId, $payment->paymentNumber, ['status' => 'paid'], null, null, $save);
    }

    public function chargeSaved(SavedMethodCharge $charge): ChargeResult
    {
        $this->charges[] = $charge;
        $answer          = \count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? self::succeeded());

        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        // Succeeded answers echo the request, like the provider would.
        if ($answer->status === ChargeStatus::Succeeded && $answer->amount === null) {
            return new ChargeResult(ChargeStatus::Succeeded, $answer->reference ?? 'pi_' . substr(md5($charge->idempotencyKey), 0, 12), $charge->amount, $charge->paymentNumber, false, null, null, ['status' => 'succeeded']);
        }

        // A new provider object per idempotency key, as Stripe creates one PaymentIntent per key.
        if ($answer->status === ChargeStatus::Failed && $answer->reference !== null) {
            return new ChargeResult($answer->status, $answer->reference . '_' . substr(md5($charge->idempotencyKey), 0, 8), $answer->amount, $answer->clientReference, $answer->retryable, $answer->code, $answer->message, $answer->providerResponse);
        }

        return $answer;
    }

    /** Body: {"id": event id, "ref": PaymentIntent id, "client": payment number from its metadata}. Trusted as signed. */
    public function handleWebhook(WebhookRequest $request): WebhookEvent
    {
        $data = json_decode($request->rawBody, true, 8, JSON_THROW_ON_ERROR);

        return new WebhookEvent($data['id'], 'payment_intent.succeeded', WebhookEvent::KIND_PAYMENT, $data['ref'], null, $data['client'] ?? null);
    }

    public static function intentEvent(string $id, string $reference, ?string $paymentNumber, \DateTimeImmutable $now): WebhookRequest
    {
        return new WebhookRequest(json_encode(['id' => $id, 'ref' => $reference, 'client' => $paymentNumber], JSON_THROW_ON_ERROR), ['User-Agent' => 'test'], $now);
    }

    public function refund(RefundRequest $refund): RefundResult
    {
        return new RefundResult(RefundResult::PENDING, 're_1', $refund->amount);
    }

    public static function succeeded(): ChargeResult
    {
        return new ChargeResult(ChargeStatus::Succeeded);
    }

    public static function declined(string $code, bool $retryable): ChargeResult
    {
        return new ChargeResult(ChargeStatus::Failed, 'pi_declined_' . bin2hex(random_bytes(3)), null, null, $retryable, $code, 'Your card was declined.');
    }

    public static function unreachable(): GatewayException
    {
        return new GatewayException('connection timed out');
    }
}
