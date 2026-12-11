<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Pdf;

/**
 * Glyph advance widths (units per 1000 em) of the PDF core fonts, indexed by
 * Windows-1252 (WinAnsiEncoding) code 0-255. Values are the published Adobe AFM metrics.
 * Oblique variants share the widths of their upright face; all Courier faces are 600.
 */
final class FontMetrics
{
    /** @var array<string, list<int>> */
    private static array $cache = [];

    /**
     * @param string $baseFont PDF BaseFont name, e.g. "Helvetica-Bold" or "Courier"
     *
     * @return list<int> 256 widths
     */
    public static function widths(string $baseFont): array
    {
        if (isset(self::$cache[$baseFont])) {
            return self::$cache[$baseFont];
        }

        if (str_starts_with($baseFont, 'Courier')) {
            $w = array_fill(0, 256, 600);
        } elseif (str_starts_with($baseFont, 'Helvetica')) {
            $w = str_contains($baseFont, 'Bold') ? self::build(self::bold()) : self::build(self::regular());
        } else {
            throw new \InvalidArgumentException('Unsupported font: ' . $baseFont);
        }

        return self::$cache[$baseFont] = $w;
    }

    /**
     * Expands [startCode => [widths...]] segments into a 256 entry list (gaps are 278).
     *
     * @param array<int, list<int>> $segments
     *
     * @return list<int>
     */
    private static function build(array $segments): array
    {
        $out = array_fill(0, 256, 278);

        foreach ($segments as $start => $list) {
            foreach ($list as $i => $width) {
                $out[$start + $i] = $width;
            }
        }

        return $out;
    }

    /** @return array<int, list<int>> */
    private static function regular(): array
    {
        return [
            32  => [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278],
            48  => [556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015],
            65  => [667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611],
            91  => [278, 278, 278, 469, 556, 333],
            97  => [556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500],
            123 => [334, 260, 334, 584, 350],
            128 => [556, 350, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350],
            144 => [350, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 350, 500, 667],
            160 => [278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333],
            176 => [400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611],
            192 => [667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278],
            208 => [722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611],
            224 => [556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278],
            240 => [556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500],
        ];
    }

    /** @return array<int, list<int>> */
    private static function bold(): array
    {
        return [
            32  => [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278],
            48  => [556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975],
            65  => [722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611],
            91  => [333, 278, 333, 584, 556, 333],
            97  => [556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500],
            123 => [389, 280, 389, 584, 350],
            128 => [556, 350, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350],
            144 => [350, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 350, 500, 667],
            160 => [278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333],
            176 => [400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611],
            192 => [722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278],
            208 => [722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611],
            224 => [556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278],
            240 => [611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556],
        ];
    }
}
