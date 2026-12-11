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
    public function __construct(
        public readonly string $defaultCurrency = 'THB',
        public readonly int $graceDays = 3,
        public readonly int $orderExpiryHours = 72,
        public readonly string $orderPrefix = 'JSM',
        public readonly int $renewalLeadDays = 7,
        public readonly int $maxRenewalAttempts = 3,
        public readonly string $privateStoragePath = '',
        public readonly int $slipMaxKb = 5120,
        public readonly int $downloadMaxMb = 200
    ) {
    }

    public static function fromParams(Registry $params): self
    {
        return self::fromArray($params->toArray());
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
            self::clamp((int) $get('download_max_size_mb', 200), 1, 2048)
        );
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
