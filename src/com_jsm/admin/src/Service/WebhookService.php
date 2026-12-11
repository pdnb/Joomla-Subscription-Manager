<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\WebhookEvent;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRejectedException;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\Exception\ExecutionFailureException;
use Joomla\Database\ParameterType;

/**
 * Receives provider notifications.
 *
 * 1. The gateway authenticates the request (signature over the raw body, timestamp tolerance, mode) or it is
 *    rejected with 400 and logged without its payload.
 * 2. The event is stored under UNIQUE(provider, event_id): a replayed or retried event that was already
 *    processed is answered 200 "duplicate" and changes nothing.
 * 3. A payment event is never trusted on its own: JSM re-reads the payment from the provider (reconcile), and
 *    applies it only if reference, amount and currency match. Refund events settle only a pending refund of
 *    the same amount.
 * 4. A provider/network failure answers 500, so the provider retries later.
 */
final class WebhookService
{
    public const MAX_BODY_BYTES = 262144;

    /** Headers worth keeping for diagnostics; everything else (and every signature) is dropped. */
    private const KEPT_HEADERS = ['content-type', 'user-agent', 'content-length'];

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly PaymentService $payments,
        private readonly RefundService $refunds
    ) {
    }

    /** @return array{status: int, message: string} */
    public function receive(string $provider, WebhookRequest $request): array
    {
        $gateway = preg_match('/^[a-z0-9_]{1,100}$/', $provider) ? $this->payments->registry()->get($provider) : null;

        if ($gateway === null || !$gateway->capabilities()->webhooks) {
            return ['status' => 404, 'message' => 'unknown provider'];
        }

        if (\strlen($request->rawBody) > self::MAX_BODY_BYTES) {
            return ['status' => 413, 'message' => 'payload too large'];
        }

        try {
            $event = $gateway->handleWebhook($request);
        } catch (WebhookRejectedException $e) {
            $this->log($provider, 'rejected:' . hash('sha256', $request->rawBody), null, false, null, $request, 'rejected', $e->getMessage());

            return ['status' => 400, 'message' => 'rejected'];
        }

        $id = $this->log($provider, $event->eventId, $event->eventType, true, $request->rawBody, $request, 'received', null);

        if ($id === null) {
            $existing = $this->event($provider, $event->eventId);

            if ($existing !== null && \in_array($existing->status, ['processed', 'ignored'], true)) {
                return ['status' => 200, 'message' => 'duplicate'];
            }

            $id = $existing !== null ? (int) $existing->id : 0;
        }

        try {
            [$status, $paymentId, $error] = $this->process($provider, $event);
        } catch (GatewayException $e) {
            $this->finish($id, 'failed', null, mb_substr($e->getMessage(), 0, 1000));

            return ['status' => 500, 'message' => 'retry later'];
        }

        $this->finish($id, $status, $paymentId, $error);

        return ['status' => 200, 'message' => $status];
    }

    /** @return array{0: string, 1: ?int, 2: ?string} */
    private function process(string $provider, WebhookEvent $event): array
    {
        if ($event->kind === WebhookEvent::KIND_PAYMENT && $event->objectReference !== null) {
            $payment = $this->payments->findByProviderReference($provider, $event->objectReference)
                ?? ($event->clientReference !== null ? $this->payments->linkUnansweredCharge($provider, $event->clientReference, $event->objectReference) : null);

            if ($payment === null) {
                return ['ignored', null, 'no payment with this provider reference'];
            }

            $outcome = $this->payments->reconcile((int) $payment->id, AuditLogService::ACTOR_PROVIDER, null);

            return ['processed', (int) $payment->id, $outcome === PaymentService::MISMATCH ? 'verification mismatch (audited)' : null];
        }

        if ($event->kind === WebhookEvent::KIND_REFUND && $event->refund !== null && $event->objectReference !== null) {
            $refund = $this->refunds->findRefund($provider, $event->objectReference);

            if ($refund === null) {
                return ['ignored', null, 'no refund with this provider reference'];
            }

            $this->refunds->settle((int) $refund->id, $event->refund, AuditLogService::ACTOR_PROVIDER, null);

            return ['processed', (int) $refund->payment_id, null];
        }

        return ['ignored', null, null];
    }

    /** Inserts the event; null when (provider, event_id) already exists. */
    private function log(string $provider, string $eventId, ?string $type, bool $valid, ?string $payload, WebhookRequest $request, string $status, ?string $error): ?int
    {
        $headers = array_intersect_key($request->headers, array_flip(self::KEPT_HEADERS));
        $row     = (object) [
            'provider'        => $provider,
            'event_id'        => mb_substr($eventId, 0, 191),
            'event_type'      => $type !== null ? mb_substr($type, 0, 100) : null,
            'signature_valid' => $valid ? 1 : 0,
            'payload'         => $payload,
            'headers'         => json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'status'          => $status,
            'error'           => $error !== null ? mb_substr($error, 0, 1000) : null,
            'attempts'        => 1,
            'received_at'     => $request->receivedAt->format(DateRange::DB_FORMAT),
        ];

        try {
            $this->db->insertObject('#__jsm_webhook_events', $row, 'id');
        } catch (ExecutionFailureException $e) {
            if (!str_contains($e->getMessage(), 'Duplicate') && $e->getCode() !== 1062) {
                throw $e;
            }

            $existing = $this->event($provider, $row->event_id);

            if ($existing !== null) {
                $this->db->setQuery(
                    $this->db->createQuery()->update($this->db->quoteName('#__jsm_webhook_events'))
                        ->set($this->db->quoteName('attempts') . ' = ' . $this->db->quoteName('attempts') . ' + 1')
                        ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $existing->id, ParameterType::INTEGER)
                )->execute();
            }

            return null;
        }

        return (int) $row->id;
    }

    private function finish(int $id, string $status, ?int $paymentId, ?string $error): void
    {
        if ($id <= 0) {
            return;
        }

        $row = (object) [
            'id'           => $id,
            'status'       => $status,
            'payment_id'   => $paymentId,
            'error'        => $error,
            'processed_at' => $this->clock->now()->format(DateRange::DB_FORMAT),
        ];
        $this->db->updateObject('#__jsm_webhook_events', $row, 'id', true);
    }

    private function event(string $provider, string $eventId): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_webhook_events'))
                ->where([$this->db->quoteName('provider') . ' = :p', $this->db->quoteName('event_id') . ' = :e'])
                ->bind(':p', $provider)->bind(':e', $eventId)
        )->loadObject() ?: null;
    }
}
