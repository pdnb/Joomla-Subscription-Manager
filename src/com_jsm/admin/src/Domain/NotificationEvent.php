<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Every e-mail JSM sends. Each case is one com_mails template "com_jsm.<value>" whose subject and body are the
 * language keys COM_JSM_MAIL_<VALUE>_SUBJECT / _BODY, editable in System → Mail Templates.
 *
 * The install script registers the same list (com_jsm/script.php TEMPLATES); a unit test keeps them in step.
 */
enum NotificationEvent: string
{
    case NewSubscription       = 'new_subscription';
    case OrderCreated          = 'order_created';
    case RenewalOrder          = 'renewal_order';
    case PaymentPending        = 'payment_pending';
    case PaymentConfirmed      = 'payment_confirmed';
    case PaymentRejected       = 'payment_rejected';
    case SubscriptionActivated = 'subscription_activated';
    case SubscriptionRenewed   = 'subscription_renewed';
    case RenewalReminderManual = 'renewal_reminder_manual';
    case RenewalReminderAuto   = 'renewal_reminder_auto';
    case GraceStarted          = 'grace_started';
    case SubscriptionExpired   = 'subscription_expired';
    case SubscriptionCancelled = 'subscription_cancelled';
    case PaymentFailed         = 'payment_failed';
    case AutoRenewStopped      = 'auto_renew_stopped';
    case Receipt               = 'receipt';
    case DonationReceipt       = 'donation_receipt';

    private const COMMON = ['name', 'username', 'sitename', 'siteurl', 'link'];

    public function templateId(): string
    {
        return 'com_jsm.' . $this->value;
    }

    /** True when the mail goes to the site's administrators rather than to the member. */
    public function toAdministrators(): bool
    {
        return $this === self::NewSubscription;
    }

    /**
     * Tags the template may use ({PLAN}, {END_DATE} …). Values are plain text; dates are already formatted in the
     * recipient's time zone.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        $specific = match ($this) {
            self::NewSubscription       => ['plan', 'member_email', 'order_number', 'amount'],
            self::OrderCreated          => ['plan', 'order_number', 'amount', 'pay_until'],
            self::RenewalOrder          => ['plan', 'order_number', 'amount', 'end_date', 'pay_until'],
            self::PaymentPending        => ['plan', 'payment_number', 'amount'],
            self::PaymentConfirmed      => ['plan', 'payment_number', 'amount'],
            self::PaymentRejected       => ['plan', 'payment_number', 'amount', 'reason'],
            self::SubscriptionActivated => ['plan', 'start_date', 'end_date'],
            self::SubscriptionRenewed   => ['plan', 'end_date'],
            self::RenewalReminderManual => ['plan', 'end_date', 'days'],
            self::RenewalReminderAuto   => ['plan', 'end_date', 'days', 'amount'],
            self::GraceStarted          => ['plan', 'end_date', 'grace_end'],
            self::SubscriptionExpired   => ['plan', 'end_date'],
            self::SubscriptionCancelled => ['plan', 'end_date'],
            self::PaymentFailed         => ['plan', 'amount', 'reason', 'retry_date'],
            self::AutoRenewStopped      => ['plan', 'amount', 'reason', 'end_date'],
            self::Receipt               => ['receipt_number', 'plan', 'amount', 'description'],
            self::DonationReceipt       => ['receipt_number', 'amount'],
        };

        return array_merge(self::COMMON, $specific);
    }

    public function languageKey(string $part): string
    {
        return 'COM_JSM_MAIL_' . strtoupper($this->value) . '_' . strtoupper($part);
    }
}
