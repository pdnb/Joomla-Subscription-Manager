<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** Neutralises spreadsheet formula injection (CWE-1236) in exported cells. */
final class CsvCell
{
    public static function safe(mixed $value): string
    {
        $value = (string) $value;

        if ($value !== '' && \in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /** @param list<mixed> $row */
    public static function line(array $row): string
    {
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, array_map([self::class, 'safe'], $row), ',', '"', '');
        rewind($fh);
        $line = (string) stream_get_contents($fh);
        fclose($fh);

        return $line;
    }
}
