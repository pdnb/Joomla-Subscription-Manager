<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Pdf;

/**
 * The parts of a TrueType (glyf outline) font file that PdfDocument needs: the character map, advance widths,
 * descriptor metrics and a subset of the font program.
 */
final class TrueTypeFont
{
    /** Tables a PDF viewer needs from an embedded CIDFontType2 program. */
    private const SUBSET_TABLES = ['cvt ', 'fpgm', 'glyf', 'head', 'hhea', 'hmtx', 'loca', 'maxp', 'prep'];

    /** @var array<string, self|null> path => font, null when the file is unusable */
    private static array $loaded = [];

    /** @var array<string, array{int, int}> tag => [offset, length] */
    private array $tables = [];

    /** @var array<int, int> code point => glyph id */
    private array $cmap = [];

    /** @var list<int> byte offsets of the glyphs within "glyf", one more than there are glyphs */
    private array $loca = [];

    private int $unitsPerEm = 1000;
    private int $glyphCount = 0;
    private int $metricCount = 0;

    /** @var array{bbox: array{int, int, int, int}, ascent: int, descent: int, capHeight: int, italicAngle: float} */
    private array $metrics;

    /** The font at $path, or null when it is missing or cannot be read. */
    public static function load(string $path): ?self
    {
        if (!\array_key_exists($path, self::$loaded)) {
            $font = null;

            if (is_file($path) && is_readable($path)) {
                try {
                    $font = new self((string) file_get_contents($path));
                } catch (\RuntimeException) {
                    // Damaged file: the caller prints "?" instead.
                }
            }

            self::$loaded[$path] = $font;
        }

        return self::$loaded[$path];
    }

    private function __construct(private readonly string $data)
    {
        $count = $this->u16(4);

        for ($i = 0; $i < $count; $i++) {
            $record = 12 + 16 * $i;
            $offset = $this->u32($record + 8);
            $length = $this->u32($record + 12);

            if ($offset + $length > \strlen($data)) {
                throw new \RuntimeException('Truncated font');
            }

            $this->tables[substr($data, $record, 4)] = [$offset, $length];
        }

        $head = $this->table('head');
        $hhea = $this->table('hhea');

        $this->unitsPerEm  = $this->u16($head + 18);
        $this->glyphCount  = $this->u16($this->table('maxp') + 4);
        $this->metricCount = $this->u16($hhea + 34);
        $this->table('glyf');
        $this->table('hmtx');

        if ($this->unitsPerEm === 0 || $this->glyphCount === 0 || $this->metricCount === 0 || $this->tables['hmtx'][1] < 4 * $this->metricCount) {
            throw new \RuntimeException('Invalid font header');
        }

        $this->readLoca($this->s16($head + 50) === 1);
        $this->readCmap();

        $os2    = $this->tables['OS/2'][0] ?? null;
        $ascent = $this->s16($hhea + 4);
        $post   = $this->tables['post'][0] ?? null;

        $this->metrics = [
            'bbox'        => [$this->scale($this->s16($head + 36)), $this->scale($this->s16($head + 38)), $this->scale($this->s16($head + 40)), $this->scale($this->s16($head + 42))],
            'ascent'      => $this->scale($ascent),
            'descent'     => $this->scale($this->s16($hhea + 6)),
            'capHeight'   => $this->scale($os2 !== null && $this->u16($os2) >= 2 ? $this->s16($os2 + 88) : $ascent),
            'italicAngle' => $post !== null ? $this->s16($post + 4) + $this->u16($post + 6) / 65536 : 0.0,
        ];
    }

    /** Glyph of a code point, 0 when the font has none. */
    public function glyph(int $codePoint): int
    {
        return $this->cmap[$codePoint] ?? 0;
    }

    /** Advance width of a glyph in thousandths of the em. */
    public function width(int $glyph): int
    {
        return $this->scale($this->u16($this->tables['hmtx'][0] + 4 * min($glyph, $this->metricCount - 1)));
    }

    /** @return array{bbox: array{int, int, int, int}, ascent: int, descent: int, capHeight: int, italicAngle: float} */
    public function metrics(): array
    {
        return $this->metrics;
    }

    /**
     * A font program holding only the outlines of the given glyphs. Glyph ids are unchanged (the other glyphs
     * are left empty), so the PDF can address it with an identity map. Returns the whole file when the outlines
     * cannot be followed.
     *
     * @param list<int> $glyphs
     */
    public function subset(array $glyphs): string
    {
        try {
            $keep  = [];
            $queue = [0, ...$glyphs];

            while ($queue !== []) {
                $glyph = array_pop($queue);

                if ($glyph < $this->glyphCount && !isset($keep[$glyph])) {
                    $keep[$glyph] = true;
                    array_push($queue, ...$this->components($glyph));
                }
            }

            return $this->build($keep);
        } catch (\RuntimeException) {
            return $this->data;
        }
    }

    /** @return list<int> the glyphs a composite glyph is drawn from */
    private function components(int $glyph): array
    {
        $start = $this->loca[$glyph];

        if ($this->loca[$glyph + 1] <= $start || $this->s16($this->tables['glyf'][0] + $start) >= 0) {
            return [];
        }

        $pos   = $this->tables['glyf'][0] + $start + 10;
        $parts = [];

        do {
            $flags   = $this->u16($pos);
            $parts[] = $this->u16($pos + 2);
            $pos    += 4 + (($flags & 0x0001) !== 0 ? 4 : 2);
            $pos    += match (true) {
                ($flags & 0x0008) !== 0 => 2,
                ($flags & 0x0040) !== 0 => 4,
                ($flags & 0x0080) !== 0 => 8,
                default                 => 0,
            };
        } while (($flags & 0x0020) !== 0);

        return $parts;
    }

    /** @param array<int, true> $keep */
    private function build(array $keep): string
    {
        $glyf = '';
        $loca = '';

        for ($i = 0; $i < $this->glyphCount; $i++) {
            $loca  .= pack('N', \strlen($glyf));
            $length = $this->loca[$i + 1] - $this->loca[$i];

            if (isset($keep[$i]) && $length > 0) {
                $glyf .= $this->pad(substr($this->data, $this->tables['glyf'][0] + $this->loca[$i], $length));
            }
        }

        $loca .= pack('N', \strlen($glyf));
        $tables = [];

        foreach (self::SUBSET_TABLES as $tag) {
            if (isset($this->tables[$tag])) {
                $tables[$tag] = substr($this->data, ...$this->tables[$tag]);
            }
        }

        $tables['glyf'] = $glyf;
        $tables['loca'] = $loca;
        // checkSumAdjustment cleared; indexToLocFormat = long.
        $tables['head'] = substr_replace(substr_replace($tables['head'], "\0\0\0\0", 8, 4), "\0\1", 50, 2);
        ksort($tables, SORT_STRING);

        $count    = \count($tables);
        $selector = (int) floor(log($count, 2));
        $out      = pack('Nnnnn', 0x00010000, $count, 16 << $selector, $selector, 16 * $count - (16 << $selector));
        $offset   = 12 + 16 * $count;
        $body     = '';
        $headAt   = 0;

        foreach ($tables as $tag => $table) {
            if ($tag === 'head') {
                $headAt = $offset;
            }

            $out    .= $tag . pack('NNN', $this->checksum($table), $offset, \strlen($table));
            $body   .= $this->pad($table);
            $offset += \strlen($this->pad($table));
        }

        $out .= $body;

        return substr_replace($out, pack('N', (0xB1B0AFBA - $this->checksum($out)) & 0xFFFFFFFF), $headAt + 8, 4);
    }

    private function pad(string $s): string
    {
        return $s . str_repeat("\0", (4 - \strlen($s) % 4) % 4);
    }

    private function checksum(string $s): int
    {
        $sum = 0;

        foreach (str_split($this->pad($s), 4096) as $chunk) {
            /** @var array<int, int> $words */
            $words = unpack('N*', $chunk);
            $sum   = ($sum + array_sum($words)) & 0xFFFFFFFF;
        }

        return $sum;
    }

    private function readLoca(bool $long): void
    {
        $start = $this->table('loca');
        $limit = $this->tables['glyf'][1];
        $prior = 0;

        for ($i = 0; $i <= $this->glyphCount; $i++) {
            $offset = $long ? $this->u32($start + 4 * $i) : 2 * $this->u16($start + 2 * $i);

            if ($offset < $prior || $offset > $limit) {
                throw new \RuntimeException('Invalid glyph index');
            }

            $this->loca[] = $prior = $offset;
        }
    }

    /** Reads the full-repertoire (format 12) map when there is one, else the BMP (format 4) map. */
    private function readCmap(): void
    {
        $cmap  = $this->table('cmap');
        $found = [];

        for ($i = 0, $n = $this->u16($cmap + 2); $i < $n; $i++) {
            $record = $cmap + 4 + 8 * $i;
            $sub    = $cmap + $this->u32($record + 4);

            if ($this->u16($record) === 3) {
                $found[$this->u16($sub)] = $sub;
            }
        }

        if (isset($found[12])) {
            $this->readCmap12($found[12]);
        } elseif (isset($found[4])) {
            $this->readCmap4($found[4]);
        }

        if ($this->cmap === []) {
            throw new \RuntimeException('No Unicode character map');
        }
    }

    private function readCmap4(int $sub): void
    {
        $segments = intdiv($this->u16($sub + 6), 2);

        for ($s = 0; $s < $segments; $s++) {
            $end     = $this->u16($sub + 14 + 2 * $s);
            $start   = $this->u16($sub + 16 + 2 * $segments + 2 * $s);
            $delta   = $this->u16($sub + 16 + 4 * $segments + 2 * $s);
            $rangeAt = $sub + 16 + 6 * $segments + 2 * $s;
            $range   = $this->u16($rangeAt);

            for ($c = $start; $c <= $end && $c < 0xFFFF; $c++) {
                if ($range === 0) {
                    $glyph = ($c + $delta) & 0xFFFF;
                } else {
                    $glyph = $this->u16($rangeAt + $range + 2 * ($c - $start));
                    $glyph = $glyph === 0 ? 0 : ($glyph + $delta) & 0xFFFF;
                }

                if ($glyph > 0 && $glyph < $this->glyphCount) {
                    $this->cmap[$c] = $glyph;
                }
            }
        }
    }

    private function readCmap12(int $sub): void
    {
        for ($i = 0, $n = $this->u32($sub + 12); $i < $n; $i++) {
            $group = $sub + 16 + 12 * $i;
            $start = $this->u32($group);
            $end   = $this->u32($group + 4);
            $first = $this->u32($group + 8);

            if ($end < $start || $end > 0x10FFFF) {
                throw new \RuntimeException('Invalid character map');
            }

            for ($c = $start; $c <= $end && $first + $c - $start < $this->glyphCount; $c++) {
                $this->cmap[$c] = $first + $c - $start;
            }
        }
    }

    private function table(string $tag): int
    {
        return $this->tables[$tag][0] ?? throw new \RuntimeException('Font table missing: ' . $tag);
    }

    /** Font units to thousandths of the em. */
    private function scale(int $units): int
    {
        return (int) round($units * 1000 / $this->unitsPerEm);
    }

    private function u16(int $at): int
    {
        if ($at < 0 || $at + 2 > \strlen($this->data)) {
            throw new \RuntimeException('Truncated font');
        }

        return (\ord($this->data[$at]) << 8) | \ord($this->data[$at + 1]);
    }

    private function s16(int $at): int
    {
        $v = $this->u16($at);

        return $v > 0x7FFF ? $v - 0x10000 : $v;
    }

    private function u32(int $at): int
    {
        return ($this->u16($at) << 16) | $this->u16($at + 2);
    }
}
