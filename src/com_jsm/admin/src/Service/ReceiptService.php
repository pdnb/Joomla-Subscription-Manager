<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\Countries;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Pdf\DonationReceiptLayout;
use Jsm\Component\Jsm\Administrator\Pdf\ReceiptLayout;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Numbered receipts for successful payments.
 *
 * A receipt freezes what was printed (payer details, description, amount), so later profile or plan edits never
 * change an issued receipt. Membership and donation receipts are two series, each numbered from its own row of
 * #__jsm_sequences, locked FOR UPDATE inside the caller's transaction: concurrent payments get consecutive numbers and
 * a rolled-back payment hands its number back. Issuing is idempotent per payment (UNIQUE payment_id).
 */
final class ReceiptService
{
    public const SEQUENCE          = 'receipt';
    public const DONATION_SEQUENCE = 'donation_receipt';

    public const SERIES_MEMBERSHIP = 'membership';
    public const SERIES_DONATION   = 'donation';

    private const MAX_LOGO_BYTES = 4194304;

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx,
        private readonly Settings $settings,
        private readonly \DateTimeZone $siteZone,
        private readonly ?NotificationService $notifications = null,
        private readonly ?string $rootPath = null
    ) {
    }

    /**
     * Issues the receipt of a succeeded payment and queues the e-mail with the PDF. Does nothing (null) when membership
     * receipts are off or the payment is for nothing; returns the existing receipt when this payment already has one.
     * Donation receipts are issued whether or not membership receipts are on: the donor gave a tax ID to get one.
     *
     * @return int|null receipt id
     */
    public function issueForPayment(int $paymentId, ?\DateTimeImmutable $at = null): ?int
    {
        return $this->tx->run(function () use ($paymentId, $at): ?int {
            $existing = $this->idForPayment($paymentId);

            if ($existing !== null) {
                return $existing;
            }

            $payment = $this->row('#__jsm_payments', $paymentId) ?? throw new NotFoundException('COM_JSM_ERROR_PAYMENT_NOT_FOUND');

            if (Money::of((string) $payment->amount, (string) $payment->currency)->isZero()) {
                return null;
            }

            $order = $this->row('#__jsm_orders', (int) $payment->order_id) ?? throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');
            $orderId = (int) $order->id;

            if ($order->order_type === OrderType::Donation->value) {
                return $this->issueDonation($payment, $order, $at);
            }

            if (!$this->settings->receiptsEnabled) {
                return null;
            }

            $item  =$this->db->setQuery(
                $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_order_items'))
                    ->where($this->db->quoteName('order_id') . ' = :id')->bind(':id', $orderId, ParameterType::INTEGER)
                    ->order($this->db->quoteName('id'))
            )->loadObject() ?: throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');
            $subscription = $order->subscription_id ? $this->row('#__jsm_subscriptions', (int) $order->subscription_id) : null;
            $userId       = (int) $order->user_id;
            $user         = $this->row('#__users', $userId);

            [$seq, $number] = $this->nextNumber(self::SEQUENCE, $this->settings->receiptStart);

            // Another request may have issued this payment's receipt while we waited for the counter lock.
            $existing = $this->idForPayment($paymentId);

            if ($existing !== null) {
                return $existing;
            }

            $now = $this->clock->now();
            $row = (object) [
                'receipt_number'    => $number,
                'seq'               => $seq,
                'series'            => self::SERIES_MEMBERSHIP,
                'payment_id'        => $paymentId,
                'order_id'          => (int) $order->id,
                'user_id'           => $userId,
                'issued_on'         => ($at ?? $now)->setTimezone($this->siteZone)->format('Y-m-d'),
                'source'            => 'jsm',
                'payer_name'        => mb_substr(trim((string) ($user->name ?? '')), 0, 255),
                'payer_affiliation' => mb_substr($this->fieldValue($userId, $this->settings->fieldAffiliation), 0, 500),
                'payer_email'       => mb_substr((string) ($user->email ?? ''), 0, 255),
                'payer_country'     => mb_substr($this->fieldValue($userId, $this->settings->fieldCountry), 0, 255),
                'description'       => mb_substr(self::describe($item, $subscription, $this->siteZone), 0, 500),
                'amount'            => (string) $payment->amount,
                'currency'          => (string) $payment->currency,
                'emailed_at'        => null,
                'created'           => $now->format(DateRange::DB_FORMAT),
            ];
            return $this->store($row);
        });
    }

    /** The donation receipt of a payment: it prints what the donor typed for this donation. Inside a transaction. */
    private function issueDonation(object $payment, object $order, ?\DateTimeImmutable $at): int
    {
        $paymentId = (int) $payment->id;
        $orderId   = (int) $order->id;
        $donation  = $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_donations'))
                ->where($this->db->quoteName('order_id') . ' = :id')->bind(':id', $orderId, ParameterType::INTEGER)
        )->loadObject() ?: throw new NotFoundException('COM_JSM_ERROR_ORDER_NOT_FOUND');
        $user      = $this->row('#__users', (int) $order->user_id);

        [$seq, $number] = $this->nextNumber(self::DONATION_SEQUENCE, $this->settings->donationReceiptStart);

        // Another request may have issued this payment's receipt while we waited for the counter lock.
        $existing = $this->idForPayment($paymentId);

        if ($existing !== null) {
            return $existing;
        }

        $now = $this->clock->now();

        return $this->store((object) [
            'receipt_number'    => $this->settings->donationReceiptPrefix . $number,
            'seq'               => $seq,
            'series'            => self::SERIES_DONATION,
            'payment_id'        => $paymentId,
            'order_id'          => $orderId,
            'user_id'           => (int) $order->user_id,
            'issued_on'         => ($at ?? $now)->setTimezone($this->siteZone)->format('Y-m-d'),
            'source'            => 'jsm',
            'payer_name'        => (string) $donation->donor_name,
            'payer_affiliation' => '',
            'payer_email'       => mb_substr((string) ($user->email ?? ''), 0, 255),
            'payer_country'     => Countries::name((string) $donation->donor_country),
            'payer_tax_id'      => (string) $donation->tax_id,
            'payer_address'     => (string) $donation->address,
            'description'       => 'Donation',
            'amount'            => (string) $payment->amount,
            'currency'          => (string) $payment->currency,
            'emailed_at'        => null,
            'created'           => $now->format(DateRange::DB_FORMAT),
        ]);
    }

    /** Saves a new receipt, audits it and queues its e-mail. */
    private function store(object $row): int
    {
        $this->db->insertObject('#__jsm_receipts', $row, 'id');
        $id = (int) $row->id;

        $this->audit->record('receipt.issued', 'receipt', $id, AuditLogService::ACTOR_SYSTEM, null, null, [
            'receipt_number' => $row->receipt_number,
            'payment_id'     => $row->payment_id,
            'amount'         => $row->amount,
            'currency'       => $row->currency,
        ]);
        $this->notifications?->receiptEvent($id, 'receipt:' . $id);

        return $id;
    }

    /**
     * What the receipt line says. Year-based plans read "Membership fee for 3 years (2026 - 2028)" (one year: "(2026)"),
     * years counted back from the year the subscription now ends; other plans "<plan> (dd-mm-YYYY - dd-mm-YYYY)".
     */
    public static function describe(object $item, ?object $subscription, \DateTimeZone $zone): string
    {
        $title = trim((string) $item->plan_title);
        $end   = self::zoned($subscription->end_date ?? null, $zone);

        if ($end === null || (int) ($item->is_lifetime ?? 0) === 1) {
            return $title;
        }

        if ((string) $item->interval_unit === 'year' && (int) $item->interval_count >= 1) {
            $years = (int) $item->interval_count;
            $last  = (int) $end->format('Y');

            return 'Membership fee for ' . $years . ' ' . ($years > 1 ? 'years' : 'year')
                . ' (' . ($years > 1 ? ($last - $years + 1) . ' - ' : '') . $last . ')';
        }

        $start = self::zoned($subscription->start_date ?? null, $zone);

        return $start === null ? $title : $title . ' (' . $start->format('d-m-Y') . ' - ' . $end->format('d-m-Y') . ')';
    }

    /** @throws NotFoundException */
    public function get(int $id): object
    {
        return $this->row('#__jsm_receipts', $id) ?? throw new NotFoundException('COM_JSM_ERROR_RECEIPT_NOT_FOUND');
    }

    /** The receipt only if it belongs to $userId; the same NotFound as a missing one otherwise (no probing). */
    public function getForUser(int $id, int $userId): object
    {
        $receipt = $this->get($id);

        if ($userId <= 0 || (int) $receipt->user_id !== $userId) {
            throw new NotFoundException('COM_JSM_ERROR_RECEIPT_NOT_FOUND');
        }

        return $receipt;
    }

    /**
     * Receipts of the given payments (id and number only), for download links.
     *
     * @param list<int> $paymentIds
     * @return array<int, object> payment id => receipt
     */
    public function byPayments(array $paymentIds): array
    {
        $paymentIds = array_values(array_filter(array_map('intval', $paymentIds), static fn (int $i): bool => $i > 0));

        if ($paymentIds === []) {
            return [];
        }

        $rows = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName(['id', 'receipt_number', 'payment_id']))
                ->from($this->db->quoteName('#__jsm_receipts'))
                ->whereIn($this->db->quoteName('payment_id'), $paymentIds)
        )->loadObjectList();
        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->payment_id] = $row;
        }

        return $map;
    }

    /** The PDF bytes. */
    public function render(int $id): string
    {
        $receipt = $this->get($id);

        if ($receipt->series === self::SERIES_DONATION) {
            return DonationReceiptLayout::render($receipt, $this->logoBytes(), $this->settings->receiptIssuer, $this->settings->donationReceiptFooter);
        }

        return ReceiptLayout::render($receipt, $this->logoBytes(), $this->settings->receiptIssuer, $this->settings->receiptFooter);
    }

    public static function filename(object $receipt): string
    {
        return 'receipt_' . preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $receipt->receipt_number) . '.pdf';
    }

    /**
     * File name and PDF of one receipt for its owner.
     *
     * @return array{name: string, bytes: string}
     * @throws NotFoundException when the receipt does not exist or belongs to someone else
     */
    public function downloadForUser(int $id, int $userId): array
    {
        $receipt = $this->getForUser($id, $userId);

        return ['name' => self::filename($receipt), 'bytes' => $this->render($id)];
    }

    /**
     * E-mail attachments of a receipt notification (file name => bytes).
     *
     * @return array<string, string>
     */
    public function attachments(int $id): array
    {
        return [self::filename($this->get($id)) => $this->render($id)];
    }

    /**
     * Queues the receipt e-mail again (a new notification each time).
     *
     * @return bool true when queued (false when e-mails are switched off)
     */
    public function resend(int $id, int $actorId): bool
    {
        $receipt = $this->get($id);
        $queued  = $this->notifications?->receiptEvent($id, 'receipt:' . $id . ':resend:' . $this->clock->now()->format('YmdHis') . ':' . bin2hex(random_bytes(3))) ?? false;

        if ($queued) {
            $this->audit->record('receipt.resend', 'receipt', $id, AuditLogService::ACTOR_ADMIN, $actorId, null, ['receipt_number' => (string) $receipt->receipt_number]);
        }

        return $queued;
    }

    /**
     * Reserves the next receipt number. Must run inside the caller's transaction: the counter row stays locked until
     * it ends.
     *
     * @return array{0: int, 1: string} [numeric value, printed number]
     */
    private function nextNumber(string $sequence, int $start): array
    {
        $name = $this->db->quote($sequence);
        $read = 'SELECT ' . $this->db->quoteName('value') . ' FROM ' . $this->db->quoteName('#__jsm_sequences')
            . ' WHERE ' . $this->db->quoteName('name') . ' = ' . $name . ' FOR UPDATE';
        $last = $this->db->setQuery($read)->loadResult();

        if ($last === null) {
            // The install SQL seeds the row; this covers a table restored without it.
            $this->db->setQuery('INSERT IGNORE INTO ' . $this->db->quoteName('#__jsm_sequences') . ' (' . $this->db->quoteName('name') . ', ' . $this->db->quoteName('value') . ') VALUES (' . $name . ', 0)')->execute();
            $last = $this->db->setQuery($read)->loadResult();
        }

        $next = max((int) $last, $start - 1) + 1;
        $this->db->setQuery(
            'UPDATE ' . $this->db->quoteName('#__jsm_sequences') . ' SET ' . $this->db->quoteName('value') . ' = ' . $next
            . ' WHERE ' . $this->db->quoteName('name') . ' = ' . $name
        )->execute();

        return [$next, sprintf('%06d', $next)];
    }

    private function idForPayment(int $paymentId): ?int
    {
        $id = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('id'))->from($this->db->quoteName('#__jsm_receipts'))
                ->where($this->db->quoteName('payment_id') . ' = :p')->bind(':p', $paymentId, ParameterType::INTEGER)
        )->loadResult();

        return $id === null ? null : (int) $id;
    }

    /** Value of a com_users user custom field (by field name); empty when the field or the value does not exist. */
    public function fieldValue(int $userId, string $fieldName): string
    {
        if ($fieldName === '') {
            return '';
        }

        $itemId  = (string) $userId;
        $context = 'com_users.user';
        $value   = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('v.value'))
                ->from($this->db->quoteName('#__fields_values', 'v'))
                ->join('INNER', $this->db->quoteName('#__fields', 'f'), $this->db->quoteName('f.id') . ' = ' . $this->db->quoteName('v.field_id'))
                ->where([
                    $this->db->quoteName('f.context') . ' = :ctx',
                    $this->db->quoteName('f.name') . ' = :name',
                    $this->db->quoteName('f.state') . ' = 1',
                    $this->db->quoteName('v.item_id') . ' = :item',
                ])
                ->bind(':ctx', $context)->bind(':name', $fieldName)->bind(':item', $itemId)
                ->order($this->db->quoteName('v.value'))
                ->setLimit(1)
        )->loadResult();

        return trim(preg_replace('/\s+/', ' ', (string) $value) ?? '');
    }

    /** The configured logo (a path below the web root); null when absent, outside the root or not JPEG/PNG. */
    private function logoBytes(): ?string
    {
        $logo = rawurldecode($this->settings->receiptLogo);
        $root = $this->rootPath !== null && $this->rootPath !== '' ? realpath($this->rootPath) : false;

        if ($logo === '' || $root === false) {
            return null;
        }

        $path = realpath($root . '/' . $logo);

        if ($path === false || !str_starts_with($path, $root . \DIRECTORY_SEPARATOR) || !is_file($path) || filesize($path) > self::MAX_LOGO_BYTES) {
            return null;
        }

        $bytes = (string) file_get_contents($path);
        $size  = @getimagesizefromstring($bytes);

        return $size !== false && \in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) ? $bytes : null;
    }

    private function row(string $table, int $id): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName($table))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
        )->loadObject() ?: null;
    }

    private static function zoned(?string $utc, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        if ($utc === null || $utc === '' || str_starts_with($utc, '0000')) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($zone);
        } catch (\Exception) {
            return null;
        }
    }
}
