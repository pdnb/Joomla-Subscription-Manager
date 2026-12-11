<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\AutoRenewStatus;
use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\NotificationEvent;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Domain\PlanTerms;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Notification\NotificationFormatter;
use Jsm\Component\Jsm\Administrator\Payment\ChargeResult;
use Jsm\Component\Jsm\Administrator\Payment\ChargeStatus;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\RecurringGatewayInterface;
use Jsm\Component\Jsm\Administrator\Payment\SavedMethodCharge;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Payment\VerificationResult;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Renewal reminders, renewal orders and automatic (provider) charging.
 *
 * Two renewal workflows, decided per subscription by renewalMode():
 *
 * - automatic: auto-renew is on, a payment method was saved with a gateway whose capabilities() report recurring
 *   support, and that gateway implements RecurringGatewayInterface. JSM issues the renewal order and charges the
 *   saved method off-session, retrying on the configured schedule.
 * - manual: everything else (bank transfer, PromptPay, no saved method, auto-renew off). JSM issues the renewal
 *   order (when auto-renew is on) and reminds the member, who pays it like any order. JSM never charges.
 *
 * Every method is safe to run again at any time: reminders and orders are de-duplicated, each charge attempt has a
 * stable idempotency key sent to the provider, and every row is re-checked under its lock before it changes.
 */
final class RenewalService
{
    public const MODE_AUTOMATIC = 'automatic';
    public const MODE_MANUAL    = 'manual';

    /** An attempt whose provider call never got an answer is given up (as a retryable failure) after this long, inside the provider's 24 h idempotency window. */
    public const UNANSWERED_HOURS = 20;

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx,
        private readonly Settings $settings,
        private readonly SubscriptionService $subscriptions,
        private readonly CheckoutService $checkout,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications
    ) {
    }

    // ------------------------------------------------------------------ mode

    public function renewalMode(object $sub): string
    {
        return $this->recurringGateway($sub) !== null ? self::MODE_AUTOMATIC : self::MODE_MANUAL;
    }

    /** The gateway that can charge this subscription's saved method now, or null (manual renewal). */
    public function recurringGateway(object $sub): ?RecurringGatewayInterface
    {
        if ($sub->auto_renew_status !== AutoRenewStatus::Active->value || (string) $sub->provider_token_ref === '' || empty($sub->payment_method_id)) {
            return null;
        }

        $plugin = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('plugin'))->from($this->db->quoteName('#__jsm_payment_methods'))
                ->where([$this->db->quoteName('id') . ' = :id', $this->db->quoteName('state') . ' = 1'])
                ->bind(':id', $sub->payment_method_id, ParameterType::INTEGER)
        )->loadResult();

        $gateway = \is_string($plugin) ? $this->payments->registry()->get($plugin) : null;

        if (!$gateway instanceof RecurringGatewayInterface || !$gateway->capabilities()->recurring || $gateway->configurationErrors() !== []) {
            return null;
        }

        return $gateway;
    }

    // ------------------------------------------------------------------ reminders

    /**
     * The reminder threshold (days before the end date) that applies now: the smallest configured value that is
     * still >= the days left. A job that missed the 7-day reminder and runs 1 day before sends only the 1-day one.
     *
     * @param list<int> $thresholds
     */
    public static function reminderThreshold(int $daysLeft, array $thresholds): ?int
    {
        sort($thresholds);

        foreach ($thresholds as $days) {
            if ($daysLeft <= $days) {
                return $daysLeft >= 0 ? $days : null;
            }
        }

        return null;
    }

    /**
     * Queues renewal reminders for active subscriptions ending within the largest threshold.
     *
     * @return array{considered: int, queued: int}
     */
    public function sendReminders(int $limit = 500): array
    {
        $thresholds = $this->settings->reminderDays;
        $counts     = ['considered' => 0, 'queued' => 0];

        if ($thresholds === []) {
            return $counts;
        }

        $now     = $this->clock->now();
        $nowDb   = $now->format(DateRange::DB_FORMAT);
        $horizon = $now->modify('+' . max($thresholds) . ' days')->format(DateRange::DB_FORMAT);

        $rows = $this->db->setQuery(
            $this->db->createQuery()
                ->select('s.*')
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->where([
                    $this->db->quoteName('s.status') . " = 'active'",
                    $this->db->quoteName('s.cancel_at_period_end') . ' = 0',
                    $this->db->quoteName('s.end_date') . ' > :now',
                    $this->db->quoteName('s.end_date') . ' <= :horizon',
                ])
                ->bind(':now', $nowDb)->bind(':horizon', $horizon)
                ->order($this->db->quoteName('s.end_date'))
                ->setLimit($limit)
        )->loadObjectList();

        foreach ($rows as $sub) {
            $counts['considered']++;
            $end  = new \DateTimeImmutable((string) $sub->end_date, new \DateTimeZone('UTC'));
            $days = self::reminderThreshold(NotificationFormatter::daysUntil($now, $end), $thresholds);
            $plan = $this->plan((int) ($sub->pending_plan_id ?: $sub->plan_id));

            if ($days === null || $plan === null || !PlanTerms::fromPlan($plan)->isRenewable()) {
                continue;
            }

            $automatic = $this->renewalMode($sub) === self::MODE_AUTOMATIC;
            $queued    = $this->notifications->subscriptionEvent(
                $automatic ? NotificationEvent::RenewalReminderAuto : NotificationEvent::RenewalReminderManual,
                (int) $sub->id,
                'renewal_reminder:' . (int) $sub->id . ':' . $sub->end_date . ':' . $days,
                [
                    'days'   => (string) NotificationFormatter::daysUntil($now, $end),
                    'amount' => NotificationFormatter::money(PlanTerms::fromPlan($plan)->price->toDecimal(), PlanTerms::fromPlan($plan)->price->currency),
                ]
            );
            $counts['queued'] += (int) $queued;
        }

        return $counts;
    }

    // ------------------------------------------------------------------ renewal orders

    /**
     * Issues one renewal order per auto-renewing subscription whose next billing date is within the lead time and
     * that has none open. Members on manual renewal are told the order is ready to pay; automatic renewals are
     * charged by chargeDue() and only get the reminder.
     *
     * @return array{issued: int, announced: int, skipped: int}
     */
    public function issueOrders(int $limit = 500): array
    {
        $horizon = $this->clock->now()->modify('+' . $this->settings->renewalLeadDays . ' days')->format(DateRange::DB_FORMAT);
        $pending = OrderStatus::Pending->value;
        $active  = AutoRenewStatus::Active->value;
        $counts  = ['issued' => 0, 'announced' => 0, 'skipped' => 0];

        $ids = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('s.id'))
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->where([
                    $this->db->quoteName('s.auto_renew_status') . ' = :active',
                    $this->db->quoteName('s.status') . " IN ('active', 'grace')",
                    $this->db->quoteName('s.cancel_at_period_end') . ' = 0',
                    $this->db->quoteName('s.next_billing_at') . ' <= :horizon',
                    'NOT EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__jsm_orders', 'o') . ' WHERE '
                        . $this->db->quoteName('o.subscription_id') . ' = ' . $this->db->quoteName('s.id') . ' AND '
                        . $this->db->quoteName('o.status') . ' = :pending AND '
                        . $this->db->quoteName('o.order_type') . " IN ('renewal', 'downgrade'))",
                ])
                ->bind(':active', $active)
                ->bind(':horizon', $horizon)
                ->bind(':pending', $pending)
                ->order($this->db->quoteName('s.next_billing_at'))
                ->setLimit($limit)
        )->loadColumn();

        foreach ($ids as $id) {
            try {
                $announced = $this->tx->run(function () use ($id): bool {
                    $orderId = $this->checkout->issueRenewalOrder((int) $id);
                    $order   = $this->order($orderId);

                    if ($order->status !== OrderStatus::Pending->value || $this->renewalMode($this->subscriptions->get((int) $id)) === self::MODE_AUTOMATIC) {
                        return false;
                    }

                    return $this->notifications->orderEvent(NotificationEvent::RenewalOrder, $orderId, 'renewal_order:' . $orderId);
                });
                $counts['issued']++;
                $counts['announced'] += (int) $announced;
            } catch (StateConflictException | NotFoundException) {
                // Member suspended, plan retired, or changed concurrently: retried next run.
                $counts['skipped']++;
            }
        }

        return $counts;
    }

    // ------------------------------------------------------------------ automatic charging

    /**
     * Charges due automatic renewals: first finishes attempts left open by an earlier run (provider still
     * processing, or no answer received), then starts new attempts for subscriptions whose next billing date is
     * within charge_lead_hours.
     *
     * @return array{charged: int, processing: int, retry_scheduled: int, stopped: int, deferred: int, skipped: int, errors: int}
     */
    public function chargeDue(int $limit = 50): array
    {
        $counts = ['charged' => 0, 'processing' => 0, 'retry_scheduled' => 0, 'stopped' => 0, 'deferred' => 0, 'skipped' => 0, 'errors' => 0];

        $open = $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_charge_attempts'))
                ->where($this->db->quoteName('status') . " IN ('pending', 'processing')")
                ->order($this->db->quoteName('id'))->setLimit($limit)
        )->loadObjectList();

        foreach ($open as $attempt) {
            $this->count($counts, fn (): string => $this->resume($attempt));
        }

        $horizon = $this->clock->now()->modify('+' . $this->settings->chargeLeadHours . ' hours')->format(DateRange::DB_FORMAT);
        $nowDb   = $this->clock->now()->format(DateRange::DB_FORMAT);
        $active  = AutoRenewStatus::Active->value;

        $due = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('s.id'))
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->where([
                    $this->db->quoteName('s.auto_renew_status') . ' = :active',
                    $this->db->quoteName('s.status') . " IN ('active', 'grace')",
                    $this->db->quoteName('s.cancel_at_period_end') . ' = 0',
                    $this->db->quoteName('s.provider_token_ref') . ' IS NOT NULL',
                    // The lead time applies to the first attempt of a cycle; a retry waits for its own date.
                    '((' . $this->db->quoteName('s.renewal_attempts') . ' = 0 AND ' . $this->db->quoteName('s.next_billing_at') . ' <= :horizon) OR ('
                        . $this->db->quoteName('s.renewal_attempts') . ' > 0 AND ' . $this->db->quoteName('s.next_billing_at') . ' <= :now))',
                    'NOT EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__jsm_charge_attempts', 'a') . ' WHERE '
                        . $this->db->quoteName('a.subscription_id') . ' = ' . $this->db->quoteName('s.id') . ' AND '
                        . $this->db->quoteName('a.status') . " IN ('pending', 'processing'))",
                ])
                ->bind(':active', $active)
                ->bind(':horizon', $horizon)
                ->bind(':now', $nowDb)
                ->order($this->db->quoteName('s.next_billing_at'))
                ->setLimit($limit)
        )->loadColumn();

        foreach ($due as $id) {
            $this->count($counts, fn (): string => $this->startAttempt((int) $id));
        }

        return $counts;
    }

    /** @return list<object> latest charge attempts of all subscriptions, newest first */
    public function recentAttempts(int $limit = 25): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select(['a.*', $this->db->quoteName('o.order_number')])
                ->from($this->db->quoteName('#__jsm_charge_attempts', 'a'))
                ->join('LEFT', $this->db->quoteName('#__jsm_orders', 'o'), 'o.id = a.order_id')
                ->order($this->db->quoteName('a.id') . ' DESC')->setLimit($limit)
        )->loadObjectList();
    }

    /** @return list<object> charge attempts of one subscription, newest first */
    public function attempts(int $subscriptionId, int $limit = 50): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()
                ->select('a.*')->select($this->db->quoteName('m.title', 'method_title'))
                ->from($this->db->quoteName('#__jsm_charge_attempts', 'a'))
                ->join('LEFT', $this->db->quoteName('#__jsm_payment_methods', 'm'), $this->db->quoteName('m.plugin') . ' = ' . $this->db->quoteName('a.provider'))
                ->where($this->db->quoteName('a.subscription_id') . ' = :id')->bind(':id', $subscriptionId, ParameterType::INTEGER)
                ->order($this->db->quoteName('a.id') . ' DESC')->setLimit($limit)
        )->loadObjectList();
    }

    /**
     * @param array<string, int>     $counts
     * @param \Closure(): string     $work
     */
    private function count(array &$counts, \Closure $work): void
    {
        try {
            $outcome = $work();
        } catch (\Throwable $e) {
            $this->audit->record('renewal.charge_error', 'system', null, AuditLogService::ACTOR_SYSTEM, null, null, [
                'error' => mb_substr($e::class . ': ' . $e->getMessage(), 0, 500),
            ]);
            $outcome = 'errors';
        }

        $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
    }

    private function startAttempt(int $subscriptionId): string
    {
        $sub     = $this->subscriptions->get($subscriptionId);
        $gateway = $this->recurringGateway($sub);

        if ($gateway === null) {
            return 'skipped'; // manual renewal: the order and reminders cover it
        }

        try {
            $orderId = $this->checkout->issueRenewalOrder($subscriptionId);
        } catch (StateConflictException | NotFoundException) {
            return 'skipped';
        }

        if ($this->order($orderId)->status !== OrderStatus::Pending->value) {
            return 'charged'; // a free renewal was fulfilled when issued
        }

        try {
            $attempt = $this->tx->run(function () use ($subscriptionId, $orderId, $gateway): ?object {
                $sub = $this->subscriptions->lockOrFail($subscriptionId);

                if ($sub->auto_renew_status !== AutoRenewStatus::Active->value || (string) $sub->provider_token_ref === '' || $sub->end_date === null || $this->openAttempt($subscriptionId) !== null) {
                    return null;
                }

                $periodEnd = (string) $sub->end_date;
                $attemptNo = 1 + (int) $this->db->setQuery(
                    $this->db->createQuery()->select('MAX(' . $this->db->quoteName('attempt_no') . ')')->from($this->db->quoteName('#__jsm_charge_attempts'))
                        ->where([$this->db->quoteName('subscription_id') . ' = :id', $this->db->quoteName('period_end') . ' = :end'])
                        ->bind(':id', $subscriptionId, ParameterType::INTEGER)->bind(':end', $periodEnd)
                )->loadResult();

                $paymentId = $this->payments->createAutomatic($orderId, $gateway->getName());
                $now       = $this->clock->now()->format(DateRange::DB_FORMAT);
                $row       = (object) [
                    'subscription_id' => $subscriptionId,
                    'period_end'      => $periodEnd,
                    'attempt_no'      => $attemptNo,
                    'order_id'        => $orderId,
                    'payment_id'      => $paymentId,
                    'provider'        => $gateway->getName(),
                    'idempotency_key' => 'jsm-renew-' . $subscriptionId . '-' . str_replace([' ', '-', ':'], '', $periodEnd) . '-' . $attemptNo,
                    'status'          => 'pending',
                    'created'         => $now,
                    'modified'        => $now,
                ];
                $this->db->insertObject('#__jsm_charge_attempts', $row, 'id');

                return $row;
            });
        } catch (StateConflictException) {
            return 'skipped'; // the member is paying the order themselves right now
        }

        return $attempt === null ? 'skipped' : $this->call($attempt, $gateway);
    }

    /** Continues an attempt an earlier run left open. */
    private function resume(object $attempt): string
    {
        $payment = $this->payments->get((int) $attempt->payment_id);
        $sub     = $this->subscriptions->get((int) $attempt->subscription_id);

        if ($attempt->status === 'processing') {
            // The provider accepted the charge but had not finished: ask again (a webhook may already have done so).
            if ($payment->status === PaymentStatus::Pending->value) {
                $this->payments->reconcile((int) $payment->id, AuditLogService::ACTOR_SYSTEM, null);
                $payment = $this->payments->get((int) $payment->id);
            }

            return match (true) {
                \in_array($payment->status, [PaymentStatus::Succeeded->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value], true) => $this->finish($attempt, 'succeeded', 'charged'),
                $payment->status === PaymentStatus::Pending->value                                                                                         => 'processing',
                default => $this->failed($attempt, $sub, new ChargeResult(ChargeStatus::Failed, $attempt->provider_reference, null, null, true, 'provider_' . $payment->status, (string) $payment->failure_reason)),
            };
        }

        // 'pending': no answer was recorded. Before calling again, make sure charging is still wanted.
        $order = $this->order((int) $attempt->order_id);

        // A provider event may have settled the unanswered charge meanwhile.
        if (\in_array($payment->status, [PaymentStatus::Succeeded->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value], true)) {
            return $this->finish($attempt, 'succeeded', 'charged');
        }

        if ($payment->status !== PaymentStatus::Pending->value || $order->status !== OrderStatus::Pending->value || $sub->auto_renew_status !== AutoRenewStatus::Active->value) {
            if ($payment->status === PaymentStatus::Pending->value) {
                $this->payments->failAutomatic((int) $payment->id, 'automatic charge withdrawn before it was confirmed');
            }

            return $this->finish($attempt, 'cancelled', 'skipped', 'no longer due');
        }

        $gateway = $this->recurringGateway($sub);

        if ($gateway === null || $gateway->getName() !== $attempt->provider) {
            // Gateway disabled meanwhile: retried with the same key once it is back, within the same 20 hours an
            // unanswered call gets; after that the attempt counts as failed so the member can pay another way.
            if ($this->unanswered($attempt)) {
                return 'deferred';
            }

            $this->payments->failAutomatic((int) $payment->id, 'payment gateway unavailable');
            $gone = new ChargeResult(ChargeStatus::Failed, null, null, null, true, 'provider_unavailable', 'The payment gateway was disabled before the charge was confirmed');
            $this->record((int) $attempt->id, $gone);

            return $this->failed($attempt, $sub, $gone);
        }

        return $this->call($attempt, $gateway);
    }

    /** Calls the provider (outside any transaction) and applies the answer. */
    private function call(object $attempt, RecurringGatewayInterface $gateway): string
    {
        $sub     = $this->subscriptions->get((int) $attempt->subscription_id);
        $payment = $this->payments->get((int) $attempt->payment_id);
        $order   = $this->order((int) $attempt->order_id);

        try {
            $result = $gateway->chargeSaved(new SavedMethodCharge(
                (string) $sub->provider_token_ref,
                Money::of((string) $payment->amount, (string) $payment->currency),
                (string) $attempt->idempotency_key,
                (string) $payment->payment_number,
                (string) $order->order_number,
                $this->description($order)
            ));
        } catch (GatewayException $e) {
            if ($this->unanswered($attempt)) {
                $this->touch((int) $attempt->id, 'pending', mb_substr('no answer yet: ' . $e->getMessage(), 0, 500));

                return 'deferred';
            }

            $this->payments->failAutomatic((int) $payment->id, 'provider did not answer');

            $silent = new ChargeResult(ChargeStatus::Failed, null, null, null, true, 'provider_unreachable', mb_substr($e->getMessage(), 0, 300));
            $this->record((int) $attempt->id, $silent);

            return $this->failed($attempt, $sub, $silent);
        }

        if ($result->reference !== null) {
            $this->payments->attachProviderReference((int) $payment->id, $result->reference);
        }

        $this->record((int) $attempt->id, $result);

        switch ($result->status) {
            case ChargeStatus::Succeeded:
                $applied = $this->payments->applyVerification(
                    (int) $payment->id,
                    new VerificationResult(VerificationOutcome::Paid, $result->reference, $result->amount, $result->reference, $result->clientReference, $result->providerResponse),
                    AuditLogService::ACTOR_SYSTEM,
                    null
                );

                if (\in_array($applied, [PaymentService::FULFILLED, PaymentService::ALREADY], true)) {
                    return 'charged';
                }

                // Money taken but not applied (amount mismatch, order closed): PaymentService audited it for review.
                $this->touch((int) $attempt->id, 'error', 'charged but not applied: ' . $applied);

                return 'errors';

            case ChargeStatus::Processing:
                return 'processing';

            default:
                $this->payments->failAutomatic((int) $payment->id, mb_substr('renewal charge ' . $result->status->value . ': ' . ($result->code ?? ''), 0, 500));

                return $this->failed($attempt, $sub, $result);
        }
    }

    /**
     * Retry policy: a declined attempt is retried after renewal_retry_days[n] days until max_renewal_attempts
     * attempts were made in this billing cycle. A permanent decline, a request for the payer's authentication or
     * the last attempt stops automatic renewal; the open renewal order then waits for a manual payment.
     */
    private function failed(object $attempt, object $sub, ChargeResult $result): string
    {
        $reason    = trim(($result->code ?? 'declined') . ($result->message ? ': ' . $result->message : ''));
        $final     = !$result->retryable || $result->status === ChargeStatus::RequiresAction || (int) $attempt->attempt_no >= $this->settings->maxRenewalAttempts;
        $order     = $this->order((int) $attempt->order_id);
        $amount    = NotificationFormatter::money((string) $order->total, (string) $order->currency);
        $memberMsg = NotificationFormatter::text($result->message ?? $result->code ?? '', 200);

        return $this->tx->run(function () use ($attempt, $sub, $result, $reason, $final, $amount, $memberMsg): string {
            $status = $result->status === ChargeStatus::RequiresAction ? 'requires_action' : 'failed';
            $this->touch((int) $attempt->id, $status, mb_substr($reason, 0, 500), $result->retryable && !$final);

            if ($final) {
                if ($this->subscriptions->stopAutoRenew((int) $sub->id, $reason)) {
                    $this->notifications->subscriptionEvent(
                        NotificationEvent::AutoRenewStopped,
                        (int) $sub->id,
                        'auto_renew_stopped:' . (int) $sub->id . ':' . $attempt->period_end,
                        ['reason' => $memberMsg, 'amount' => $amount]
                    );
                }

                return 'stopped';
            }

            $retryAt = $this->clock->now()->modify('+' . $this->settings->retryDelayDays((int) $attempt->attempt_no) . ' days');
            $this->subscriptions->scheduleRenewalRetry((int) $sub->id, $retryAt, $reason);
            $this->notifications->subscriptionEvent(
                NotificationEvent::PaymentFailed,
                (int) $sub->id,
                'payment_failed:' . (int) $attempt->id,
                ['reason' => $memberMsg, 'amount' => $amount],
                ['retry_date' => $retryAt->format(DateRange::DB_FORMAT)]
            );

            return 'retry_scheduled';
        });
    }

    private function finish(object $attempt, string $status, string $outcome, ?string $message = null): string
    {
        $this->touch((int) $attempt->id, $status, $message);

        return $outcome;
    }

    /** Still inside the window in which an unconfirmed charge is asked again rather than counted as failed. */
    private function unanswered(object $attempt): bool
    {
        $created = new \DateTimeImmutable((string) $attempt->created, new \DateTimeZone('UTC'));

        return $created->modify('+' . self::UNANSWERED_HOURS . ' hours') > $this->clock->now();
    }

    private function record(int $attemptId, ChargeResult $result): void
    {
        $row = (object) [
            'id'                 => $attemptId,
            'status'             => $result->status->value,
            'retryable'          => (int) $result->retryable,
            'error_code'         => $result->code !== null ? mb_substr($result->code, 0, 64) : null,
            'message'            => $result->message !== null ? mb_substr($result->message, 0, 500) : null,
            'provider_reference' => $result->reference !== null ? mb_substr($result->reference, 0, 191) : null,
            'provider_response'  => json_encode($result->providerResponse, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: null,
            'modified'           => $this->clock->now()->format(DateRange::DB_FORMAT),
        ];
        $this->db->updateObject('#__jsm_charge_attempts', $row, 'id', true);
    }

    private function touch(int $attemptId, string $status, ?string $message, ?bool $retryable = null): void
    {
        $row = (object) ['id' => $attemptId, 'status' => $status, 'modified' => $this->clock->now()->format(DateRange::DB_FORMAT)];

        if ($message !== null) {
            $row->message = mb_substr($message, 0, 500);
        }

        if ($retryable !== null) {
            $row->retryable = (int) $retryable;
        }

        $this->db->updateObject('#__jsm_charge_attempts', $row, 'id');
    }

    private function openAttempt(int $subscriptionId): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_charge_attempts'))
                ->where([$this->db->quoteName('subscription_id') . ' = :id', $this->db->quoteName('status') . " IN ('pending', 'processing')"])
                ->bind(':id', $subscriptionId, ParameterType::INTEGER)
        )->loadObject() ?: null;
    }

    private function order(int $orderId): object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_orders'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $orderId, ParameterType::INTEGER)
        )->loadObject() ?: throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');
    }

    private function plan(int $planId): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_plans'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $planId, ParameterType::INTEGER)
        )->loadObject() ?: null;
    }

    private function description(object $order): string
    {
        $title = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('plan_title'))->from($this->db->quoteName('#__jsm_order_items'))
                ->where($this->db->quoteName('order_id') . ' = :id')->bind(':id', $order->id, ParameterType::INTEGER)
        )->loadResult();

        return mb_substr('Renewal ' . (string) $order->order_number . ($title ? ' - ' . $title : ''), 0, 250);
    }
}
