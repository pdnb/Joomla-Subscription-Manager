<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Helper;

use Jsm\Component\Jsm\Administrator\Domain\BillingTerms;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Joomla\CMS\Language\Text;

/** Presentation helpers. Every return value is HTML-safe. */
final class JsmHtml
{
    /** Formats a DECIMAL string with thousands separators without float conversion. */
    public static function money(string $amount, string $currency): string
    {
        try {
            $decimal = Money::of($amount, $currency)->toDecimal();
        } catch (\InvalidArgumentException) {
            return '&ndash;';
        }

        $negative = str_starts_with($decimal, '-');
        [$int, $frac] = explode('.', ltrim($decimal, '-'));
        $grouped = strrev(implode(',', str_split(strrev($int), 3)));

        return htmlspecialchars(($negative ? '-' : '') . $grouped . '.' . $frac . ' ' . strtoupper($currency), ENT_QUOTES, 'UTF-8');
    }

    /** "Ends every 31 December" for plans with a fixed expiry date, else an empty string. */
    public static function fixedEnd(object $plan): string
    {
        $fixed = BillingTerms::fixedEnd($plan);

        return $fixed === null ? '' : htmlspecialchars(Text::sprintf($fixed[0], $fixed[1][0], Text::_($fixed[1][1])), ENT_QUOTES, 'UTF-8');
    }

    /** Bootstrap badge for a status value; $label is the already-translated text (defaults to the raw value). */
    public static function statusBadge(string $status, ?string $label = null): string
    {
        $class = match ($status) {
            'active', 'succeeded', 'paid', 'sent', 'processed', 'charge' => 'bg-success',
            'pending', 'pending_verification', 'grace', 'queued'         => 'bg-warning text-dark',
            'failed', 'rejected', 'expired', 'chargeback', 'suspended'               => 'bg-danger',
            'refunded', 'partially_refunded', 'refund'                   => 'bg-info text-dark',
            default                                                      => 'bg-secondary',
        };

        return '<span class="badge ' . $class . '">' . htmlspecialchars($label ?? $status, ENT_QUOTES, 'UTF-8') . '</span>';
    }
}
