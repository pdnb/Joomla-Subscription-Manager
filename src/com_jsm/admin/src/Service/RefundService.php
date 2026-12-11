<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\RefundRequest;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Refunds of succeeded payments. A refund never exceeds what is left of the payment (amount - refunded - refunds
 * still pending), which is checked under the payment's row lock.
 *
 * - Provider refunds (gateway supports them): a 'pending' refund transaction is committed first, the provider is
 *   called outside the database transaction with the transaction's idempotency key, and the answer (or a later
 *   refund webhook) settles it.
 * - Manual methods: the administrator records a refund made outside JSM (bank transfer back); it is stored as
 *   succeeded immediately with the administrator, reason and external reference.
 * - Hosted providers without a refund API (2C2P): the same, but the refund is made in the provider's merchant
 *   portal and its reference is required.
 *
 * Refunds do not change the subscription; cancel it separately if access should end.
 */
final class RefundService
{
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx,
        private readonly PaymentService $payments
    ) {
    }

    /**
     * @return string RefundResult status of the new refund transaction
     * @throws NotFoundException|StateConflictException|ValidationException
     */
    public function refund(int $paymentId, int $adminId, string $amount, string $reason, string $externalReference = ''): string
    {
        $payment = $this->payments->get($paymentId);
        $reason  = trim($reason);

        if ($reason === '') {
            throw new ValidationException(['reason' => 'COM_JSM_ERROR_REFUND_REASON']);
        }

        try {
            $money = Money::of(trim($amount), (string) $payment->currency);
        } catch (\InvalidArgumentException) {
            throw new ValidationException(['amount' => 'COM_JSM_ERROR_PAYMENT_AMOUNT_INVALID']);
        }

        if ($money->isZero() || $money->isNegative()) {
            throw new ValidationException(['amount' => 'COM_JSM_ERROR_PAYMENT_AMOUNT_INVALID']);
        }

        $gateway  = $this->payments->registry()->get((string) $payment->provider);
        $viaApi   = $gateway !== null && $gateway->capabilities()->refunds;
        $manual   = $this->payments->isManual($payment);
        $external = mb_substr(trim($externalReference), 0, 191);

        if (!$viaApi && !$manual && $gateway === null) {
            throw new StateConflictException('COM_JSM_ERROR_REFUND_UNSUPPORTED');
        }

        // A hosted provider without a refund API (2C2P): the refund is made in its merchant portal and only
        // recorded here, so its reference is what ties the two together.
        if (!$viaApi && !$manual && $external === '') {
            throw new ValidationException(['external_reference' => 'COM_JSM_ERROR_REFUND_REFERENCE_REQUIRED']);
        }

        $transactionId = $this->tx->run(function () use ($paymentId, $money, $reason, $adminId, $viaApi, $external): int {
            $payment = $this->tx->lock('#__jsm_payments', $paymentId) ?? throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');

            if (!PaymentStatus::from((string) $payment->status)->isRevenueRecognised()) {
                throw new StateConflictException('COM_JSM_ERROR_REFUND_NOT_REFUNDABLE');
            }

            if ($money->compare($this->remaining($payment)) > 0) {
                throw new ValidationException(['amount' => 'COM_JSM_ERROR_REFUND_TOO_MUCH']);
            }

            $row = (object) [
                'payment_id'         => $paymentId,
                'order_id'           => (int) $payment->order_id,
                'type'               => 'refund',
                'status'             => $viaApi ? RefundResult::PENDING : RefundResult::SUCCEEDED,
                'amount'             => $money->toDecimal(),
                'currency'           => $money->currency,
                'provider'           => (string) $payment->provider,
                'provider_reference' => $viaApi || $external === '' ? null : $external,
                'idempotency_key'    => bin2hex(random_bytes(16)),
                'note'               => mb_substr($reason, 0, 500),
                'created_by'         => $adminId,
                'created'            => $this->now(),
                'modified'           => $this->now(),
            ];
            $this->db->insertObject('#__jsm_transactions', $row, 'id');

            $this->audit->record($viaApi ? 'payment.refund_requested' : 'payment.refund_recorded', 'payment', $paymentId, AuditLogService::ACTOR_ADMIN, $adminId, null, [
                'transaction_id'     => (int) $row->id,
                'amount'             => $money->toDecimal(),
                'currency'           => $money->currency,
                'reason'             => $reason,
                'external_reference' => $external === '' ? null : $external,
            ]);

            if (!$viaApi) {
                $this->addRefunded($payment, $money);
            }

            return (int) $row->id;
        });

        if (!$viaApi) {
            return RefundResult::SUCCEEDED;
        }

        $transaction = $this->transaction($transactionId);
        $charge      = $this->chargeReference($paymentId);

        try {
            $result = $gateway->refund(new RefundRequest($transactionId, (string) $transaction->idempotency_key, $money, (string) $payment->payment_number, $charge, $reason));
        } catch (GatewayException $e) {
            $result = new RefundResult(RefundResult::FAILED, null, $money, [], mb_substr($e->getMessage(), 0, 500));
        }

        $this->settle($transactionId, $result, AuditLogService::ACTOR_ADMIN, $adminId);

        return $result->status;
    }

    /**
     * Applies a provider's refund answer (direct response or authenticated webhook) to a refund transaction.
     * Only a pending refund changes; its amount and currency must match what JSM requested.
     */
    public function settle(int $transactionId, RefundResult $result, string $actorType, ?int $actorId): void
    {
        $this->tx->run(function () use ($transactionId, $result, $actorType, $actorId): void {
            $peek    = $this->transaction($transactionId);
            $payment = $this->tx->lock('#__jsm_payments', (int) $peek->payment_id) ?? throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');
            $txn     = $this->tx->lock('#__jsm_transactions', $transactionId) ?? throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');

            if ($txn->status !== RefundResult::PENDING) {
                return; // already settled: a duplicate notification
            }

            $requested = Money::of((string) $txn->amount, (string) $txn->currency);

            if ($result->amount !== null && !$result->amount->equals($requested)) {
                $this->audit->record('payment.refund_mismatch', 'payment', (int) $payment->id, $actorType, $actorId, null, [
                    'transaction_id' => $transactionId,
                    'requested'      => $requested->toDecimal() . ' ' . $requested->currency,
                    'reported'       => $result->amount->toDecimal() . ' ' . $result->amount->currency,
                ]);

                return;
            }

            $row = (object) [
                'id'                 => $transactionId,
                'status'             => $result->status,
                'provider_reference' => $result->providerReference ?? $txn->provider_reference,
                'provider_response'  => json_encode(AuditLogService::redact($result->providerResponse), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'note'               => $result->failureReason !== null ? mb_substr($txn->note . ' | ' . $result->failureReason, 0, 500) : $txn->note,
                'modified'           => $this->now(),
            ];
            $this->db->updateObject('#__jsm_transactions', $row, 'id', true);

            if ($result->status === RefundResult::SUCCEEDED) {
                $this->addRefunded($payment, $requested);
            }

            if ($result->status !== RefundResult::PENDING) {
                $this->audit->record('payment.refund_' . $result->status, 'payment', (int) $payment->id, $actorType, $actorId, null, [
                    'transaction_id'     => $transactionId,
                    'provider_reference' => $row->provider_reference,
                    'failure_reason'     => $result->failureReason,
                ]);
            }
        });
    }

    public function findRefund(string $provider, string $reference): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_transactions'))
                ->where([
                    $this->db->quoteName('provider') . ' = :p',
                    $this->db->quoteName('provider_reference') . ' = :r',
                    $this->db->quoteName('type') . ' = ' . $this->db->quote('refund'),
                ])
                ->bind(':p', $provider)->bind(':r', $reference)
        )->loadObject() ?: null;
    }

    /** What can still be refunded: amount - refunded - refunds awaiting the provider. */
    public function remaining(object $payment): Money
    {
        $pending = $this->db->setQuery(
            $this->db->createQuery()->select('COALESCE(SUM(' . $this->db->quoteName('amount') . '), 0)')->from($this->db->quoteName('#__jsm_transactions'))
                ->where([
                    $this->db->quoteName('payment_id') . ' = :id',
                    $this->db->quoteName('type') . ' = ' . $this->db->quote('refund'),
                    $this->db->quoteName('status') . ' = ' . $this->db->quote(RefundResult::PENDING),
                ])
                ->bind(':id', $payment->id, ParameterType::INTEGER)
        )->loadResult();

        return Money::of((string) $payment->amount, (string) $payment->currency)
            ->subtract(Money::of((string) $payment->refunded_amount, (string) $payment->currency))
            ->subtract(Money::of((string) $pending, (string) $payment->currency));
    }

    private function addRefunded(object $payment, Money $amount): void
    {
        $total    = Money::of((string) $payment->amount, (string) $payment->currency);
        $refunded = Money::of((string) $payment->refunded_amount, (string) $payment->currency)->add($amount);
        $status   = $refunded->compare($total) >= 0 ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded;

        if (!PaymentStatus::from((string) $payment->status)->canTransitionTo($status)) {
            throw new StateConflictException('COM_JSM_ERROR_REFUND_NOT_REFUNDABLE');
        }

        $row = (object) ['id' => (int) $payment->id, 'refunded_amount' => $refunded->toDecimal(), 'status' => $status->value, 'modified' => $this->now()];
        $this->db->updateObject('#__jsm_payments', $row, 'id');

        $payment->refunded_amount = $row->refunded_amount;
        $payment->status          = $row->status;
    }

    private function transaction(int $id): object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_transactions'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
        )->loadObject() ?: throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');
    }

    private function chargeReference(int $paymentId): ?string
    {
        $ref = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('provider_reference'))->from($this->db->quoteName('#__jsm_transactions'))
                ->where([
                    $this->db->quoteName('payment_id') . ' = :id',
                    $this->db->quoteName('type') . ' = ' . $this->db->quote('charge'),
                    $this->db->quoteName('status') . ' = ' . $this->db->quote('succeeded'),
                ])
                ->bind(':id', $paymentId, ParameterType::INTEGER)
                ->order($this->db->quoteName('id'))
        )->loadResult();

        return $ref !== null ? (string) $ref : null;
    }

    private function now(): string
    {
        return $this->clock->now()->format(DateRange::DB_FORMAT);
    }
}
