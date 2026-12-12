<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** A Thai 13-digit taxpayer / national ID number and its check digit. */
final class ThaiTaxId
{
    /** Thirteen digits, the last one (11 - weighted sum of the first twelve mod 11) mod 10, weights 13 down to 2. */
    public static function isValid(string $id): bool
    {
        if (preg_match('/^\d{13}$/D', $id) !== 1) {
            return false;
        }

        $sum = 0;

        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $id[$i] * (13 - $i);
        }

        return (11 - $sum % 11) % 10 === (int) $id[12];
    }
}
