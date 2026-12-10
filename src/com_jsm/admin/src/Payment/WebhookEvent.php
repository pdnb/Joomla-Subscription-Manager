<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

/**
 * An authenticated provider notification. It only says which object changed: PaymentService re-reads the
 * object from the provider (verifyPayment) or checks it against stored records before changing anything.
 */
final class WebhookEvent
{
    public const KIND_PAYMENT = 'payment';
    public const KIND_REFUND  = 'refund';
    public const KIND_IGNORED = 'ignored';

    public function __construct(
        public readonly string $eventId,
        public readonly string $eventType,
        public readonly string $kind,
        public readonly ?string $objectReference = null,
        public readonly ?RefundResult $refund = null
    ) {
    }
}
