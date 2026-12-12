<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Joomla\Registry\Registry;

/**
 * Component options needed by the billing services, read once and clamped to the ranges config.xml allows,
 * so a hand-edited params row cannot produce negative grace periods or zero-hour order expiry.
 */
final class Settings
{
    public const DEFAULT_RECEIPT_FOOTER = 'This official receipt is a computer-generated advice and requires no signature.';

    public function __construct(
        public readonly string $defaultCurrency = 'THB',
        public readonly int $graceDays = 3,
        public readonly int $orderExpiryHours = 72,
        public readonly string $orderPrefix = 'JSM',
        public readonly int $renewalLeadDays = 7,
        public readonly int $maxRenewalAttempts = 3,
        public readonly string $privateStoragePath = '',
        public readonly int $slipMaxKb = 5120,
        public readonly int $downloadMaxMb = 200,
        /** @var list<int> days before the end date, largest first */
        public readonly array $reminderDays = [7, 1],
        /** @var list<int> days to wait before automatic charge retry 1, 2, … (the last value repeats) */
        public readonly array $retryDays = [1, 3],
        public readonly bool $notificationsEnabled = true,
        public readonly int $notificationMaxAttempts = 5,
        /** @var list<string> */
        public readonly array $adminEmails = [],
        /** Absolute site URL used for links in e-mails sent by scheduled tasks (no request host there). */
        public readonly string $siteUrl = '',
        public readonly string $siteName = '',
        public readonly string $siteTimezone = 'UTC',
        public readonly string $siteLanguage = 'en-GB',
        /** Automatic charges run this many hours before next_billing_at, so the renewal is paid before access ends. */
        public readonly int $chargeLeadHours = 24,
        public readonly bool $receiptsEnabled = true,
        /** The next receipt number is at least this value (continues a number series that started elsewhere). */
        public readonly int $receiptStart = 1,
        /** Joomla media path of the logo printed on receipts (JPEG or PNG); empty for none. */
        public readonly string $receiptLogo = '',
        /** Header lines (issuer name, address) printed at the top left of a receipt. */
        public readonly string $receiptIssuer = '',
        public readonly string $receiptFooter = self::DEFAULT_RECEIPT_FOOTER,
        /** Names of the com_users user custom fields printed as Affiliation and Country. */
        public readonly string $fieldAffiliation = 'affiliation',
        public readonly string $fieldCountry = 'country_of_citizenship',
        public readonly bool $donationsEnabled = false,
        /** Donation limits as decimal strings in the donation currency (DonationService::CURRENCY). */
        public readonly string $donationMin = '10.00',
        public readonly string $donationMax = '50000.00',
        /** @var list<int> amounts offered as buttons */
        public readonly array $donationPresets = [25, 50, 100, 500],
        /** @var list<string> payment method plugins a donor may use */
        public readonly array $donationMethods = ['twoctwop'],
        /** Starts every donation receipt number; letters, so they never collide with membership receipts. */
        public readonly string $donationReceiptPrefix = 'D',
        /** The next donation receipt number is at least this value. */
        public readonly int $donationReceiptStart = 1,
        /** Plain text above the donation form. */
        public readonly string $donationIntro = '',
        public readonly string $donationReceiptFooter = self::DEFAULT_RECEIPT_FOOTER
    ) {
    }

    /** Wait before automatic charge retry number $retry (1 = first retry). */
    public function retryDelayDays(int $retry): int
    {
        if ($this->retryDays === []) {
            return 1;
        }

        return $this->retryDays[min(max($retry, 1), \count($this->retryDays)) - 1];
    }

    /** @param array{sitename?: string, offset?: string, live_site?: string, language?: string} $site Joomla global configuration values */
    public static function fromParams(Registry $params, array $site = []): self
    {
        return self::fromArray($params->toArray() + array_filter([
            '_sitename' => $site['sitename'] ?? null,
            '_offset'   => $site['offset'] ?? null,
            '_live_site' => $site['live_site'] ?? null,
            '_language' => $site['language'] ?? null,
        ], static fn ($v): bool => $v !== null && $v !== ''));
    }

    /** @param array<string, mixed> $params */
    public static function fromArray(array $params): self
    {
        $get      = static fn (string $key, int|string $default): string => (string) ($params[$key] ?? $default);
        $currency = strtoupper($get('default_currency', 'THB'));
        $prefix   = strtoupper($get('order_number_prefix', 'JSM'));
        $storage  = trim($get('private_storage_path', ''));

        if ($storage === '' && \defined('JPATH_ROOT')) {
            $storage = \dirname(JPATH_ROOT) . '/jsm_private';
        }

        return new self(
            preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'THB',
            self::clamp((int) $get('grace_days', 3), 0, 365),
            self::clamp((int) $get('order_expiry_hours', 72), 1, 720),
            preg_match('/^[A-Z0-9]{1,8}$/', $prefix) ? $prefix : 'JSM',
            self::clamp((int) $get('renewal_lead_days', 7), 0, 60),
            self::clamp((int) $get('max_renewal_attempts', 3), 1, 10),
            $storage,
            self::clamp((int) $get('slip_max_size_kb', 5120), 100, 20480),
            self::clamp((int) $get('download_max_size_mb', 200), 1, 2048),
            array_reverse(self::intList($get('reminder_days', '7,1'), 1, 60, 5)),
            self::intList($get('renewal_retry_days', '1,3'), 1, 30, 9, false),
            (int) $get('notifications_enabled', 1) === 1,
            self::clamp((int) $get('notification_max_attempts', 5), 1, 20),
            self::emails($get('admin_notification_emails', '')),
            self::siteUrl($get('email_site_url', '') ?: $get('_live_site', '')),
            mb_substr(trim($get('_sitename', '')), 0, 200),
            self::timezone($get('_offset', 'UTC')),
            preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $get('_language', 'en-GB')) ? $get('_language', 'en-GB') : 'en-GB',
            self::clamp((int) $get('charge_lead_hours', 24), 0, 168),
            (int) $get('receipts_enabled', 1) === 1,
            self::clamp((int) $get('receipt_start', 1), 1, 999999999),
            self::mediaPath($get('receipt_logo', '')),
            mb_substr(trim(str_replace("\r", '', $get('receipt_issuer', ''))), 0, 1000),
            mb_substr(trim($get('receipt_footer', self::DEFAULT_RECEIPT_FOOTER)), 0, 500),
            self::fieldName($get('field_affiliation', 'affiliation'), 'affiliation'),
            self::fieldName($get('field_country', 'country_of_citizenship'), 'country_of_citizenship'),
            (int) $get('donations_enabled', 0) === 1,
            self::amount($get('donation_min_amount', '10'), '10.00'),
            self::amount($get('donation_max_amount', '50000'), '50000.00'),
            self::intList($get('donation_presets', '25,50,100,500'), 1, 999999999, 8),
            self::plugins($params['donation_methods'] ?? 'twoctwop'),
            self::receiptPrefix($get('donation_receipt_prefix', 'D')),
            self::clamp((int) $get('donation_receipt_start', 1), 1, 999999999),
            mb_substr(trim(str_replace("\r", '', $get('donation_intro', ''))), 0, 2000),
            mb_substr(trim($get('donation_receipt_footer', self::DEFAULT_RECEIPT_FOOTER)), 0, 500)
        );
    }

    /**
     * "7, 1" -> [1, 7]: integers within range, unique and sorted ascending (or in the given order), at most $max.
     *
     * @return list<int>
     */
    public static function intList(string $value, int $min, int $maxValue, int $max, bool $sort = true): array
    {
        $out = [];

        foreach (preg_split('/[\s,;]+/', $value) ?: [] as $part) {
            if ($part !== '' && ctype_digit($part)) {
                $n = (int) $part;

                if ($n >= $min && $n <= $maxValue && ($sort ? !\in_array($n, $out, true) : true)) {
                    $out[] = $n;
                }
            }
        }

        if ($sort) {
            sort($out);
        }

        return \array_slice($out, 0, $max);
    }

    /** @return list<string> */
    private static function emails(string $value): array
    {
        $out = [];

        foreach (preg_split('/[\s,;]+/', $value) ?: [] as $part) {
            if ($part !== '' && filter_var($part, FILTER_VALIDATE_EMAIL) && !\in_array(strtolower($part), $out, true)) {
                $out[] = strtolower($part);
            }
        }

        return \array_slice($out, 0, 10);
    }

    /** Only http(s) URLs without query or fragment; trailing slash removed. */
    private static function siteUrl(string $value): string
    {
        $value = trim($value);

        if ($value === '' || !preg_match('#^https?://[^\s/?\#]+(/[^\s?\#]*)?$#i', $value)) {
            return '';
        }

        return rtrim($value, '/');
    }

    /** Joomla's media field stores "images/logo.png#joomlaImage://local-images/logo.png?width=1&height=2": keep the path. */
    private static function mediaPath(string $value): string
    {
        $path = trim(explode('#', $value, 2)[0]);

        return str_contains($path, '..') || str_contains($path, "\0") ? '' : ltrim($path, '/\\');
    }

    private static function fieldName(string $value, string $default): string
    {
        $value = trim($value);

        return preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $value) ? $value : $default;
    }

    private static function timezone(string $value): string
    {
        return \in_array($value, \DateTimeZone::listIdentifiers(), true) ? $value : 'UTC';
    }

    /** A positive amount with at most two decimals, as a decimal string; anything else gives the default. */
    private static function amount(string $value, string $default): string
    {
        return preg_match('/^\d{1,9}(\.\d{1,2})?$/D', trim($value)) === 1 && (float) $value >= 1 ? trim($value) : $default;
    }

    /**
     * Plugin names from a multiple-choice option (array) or a comma-separated string. The offline method only labels
     * payments staff recorded by hand, so it is never one of them.
     *
     * @return list<string>
     */
    private static function plugins(mixed $value): array
    {
        $out = [];

        foreach (\is_array($value) ? $value : (preg_split('/[\s,;]+/', (string) $value) ?: []) as $part) {
            $part = \is_string($part) ? trim($part) : '';

            if (preg_match('/^[a-z0-9_]{1,50}$/D', $part) === 1 && $part !== PaymentService::OFFLINE_PLUGIN && !\in_array($part, $out, true)) {
                $out[] = $part;
            }
        }

        return $out;
    }

    private static function receiptPrefix(string $value): string
    {
        $value = strtoupper(trim($value));

        return preg_match('/^[A-Z]{1,6}-?$/D', $value) === 1 ? $value : 'D';
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
