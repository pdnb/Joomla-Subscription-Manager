<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\NotificationEvent;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Notification\MailMessage;
use Jsm\Component\Jsm\Administrator\Notification\MailSender;
use Jsm\Component\Jsm\Administrator\Notification\NotificationFormatter as Fmt;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\Exception\ExecutionFailureException;
use Joomla\Database\ParameterType;

/**
 * Notification queue (outbox) and history.
 *
 * Business services call the *Event() methods inside their own transactions, so a notification exists exactly when
 * the change that caused it was committed. Each row carries a dedupe key: re-running a job or replaying a webhook
 * never queues the same e-mail twice. Mail is sent later by the scheduled task (send / retry), never inside a
 * billing transaction, and every row keeps its status, attempts and last error as the notification history.
 *
 * Tag values are resolved when queued: dates in the recipient's time zone (user setting, else the site's), in the
 * recipient's language (user setting, else the site default). No secrets, tokens or card data are stored.
 */
final class NotificationService
{
    public const QUEUED    = 'queued';
    public const SENDING   = 'sending';
    public const SENT      = 'sent';
    public const FAILED    = 'failed';
    public const ABANDONED = 'abandoned';
    public const SKIPPED   = 'skipped';

    /** A claimed row whose sender died is picked up again after this long. */
    public const CLAIM_MINUTES = 15;

    /** First retry after 5 minutes, doubling, at most a day. */
    public const BACKOFF_BASE_MINUTES = 5;
    public const BACKOFF_MAX_MINUTES  = 1440;

    /**
     * @param \Closure(): MailSender|MailSender|null                  $sender
     * @param (\Closure(int): array<string, string>)|null              $receiptAttachments file name => bytes of a receipt e-mail
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly Settings $settings,
        private readonly \Closure|MailSender|null $sender = null,
        private readonly ?\Closure $receiptAttachments = null
    ) {
    }

    // ------------------------------------------------------------------ queueing

    /**
     * @param array<string, string>      $extra additional tag values (already plain text)
     * @param array<string, string|null> $extraDates additional UTC datetimes, formatted in the recipient's zone
     * @return bool true when a new row was queued
     */
    public function subscriptionEvent(NotificationEvent $event, int $subscriptionId, string $dedupeKey, array $extra = [], array $extraDates = []): bool
    {
        $sub = $this->row(
            $this->db->createQuery()
                ->select(['s.*', $this->db->quoteName('p.title', 'plan_title')])
                ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
                ->join('LEFT', $this->db->quoteName('#__jsm_plans', 'p'), 'p.id = s.plan_id')
                ->where('s.id = :id')->bind(':id', $subscriptionId, ParameterType::INTEGER)
        );

        if ($sub === null) {
            return false;
        }

        $dates = [
            'start_date' => $sub->start_date,
            'end_date'   => $sub->end_date,
            'grace_end'  => $sub->grace_end,
        ] + $extraDates;

        return $this->queueForUser($event, (int) $sub->user_id, $dedupeKey, 'subscription', $subscriptionId, [
            'plan' => Fmt::text((string) $sub->plan_title),
            'link' => $this->link('index.php?option=com_jsm&view=member'),
        ], $dates, $extra);
    }

    /** @param array<string, string> $extra */
    public function orderEvent(NotificationEvent $event, int $orderId, string $dedupeKey, array $extra = []): bool
    {
        $order = $this->row(
            $this->db->createQuery()
                ->select(['o.*', $this->db->quoteName('i.plan_title'), $this->db->quoteName('s.end_date')])
                ->from($this->db->quoteName('#__jsm_orders', 'o'))
                ->join('LEFT', $this->db->quoteName('#__jsm_order_items', 'i'), 'i.order_id = o.id')
                ->join('LEFT', $this->db->quoteName('#__jsm_subscriptions', 's'), 's.id = o.subscription_id')
                ->where('o.id = :id')->bind(':id', $orderId, ParameterType::INTEGER)
        );

        if ($order === null) {
            return false;
        }

        return $this->queueForUser($event, (int) $order->user_id, $dedupeKey, 'order', $orderId, [
            'plan'         => Fmt::text((string) $order->plan_title),
            'order_number' => (string) $order->order_number,
            'amount'       => Fmt::money((string) $order->total, (string) $order->currency),
            'link'         => $this->link('index.php?option=com_jsm&view=order&id=' . $orderId),
        ], ['pay_until' => $order->expires_at, 'end_date' => $order->end_date], $extra);
    }

    /** @param array<string, string> $extra */
    public function paymentEvent(NotificationEvent $event, int $paymentId, string $dedupeKey, array $extra = []): bool
    {
        $payment = $this->row(
            $this->db->createQuery()
                ->select(['pay.*', $this->db->quoteName('i.plan_title')])
                ->from($this->db->quoteName('#__jsm_payments', 'pay'))
                ->join('LEFT', $this->db->quoteName('#__jsm_order_items', 'i'), 'i.order_id = pay.order_id')
                ->where('pay.id = :id')->bind(':id', $paymentId, ParameterType::INTEGER)
        );

        if ($payment === null) {
            return false;
        }

        return $this->queueForUser($event, (int) $payment->user_id, $dedupeKey, 'payment', $paymentId, [
            // Only a donation's order has no line.
            'plan'           => Fmt::text((string) ($payment->plan_title ?? 'Donation')),
            'payment_number' => (string) $payment->payment_number,
            'amount'         => Fmt::money((string) $payment->amount, (string) $payment->currency),
            'link'           => $this->link('index.php?option=com_jsm&view=payment&id=' . $paymentId),
        ], [], $extra);
    }

    /** Receipt e-mail; the PDF is rendered and attached when the row is sent. */
    public function receiptEvent(int $receiptId, string $dedupeKey): bool
    {
        $receipt = $this->row(
            $this->db->createQuery()
                ->select(['r.*', $this->db->quoteName('i.plan_title')])
                ->from($this->db->quoteName('#__jsm_receipts', 'r'))
                ->join('LEFT', $this->db->quoteName('#__jsm_order_items', 'i'), 'i.order_id = r.order_id')
                ->where('r.id = :id')->bind(':id', $receiptId, ParameterType::INTEGER)
        );

        if ($receipt === null) {
            return false;
        }

        $event = $receipt->series === ReceiptService::SERIES_DONATION ? NotificationEvent::DonationReceipt : NotificationEvent::Receipt;

        return $this->queueForUser($event, (int) $receipt->user_id, $dedupeKey, 'receipt', $receiptId, [
            'receipt_number' => (string) $receipt->receipt_number,
            'plan'           => Fmt::text((string) $receipt->plan_title),
            'amount'         => Fmt::money((string) $receipt->amount, (string) $receipt->currency),
            'description'    => Fmt::text((string) $receipt->description),
            'link'           => $this->link('index.php?option=com_jsm&view=payments'),
        ], [], []);
    }

    /**
     * New paid subscription: one row per administrator address (the option, else users who receive system e-mails).
     *
     * @return int rows queued
     */
    public function adminSubscriptionEvent(int $orderId): int
    {
        $order = $this->row(
            $this->db->createQuery()
                ->select(['o.*', $this->db->quoteName('i.plan_title'), $this->db->quoteName('u.email', 'member_email'), $this->db->quoteName('u.name', 'member_name'), $this->db->quoteName('u.username', 'member_username')])
                ->from($this->db->quoteName('#__jsm_orders', 'o'))
                ->join('LEFT', $this->db->quoteName('#__jsm_order_items', 'i'), 'i.order_id = o.id')
                ->join('LEFT', $this->db->quoteName('#__users', 'u'), 'u.id = o.user_id')
                ->where('o.id = :id')->bind(':id', $orderId, ParameterType::INTEGER)
        );

        if ($order === null || !$this->settings->notificationsEnabled) {
            return 0;
        }

        $tags = [
            'name'         => Fmt::text((string) $order->member_name),
            'username'     => Fmt::text((string) $order->member_username),
            'member_email' => (string) $order->member_email,
            'plan'         => Fmt::text((string) $order->plan_title),
            'order_number' => (string) $order->order_number,
            'amount'       => Fmt::money((string) $order->total, (string) $order->currency),
            'link'         => $this->link('administrator/index.php?option=com_jsm&view=order&id=' . $orderId),
        ];
        $queued = 0;

        foreach ($this->adminRecipients() as $email) {
            $queued += (int) $this->queue(
                NotificationEvent::NewSubscription,
                null,
                $email,
                $this->settings->siteLanguage,
                $tags,
                'new_subscription:' . $orderId . ':' . md5($email),
                'order',
                $orderId
            );
        }

        return $queued;
    }

    /**
     * Inserts one row unless its dedupe key exists. Safe inside a caller's transaction: a duplicate key only
     * fails this statement.
     *
     * @param array<string, string> $tags
     */
    public function queue(
        NotificationEvent $event,
        ?int $userId,
        string $recipient,
        string $language,
        array $tags,
        string $dedupeKey,
        ?string $relatedType,
        ?int $relatedId
    ): bool {
        if (!$this->settings->notificationsEnabled) {
            return false;
        }

        $dedupeKey = mb_substr($dedupeKey, 0, 191);

        if ($this->exists($dedupeKey)) {
            return false;
        }

        $now   = $this->now();
        $valid = filter_var($recipient, FILTER_VALIDATE_EMAIL) !== false;
        $tags += [
            'sitename' => $this->settings->siteName,
            'siteurl'  => $this->settings->siteUrl,
        ];
        $row = (object) [
            'user_id'         => $userId,
            'event'           => $event->value,
            'template_id'     => $event->templateId(),
            'language'        => preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $language) ? $language : $this->settings->siteLanguage,
            'recipient'       => mb_substr($recipient, 0, 255),
            'data'            => json_encode(array_intersect_key($tags, array_flip($event->tags())), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status'          => $valid ? self::QUEUED : self::SKIPPED,
            'attempts'        => 0,
            'last_error'      => $valid ? null : 'recipient has no valid e-mail address',
            'next_attempt_at' => null,
            'dedupe_key'      => $dedupeKey,
            'related_type'    => $relatedType,
            'related_id'      => $relatedId,
            'created'         => $now,
            'modified'        => $now,
        ];

        try {
            $this->db->insertObject('#__jsm_notifications', $row, 'id');
        } catch (ExecutionFailureException $e) {
            if ($e->getCode() === 1062 || str_contains($e->getMessage(), 'Duplicate')) {
                return false; // queued concurrently by another process
            }

            throw $e;
        }

        return true;
    }

    // ------------------------------------------------------------------ delivery

    /**
     * Sends queued notifications (and recovers rows whose sender crashed).
     *
     * @return array{sent: int, failed: int, abandoned: int}
     */
    public function send(int $limit = 50): array
    {
        $now = $this->now();

        return $this->deliver(
            '((' . $this->db->quoteName('status') . ' = ' . $this->db->quote(self::QUEUED) . ')'
            . ' OR (' . $this->db->quoteName('status') . ' = ' . $this->db->quote(self::SENDING) . ' AND ' . $this->db->quoteName('locked_until') . ' < ' . $this->db->quote($now) . '))',
            $limit
        );
    }

    /**
     * Sends failed notifications whose back-off has passed.
     *
     * @return array{sent: int, failed: int, abandoned: int}
     */
    public function retryFailed(int $limit = 50): array
    {
        return $this->deliver(
            '(' . $this->db->quoteName('status') . ' = ' . $this->db->quote(self::FAILED)
            . ' AND (' . $this->db->quoteName('next_attempt_at') . ' IS NULL OR ' . $this->db->quoteName('next_attempt_at') . ' <= ' . $this->db->quote($this->now()) . '))',
            $limit
        );
    }

    /** An administrator puts a failed, abandoned or skipped notification back in the queue. */
    public function requeue(int $id): void
    {
        $row = $this->get($id);

        if (!\in_array($row->status, [self::FAILED, self::ABANDONED, self::SKIPPED], true)) {
            throw new StateConflictException('COM_JSM_ERROR_NOTIFICATION_NOT_REQUEUEABLE');
        }

        if (filter_var((string) $row->recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new StateConflictException('COM_JSM_ERROR_NOTIFICATION_NO_RECIPIENT');
        }

        $update = (object) [
            'id'              => $id,
            'status'          => self::QUEUED,
            'attempts'        => 0,
            'next_attempt_at' => null,
            'locked_until'    => null,
            'modified'        => $this->now(),
        ];
        $this->db->updateObject('#__jsm_notifications', $update, 'id', true);
    }

    /** @throws NotFoundException */
    public function get(int $id): object
    {
        return $this->row(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_notifications'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
        ) ?? throw new NotFoundException('COM_JSM_ERROR_NOTIFICATION_NOT_FOUND');
    }

    /** @return list<object> notifications about one record, newest first */
    public function forRelated(string $type, int $id, int $limit = 50): array
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_notifications'))
                ->where([$this->db->quoteName('related_type') . ' = :t', $this->db->quoteName('related_id') . ' = :id'])
                ->bind(':t', $type)->bind(':id', $id, ParameterType::INTEGER)
                ->order($this->db->quoteName('id') . ' DESC')->setLimit($limit)
        )->loadObjectList();
    }

    /** Minutes to wait after failed attempt number $attempt (1-based). */
    public static function backoffMinutes(int $attempt): int
    {
        $minutes = self::BACKOFF_BASE_MINUTES * (2 ** min(max($attempt, 1) - 1, 16));

        return (int) min($minutes, self::BACKOFF_MAX_MINUTES);
    }

    /** @return array{sent: int, failed: int, abandoned: int} */
    private function deliver(string $condition, int $limit): array
    {
        $counts = ['sent' => 0, 'failed' => 0, 'abandoned' => 0];
        $ids    = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('id'))->from($this->db->quoteName('#__jsm_notifications'))
                ->where($condition)->order($this->db->quoteName('id'))->setLimit(max(1, $limit))
        )->loadColumn();

        foreach ($ids as $id) {
            $row = $this->claim((int) $id, $condition);

            if ($row === null) {
                continue; // another sender took it
            }

            $outcome          = $this->deliverOne($row);
            $counts[$outcome] = $counts[$outcome] + 1;
        }

        return $counts;
    }

    /**
     * Marks a row as being sent (conditional UPDATE: only one process wins) and counts the attempt before sending,
     * so a crash mid-send still uses up an attempt.
     */
    private function claim(int $id, string $condition): ?object
    {
        $now   = $this->clock->now();
        $query = $this->db->createQuery()
            ->update($this->db->quoteName('#__jsm_notifications'))
            ->set([
                $this->db->quoteName('status') . ' = ' . $this->db->quote(self::SENDING),
                $this->db->quoteName('locked_until') . ' = ' . $this->db->quote($now->modify('+' . self::CLAIM_MINUTES . ' minutes')->format(DateRange::DB_FORMAT)),
                $this->db->quoteName('attempts') . ' = ' . $this->db->quoteName('attempts') . ' + 1',
                $this->db->quoteName('modified') . ' = ' . $this->db->quote($now->format(DateRange::DB_FORMAT)),
            ])
            ->where([$this->db->quoteName('id') . ' = ' . $id, $condition]);
        $this->db->setQuery($query)->execute();

        if ($this->db->getAffectedRows() !== 1) {
            return null;
        }

        return $this->get($id);
    }

    /** @return 'sent'|'failed'|'abandoned' */
    private function deliverOne(object $row): string
    {
        $tags = json_decode((string) $row->data, true);

        try {
            $this->sender()->send(new MailMessage(
                (string) $row->template_id,
                (string) $row->language,
                (string) $row->recipient,
                (string) (\is_array($tags) ? ($tags['name'] ?? '') : ''),
                \is_array($tags) ? array_map('strval', $tags) : [],
                $this->attachmentsFor($row)
            ));
            $error = null;
        } catch (\Throwable $e) {
            $error = mb_substr(($e::class === \RuntimeException::class ? '' : (new \ReflectionClass($e))->getShortName() . ': ') . $e->getMessage(), 0, 1000);
        }

        $now      = $this->clock->now();
        $attempts = (int) $row->attempts;
        $outcome  = $error === null ? self::SENT : ($attempts >= $this->settings->notificationMaxAttempts ? self::ABANDONED : self::FAILED);
        $update   = (object) [
            'id'              => (int) $row->id,
            'status'          => $outcome,
            'last_error'      => $error,
            'locked_until'    => null,
            'sent_at'         => $error === null ? $now->format(DateRange::DB_FORMAT) : null,
            'next_attempt_at' => $outcome === self::FAILED ? $now->modify('+' . self::backoffMinutes($attempts) . ' minutes')->format(DateRange::DB_FORMAT) : null,
            'modified'        => $now->format(DateRange::DB_FORMAT),
        ];
        $this->db->updateObject('#__jsm_notifications', $update, 'id', true);

        if ($outcome === self::SENT && self::isReceipt($row)) {
            $emailed = (object) ['id' => (int) $row->related_id, 'emailed_at' => $now->format(DateRange::DB_FORMAT)];
            $this->db->updateObject('#__jsm_receipts', $emailed, 'id');
        }

        return $outcome;
    }

    /** A receipt e-mail of either series: it carries the PDF and marks the receipt as sent. */
    private static function isReceipt(object $row): bool
    {
        return $row->related_type === 'receipt'
            && \in_array($row->event, [NotificationEvent::Receipt->value, NotificationEvent::DonationReceipt->value], true);
    }

    /** @return array<string, string> file name => bytes (the receipt PDF for receipt e-mails) */
    private function attachmentsFor(object $row): array
    {
        if (!self::isReceipt($row)) {
            return [];
        }

        if ($this->receiptAttachments === null) {
            throw new \RuntimeException('Receipt rendering is not configured');
        }

        return ($this->receiptAttachments)((int) $row->related_id);
    }

    private function sender(): MailSender
    {
        $sender = $this->sender instanceof \Closure ? ($this->sender)() : $this->sender;

        if (!$sender instanceof MailSender) {
            throw new \RuntimeException('No mail sender configured');
        }

        return $sender;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param array<string, string>      $tags
     * @param array<string, string|null> $dates UTC database values, formatted in the recipient's time zone
     * @param array<string, string>      $extra
     */
    private function queueForUser(NotificationEvent $event, int $userId, string $dedupeKey, string $relatedType, int $relatedId, array $tags, array $dates, array $extra): bool
    {
        if (!$this->settings->notificationsEnabled || $this->exists(mb_substr($dedupeKey, 0, 191))) {
            return false;
        }

        $user = $this->row(
            $this->db->createQuery()->select($this->db->quoteName(['id', 'name', 'username', 'email', 'block', 'params']))
                ->from($this->db->quoteName('#__users'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $userId, ParameterType::INTEGER)
        );

        $params   = json_decode((string) ($user->params ?? ''), true);
        $params   = \is_array($params) ? $params : [];
        $timezone = \is_string($params['timezone'] ?? null) && $params['timezone'] !== '' ? $params['timezone'] : $this->settings->siteTimezone;
        $language = \is_string($params['language'] ?? null) && $params['language'] !== '' ? $params['language'] : $this->settings->siteLanguage;

        foreach ($dates as $key => $utc) {
            $tags[$key] = Fmt::date($utc, $timezone);
        }

        $tags = $extra + $tags + [
            'name'     => Fmt::text((string) ($user->name ?? '')),
            'username' => Fmt::text((string) ($user->username ?? '')),
        ];

        // Blocked or deleted accounts get no mail; the row still records that the event happened.
        $recipient = $user !== null && (int) $user->block === 0 ? (string) $user->email : '';

        return $this->queue($event, $userId, $recipient, $language, $tags, $dedupeKey, $relatedType, $relatedId);
    }

    /** @return list<string> */
    private function adminRecipients(): array
    {
        if ($this->settings->adminEmails !== []) {
            return $this->settings->adminEmails;
        }

        $emails = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('email'))->from($this->db->quoteName('#__users'))
                ->where([$this->db->quoteName('sendEmail') . ' = 1', $this->db->quoteName('block') . ' = 0'])
                ->order($this->db->quoteName('id'))->setLimit(10)
        )->loadColumn();

        return array_values(array_filter(array_map('strval', $emails), static fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
    }

    /** Absolute link for e-mails; empty when no site URL is known (CLI without the option set). */
    private function link(string $path): string
    {
        return $this->settings->siteUrl === '' ? '' : $this->settings->siteUrl . '/' . $path;
    }

    private function exists(string $dedupeKey): bool
    {
        return (bool) $this->db->setQuery(
            $this->db->createQuery()->select('1')->from($this->db->quoteName('#__jsm_notifications'))
                ->where($this->db->quoteName('dedupe_key') . ' = :k')->bind(':k', $dedupeKey)
        )->loadResult();
    }

    private function row(\Joomla\Database\QueryInterface $query): ?object
    {
        return $this->db->setQuery($query)->loadObject() ?: null;
    }

    private function now(): string
    {
        return $this->clock->now()->format(DateRange::DB_FORMAT);
    }
}
