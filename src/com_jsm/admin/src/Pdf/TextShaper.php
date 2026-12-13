<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Pdf;

/**
 * Turns UTF-8 text into runs, one per font:
 *
 * 1. whatever Windows-1252 can encode stays in the core font of the document;
 * 2. Thai is drawn with TH Sarabun New, other scripts that need no shaping (extended Latin, Greek, Cyrillic ...)
 *    with DejaVu Sans Mono, both embedded;
 * 3. Chinese, Japanese and Korean use the standard CID fonts of PDF viewers, which are not embedded;
 * 4. everything else (right-to-left and Indic scripts, emoji ...) becomes "?", also when a font file is missing.
 *
 * There is no OpenType shaping. Thai marks are placed with the positioned variants the font carries in the
 * private use area (the Windows convention).
 *
 * @phpstan-type Glyph array{id: int, width: int, text: string, mark: bool}
 * @phpstan-type Run array{kind: 'core', bytes: string}|array{kind: 'ttf', file: string, font: TrueTypeFont, glyphs: list<Glyph>, scale: float, actual: ?string, stretch: float}|array{kind: 'cid', collection: string, glyphs: list<Glyph>}
 */
final class TextShaper
{
    /** TH Sarabun New draws small on its em; this makes it match Courier of the same nominal size. */
    public const THAI_SCALE = 1.3;

    /**
     * DejaVu Sans Mono has taller letters than Courier: it is set smaller, and stretched sideways by the inverse
     * so that a character keeps the width of a Courier one.
     */
    public const MONO_SCALE = 0.86;

    /** Unicode code points of Windows-1252 bytes 0x80-0x9F (0 = undefined). */
    private const CP1252_HIGH = [
        0x20AC, 0, 0x201A, 0x0192, 0x201E, 0x2026, 0x2020, 0x2021, 0x02C6, 0x2030, 0x0160, 0x2039, 0x0152, 0, 0x017D, 0,
        0, 0x2018, 0x2019, 0x201C, 0x201D, 0x2022, 0x2013, 0x2014, 0x02DC, 0x2122, 0x0161, 0x203A, 0x0153, 0, 0x017E, 0x0178,
    ];

    private const FILES = [
        'mono' => ['' => 'DejaVuSansMono.ttf', 'B' => 'DejaVuSansMono-Bold.ttf', 'I' => 'DejaVuSansMono-Oblique.ttf'],
        'thai' => ['' => 'THSarabunNew.ttf', 'B' => 'THSarabunNew-Bold.ttf', 'I' => 'THSarabunNew-Italic.ttf'],
    ];

    /** Scripts and symbols that read correctly glyph by glyph, left to right. */
    private const PLAIN = [
        [0x0100, 0x058F], [0x0E80, 0x0EFF], [0x10A0, 0x10FF], [0x1D00, 0x1FFF], [0x2000, 0x27BF], [0x27C0, 0x2BFF],
        [0x2C60, 0x2C7F], [0x2E00, 0x2E7F], [0xA720, 0xA7FF], [0xFB00, 0xFB06],
    ];

    /** Characters of the CID fonts. All are in the BMP and, unless noted in cid(), one em wide. */
    private const CJK = [
        [0x3000, 0x30FF], [0x3130, 0x318F], [0x31F0, 0x33FF], [0x3400, 0x4DBF], [0x4E00, 0x9FA5], [0xAC00, 0xD7A3],
        [0xF900, 0xFAFF], [0xFF01, 0xFF9F], [0xFFE0, 0xFFE6],
    ];

    private readonly string $dir;

    public function __construct(?string $fontDir = null)
    {
        $this->dir = $fontDir ?? \dirname(__DIR__, 2) . '/fonts';
    }

    /** Whether every character of the text can be printed, i.e. none of it would come out as "?". */
    public function canPrint(string $utf8): bool
    {
        if (!preg_match('//u', $utf8)) {
            return false;
        }

        foreach ($this->chars($utf8) as $ch) {
            if ($ch !== '?' && !$this->ignorable(mb_ord($ch, 'UTF-8')) && $this->route(mb_ord($ch, 'UTF-8'), '') === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string $style    "", "B" or "I"
     * @param bool   $japanese the text is part of a Japanese paragraph even if it holds no kana itself
     *
     * @return list<Run>
     */
    public function shape(string $utf8, string $style = '', bool $japanese = false): array
    {
        if (!preg_match('//u', $utf8)) {
            $utf8 = (string) mb_convert_encoding($utf8, 'UTF-8', 'UTF-8');
        }

        $japanese = $japanese || self::hasKana($utf8);
        $korean   = preg_match('/[\x{3130}-\x{318F}\x{AC00}-\x{D7A3}]/u', $utf8) === 1;
        $groups   = [];
        $key      = null;

        foreach ($this->chars($utf8) as $ch) {
            $cp = mb_ord($ch, 'UTF-8');

            if ($this->ignorable($cp)) {
                continue;
            }

            $route = $this->route($cp, $style) ?? ['core', '?'];

            if ($route[0] === 'cid') {
                $route[1] = $this->collection($cp, $japanese, $korean);
            }

            $next = $route[0] === 'core' ? 'core' : $route[0] . ':' . $route[1];

            if ($next !== $key) {
                $groups[] = [$route[0], $route[1], []];
                $key      = $next;
            }

            $groups[\count($groups) - 1][2][] = $route[0] === 'core' ? $route[1] : $cp;
        }

        $runs = [];

        foreach ($groups as [$kind, $name, $items]) {
            if ($kind === 'core') {
                $runs[] = ['kind' => 'core', 'bytes' => implode('', $items)];
            } elseif ($kind === 'cid') {
                $runs[] = ['kind' => 'cid', 'collection' => $name, 'glyphs' => array_map($this->cid(...), $items)];
            } else {
                $font = TrueTypeFont::load($this->dir . '/' . $name);
                \assert($font !== null); // route() only names fonts that load
                $thai   = str_starts_with($name, 'THSarabun');
                $actual = null;

                if ($thai) {
                    [$glyphs, $reordered] = $this->thai($font, $items);
                    $actual = $reordered ? implode('', array_map(static fn (int $cp): string => mb_chr($cp, 'UTF-8'), $items)) : null;
                } else {
                    $glyphs = array_map(fn (int $cp): array => $this->ttfGlyph($font, $cp, $cp), $items);
                }

                $runs[] = ['kind' => 'ttf', 'file' => $name, 'font' => $font, 'glyphs' => $glyphs, 'actual' => $actual,
                    'scale' => $thai ? self::THAI_SCALE : self::MONO_SCALE, 'stretch' => $thai ? 1.0 : 1 / self::MONO_SCALE];
            }
        }

        return $runs;
    }

    public static function hasKana(string $utf8): bool
    {
        return preg_match('/[\x{3041}-\x{30FF}\x{31F0}-\x{31FF}\x{FF66}-\x{FF9F}]/u', $utf8) === 1;
    }

    /** @return list<string> characters, with decomposed accented letters put together where possible */
    private function chars(string $utf8): array
    {
        if (class_exists(\Normalizer::class) && preg_match('/[\x{0300}-\x{036F}]/u', $utf8) === 1) {
            $utf8 = \Normalizer::normalize($utf8) ?: $utf8;
        }

        return preg_split('//u', $utf8, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** Joiners, direction marks and variation selectors draw nothing. */
    private function ignorable(int $cp): bool
    {
        return ($cp >= 0x200B && $cp <= 0x200F) || ($cp >= 0x202A && $cp <= 0x202E) || ($cp >= 0x2060 && $cp <= 0x2064)
            || ($cp >= 0xFE00 && $cp <= 0xFE0F) || $cp === 0xFEFF;
    }

    /** The Windows-1252 byte of a code point; control characters count as a space. */
    private static function byte(int $cp): ?string
    {
        if ($cp < 0x20 || $cp === 0x7F || $cp === 0x2028 || $cp === 0x2029) {
            return ' ';
        }

        if ($cp < 0x80 || ($cp >= 0xA0 && $cp <= 0xFF)) {
            return \chr($cp);
        }

        $index = array_search($cp, self::CP1252_HIGH, true);

        return $index === false ? null : \chr(0x80 + $index);
    }

    /**
     * Which font draws a code point: ['core', byte], ['ttf', file] or ['cid', ''] (collection chosen by the
     * caller). Null when it cannot be printed.
     *
     * @return array{string, string}|null
     */
    private function route(int $cp, string $style): ?array
    {
        $byte = self::byte($cp);

        if ($byte !== null) {
            return ['core', $byte];
        }

        if ($cp >= 0x0E00 && $cp <= 0x0E7F) {
            $families = ['thai'];
        } elseif ($cp >= 0x0300 && $cp <= 0x036F) {
            $families = ['mono', 'thai'];
        } elseif ($this->in($cp, self::PLAIN)) {
            // TH Sarabun New also covers Vietnamese, which the monospaced font does only in part.
            $families = ['mono', 'thai'];
        } elseif ($this->in($cp, self::CJK)) {
            return ['cid', ''];
        } else {
            return null;
        }

        foreach ($families as $family) {
            foreach (array_unique([$style, '']) as $variant) {
                $file = self::FILES[$family][$variant] ?? null;

                if ($file !== null && TrueTypeFont::load($this->dir . '/' . $file)?->glyph($cp)) {
                    return ['ttf', $file];
                }
            }
        }

        return null;
    }

    /** @param list<array{int, int}> $ranges */
    private function in(int $cp, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($cp >= $from && $cp <= $to) {
                return true;
            }
        }

        return false;
    }

    private function collection(int $cp, bool $japanese, bool $korean): string
    {
        if (($cp >= 0x3130 && $cp <= 0x318F) || ($cp >= 0xAC00 && $cp <= 0xD7A3)) {
            return 'ko';
        }

        if ($japanese) {
            return 'ja';
        }

        // Ideographs default to Chinese; punctuation and full-width forms follow Hangul in Korean text.
        $ideograph = ($cp >= 0x3400 && $cp <= 0x9FFF) || ($cp >= 0xF900 && $cp <= 0xFAFF);

        return $korean && !$ideograph ? 'ko' : 'zh';
    }

    /** @return Glyph */
    private function cid(int $cp): array
    {
        // Half-width katakana are the only narrow characters routed here.
        $half = $cp >= 0xFF61 && $cp <= 0xFF9F;

        return ['id' => $cp, 'width' => $half ? 500 : 1000, 'text' => mb_chr($cp, 'UTF-8'), 'mark' => false];
    }

    /**
     * @param int $shown    code point whose glyph is drawn (may be a positioned variant)
     * @param int $original code point the glyph stands for, used for copying and searching
     *
     * @return Glyph
     */
    private function ttfGlyph(TrueTypeFont $font, int $shown, int $original): array
    {
        $id = $font->glyph($shown) ?: $font->glyph($original);
        // The monospaced font gives combining accents a full cell: they are drawn back over the letter instead.
        $mark = $original >= 0x0300 && $original <= 0x036F;

        return ['id' => $id, 'width' => $font->width($id), 'text' => mb_chr($original, 'UTF-8'), 'mark' => $mark];
    }

    /**
     * Places Thai vowel and tone marks.
     *
     * - ป ฝ ฟ have an ascender: marks above them move left.
     * - A tone mark with no vowel above its consonant sits low.
     * - Below ฎ ฏ a lower vowel moves down; ญ ฐ lose their lower part instead.
     * - ำ splits into ํ and า when a tone mark or an ascender has to go with the ring.
     *
     * @param list<int> $cps
     *
     * @return array{list<Glyph>, bool} glyphs, and whether their order differs from the text
     */
    private function thai(TrueTypeFont $font, array $cps): array
    {
        $glyphs    = [];
        $reordered = false;
        $base      = 0;
        $above     = false;

        for ($i = 0, $n = \count($cps); $i < $n; $i++) {
            $cp       = $cps[$i];
            $next     = $cps[$i + 1] ?? 0;
            $ascender = \in_array($base, [0x0E1B, 0x0E1D, 0x0E1F], true);
            $shown    = $cp;
            $tone     = $cp >= 0x0E48 && $cp <= 0x0E4C;

            if ($cp >= 0x0E01 && $cp <= 0x0E2E) {
                $base  = $cp;
                $above = false;

                if ($next >= 0x0E38 && $next <= 0x0E3A) {
                    $shown = match ($cp) {
                        0x0E0D  => 0xF70F,
                        0x0E10  => 0xF700,
                        default => $cp,
                    };
                }
            } elseif (($tone && $next === 0x0E33) || ($cp === 0x0E33 && $ascender)) {
                $glyphs[] = $this->ttfGlyph($font, $ascender ? 0xF711 : 0x0E4D, 0x0E4D);

                if ($tone) {
                    $glyphs[] = $this->ttfGlyph($font, $ascender ? 0xF713 + $cp - 0x0E48 : $cp, $cp);
                    $i++;
                }

                $glyphs[]  = $this->ttfGlyph($font, 0x0E32, 0x0E32);
                $reordered = true;
                continue;
            } elseif ($tone) {
                $shown = match (true) {
                    $above && $ascender => 0xF713 + $cp - 0x0E48,
                    $above              => $cp,
                    $ascender           => 0xF705 + $cp - 0x0E48,
                    default             => 0xF70A + $cp - 0x0E48,
                };
            } elseif ($cp === 0x0E31 || ($cp >= 0x0E34 && $cp <= 0x0E37) || $cp === 0x0E47 || $cp === 0x0E4D) {
                $above = true;

                if ($ascender) {
                    $shown = match ($cp) {
                        0x0E31  => 0xF710,
                        0x0E47  => 0xF712,
                        0x0E4D  => 0xF711,
                        default => 0xF701 + $cp - 0x0E34,
                    };
                }
            } elseif ($cp >= 0x0E38 && $cp <= 0x0E3A && ($base === 0x0E0E || $base === 0x0E0F)) {
                $shown = 0xF718 + $cp - 0x0E38;
            }

            $glyphs[] = $this->ttfGlyph($font, $shown, $cp);
        }

        return [$glyphs, $reordered];
    }
}
