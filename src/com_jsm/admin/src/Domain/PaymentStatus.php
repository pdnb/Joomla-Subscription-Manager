<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

enum PaymentStatus: string
{
    /** Created, waiting for the payer (QR shown, redirect pending, transfer not yet reported). */
    case Pending             = 'pending';
    /** Payer submitted evidence (e.g. bank slip); waits for a payment officer. */
    case PendingVerification = 'pending_verification';
    case Succeeded           = 'succeeded';
    case Failed              = 'failed';
    case Rejected            = 'rejected';
    case Cancelled           = 'cancelled';
    case Expired             = 'expired';
    case PartiallyRefunded   = 'partially_refunded';
    case Refunded            = 'refunded';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [
                self::PendingVerification, self::Succeeded, self::Failed,
                self::Cancelled, self::Expired,
            ],
            self::PendingVerification => [self::Succeeded, self::Rejected],
            self::Succeeded           => [self::PartiallyRefunded, self::Refunded],
            self::PartiallyRefunded   => [self::PartiallyRefunded, self::Refunded],
            self::Failed, self::Rejected, self::Cancelled, self::Expired, self::Refunded => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return \in_array($target, $this->allowedTransitions(), true);
    }

    /** Statuses whose (amount - refunded_amount) counts as recognised revenue. */
    public function isRevenueRecognised(): bool
    {
        return $this === self::Succeeded || $this === self::PartiallyRefunded;
    }

    /** @return list<string> */
    public static function revenueValues(): array
    {
        return [self::Succeeded->value, self::PartiallyRefunded->value];
    }

    /** @return list<string> */
    public static function awaitingValues(): array
    {
        return [self::Pending->value, self::PendingVerification->value];
    }
}
