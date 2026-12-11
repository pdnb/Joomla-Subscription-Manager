<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** Builds the part of a protected article that visitors without access may see. */
final class ContentPreview
{
    public const MAX_LENGTH = 5000;

    /**
     * With a length, the first $length characters of the full text as escaped plain text, cut at a word boundary.
     * Without one, the article's own introduction (the author's teaser, already public in blog and list layouts).
     * Plugin shortcodes such as {loadmodule} are removed so the preview cannot pull in other protected output.
     */
    public static function make(string $introHtml, string $fullHtml, int $length): string
    {
        if ($length <= 0) {
            return self::stripShortcodes($introHtml);
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(self::stripShortcodes($introHtml . ' ' . $fullHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $text = (string) preg_replace('/\{[^{}]*\}/u', '', $text);

        if (mb_strlen($text) > $length) {
            $cut  = mb_substr($text, 0, $length);
            $last = mb_strrpos($cut, ' ');
            $text = rtrim($last !== false && $last > (int) ($length * 0.6) ? mb_substr($cut, 0, $last) : $cut, " ,.;:") . '…';
        }

        return $text === '' ? '' : '<p>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    private static function stripShortcodes(string $html): string
    {
        // {loadmodule ...}, {loadposition ...}, {field ...}, {fieldgroup ...}, {emailcloak=off} and similar plugin tags
        return (string) preg_replace('/\{(?:\/)?(?:load[a-z]*|field[a-z]*|emailcloak|pagebreak|jsm)[^{}]*\}/iu', '', $html);
    }
}
