<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\NotificationEvent;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\GatewayRegistry;
use Jsm\Component\Jsm\Administrator\Payment\PaymentContext;
use Jsm\Component\Jsm\Administrator\Payment\PaymentGatewayInterface;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Payment\VerificationResult;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Provider-independent payment lifecycle. The only code that moves a payment to 'succeeded':
 *
 * - approve(): a payment officer confirms a manual payment (bank transfer, PromptPay without a provider),
 *   after entering the amount actually received, which must equal the amount due;
 * - applyVerification(): a gateway's server-to-server answer (verifyPayment), after the provider reference,
 *   the client reference, the amount and the currency all match the stored payment.
 *
 * Both mark the payment and fulfil the order in one transaction (lock order: subscription, order, payment).
 * Browser input never carries amounts, statuses or references: the amount due is always the order total.
 */
final class PaymentService
{
    /** A manual payment stays open for a slip this long after its transfer/QR window closes. */
    public const SLIP_GRACE_HOURS = 24;
    /** Instruction type of an off-session renewal charge made by RenewalService. */
    public const INSTRUCTION_AUTOMATIC = 'automatic';
    /** Provider and method plugin of payments that staff record for money received outside the system. */
    public const OFFLINE_PLUGIN = 'offline';
    public const INSTRUCTION_OFFLINE = 'offline';

    /** Outcomes of approve() / applyVerification(). */
    public const FULFILLED = 'fulfilled';
    public const ALREADY   = 'already';
    public const UNAPPLIED = 'unapplied';
    public const LATE      = 'late';
    public const MISMATCH  = 'mismatch';
    public const NONE      = 'none';

    private ?GatewayRegistry $registry = null;
    private ?SlipStorage $storage = null;

    /**
     * @param GatewayRegistry|\Closure(): GatewayRegistry $registrySource
     * @param SlipStorage|\Closure(): SlipStorage         $storageSource
     * @param list<string>|(\Closure(): list<string>)     $donationMethods plugins a donation may be paid with
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx,
        private readonly OrderService $orders,
        private readonly OrderFulfilmentService $fulfilment,
        private readonly GatewayRegistry|\Closure $registrySource,
        private readonly SlipStorage|\Closure $storageSource,
        private readonly string $numberPrefix = 'JSM',
        private readonly ?NotificationService $notifications = null,
        private readonly ?SubscriptionService $subscriptions = null,
        private readonly array|\Closure $donationMethods = []
    ) {
    }

    public function registry(): GatewayRegistry
    {
        if ($this->registry === null) {
            $source         = $this->registrySource;
            $this->registry = $source instanceof \Closure ? $source() : $source;
        }

        return $this->registry;
    }

    public function storage(): SlipStorage
    {
        if ($this->storage === null) {
            $source        = $this->storageSource;
            $this->storage = $source instanceof \Closure ? $source() : $source;
        }

        return $this->storage;
    }

    // ------------------------------------------------------------------ payment methods

    /** @return list<object> every configured method, with installed / configuration_errors / usable flags */
    public function methods(): array
    {
        // The offline method only labels payments staff recorded by hand; it is never configured or offered.
        $offline = self::OFFLINE_PLUGIN;
        $rows = $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_payment_methods'))
                ->where($this->db->quoteName('plugin') . ' <> :offline')
                ->bind(':offline', $offline)
                ->order($this->db->quoteName('ordering') . ', ' . $this->db->quoteName('id'))
        )->loadObjectList();

        foreach ($rows as $row) {
            $gateway                   = $this->registry()->get((string) $row->plugin);
            $row->installed            = $gateway !== null;
            $row->configuration_errors = $gateway?->configurationErrors() ?? ['COM_JSM_PAYMENT_METHOD_PLUGIN_DISABLED'];
            $row->usable               = (int) $row->state === 1 && $row->configuration_errors === [];
            $row->manual               = $gateway?->capabilities()->manualVerification ?? true;
        }

        return $rows;
    }

    /** @return list<object> methods the payer may choose for this order (published, configured, currency accepted) */
    public function availableMethods(object $order): array
    {
        $allowed = null;

        if (($order->order_type ?? null) === OrderType::Donation->value) {
            $allowed = $this->donationMethods instanceof \Closure ? ($this->donationMethods)() : $this->donationMethods;
        }

        return array_values(array_filter(
            $this->methods(),
            fn (object $m): bool => $m->usable
                && ($allowed === null || \in_array($m->plugin, $allowed, true))
                && ($this->registry()->get((string) $m->plugin)?->capabilities()->acceptsCurrency((string) $order->currency) ?? false)
        ));
    }

    /** Publishing a method requires its plugin to be enabled and fully configured. */
    public function setMethodState(int $methodId, bool $published, int $adminId): void
    {
        $method = $this->method($methodId);

        if ($method->plugin === self::OFFLINE_PLUGIN) {
            throw new ValidationException(['method' => 'COM_JSM_ERROR_PAYMENT_METHOD_RESERVED']);
        }

        if ($published) {
            $gateway = $this->registry()->get((string) $method->plugin);
            $errors  = $gateway?->configurationErrors() ?? ['COM_JSM_PAYMENT_METHOD_PLUGIN_DISABLED'];

            if ($errors !== []) {
                throw new ValidationException(['method' => $errors[0]]);
            }
        }

        $row = (object) ['id' => $methodId, 'state' => $published ? 1 : 0, 'modified' => $this->now()];
        $this->db->updateObject('#__jsm_payment_methods', $row, 'id');
        $this->audit->record('payment_method.state', 'payment_method', $methodId, AuditLogService::ACTOR_ADMIN, $adminId, ['state' => (int) $method->state], ['state' => $row->state]);
    }

    /** Display texts and ordering only; credentials live in the plugin's parameters. */
    public function saveMethod(int $methodId, string $title, string $description, int $ordering, int $adminId): void
    {
        $method = $this->method($methodId);
        $title  = trim($title);

        if ($method->plugin === self::OFFLINE_PLUGIN) {
            throw new ValidationException(['method' => 'COM_JSM_ERROR_PAYMENT_METHOD_RESERVED']);
        }

        if ($title === '' || mb_strlen($title) > 255) {
            throw new ValidationException(['title' => 'COM_JSM_ERROR_PAYMENT_METHOD_TITLE']);
        }

        $row = (object) ['id' => $methodId, 'title' => $title, 'description' => trim($description), 'ordering' => $ordering, 'modified' => $this->now()];
        $this->db->updateObject('#__jsm_payment_methods', $row, 'id');
        $this->audit->record(
            'payment_method.update',
            'payment_method',
            $methodId,
            AuditLogService::ACTOR_ADMIN,
            $adminId,
            ['title' => $method->title, 'ordering' => (int) $method->ordering],
            ['title' => $title, 'ordering' => $ordering]
        );
    }

    /** @throws NotFoundException */
    public function method(int $methodId): object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_payment_methods'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $methodId, ParameterType::INTEGER)
        )->loadObject() ?: throw new NotFoundException('COM_JSM_ERROR_PAYMENT_METHOD_NOT_FOUND');
    }

    // ------------------------------------------------------------------ payer actions

    /**
     * Starts paying one of the member's own pending orders with a method. The amount is the order total.
     * Re-entering with the same method returns the open payment instead of creating another.
     *
     * @param \Closure(string): array{0: string, 1: string} $urls payment number => [return URL, cancel URL]
     * @return array{payment: object, instruction: ?PaymentInstruction}
     * @throws NotFoundException|StateConflictException|ValidationException
     */
    public function start(int $orderId, int $userId, string $plugin, \Closure $urls, ?string $payerEmail = null): array
    {
        $order = $this->orders->getForUser($orderId, $userId);
        $this->assertPayable($order);

        $method = null;

        foreach ($this->availableMethods($order) as $candidate) {
            if ($candidate->plugin === $plugin) {
                $method = $candidate;
            }
        }

        if ($method === null) {
            throw new ValidationException(['method' => 'COM_JSM_ERROR_PAYMENT_METHOD_UNAVAILABLE']);
        }

        $gateway = $this->gateway($plugin);

        foreach ($this->awaiting($orderId) as $open) {
            if ($open->status === PaymentStatus::PendingVerification->value) {
                throw new StateConflictException('COM_JSM_ERROR_PAYMENT_UNDER_REVIEW');
            }

            $manual = $this->isManual($open);

            if ($open->provider === $plugin && $manual && !$this->isPastExpiry($open)) {
                return ['payment' => $this->get((int) $open->id), 'instruction' => null];
            }

            if ($manual) {
                $this->closeOpen((int) $open->id, PaymentStatus::Cancelled, AuditLogService::ACTOR_USER, $userId, 'replaced by a new payment');
                continue;
            }

            // A hosted checkout may still be paid: ask the provider before allowing another payment.
            $this->reconcile((int) $open->id, AuditLogService::ACTOR_SYSTEM, null);

            if ($this->get((int) $open->id)->status === PaymentStatus::Pending->value) {
                throw new StateConflictException('COM_JSM_ERROR_PAYMENT_IN_PROGRESS');
            }
        }

        $paymentId = $this->tx->run(function () use ($orderId, $method, $plugin): int {
            $order = $this->lockOrderChain($orderId);
            $this->assertPayable($order);

            $now = $this->now();
            $row = (object) [
                'payment_number'    => $this->newNumber(),
                'order_id'          => $orderId,
                'user_id'           => (int) $order->user_id,
                'payment_method_id' => (int) $method->id,
                'provider'          => $plugin,
                'idempotency_key'   => bin2hex(random_bytes(16)),
                'amount'            => (string) $order->total,
                'currency'          => (string) $order->currency,
                'status'            => PaymentStatus::Pending->value,
                'created'           => $now,
                'modified'          => $now,
            ];
            $this->db->insertObject('#__jsm_payments', $row, 'id');

            return (int) $row->id;
        });

        $payment = $this->get($paymentId);
        [$returnUrl, $cancelUrl] = $urls((string) $payment->payment_number);

        try {
            $instruction = $gateway->createPayment($this->context($payment, $order, $returnUrl, $cancelUrl, $payerEmail));
        } catch (GatewayException $e) {
            $this->closeOpen($paymentId, PaymentStatus::Failed, AuditLogService::ACTOR_SYSTEM, null, mb_substr('provider error: ' . $e->getMessage(), 0, 500));

            throw new StateConflictException('COM_JSM_ERROR_PAYMENT_PROVIDER');
        }

        // The method decides its window (QR minutes, transfer hours, checkout session) but never past the order.
        $latest  = $this->orderDeadline($order) ?? $this->clock->now()->modify('+24 hours');
        $expires = $instruction->expiresAt !== null && $instruction->expiresAt < $latest ? $instruction->expiresAt : $latest;
        $update  = (object) [
            'id'                 => $paymentId,
            'provider_reference' => $instruction->providerReference,
            'expires_at'         => $expires->format(DateRange::DB_FORMAT),
            'instructions'       => json_encode(
                ['type' => $instruction->type, 'display' => $instruction->display]
                    + ($instruction->type === PaymentInstruction::REDIRECT ? ['redirect_url' => $instruction->redirectUrl] : []),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            'modified'           => $this->now(),
        ];
        $this->db->updateObject('#__jsm_payments', $update, 'id', true);

        $this->audit->record('payment.created', 'payment', $paymentId, AuditLogService::ACTOR_USER, $userId, null, [
            'order_id'           => $orderId,
            'provider'           => $plugin,
            'amount'             => (string) $order->total,
            'currency'           => (string) $order->currency,
            'provider_reference' => $instruction->providerReference,
            'provider_response'  => $instruction->providerResponse,
        ]);

        return ['payment' => $this->get($paymentId), 'instruction' => $instruction];
    }

    /**
     * For a hosted checkout still open: the provider's current URL to continue paying, or null.
     *
     * @throws NotFoundException
     */
    public function resumeUrl(int $paymentId, int $userId): ?string
    {
        $payment = $this->getForUser($paymentId, $userId);
        $gateway = $this->registry()->get((string) $payment->provider);

        if ($gateway === null || $gateway->capabilities()->manualVerification || $payment->status !== PaymentStatus::Pending->value) {
            return null;
        }

        try {
            $result = $gateway->verifyPayment($this->context($payment, $this->orders->get((int) $payment->order_id)));
        } catch (GatewayException) {
            return null;
        }

        $this->applyVerification($paymentId, $result, AuditLogService::ACTOR_SYSTEM, null);

        return $result->outcome === VerificationOutcome::Pending ? $result->redirectUrl : null;
    }

    /** The payer abandons a manual payment that has no slip yet. */
    public function cancelByUser(int $paymentId, int $userId): void
    {
        $payment = $this->getForUser($paymentId, $userId);

        if (!$this->isManual($payment)) {
            throw new StateConflictException('COM_JSM_ERROR_PAYMENT_CANNOT_CANCEL');
        }

        $this->closeOpen($paymentId, PaymentStatus::Cancelled, AuditLogService::ACTOR_USER, $userId, 'cancelled by member');
    }

    /**
     * The payer uploads transfer evidence. The payment then waits for a payment officer; it is not paid.
     *
     * @throws NotFoundException|StateConflictException|ValidationException
     */
    public function submitSlip(int $paymentId, int $userId, string $tmpPath, string $originalName, bool $isUpload): void
    {
        $payment = $this->getForUser($paymentId, $userId);

        if (!($this->registry()->get((string) $payment->provider)?->capabilities()->slipUpload ?? false)) {
            throw new StateConflictException('COM_JSM_ERROR_PAYMENT_NO_SLIP');
        }

        if ($payment->status !== PaymentStatus::Pending->value || $this->isPastExpiry($payment)) {
            throw new StateConflictException('COM_JSM_ERROR_PAYMENT_NOT_OPEN');
        }

        $file = $this->storage()->store($tmpPath, $originalName, $isUpload);

        try {
            $this->tx->run(function () use ($paymentId, $userId, $file): void {
                $peek = $this->get($paymentId);
                $this->lockOrderChain((int) $peek->order_id);
                $payment = $this->lockPayment($paymentId);

                if ($payment->status !== PaymentStatus::Pending->value) {
                    throw new StateConflictException('COM_JSM_ERROR_PAYMENT_NOT_OPEN');
                }

                $duplicates = $this->db->setQuery(
                    $this->db->createQuery()->select($this->db->quoteName('payment_number'))->from($this->db->quoteName('#__jsm_payments'))
                        ->where([$this->db->quoteName('slip_sha256') . ' = :sha', $this->db->quoteName('id') . ' <> :id'])
                        ->bind(':sha', $file['sha256'])->bind(':id', $paymentId, ParameterType::INTEGER)
                )->loadColumn();

                $row = (object) [
                    'id'                 => $paymentId,
                    'status'             => PaymentStatus::PendingVerification->value,
                    'slip_path'          => $file['path'],
                    'slip_original_name' => $file['name'],
                    'slip_mime'          => $file['mime'],
                    'slip_sha256'        => $file['sha256'],
                    'modified'           => $this->now(),
                ];
                $this->db->updateObject('#__jsm_payments', $row, 'id');

                $this->audit->record('payment.slip_submitted', 'payment', $paymentId, AuditLogService::ACTOR_USER, $userId, ['status' => PaymentStatus::Pending->value], array_filter([
                    'status'       => PaymentStatus::PendingVerification->value,
                    'slip_sha256'  => $file['sha256'],
                    'duplicate_of' => $duplicates === [] ? null : $duplicates,
                ], static fn ($v) => $v !== null));
                $this->notifications?->paymentEvent(NotificationEvent::PaymentPending, $paymentId, 'payment_pending:' . $paymentId);
            });
        } catch (\Throwable $e) {
            @unlink($this->storage()->absolute($file['path']));

            throw $e;
        }
    }

    // ------------------------------------------------------------------ payment officer actions

    /**
     * A payment officer confirms a manual payment after checking the money arrived. $amountReceived is what the
     * officer saw on the bank statement; it must equal the amount due exactly.
     *
     * @return string self::FULFILLED, or self::UNAPPLIED when the money was recorded but the order could not be
     *                fulfilled (already paid / closed): audited for a refund
     * @throws NotFoundException|StateConflictException|ValidationException
     */
    public function approve(int $paymentId, int $officerId, string $note, string $amountReceived): string
    {
        $payment = $this->get($paymentId);
        $this->assertManual($payment);

        try {
            $received = Money::of(trim($amountReceived), (string) $payment->currency);
        } catch (\InvalidArgumentException) {
            throw new ValidationException(['amount' => 'COM_JSM_ERROR_PAYMENT_AMOUNT_INVALID']);
        }

        if (!$received->equals(Money::of((string) $payment->amount, (string) $payment->currency))) {
            throw new ValidationException(['amount' => 'COM_JSM_ERROR_PAYMENT_AMOUNT_MISMATCH']);
        }

        $note = trim($note);

        return $this->tx->run(function () use ($paymentId, $officerId, $note): string {
            $peek = $this->get($paymentId);
            $this->lockOrderChain((int) $peek->order_id);
            $payment = $this->lockPayment($paymentId);

            if (!\in_array($payment->status, PaymentStatus::awaitingValues(), true)) {
                throw new StateConflictException('COM_JSM_ERROR_PAYMENT_NOT_AWAITING');
            }

            $now = $this->now();
            $row = (object) [
                'id'                => $paymentId,
                'status'            => PaymentStatus::Succeeded->value,
                'verified_by'       => $officerId,
                'verified_at'       => $now,
                'verification_note' => $note,
                'paid_at'           => $now,
                'modified'          => $now,
            ];
            $this->db->updateObject('#__jsm_payments', $row, 'id');

            $this->recordCharge($payment, (string) $payment->payment_number, 'succeeded', ['verified_by' => $officerId], $officerId, $note);
            $this->audit->record('payment.approved', 'payment', $paymentId, AuditLogService::ACTOR_ADMIN, $officerId, ['status' => $payment->status], [
                'status' => PaymentStatus::Succeeded->value,
                'amount' => (string) $payment->amount,
                'note'   => $note,
            ]);

            return $this->fulfil($paymentId, AuditLogService::ACTOR_ADMIN, $officerId);
        });
    }

    /** A payment officer refuses a manual payment (wrong amount, unreadable or reused slip ...). Reason required. */
    public function reject(int $paymentId, int $officerId, string $note): void
    {
        $note = trim($note);

        if ($note === '') {
            throw new ValidationException(['note' => 'COM_JSM_ERROR_PAYMENT_REJECT_REASON']);
        }

        $this->assertManual($this->get($paymentId));

        $this->tx->run(function () use ($paymentId, $officerId, $note): void {
            $peek = $this->get($paymentId);
            $this->lockOrderChain((int) $peek->order_id);
            $payment = $this->lockPayment($paymentId);

            if (!\in_array($payment->status, PaymentStatus::awaitingValues(), true)) {
                throw new StateConflictException('COM_JSM_ERROR_PAYMENT_NOT_AWAITING');
            }

            $target = PaymentStatus::from((string) $payment->status) === PaymentStatus::PendingVerification ? PaymentStatus::Rejected : PaymentStatus::Failed;
            $now    = $this->now();
            $row    = (object) [
                'id'                => $paymentId,
                'status'            => $target->value,
                'verified_by'       => $officerId,
                'verified_at'       => $now,
                'verification_note' => $note,
                'failure_reason'    => mb_substr($note, 0, 500),
                'modified'          => $now,
            ];
            $this->db->updateObject('#__jsm_payments', $row, 'id');
            $this->audit->record('payment.rejected', 'payment', $paymentId, AuditLogService::ACTOR_ADMIN, $officerId, ['status' => $payment->status], [
                'status' => $target->value,
                'note'   => $note,
            ]);
            $this->notifications?->paymentEvent(NotificationEvent::PaymentRejected, $paymentId, 'payment_rejected:' . $paymentId, ['reason' => mb_substr($note, 0, 255)]);
        });
    }

    /**
     * Records money that staff received outside the system (cash, a transfer to another account ...) for a pending
     * order and fulfils the order through the normal path, so the member gets the receipt and e-mail as for any
     * payment. The amount is always the order total: the caller has already checked what staff typed against it.
     * Runs inside the caller's transaction; a refused fulfilment is an error here, so nothing is left behind.
     *
     * @return int the new payment's id
     * @throws NotFoundException|StateConflictException|ValidationException
     */
    public function recordOffline(int $orderId, int $adminId, string $reference, string $note): int
    {
        if (!$this->tx->active()) {
            throw new \LogicException('Offline payments are recorded inside a transaction');
        }

        $order = $this->lockOrderChain($orderId);
        $this->assertPayable($order);

        if ($this->awaiting($orderId) !== []) {
            throw new StateConflictException('COM_JSM_ERROR_ORDER_AWAITING_PAYMENT');
        }

        $offline  = self::OFFLINE_PLUGIN;
        $methodId = (int) $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('id'))->from($this->db->quoteName('#__jsm_payment_methods'))
                ->where($this->db->quoteName('plugin') . ' = :p')->bind(':p', $offline)
        )->loadResult();

        if ($methodId === 0) {
            throw new StateConflictException('COM_JSM_ERROR_PAYMENT_METHOD_UNAVAILABLE');
        }

        $reference = mb_substr(trim($reference), 0, 191);
        $note      = trim($note);

        // provider + provider_reference is a unique key: check first so staff get a clear message.
        if ($reference !== '' && $this->findByProviderReference(self::OFFLINE_PLUGIN, $reference) !== null) {
            throw new ValidationException(['reference' => 'COM_JSM_ERROR_OFFLINE_REFERENCE_USED']);
        }

        $now = $this->now();
        $row = (object) [
            'payment_number'     => $this->newNumber(),
            'order_id'           => $orderId,
            'user_id'            => (int) $order->user_id,
            'payment_method_id'  => $methodId,
            'provider'           => self::OFFLINE_PLUGIN,
            'provider_reference' => $reference === '' ? null : $reference,
            'idempotency_key'    => bin2hex(random_bytes(16)),
            'amount'             => (string) $order->total,
            'currency'           => (string) $order->currency,
            'status'             => PaymentStatus::Succeeded->value,
            'verified_by'        => $adminId,
            'verified_at'        => $now,
            'verification_note'  => $note === '' ? null : $note,
            'instructions'       => json_encode(['type' => self::INSTRUCTION_OFFLINE, 'display' => []], JSON_THROW_ON_ERROR),
            'paid_at'            => $now,
            'created'            => $now,
            'modified'           => $now,
        ];
        $this->db->insertObject('#__jsm_payments', $row, 'id');
        $paymentId = (int) $row->id;

        $this->recordCharge($row, (string) $row->payment_number, 'succeeded', ['recorded_by' => $adminId], $adminId, $note === '' ? null : $note);
        $this->audit->record('payment.recorded_offline', 'payment', $paymentId, AuditLogService::ACTOR_ADMIN, $adminId, null, [
            'order_id'  => $orderId,
            'amount'    => (string) $order->total,
            'currency'  => (string) $order->currency,
            'reference' => $reference === '' ? null : $reference,
            'note'      => $note === '' ? null : $note,
        ]);

        if ($this->fulfil($paymentId, AuditLogService::ACTOR_ADMIN, $adminId) === self::UNAPPLIED) {
            throw new StateConflictException('COM_JSM_ERROR_ORDER_NOT_OPEN');
        }

        return $paymentId;
    }

    // ------------------------------------------------------------------ provider confirmation

    /**
     * Asks the payment's gateway for the authoritative status and applies it.
     *
     * @phpstan-impure
     *
     * @throws NotFoundException|GatewayException
     */
    public function reconcile(int $paymentId, string $actorType, ?int $actorId): string
    {
        $payment = $this->get($paymentId);
        $gateway = $this->registry()->get((string) $payment->provider);

        // An automatic renewal charge has no provider reference until the provider answered: nothing to ask yet.
        if ($gateway === null || $gateway->capabilities()->manualVerification || (string) $payment->provider_reference === '') {
            return self::NONE;
        }

        return $this->applyVerification($paymentId, $gateway->verifyPayment($this->context($payment, $this->orders->get((int) $payment->order_id))), $actorType, $actorId);
    }

    /**
     * Applies a provider's verification answer. Paid is accepted only when the provider and client references,
     * the amount and the currency all equal the stored payment; anything else is audited and changes nothing.
     */
    public function applyVerification(int $paymentId, VerificationResult $result, string $actorType, ?int $actorId): string
    {
        $payment = $this->get($paymentId);

        if ($result->outcome === VerificationOutcome::Manual || $result->outcome === VerificationOutcome::Pending) {
            return self::NONE;
        }

        if ($result->outcome !== VerificationOutcome::Paid) {
            if ($payment->status === PaymentStatus::Pending->value) {
                $this->closeOpen(
                    $paymentId,
                    $result->outcome === VerificationOutcome::Expired ? PaymentStatus::Expired : PaymentStatus::Failed,
                    $actorType,
                    $actorId,
                    $result->failureReason ?? 'provider reported ' . $result->outcome->value
                );
            }

            return self::NONE;
        }

        $problem = $this->verificationProblem($payment, $result);

        if ($problem !== null) {
            $this->audit->record('payment.verification_mismatch', 'payment', $paymentId, $actorType, $actorId, null, [
                'problem'           => $problem,
                'provider_response' => $result->providerResponse,
            ]);

            return self::MISMATCH;
        }

        return $this->tx->run(function () use ($paymentId, $result, $actorType, $actorId): string {
            $peek = $this->get($paymentId);
            $this->lockOrderChain((int) $peek->order_id);
            $payment   = $this->lockPayment($paymentId);
            $reference = $result->chargeReference ?? (string) $result->providerReference;

            if ($payment->status === PaymentStatus::Succeeded->value || $payment->status === PaymentStatus::PartiallyRefunded->value || $payment->status === PaymentStatus::Refunded->value) {
                return self::ALREADY;
            }

            if ($payment->status !== PaymentStatus::Pending->value) {
                // Money arrived for a payment JSM had already closed: keep the evidence for a refund.
                $this->recordCharge($payment, $reference, 'unapplied', $result->providerResponse, null, 'paid after the payment was ' . $payment->status);
                $this->audit->record('payment.late_success', 'payment', $paymentId, $actorType, $actorId, ['status' => $payment->status], [
                    'provider_reference' => $reference,
                    'action'             => 'refund required',
                ]);

                return self::LATE;
            }

            $now = $this->now();
            $row = (object) ['id' => $paymentId, 'status' => PaymentStatus::Succeeded->value, 'paid_at' => $now, 'modified' => $now];
            $this->db->updateObject('#__jsm_payments', $row, 'id');

            $this->recordCharge($payment, $reference, 'succeeded', $result->providerResponse, null, null);
            $this->audit->record('payment.succeeded', 'payment', $paymentId, $actorType, $actorId, ['status' => PaymentStatus::Pending->value], [
                'status'           => PaymentStatus::Succeeded->value,
                'charge_reference' => $reference,
            ]);

            $outcome = $this->fulfil($paymentId, $actorType, $actorId);

            if ($outcome === self::FULFILLED && $result->savedMethodReference !== null && $this->subscriptions !== null) {
                $order = $this->orders->get((int) $payment->order_id);

                if ($order->subscription_id) {
                    $this->subscriptions->storeSavedMethod((int) $order->subscription_id, (int) $payment->payment_method_id, $result->savedMethodReference);
                }
            }

            return $outcome;
        });
    }

    /**
     * Expires open payments past their window. Manual payments get SLIP_GRACE_HOURS for a late slip; a hosted
     * checkout is reconciled with its provider first, so a payment completed at the last second is not lost.
     *
     * @return int number of payments closed
     */
    public function expireDue(int $limit = 200): int
    {
        $now  = $this->now();
        $rows = $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_payments'))
                ->where([
                    $this->db->quoteName('status') . ' = ' . $this->db->quote(PaymentStatus::Pending->value),
                    $this->db->quoteName('expires_at') . ' <= :now',
                ])
                ->bind(':now', $now)
                ->order($this->db->quoteName('id'))
                ->setLimit($limit)
        )->loadObjectList();

        $closed = 0;

        foreach ($rows as $row) {
            $gateway = $this->registry()->get((string) $row->provider);

            try {
                if ($gateway !== null && !$gateway->capabilities()->manualVerification) {
                    $this->reconcile((int) $row->id, AuditLogService::ACTOR_SYSTEM, null);
                } elseif ($this->isPastExpiry($row)) {
                    $this->closeOpen((int) $row->id, PaymentStatus::Expired, AuditLogService::ACTOR_SYSTEM, null, 'payment window elapsed');
                }
            } catch (GatewayException | StateConflictException) {
                continue; // provider unreachable or changed concurrently: next run retries
            }

            $closed += $this->get((int) $row->id)->status !== PaymentStatus::Pending->value ? 1 : 0;
        }

        return $closed;
    }

    // ------------------------------------------------------------------ queries

    /** @throws NotFoundException */
    public function get(int $paymentId): object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_payments'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $paymentId, ParameterType::INTEGER)
        )->loadObject() ?: throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');
    }

    /** The payment only if it belongs to $userId; otherwise the same NotFound as a missing one. */
    public function getForUser(int $paymentId, int $userId): object
    {
        $payment = $this->get($paymentId);

        if ($userId <= 0 || (int) $payment->user_id !== $userId) {
            throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');
        }

        return $payment;
    }

    public function findByNumber(string $number): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_payments'))
                ->where($this->db->quoteName('payment_number') . ' = :n')->bind(':n', $number)
        )->loadObject() ?: null;
    }

    public function findByProviderReference(string $provider, string $reference): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_payments'))
                ->where([$this->db->quoteName('provider') . ' = :p', $this->db->quoteName('provider_reference') . ' = :r'])
                ->bind(':p', $provider)->bind(':r', $reference)
        )->loadObject() ?: null;
    }

    /** @return list<object> the member's payments, newest first */
    public function listForUser(int $userId, int $limit = 100): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(
                    ['p.id', 'p.payment_number', 'p.order_id', 'p.provider', 'p.amount', 'p.refunded_amount', 'p.currency', 'p.status', 'p.paid_at', 'p.created', 'o.order_number', 'm.title'],
                    ['id', 'payment_number', 'order_id', 'provider', 'amount', 'refunded_amount', 'currency', 'status', 'paid_at', 'created', 'order_number', 'method_title']
                ))
                ->from($this->db->quoteName('#__jsm_payments', 'p'))
                ->join('INNER', $this->db->quoteName('#__jsm_orders', 'o'), $this->db->quoteName('o.id') . ' = ' . $this->db->quoteName('p.order_id'))
                ->join('LEFT', $this->db->quoteName('#__jsm_payment_methods', 'm'), $this->db->quoteName('m.id') . ' = ' . $this->db->quoteName('p.payment_method_id'))
                ->where($this->db->quoteName('p.user_id') . ' = :uid')
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->order($this->db->quoteName('p.id') . ' DESC')
                ->setLimit($limit)
        )->loadObjectList();
    }

    /** @return list<object> */
    public function transactions(int $paymentId): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_transactions'))
                ->where($this->db->quoteName('payment_id') . ' = :id')->bind(':id', $paymentId, ParameterType::INTEGER)
                ->order($this->db->quoteName('id'))
        )->loadObjectList();
    }

    /** @return list<object> */
    public function webhookEvents(int $paymentId): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'provider', 'event_id', 'event_type', 'signature_valid', 'status', 'error', 'attempts', 'received_at', 'processed_at']))
                ->from($this->db->quoteName('#__jsm_webhook_events'))
                ->where($this->db->quoteName('payment_id') . ' = :id')->bind(':id', $paymentId, ParameterType::INTEGER)
                ->order($this->db->quoteName('id'))
        )->loadObjectList();
    }

    /** @return array<string, string> the display data stored when the payment was created */
    public static function instructions(object $payment): array
    {
        $data = json_decode((string) ($payment->instructions ?? ''), true);

        return \is_array($data) && \is_array($data['display'] ?? null) ? array_map('strval', $data['display']) : [];
    }

    public static function instructionType(object $payment): ?string
    {
        $data = json_decode((string) ($payment->instructions ?? ''), true);

        return \is_array($data) && \is_string($data['type'] ?? null) ? $data['type'] : null;
    }

    /** Whether the payer may still act on a pending payment (manual: window + slip grace). */
    public function isPastExpiry(object $payment): bool
    {
        if (empty($payment->expires_at)) {
            return false;
        }

        $expires = new \DateTimeImmutable((string) $payment->expires_at, new \DateTimeZone('UTC'));
        return $this->clock->now() >= ($this->isManual($payment) ? $expires->modify('+' . self::SLIP_GRACE_HOURS . ' hours') : $expires);
    }

    // ------------------------------------------------------------------ internals

    /** @throws ValidationException */
    public function gateway(string $plugin): PaymentGatewayInterface
    {
        return $this->registry()->get($plugin) ?? throw new ValidationException(['method' => 'COM_JSM_ERROR_PAYMENT_METHOD_UNAVAILABLE']);
    }

    public function context(object $payment, object $order, ?string $returnUrl = null, ?string $cancelUrl = null, ?string $email = null): PaymentContext
    {
        // What the provider shows the payer.
        $description = $order->order_type === OrderType::Donation->value
            ? 'Donation'
            : (string) $this->orders->item((int) $order->id)->plan_title;

        return new PaymentContext(
            (int) $payment->id,
            (string) $payment->payment_number,
            (string) $payment->idempotency_key,
            Money::of((string) $payment->amount, (string) $payment->currency),
            (string) $order->order_number,
            mb_substr($description, 0, 200) ?: (string) $order->order_number,
            $this->clock->now(),
            min($this->clock->now()->modify('+24 hours'), $this->orderDeadline($order) ?? $this->clock->now()->modify('+24 hours')),
            $payment->provider_reference !== null ? (string) $payment->provider_reference : null,
            $returnUrl,
            $cancelUrl,
            $email,
            $this->wantsSavedMethod($order),
            empty($payment->expires_at) ? null : new \DateTimeImmutable((string) $payment->expires_at, new \DateTimeZone('UTC')),
            $this->storedRedirectUrl($payment)
        );
    }

    /** The provider checkout URL kept in a hosted payment's instructions, or null. */
    private function storedRedirectUrl(object $payment): ?string
    {
        $data = json_decode((string) ($payment->instructions ?? ''), true);
        $url  = \is_array($data) && \is_string($data['redirect_url'] ?? null) ? $data['redirect_url'] : null;

        return $url !== null && str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * Creates the payment record of a merchant-initiated renewal charge. Inside the caller's transaction, which
     * holds the subscription lock; refuses while another payment of the order is open (the member is paying).
     *
     * @throws StateConflictException|NotFoundException
     */
    public function createAutomatic(int $orderId, string $plugin): int
    {
        if (!$this->tx->active()) {
            throw new \LogicException('Automatic payments are created inside a transaction');
        }

        $order = $this->lockOrderChain($orderId);
        $this->assertPayable($order);

        if ($this->awaiting($orderId) !== []) {
            throw new StateConflictException('COM_JSM_ERROR_PAYMENT_IN_PROGRESS');
        }

        $methodId = (int) $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('id'))->from($this->db->quoteName('#__jsm_payment_methods'))
                ->where($this->db->quoteName('plugin') . ' = :p')->bind(':p', $plugin)
        )->loadResult();

        if ($methodId === 0) {
            throw new StateConflictException('COM_JSM_ERROR_PAYMENT_METHOD_UNAVAILABLE');
        }

        $now = $this->now();
        $row = (object) [
            'payment_number'    => $this->newNumber(),
            'order_id'          => $orderId,
            'user_id'           => (int) $order->user_id,
            'payment_method_id' => $methodId,
            'provider'          => $plugin,
            'idempotency_key'   => bin2hex(random_bytes(16)),
            'amount'            => (string) $order->total,
            'currency'          => (string) $order->currency,
            'status'            => PaymentStatus::Pending->value,
            'expires_at'        => ($this->orderDeadline($order) ?? $this->clock->now()->modify('+24 hours'))->format(DateRange::DB_FORMAT),
            'instructions'      => json_encode(['type' => self::INSTRUCTION_AUTOMATIC, 'display' => []], JSON_THROW_ON_ERROR),
            'created'           => $now,
            'modified'          => $now,
        ];
        $this->db->insertObject('#__jsm_payments', $row, 'id');
        $paymentId = (int) $row->id;

        $this->audit->record('payment.created', 'payment', $paymentId, AuditLogService::ACTOR_SYSTEM, null, null, [
            'order_id'  => $orderId,
            'provider'  => $plugin,
            'amount'    => (string) $order->total,
            'currency'  => (string) $order->currency,
            'automatic' => true,
        ]);

        return $paymentId;
    }

    /** Records the provider's id of an automatic charge (set once; a different id is refused). */
    public function attachProviderReference(int $paymentId, string $reference): void
    {
        $this->tx->run(function () use ($paymentId, $reference): void {
            $payment = $this->lockPayment($paymentId);

            if ($payment->provider_reference !== null && $payment->provider_reference !== '') {
                if (!hash_equals((string) $payment->provider_reference, $reference)) {
                    throw new StateConflictException('COM_JSM_ERROR_PAYMENT_REFERENCE_CONFLICT');
                }

                return;
            }

            $row = (object) ['id' => $paymentId, 'provider_reference' => mb_substr($reference, 0, 191), 'modified' => $this->now()];
            $this->db->updateObject('#__jsm_payments', $row, 'id');
        });
    }

    /**
     * An automatic renewal charge whose call never got an answer has no provider reference, so the provider's
     * events can't find it. A signed event naming its payment number links it here (only an automatic payment of
     * that provider still without a reference); reconcile() then verifies it with the provider as usual, and a
     * charge that arrives after JSM gave up is recorded as unapplied for refund.
     */
    public function linkUnansweredCharge(string $provider, string $paymentNumber, string $reference): ?object
    {
        $payment = $this->findByNumber($paymentNumber);

        if ($payment === null || $payment->provider !== $provider || ($payment->provider_reference !== null && $payment->provider_reference !== '')
            || self::instructionType($payment) !== self::INSTRUCTION_AUTOMATIC || $this->findByProviderReference($provider, $reference) !== null) {
            return null;
        }

        $this->attachProviderReference((int) $payment->id, $reference);
        $this->audit->record('payment.reference_linked', 'payment', (int) $payment->id, AuditLogService::ACTOR_PROVIDER, null, null, ['provider_reference' => $reference]);

        return $this->get((int) $payment->id);
    }

    /** Closes a still-pending automatic payment after the provider refused the charge. */
    public function failAutomatic(int $paymentId, string $reason): void
    {
        if ($this->get($paymentId)->status === PaymentStatus::Pending->value) {
            $this->closeOpen($paymentId, PaymentStatus::Failed, AuditLogService::ACTOR_SYSTEM, null, $reason);
        }
    }

    /** Checkout asks the provider to keep the payment method only for a subscription with auto-renew on. */
    private function wantsSavedMethod(object $order): bool
    {
        return !empty($order->subscription_id) && $this->autoRenewOn((int) $order->subscription_id);
    }

    private function autoRenewOn(int $subscriptionId): bool
    {
        return $subscriptionId > 0 && $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('auto_renew_status'))->from($this->db->quoteName('#__jsm_subscriptions'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $subscriptionId, ParameterType::INTEGER)
        )->loadResult() === 'active';
    }

    /** When the order stops accepting payment, if it has a deadline still ahead. */
    private function orderDeadline(object $order): ?\DateTimeImmutable
    {
        if (empty($order->expires_at)) {
            return null;
        }

        $deadline = new \DateTimeImmutable((string) $order->expires_at, new \DateTimeZone('UTC'));

        return $deadline > $this->clock->now() ? $deadline : null;
    }

    /** Locks the order's subscription (if any) then the order, per the global lock order. */
    private function lockOrderChain(int $orderId): object
    {
        $peek = $this->orders->get($orderId);

        if ($peek->subscription_id) {
            $this->tx->lock('#__jsm_subscriptions', (int) $peek->subscription_id);
        }

        return $this->tx->lock('#__jsm_orders', $orderId) ?? throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');
    }

    private function lockPayment(int $paymentId): object
    {
        return $this->tx->lock('#__jsm_payments', $paymentId) ?? throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');
    }

    /** Fulfils inside the caller's transaction; a refused fulfilment keeps the payment (money did arrive). */
    private function fulfil(int $paymentId, string $actorType, ?int $actorId): string
    {
        try {
            return $this->fulfilment->onPaymentSucceeded($paymentId, $actorType, $actorId) ? self::FULFILLED : self::ALREADY;
        } catch (StateConflictException) {
            // OrderFulfilmentService audited order.payment_rejected; the payment stays succeeded for a refund.
            return self::UNAPPLIED;
        }
    }

    /** @param array<string, mixed> $response */
    private function recordCharge(object $payment, string $reference, string $status, array $response, ?int $createdBy, ?string $note): void
    {
        $exists = (int) $this->db->setQuery(
            $this->db->createQuery()->select('COUNT(*)')->from($this->db->quoteName('#__jsm_transactions'))
                ->where([
                    $this->db->quoteName('provider') . ' = :p',
                    $this->db->quoteName('provider_reference') . ' = :r',
                    $this->db->quoteName('type') . ' = ' . $this->db->quote('charge'),
                ])
                ->bind(':p', $payment->provider)->bind(':r', $reference)
        )->loadResult();

        if ($exists > 0) {
            return;
        }

        $row = (object) [
            'payment_id'         => (int) $payment->id,
            'order_id'           => (int) $payment->order_id,
            'type'               => 'charge',
            'status'             => $status,
            'amount'             => (string) $payment->amount,
            'currency'           => (string) $payment->currency,
            'provider'           => (string) $payment->provider,
            'provider_reference' => $reference,
            'provider_response'  => json_encode(AuditLogService::redact($response), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'note'               => $note !== null ? mb_substr($note, 0, 500) : null,
            'created_by'         => $createdBy,
            'created'            => $this->now(),
        ];
        $this->db->insertObject('#__jsm_transactions', $row, 'id');
    }

    private function verificationProblem(object $payment, VerificationResult $result): ?string
    {
        if ($result->providerReference === null || $payment->provider_reference === null || !hash_equals((string) $payment->provider_reference, $result->providerReference)) {
            return 'provider reference differs';
        }

        if ($result->clientReference !== null && !hash_equals((string) $payment->payment_number, $result->clientReference)) {
            return 'client reference differs';
        }

        if ($result->amount === null) {
            return 'provider reported no amount';
        }

        $due = Money::of((string) $payment->amount, (string) $payment->currency);

        if ($result->amount->currency !== $due->currency) {
            return 'currency ' . $result->amount->currency . ' differs from ' . $due->currency;
        }

        if (!$result->amount->equals($due)) {
            return 'amount ' . $result->amount->toDecimal() . ' differs from ' . $due->toDecimal();
        }

        return null;
    }

    /** Closes an open (pending) payment as cancelled / expired / failed. */
    private function closeOpen(int $paymentId, PaymentStatus $target, string $actorType, ?int $actorId, string $reason): void
    {
        $this->tx->run(function () use ($paymentId, $target, $actorType, $actorId, $reason): void {
            $peek = $this->get($paymentId);
            $this->lockOrderChain((int) $peek->order_id);
            $payment = $this->lockPayment($paymentId);

            if ($payment->status !== PaymentStatus::Pending->value || !PaymentStatus::Pending->canTransitionTo($target)) {
                throw new StateConflictException('COM_JSM_ERROR_PAYMENT_NOT_OPEN');
            }

            $row = (object) ['id' => $paymentId, 'status' => $target->value, 'failure_reason' => mb_substr($reason, 0, 500), 'modified' => $this->now()];
            $this->db->updateObject('#__jsm_payments', $row, 'id');
            $this->audit->record('payment.' . $target->value, 'payment', $paymentId, $actorType, $actorId, ['status' => $payment->status], ['status' => $target->value, 'reason' => $reason]);
        });
    }

    /** @return list<object> */
    private function awaiting(int $orderId): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_payments'))
                ->where($this->db->quoteName('order_id') . ' = :id')
                ->whereIn($this->db->quoteName('status'), PaymentStatus::awaitingValues(), ParameterType::STRING)
                ->bind(':id', $orderId, ParameterType::INTEGER)
                ->order($this->db->quoteName('id'))
        )->loadObjectList();
    }

    private function assertPayable(object $order): void
    {
        if ($order->status !== OrderStatus::Pending->value) {
            throw new StateConflictException('COM_JSM_ERROR_ORDER_NOT_OPEN');
        }

        if (Money::of((string) $order->total, (string) $order->currency)->isZero()) {
            throw new StateConflictException('COM_JSM_ERROR_ORDER_NOTHING_TO_PAY');
        }
    }

    private function assertManual(object $payment): void
    {
        if (!$this->isManual($payment)) {
            throw new StateConflictException('COM_JSM_ERROR_PAYMENT_PROVIDER_CONFIRMS');
        }
    }

    /**
     * Whether a payment officer (not the provider) confirms this payment. When its plugin is disabled the stored
     * instruction type decides, so a hosted-checkout payment can never be approved by hand.
     */
    public function isManual(object $payment): bool
    {
        $gateway = $this->registry()->get((string) $payment->provider);

        return $gateway !== null
            ? $gateway->capabilities()->manualVerification
            // Without its plugin, only a slip or QR payment is manual; a redirect or an off-session charge may
            // have been paid at the provider and is never cancelled as if it were a manual payment.
            : !\in_array(self::instructionType($payment), [PaymentInstruction::REDIRECT, self::INSTRUCTION_AUTOMATIC], true);
    }

    private function newNumber(): string
    {
        return mb_substr($this->numberPrefix, 0, 8) . '-P' . $this->clock->now()->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    }

    private function now(): string
    {
        return $this->clock->now()->format(DateRange::DB_FORMAT);
    }
}
