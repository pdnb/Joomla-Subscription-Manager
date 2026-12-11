<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Spells a Money amount in English words, without the intl extension.
 *
 * USD reads "Seventy-Five Dollars" / "One Thousand Two Hundred Fifty Dollars and Fifty Cents".
 * Every other currency uses the ISO code and a fraction: "Seventy-Five THB" for whole amounts,
 * "Seventy-Five and 50/100 THB" otherwise. Negative amounts are prefixed with "Minus".
 */
final class AmountInWords
{
    private const ONES = [
        'Zero', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
        'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen',
    ];

    private const TENS = [2 => 'Twenty', 3 => 'Thirty', 4 => 'Forty', 5 => 'Fifty', 6 => 'Sixty', 7 => 'Seventy', 8 => 'Eighty', 9 => 'Ninety'];

    private const SCALES = [1000000000000 => 'Trillion', 1000000000 => 'Billion', 1000000 => 'Million', 1000 => 'Thousand'];

    public static function of(Money $amount): string
    {
        $abs    = abs($amount->minor);
        $whole  = intdiv($abs, 100);
        $cents  = $abs % 100;
        $prefix = $amount->minor < 0 ? 'Minus ' : '';

        if ($amount->currency === 'USD') {
            $text = self::number($whole) . ' ' . ($whole === 1 ? 'Dollar' : 'Dollars');

            if ($cents > 0) {
                $text .= ' and ' . self::number($cents) . ' ' . ($cents === 1 ? 'Cent' : 'Cents');
            }

            return $prefix . $text;
        }

        $text = self::number($whole);

        if ($cents > 0) {
            $text .= sprintf(' and %02d/100', $cents);
        }

        return $prefix . $text . ' ' . $amount->currency;
    }

    private static function number(int $n): string
    {
        if ($n < 1000) {
            return self::below1000($n);
        }

        $parts = [];

        foreach (self::SCALES as $size => $name) {
            if ($n >= $size) {
                $parts[] = self::below1000(intdiv($n, $size)) . ' ' . $name;
                $n      %= $size;
            }
        }

        if ($n > 0) {
            $parts[] = self::below1000($n);
        }

        return implode(' ', $parts);
    }

    private static function below1000(int $n): string
    {
        $words = [];

        if ($n >= 100) {
            $words[] = self::ONES[intdiv($n, 100)] . ' Hundred';
            $n      %= 100;
        }

        if ($n >= 20) {
            $words[] = self::TENS[intdiv($n, 10)] . ($n % 10 > 0 ? '-' . self::ONES[$n % 10] : '');
        } elseif ($n > 0 || $words === []) {
            $words[] = self::ONES[$n];
        }

        return implode(' ', $words);
    }
}
