<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Pdf;

/**
 * Minimal dependency-free PDF 1.4 writer for A4 portrait documents.
 *
 * Units are millimetres with the origin at the top-left of the page. Text uses the
 * standard core fonts (Helvetica, Courier) with WinAnsiEncoding. Characters outside
 * Windows-1252 are drawn with other fonts run by run (see TextShaper): embedded subsets of
 * the fonts shipped with the component, or the viewer's Chinese, Japanese and Korean fonts.
 * What none of them covers is replaced by "?". Supports JPEG and non-interlaced 8-bit PNG
 * images (alpha is carried over as a soft mask).
 *
 * @phpstan-import-type Run from TextShaper
 * @phpstan-import-type Glyph from TextShaper
 */
final class PdfDocument
{
    public const PAGE_WIDTH  = 210.0;
    public const PAGE_HEIGHT = 297.0;

    /** Points per millimetre. */
    private const K = 72 / 25.4;

    /**
     * The viewer fonts used for Chinese, Japanese and Korean (not embedded): font, CMap, character collection,
     * supplement, font descriptor flags.
     */
    private const CID_FONTS = [
        'zh' => ['STSong-Light', 'UniGB-UCS2-H', 'GB1', 2, 6],
        'ja' => ['HeiseiMin-W3', 'UniJIS-UCS2-H', 'Japan1', 2, 6],
        'ko' => ['HYSMyeongJo-Medium', 'UniKS-UCS2-H', 'Korea1', 1, 6],
    ];

    /** @var list<string> page content streams (uncompressed) */
    private array $pages = [];

    /** @var array<string, string> core BaseFont, "ttf:<file>" or "cid:<language>" => resource name */
    private array $fonts = [];

    /** @var array<string, array{font: TrueTypeFont, glyphs: array<int, Glyph>}> resource key => glyphs used */
    private array $embedded = [];

    /** @var array<string, array<int, string>> resource key => code point => character, for the CID fonts */
    private array $cidUsed = [];

    /** @var array<string, true> wrapped lines of Japanese paragraphs, which may hold no kana themselves */
    private array $japanese = [];

    private readonly TextShaper $shaper;

    /** @var array<string, array<string, mixed>> md5 => image info */
    private array $images = [];

    private string $baseFont = 'Helvetica';
    private float $fontSize  = 10.0;
    private string $textColor = '0 0 0';
    private string $fillColor = '1 1 1';
    private string $drawColor = '0 0 0';
    private float $lineWidth  = 0.2;
    private string $title     = '';
    private string $author    = '';

    /** @param string|null $fontDir where the TrueType fonts are; the component's "fonts" folder by default */
    public function __construct(private readonly bool $compress = true, ?string $fontDir = null)
    {
        $this->shaper = new TextShaper($fontDir);
        $this->setFont('Helvetica', '', 10);
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function setAuthor(string $author): void
    {
        $this->author = $author;
    }

    public function addPage(): void
    {
        $this->pages[] = '';
    }

    public function pageCount(): int
    {
        return \count($this->pages);
    }

    /** @param string $style any combination of "B" and "I" */
    public function setFont(string $family, string $style = '', float $sizePt = 10.0): void
    {
        $family = strtolower($family);
        $bold   = str_contains(strtoupper($style), 'B');
        $italic = str_contains(strtoupper($style), 'I');

        if (\in_array($family, ['courier', 'mono', 'monospace'], true)) {
            $base = 'Courier' . ($bold || $italic ? '-' : '') . ($bold ? 'Bold' : '') . ($italic ? 'Oblique' : '');
        } elseif (\in_array($family, ['helvetica', 'arial', 'sans', 'sans-serif'], true)) {
            $base = 'Helvetica' . ($bold || $italic ? '-' : '') . ($bold ? 'Bold' : '') . ($italic ? 'Oblique' : '');
        } else {
            throw new \InvalidArgumentException('Unsupported font family: ' . $family);
        }

        if ($sizePt <= 0) {
            throw new \InvalidArgumentException('Font size must be positive');
        }

        $this->fonts[$base] ??= 'F' . (\count($this->fonts) + 1);
        $this->baseFont = $base;
        $this->fontSize = $sizePt;
    }

    public function setTextColor(int $r, int $g, int $b): void
    {
        $this->textColor = $this->rgb($r, $g, $b);
    }

    public function setFillColor(int $r, int $g, int $b): void
    {
        $this->fillColor = $this->rgb($r, $g, $b);
    }

    public function setDrawColor(int $r, int $g, int $b): void
    {
        $this->drawColor = $this->rgb($r, $g, $b);
    }

    /** @param float $width line width in mm */
    public function setLineWidth(float $width): void
    {
        $this->lineWidth = $width;
    }

    /** Whether every character of the text can be printed, i.e. none of it would come out as "?". */
    public static function isPrintable(string $utf8, ?string $fontDir = null): bool
    {
        return (new TextShaper($fontDir))->canPrint($utf8);
    }

    /** Width of the UTF-8 string in mm using the current font and size. */
    public function stringWidth(string $utf8): float
    {
        $widths = FontMetrics::widths($this->baseFont);
        $sum    = 0.0;

        foreach ($this->shaper->shape($utf8, $this->style()) as $run) {
            if ($run['kind'] === 'core') {
                foreach (str_split($run['bytes']) as $ch) {
                    $sum += $widths[\ord($ch)];
                }

                continue;
            }

            $scale = $run['kind'] === 'ttf' ? $run['scale'] * $run['stretch'] : 1.0;

            foreach ($run['glyphs'] as $glyph) {
                $sum += $glyph['mark'] ? 0 : $glyph['width'] * $scale;
            }
        }

        return $sum / 1000 * $this->fontSize / self::K;
    }

    /** Draws text with its baseline at $y (mm from top). */
    public function text(float $x, float $y, string $s): void
    {
        $this->ensurePage();
        $runs     = $this->shaper->shape($s, $this->style(), isset($this->japanese[$s])) ?: [['kind' => 'core', 'bytes' => '']];
        $position = sprintf('%s %s Td ', $this->n($x * self::K), $this->n((self::PAGE_HEIGHT - $y) * self::K));
        $ops      = '';
        $selected = '';

        foreach ($runs as $i => $run) {
            [$resource, $size, $show] = $this->showRun($run);
            $select                   = sprintf('/%s %s Tf ', $resource, $this->n($size));
            $ops                     .= ($select === $selected ? '' : $select) . ($i === 0 ? $position : '') . $show . ' ';
            $selected                 = $select;
        }

        $this->emit(sprintf('q %s rg BT %sET Q', $this->textColor, $ops));
    }
    /**
     * Draws a box with the text vertically centred. No inner padding is applied:
     * "L" starts at $x, "R" ends exactly at $x + $w.
     *
     * @param array{0:int,1:int,2:int}|null $fillRgb
     * @param string                        $align   L, C or R
     */
    public function cell(float $x, float $y, float $w, float $h, string $s, string $align = 'L', bool $border = false, ?array $fillRgb = null): void
    {
        if ($fillRgb !== null || $border) {
            $saved = $this->fillColor;

            if ($fillRgb !== null) {
                $this->setFillColor($fillRgb[0], $fillRgb[1], $fillRgb[2]);
            }

            $this->rect($x, $y, $w, $h, ($fillRgb !== null ? 'F' : '') . ($border ? 'D' : ''));
            $this->fillColor = $saved;
        }

        if ($s === '') {
            return;
        }

        $tw = $this->stringWidth($s);
        $tx = match (strtoupper($align)) {
            'R'     => $x + $w - $tw,
            'C'     => $x + ($w - $tw) / 2,
            default => $x,
        };
        $fontMm   = $this->fontSize / self::K;
        $baseline = $y + $h / 2 + 0.3 * $fontMm;

        $this->text($tx, $baseline, $s);
    }

    /**
     * Word-wraps text into $w mm using real glyph widths, drawing one line per $lineHeight.
     * Over-long words are broken. Returns the y coordinate below the last line.
     */
    public function multiCell(float $x, float $y, float $w, float $lineHeight, string $s, string $align = 'L'): float
    {
        foreach ($this->wrap($s, $w) as $line) {
            $this->cell($x, $y, $w, $lineHeight, $line, $align);
            $y += $lineHeight;
        }

        return $y;
    }

    /**
     * Splits text into lines that fit $w mm (without drawing). Lines end at spaces; Thai, Chinese, Japanese
     * and Korean text may also be cut between words or characters.
     *
     * @return list<string>
     */
    public function wrap(string $s, float $w): array
    {
        if (!preg_match('//u', $s)) {
            $s = (string) mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }

        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $s) ?: [''] as $paragraph) {
            $first   = \count($lines);
            $current = '';

            foreach (preg_split('/ +/', $paragraph, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                foreach (LineBreaker::segments($word) as $i => $segment) {
                    $candidate = $current === '' ? $segment : $current . ($i === 0 ? ' ' : '') . $segment;

                    if ($this->stringWidth($candidate) <= $w) {
                        $current = $candidate;
                        continue;
                    }

                    if ($current !== '') {
                        $lines[] = $current;
                    }

                    // The piece alone may still be too wide: break it by characters.
                    while ($this->stringWidth($segment) > $w) {
                        $clusters = LineBreaker::clusters($segment);
                        $piece    = '';
                        $taken    = 0;

                        foreach ($clusters as $cluster) {
                            if ($piece !== '' && $this->stringWidth($piece . $cluster) > $w) {
                                break;
                            }

                            $piece .= $cluster;
                            $taken++;
                        }

                        if ($taken === \count($clusters)) {
                            break;
                        }

                        $lines[] = $piece;
                        $segment = implode('', \array_slice($clusters, $taken));
                    }

                    $current = $segment;
                }
            }

            $lines[] = $current;

            if (TextShaper::hasKana($paragraph)) {
                $this->japanese += array_fill_keys(\array_slice($lines, $first), true);
            }
        }

        return $lines;
    }
    public function line(float $x1, float $y1, float $x2, float $y2): void
    {
        $this->ensurePage();
        $this->emit(sprintf(
            'q %s RG %s w %s %s m %s %s l S Q',
            $this->drawColor,
            $this->n($this->lineWidth * self::K),
            $this->n($x1 * self::K),
            $this->n((self::PAGE_HEIGHT - $y1) * self::K),
            $this->n($x2 * self::K),
            $this->n((self::PAGE_HEIGHT - $y2) * self::K),
        ));
    }

    /** @param string $style D (stroke), F (fill) or DF */
    public function rect(float $x, float $y, float $w, float $h, string $style = 'D'): void
    {
        $style = strtoupper($style);
        $op    = match (true) {
            $style === 'F' => 'f',
            $style === 'DF', $style === 'FD' => 'B',
            default => 'S',
        };

        $this->ensurePage();
        $this->emit(sprintf(
            'q %s rg %s RG %s w %s %s %s %s re %s Q',
            $this->fillColor,
            $this->drawColor,
            $this->n($this->lineWidth * self::K),
            $this->n($x * self::K),
            $this->n((self::PAGE_HEIGHT - $y - $h) * self::K),
            $this->n($w * self::K),
            $this->n($h * self::K),
            $op,
        ));
    }

    /**
     * Places a JPEG or PNG (raw file bytes) with its top-left corner at ($x, $y).
     * When $h is null the aspect ratio is preserved.
     */
    public function image(string $bytes, float $x, float $y, float $w, ?float $h = null): void
    {
        $key = md5($bytes);

        if (!isset($this->images[$key])) {
            $info                = $this->parseImage($bytes);
            $info['name']        = 'I' . (\count($this->images) + 1);
            $this->images[$key]  = $info;
        }

        $info = $this->images[$key];
        $h  ??= $w * (int) $info['h'] / (int) $info['w'];

        $this->ensurePage();
        $this->emit(sprintf(
            'q %s 0 0 %s %s %s cm /%s Do Q',
            $this->n($w * self::K),
            $this->n($h * self::K),
            $this->n($x * self::K),
            $this->n((self::PAGE_HEIGHT - $y - $h) * self::K),
            $info['name'],
        ));
    }

    /** Serialises the document to PDF bytes. */
    public function output(): string
    {
        if ($this->pages === []) {
            $this->addPage();
        }

        /** @var array<int, string> $objects */
        $objects = [];
        $next    = 4; // 1 catalog, 2 pages, 3 info
        $fontRes = '';
        $imgRes  = '';

        foreach ($this->fonts as $key => $name) {
            $id = $next++;

            if (isset($this->embedded[$key])) {
                $this->embeddedFont($objects, $id, $next, substr($key, 4));
            } elseif (isset($this->cidUsed[$key])) {
                $this->cidFont($objects, $id, $next, substr($key, 4));
            } else {
                $objects[$id] = sprintf('<< /Type /Font /Subtype /Type1 /BaseFont /%s /Encoding /WinAnsiEncoding >>', $key);
            }

            $fontRes .= sprintf('/%s %d 0 R ', $name, $id);
        }

        foreach ($this->images as $info) {
            $smaskId = null;

            if (isset($info['smask'])) {
                $smaskId           = $next++;
                $objects[$smaskId] = $this->stream(
                    sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent 8', $info['w'], $info['h']),
                    (string) $info['smask'],
                    true,
                );
            }

            $id           = $next++;
            $dict         = sprintf(
                '/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent %d',
                $info['w'],
                $info['h'],
                $info['cs'],
                $info['bpc'],
            );
            $dict .= ($info['decode'] ?? '') !== '' ? ' /Decode ' . $info['decode'] : '';
            $dict .= $smaskId !== null ? sprintf(' /SMask %d 0 R', $smaskId) : '';

            if ($info['filter'] === 'DCT') {
                $objects[$id] = $this->stream($dict . ' /Filter /DCTDecode', (string) $info['data'], false);
            } else {
                $parms = (string) ($info['parms'] ?? '');
                $objects[$id] = $this->stream(
                    $dict . ' /Filter /FlateDecode' . ($parms !== '' ? ' /DecodeParms << ' . $parms . ' >>' : ''),
                    (string) $info['data'],
                    false,
                );
            }

            $imgRes .= sprintf('/%s %d 0 R ', $info['name'], $id);
        }

        $resources = sprintf('<< /Font << %s>> /XObject << %s>> >>', $fontRes, $imgRes);
        $kids      = [];

        foreach ($this->pages as $content) {
            $pageId        = $next++;
            $contentId     = $next++;
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Resources %s /Contents %d 0 R >>',
                $this->n(self::PAGE_WIDTH * self::K),
                $this->n(self::PAGE_HEIGHT * self::K),
                $resources,
                $contentId,
            );
            $objects[$contentId] = $this->stream('', $content, true);
            $kids[]              = $pageId . ' 0 R';
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kids), \count($kids));
        $objects[3] = '<< /Producer (JSM)'
            . ($this->title !== '' ? ' /Title ' . $this->infoString($this->title) : '')
            . ($this->author !== '' ? ' /Author ' . $this->infoString($this->author) : '')
            . ' >>';
        ksort($objects);

        $out     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $id => $body) {
            $offsets[$id] = \strlen($out);
            $out         .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }

        $count = \count($objects) + 1;
        $xref  = \strlen($out);
        $out  .= "xref\n0 " . $count . "\n0000000000 65535 f \n";

        for ($i = 1; $i < $count; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        return $out . "trailer\n<< /Size " . $count . " /Root 1 0 R /Info 3 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    /** Builds a stream object body; optionally compresses the data. */
    private function stream(string $dict, string $data, bool $compressible): string
    {
        $filter = '';

        if ($compressible && $this->compress && \function_exists('gzcompress')) {
            $data   = (string) gzcompress($data, 6);
            $filter = ' /Filter /FlateDecode';
        }

        return sprintf("<< %s%s /Length %d >>\nstream\n%s\nendstream", $dict, $filter, \strlen($data), $data);
    }

    private function ensurePage(): void
    {
        if ($this->pages === []) {
            $this->addPage();
        }
    }

    private function emit(string $op): void
    {
        $this->pages[\count($this->pages) - 1] .= $op . "\n";
    }

    private function rgb(int $r, int $g, int $b): string
    {
        return $this->n(max(0, min(255, $r)) / 255) . ' ' . $this->n(max(0, min(255, $g)) / 255) . ' ' . $this->n(max(0, min(255, $b)) / 255);
    }

    /** Locale-independent number formatting. */
    private function n(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');

        return $s === '' || $s === '-0' ? '0' : $s;
    }

    private function escape(string $s): string
    {
        return strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '\\r', "\n" => '\\n']);
    }

    /** "B" or "I" as far as the fallback fonts care (bold wins). */
    private function style(): string
    {
        return str_contains($this->baseFont, 'Bold') ? 'B' : (str_contains($this->baseFont, 'Oblique') ? 'I' : '');
    }

    /**
     * Registers what one run needs.
     *
     * @param Run $run
     *
     * @return array{string, float, string} font resource, size in points, text showing operators
     */
    private function showRun(array $run): array
    {
        if ($run['kind'] === 'core') {
            return [$this->fonts[$this->baseFont], $this->fontSize, '(' . $this->escape($run['bytes']) . ') Tj'];
        }

        if ($run['kind'] === 'cid') {
            $key = 'cid:' . $run['collection'];
            $hex = '';

            foreach ($run['glyphs'] as $glyph) {
                $this->cidUsed[$key][$glyph['id']] = $glyph['text'];
                $hex                              .= sprintf('%04X', $glyph['id']);
            }

            $show = '<' . $hex . '> Tj';

            // The viewer's fonts have no bold face of their own: thicken the outline instead.
            if ($this->style() === 'B') {
                $show = sprintf('2 Tr %s RG %s w %s 0 Tr', $this->textColor, $this->n($this->fontSize * 0.025), $show);
            }

            return [$this->fonts[$key] ??= 'F' . (\count($this->fonts) + 1), $this->fontSize, $show];
        }

        $key   = 'ttf:' . $run['file'];
        $parts = [];
        $hex   = '';

        $this->embedded[$key] ??= ['font' => $run['font'], 'glyphs' => []];

        foreach ($run['glyphs'] as $glyph) {
            $this->embedded[$key]['glyphs'][$glyph['id']] ??= $glyph;

            if ($glyph['mark']) {
                // Zero advance in the PDF: step back over the letter, draw, step forward again.
                $parts[] = ($hex === '' ? '' : '<' . $hex . '> ') . sprintf('%d <%04X> %d', $glyph['width'], $glyph['id'], -$glyph['width']);
                $hex     = '';
            } else {
                $hex .= sprintf('%04X', $glyph['id']);
            }
        }

        if ($parts === []) {
            $show = '<' . $hex . '> Tj';
        } else {
            $show = '[' . implode(' ', $parts) . ($hex === '' ? '' : ' <' . $hex . '>') . '] TJ';
        }

        if ($run['stretch'] !== 1.0) {
            $show = sprintf('%s Tz %s 100 Tz', $this->n($run['stretch'] * 100), $show);
        }

        if ($run['actual'] !== null) {
            $show = sprintf('/Span << /ActualText <FEFF%s> >> BDC %s EMC', $this->utf16($run['actual']), $show);
        }

        return [$this->fonts[$key] ??= 'F' . (\count($this->fonts) + 1), $this->fontSize * $run['scale'], $show];
    }

    /**
     * A TrueType subset as a Type0 font addressed by glyph id.
     *
     * @param array<int, string> $objects
     */
    private function embeddedFont(array &$objects, int $id, int &$next, string $file): void
    {
        ['font' => $font, 'glyphs' => $glyphs] = $this->embedded['ttf:' . $file];
        ksort($glyphs);

        $widths = '';
        $text   = [];

        foreach ($glyphs as $glyphId => $glyph) {
            $widths        .= sprintf('%d [%d] ', $glyphId, $glyph['mark'] ? 0 : $glyph['width']);
            $text[$glyphId] = $glyph['text'];
        }

        // A subset is named with six capitals that differ from those of other subsets.
        $tag     = substr(strtr(md5(implode(',', array_keys($glyphs))), '0123456789abcdef', 'ABCDEFGHIJKLMNOP'), 0, 6);
        $name    = $tag . '+' . pathinfo($file, PATHINFO_FILENAME);
        $program = $font->subset(array_keys($glyphs));
        $metrics = $font->metrics();
        $mono    = str_contains($file, 'Mono');

        $descendant = $next++;
        $descriptor = $next++;
        $fontFile   = $next++;
        $toUnicode  = $next++;

        $objects[$id] = sprintf(
            '<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>',
            $name,
            $descendant,
            $toUnicode,
        );
        $objects[$descendant] = sprintf(
            '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>'
            . ' /FontDescriptor %d 0 R /CIDToGIDMap /Identity /DW 1000 /W [%s] >>',
            $name,
            $descriptor,
            rtrim($widths),
        );
        $objects[$descriptor] = sprintf(
            '<< /Type /FontDescriptor /FontName /%s /Flags %d /FontBBox [%s] /ItalicAngle %s /Ascent %d /Descent %d /CapHeight %d /StemV %d /FontFile2 %d 0 R >>',
            $name,
            4 + ($mono ? 1 : 0) + ($metrics['italicAngle'] !== 0.0 ? 64 : 0),
            implode(' ', $metrics['bbox']),
            $this->n($metrics['italicAngle']),
            $metrics['ascent'],
            $metrics['descent'],
            $metrics['capHeight'],
            str_contains($file, 'Bold') ? 120 : 80,
            $fontFile,
        );
        $objects[$fontFile]  = $this->stream('/Length1 ' . \strlen($program), $program, true);
        $objects[$toUnicode] = $this->stream('', $this->toUnicode($text), true);
    }

    /**
     * A CID font of the viewer, addressed by Unicode code (UCS-2) through a predefined CMap.
     *
     * @param array<int, string> $objects
     */
    private function cidFont(array &$objects, int $id, int &$next, string $language): void
    {
        [$font, $cmap, $ordering, $supplement, $flags] = self::CID_FONTS[$language];

        $text = $this->cidUsed['cid:' . $language];
        ksort($text);

        $descendant = $next++;
        $descriptor = $next++;
        $toUnicode  = $next++;

        $objects[$id] = sprintf(
            '<< /Type /Font /Subtype /Type0 /BaseFont /%s-%s /Encoding /%s /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>',
            $font,
            $cmap,
            $cmap,
            $descendant,
            $toUnicode,
        );
        // Japan1 CIDs 231-632 are the half-width forms.
        $objects[$descendant] = sprintf(
            '<< /Type /Font /Subtype /CIDFontType0 /BaseFont /%s /CIDSystemInfo << /Registry (Adobe) /Ordering (%s) /Supplement %d >>'
            . ' /FontDescriptor %d 0 R /DW 1000%s >>',
            $font,
            $ordering,
            $supplement,
            $descriptor,
            $language === 'ja' ? ' /W [231 632 500]' : '',
        );
        $objects[$descriptor] = sprintf(
            '<< /Type /FontDescriptor /FontName /%s /Flags %d /FontBBox [-100 -200 1100 900] /ItalicAngle 0 /Ascent 880 /Descent -120 /CapHeight 700 /StemV 80 >>',
            $font,
            $flags,
        );
        $objects[$toUnicode] = $this->stream('', $this->toUnicode($text), true);
    }

    /** @param array<int, string> $text character code => the characters it stands for */
    private function toUnicode(array $text): string
    {
        $blocks = '';

        foreach (array_chunk($text, 100, true) as $chunk) {
            $blocks .= \count($chunk) . " beginbfchar\n";

            foreach ($chunk as $code => $chars) {
                $blocks .= sprintf("<%04X> <%s>\n", $code, $this->utf16($chars));
            }

            $blocks .= "endbfchar\n";
        }

        return "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
            . $blocks
            . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
    }

    /** UTF-16BE as hex digits. */
    private function utf16(string $utf8): string
    {
        return strtoupper(bin2hex((string) mb_convert_encoding($utf8, 'UTF-16BE', 'UTF-8')));
    }

    /** A document information string: plain ASCII as is, anything else as UTF-16BE with a byte order mark. */
    private function infoString(string $s): string
    {
        return preg_match('/^[\x20-\x7E]*$/', $s) === 1 ? '(' . $this->escape($s) . ')' : '<FEFF' . $this->utf16($s) . '>';
    }

    /** @return array<string, mixed> */
    private function parseImage(string $bytes): array
    {
        if (str_starts_with($bytes, "\xFF\xD8")) {
            return $this->parseJpeg($bytes);
        }

        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return $this->parsePng($bytes);
        }

        throw new \InvalidArgumentException('Unsupported image format: only JPEG and PNG are supported');
    }

    /** @return array<string, mixed> */
    private function parseJpeg(string $b): array
    {
        $pos = 2;
        $len = \strlen($b);

        while ($pos + 4 <= $len) {
            if ($b[$pos] !== "\xFF") {
                $pos++;
                continue;
            }

            $marker = \ord($b[$pos + 1]);

            if ($marker === 0xFF) {
                $pos++;
                continue;
            }

            if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $pos += 2;
                continue;
            }

            /** @var array{1:int} $l */
            $l = unpack('n', substr($b, $pos + 2, 2));

            if ($marker >= 0xC0 && $marker <= 0xCF && !\in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                if ($marker !== 0xC0 && $marker !== 0xC1 && $marker !== 0xC2) {
                    throw new \InvalidArgumentException('Unsupported JPEG encoding (lossless/arithmetic)');
                }

                /** @var array{bpc:int,h:int,w:int,c:int} $f */
                $f = unpack('Cbpc/nh/nw/Cc', substr($b, $pos + 4, 6));

                if ($f['bpc'] !== 8) {
                    throw new \InvalidArgumentException('Unsupported JPEG: only 8-bit samples are supported');
                }

                $cs = match ($f['c']) {
                    1       => '/DeviceGray',
                    3       => '/DeviceRGB',
                    4       => '/DeviceCMYK',
                    default => throw new \InvalidArgumentException('Unsupported JPEG component count: ' . $f['c']),
                };

                return [
                    'w' => $f['w'], 'h' => $f['h'], 'cs' => $cs, 'bpc' => 8, 'filter' => 'DCT', 'data' => $b,
                    'decode' => $f['c'] === 4 ? '[1 0 1 0 1 0 1 0]' : '',
                ];
            }

            $pos += 2 + $l[1];
        }

        throw new \InvalidArgumentException('Invalid JPEG: no frame header found');
    }

    /** @return array<string, mixed> */
    private function parsePng(string $b): array
    {
        $pos     = 8;
        $len     = \strlen($b);
        $hdr     = null;
        $idat    = '';
        $palette = '';

        while ($pos + 8 <= $len) {
            /** @var array{1:int} $l */
            $l    = unpack('N', substr($b, $pos, 4));
            $type = substr($b, $pos + 4, 4);
            $data = substr($b, $pos + 8, $l[1]);
            $pos += 12 + $l[1];

            if ($type === 'IHDR') {
                /** @var array{w:int,h:int,depth:int,type:int,comp:int,filter:int,interlace:int} $hdr */
                $hdr = unpack('Nw/Nh/Cdepth/Ctype/Ccomp/Cfilter/Cinterlace', $data);
            } elseif ($type === 'PLTE') {
                $palette = $data;
            } elseif ($type === 'IDAT') {
                $idat .= $data;
            } elseif ($type === 'IEND') {
                break;
            }
        }

        if ($hdr === null || $idat === '') {
            throw new \InvalidArgumentException('Invalid PNG: missing header or image data');
        }

        if ($hdr['interlace'] !== 0) {
            throw new \InvalidArgumentException('Unsupported PNG: interlaced images are not supported');
        }

        $w     = $hdr['w'];
        $h     = $hdr['h'];
        $depth = $hdr['depth'];
        $ct    = $hdr['type'];

        if ($ct === 3) {
            if ($palette === '' || !\in_array($depth, [1, 2, 4, 8], true)) {
                throw new \InvalidArgumentException('Unsupported PNG: invalid palette image');
            }

            return [
                'w' => $w, 'h' => $h, 'bpc' => $depth, 'filter' => 'Flate', 'data' => $idat,
                'cs' => sprintf('[/Indexed /DeviceRGB %d <%s>]', intdiv(\strlen($palette), 3) - 1, strtoupper(bin2hex($palette))),
                'parms' => sprintf('/Predictor 15 /Colors 1 /BitsPerComponent %d /Columns %d', $depth, $w),
            ];
        }

        if ($depth !== 8 || !\in_array($ct, [0, 2, 4, 6], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported PNG: only 8-bit gray, RGB, gray+alpha and RGBA are supported (colour type %d, depth %d)', $ct, $depth));
        }

        if ($ct === 0 || $ct === 2) {
            $colors = $ct === 0 ? 1 : 3;

            return [
                'w' => $w, 'h' => $h, 'bpc' => 8, 'filter' => 'Flate', 'data' => $idat,
                'cs' => $ct === 0 ? '/DeviceGray' : '/DeviceRGB',
                'parms' => sprintf('/Predictor 15 /Colors %d /BitsPerComponent 8 /Columns %d', $colors, $w),
            ];
        }

        // Types 4 and 6 carry alpha: unfilter, then split colour and alpha planes.
        $raw = @gzuncompress($idat);

        if ($raw === false) {
            throw new \InvalidArgumentException('Invalid PNG: image data cannot be decompressed');
        }

        $channels = $ct === 4 ? 2 : 4;
        $rows     = $this->unfilterPng($raw, $w, $h, $channels);
        $color    = '';
        $alpha    = '';
        $cc       = $channels - 1;

        foreach ($rows as $row) {
            if ($cc === 1) {
                $px = str_split($row, 2);

                foreach ($px as $p) {
                    $color .= $p[0];
                    $alpha .= $p[1];
                }
            } else {
                foreach (str_split($row, 4) as $p) {
                    $color .= substr($p, 0, 3);
                    $alpha .= $p[3];
                }
            }
        }

        return [
            'w' => $w, 'h' => $h, 'bpc' => 8, 'filter' => 'Flate',
            'data' => (string) gzcompress($color, 6),
            'cs' => $cc === 1 ? '/DeviceGray' : '/DeviceRGB',
            'smask' => $alpha,
        ];
    }

    /**
     * Reverses PNG scanline filtering (8-bit samples).
     *
     * @return list<string> unfiltered rows without the filter byte
     */
    private function unfilterPng(string $raw, int $w, int $h, int $bpp): array
    {
        $stride = $w * $bpp;

        if (\strlen($raw) < ($stride + 1) * $h) {
            throw new \InvalidArgumentException('Invalid PNG: truncated image data');
        }

        $rows  = [];
        $prior = array_fill(0, $stride, 0);

        for ($y = 0; $y < $h; $y++) {
            $ft  = \ord($raw[$y * ($stride + 1)]);
            /** @var array<int, int> $cur */
            $cur = unpack('C*', substr($raw, $y * ($stride + 1) + 1, $stride));
            $cur = array_values($cur);

            for ($i = 0; $i < $stride; $i++) {
                $a = $i >= $bpp ? $cur[$i - $bpp] : 0;
                $up = $prior[$i];
                $c = $i >= $bpp ? $prior[$i - $bpp] : 0;

                $cur[$i] = match ($ft) {
                    0       => $cur[$i],
                    1       => ($cur[$i] + $a) & 0xFF,
                    2       => ($cur[$i] + $up) & 0xFF,
                    3       => ($cur[$i] + (($a + $up) >> 1)) & 0xFF,
                    4       => ($cur[$i] + $this->paeth($a, $up, $c)) & 0xFF,
                    default => throw new \InvalidArgumentException('Invalid PNG: unknown filter type ' . $ft),
                };
            }

            $rows[] = pack('C*', ...$cur);
            $prior  = $cur;
        }

        return $rows;
    }

    private function paeth(int $a, int $b, int $c): int
    {
        $p  = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }

        return $pb <= $pc ? $b : $c;
    }
}
