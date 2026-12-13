<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Pdf;

/**
 * Where a word (text without spaces) may be broken. Latin words may not; Chinese, Japanese and Korean may between
 * characters; Thai between words (ICU dictionary when the intl extension is there, else between syllable parts).
 * A combining mark never leaves its base.
 */
final class LineBreaker
{
    private const THAI = '/[\x{0E01}-\x{0E5B}]/u';
    private const CJK  = '/[\x{3000}-\x{30FF}\x{3130}-\x{9FFF}\x{AC00}-\x{D7A3}\x{F900}-\x{FAFF}\x{FF01}-\x{FFE6}]/u';

    /** Never at the start of a line: closing punctuation, small kana, the long vowel and iteration marks. */
    private const NOT_FIRST = '/^[、。，．・：；？！ー々」』）】〕］｝〉》”’,.:;?!)\]}%ぁぃぅぇぉっゃゅょゎァィゥェォッャュョヮ]/u';

    /** Never at the end of a line: opening brackets. */
    private const NOT_LAST = '/[「『（【〔［｛〈《“‘(\[{]$/u';

    /** @return list<string> the smallest pieces the text can be cut into without damaging a character */
    public static function clusters(string $text): array
    {
        preg_match_all('/\X/u', $text, $m);
        $clusters = [];

        foreach ($m[0] as $cluster) {
            $last = \count($clusters) - 1;

            // Thai: following vowels and repetition marks belong to the syllable before them, a leading vowel to
            // the consonant after it, mai han akat needs its final consonant, and so does a silenced letter.
            if (
                $last >= 0 && (
                    preg_match('/^[\x{0E2F}\x{0E30}\x{0E32}\x{0E33}\x{0E45}\x{0E46}\p{M}]/u', $cluster) === 1
                    || preg_match('/[\x{0E31}\x{0E40}-\x{0E44}]$/u', $clusters[$last]) === 1
                    || preg_match('/^[\x{0E01}-\x{0E2E}]\p{M}*\x{0E4C}/u', $cluster) === 1
                )
            ) {
                $clusters[$last] .= $cluster;
            } else {
                $clusters[] = $cluster;
            }
        }

        return $clusters;
    }

    /** @return list<string> pieces of one word; a line may end after any of them */
    public static function segments(string $word): array
    {
        if (preg_match(self::THAI, $word) !== 1 && preg_match(self::CJK, $word) !== 1) {
            return [$word];
        }

        $words    = self::thaiBoundaries($word);
        $segments = [];
        $offset   = 0;
        $prior    = '';

        foreach (self::clusters($word) as $cluster) {
            if ($segments !== [] && !self::breakBetween($prior, $cluster, $words === null || isset($words[$offset]))) {
                $segments[\count($segments) - 1] .= $cluster;
            } else {
                $segments[] = $cluster;
            }

            $offset += \strlen($cluster);
            $prior   = $cluster;
        }

        return $segments;
    }

    private static function breakBetween(string $a, string $b, bool $wordStart): bool
    {
        if (preg_match(self::NOT_FIRST, $b) === 1 || preg_match(self::NOT_LAST, $a) === 1) {
            return false;
        }

        if (preg_match(self::CJK, $a) === 1 || preg_match(self::CJK, $b) === 1) {
            return true;
        }

        $thaiA = preg_match(self::THAI, $a) === 1;
        $thaiB = preg_match(self::THAI, $b) === 1;

        if ($thaiA && $thaiB) {
            return $wordStart;
        }

        // Between Thai and Latin letters or digits.
        return ($thaiA && preg_match('/^[\p{L}\p{N}]/u', $b) === 1) || ($thaiB && preg_match('/[\p{L}\p{N}]$/u', $a) === 1);
    }

    /** @return array<int, true>|null byte offsets where a Thai word starts, null without the intl extension */
    private static function thaiBoundaries(string $word): ?array
    {
        if (!class_exists(\IntlBreakIterator::class)) {
            return null;
        }

        $iterator = \IntlBreakIterator::createWordInstance('th_TH');

        if ($iterator === null || !$iterator->setText($word)) {
            return null;
        }

        $offsets = [];

        foreach ($iterator as $offset) {
            $offsets[$offset] = true;
        }

        return $offsets;
    }
}
