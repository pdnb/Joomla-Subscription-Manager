<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Pdf\FontMetrics;
use Jsm\Component\Jsm\Administrator\Pdf\PdfDocument;
use Jsm\Component\Jsm\Administrator\Pdf\TrueTypeFont;
use PHPUnit\Framework\TestCase;

final class PdfDocumentTest extends TestCase
{
    private const K = 72 / 25.4;

    public function testStructureAndXrefOffsets(): void
    {
        $pdf = new PdfDocument();
        $pdf->setTitle('Test');
        $pdf->addPage();
        $pdf->setFont('Helvetica', 'B', 12);
        $pdf->text(20, 30, 'Hello (world) \\ test');
        $pdf->addPage();
        $pdf->setFont('Courier', '', 9);
        $pdf->text(20, 30, 'Second');
        $out = $pdf->output();

        self::assertStringStartsWith('%PDF-1.4', $out);
        self::assertStringEndsWith("%%EOF\n", $out);
        self::assertSame(2, substr_count($out, '/Type /Page '));

        self::assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF\n$/', $out, $m));
        self::assertSame('xref', substr($out, (int) $m[1], 4));

        self::assertSame(1, preg_match('/xref\n0 (\d+)\n/', $out, $c));
        $count = (int) $c[1];
        self::assertSame(1, preg_match('/\/Size (\d+)/', $out, $s));
        self::assertSame($count, (int) $s[1]);

        preg_match_all('/^(\d{10}) 00000 n $/m', $out, $entries);
        self::assertCount($count - 1, $entries[1]);

        foreach ($entries[1] as $i => $offset) {
            self::assertStringStartsWith(($i + 1) . ' 0 obj', substr($out, (int) $offset, 12));
        }
    }

    public function testEmptyDocumentStillHasAPage(): void
    {
        self::assertStringContainsString('/Count 1', (new PdfDocument())->output());
    }

    public function testMetricsMatchPublishedValues(): void
    {
        $h = FontMetrics::widths('Helvetica');
        self::assertSame([278, 667, 556, 944, 222, 833], [$h[32], $h[65], $h[97], $h[87], $h[105], $h[109]]);
        $b = FontMetrics::widths('Helvetica-Bold');
        self::assertSame([278, 722, 556, 278, 889], [$b[32], $b[65], $b[97], $b[105], $b[109]]);
        self::assertSame($h, FontMetrics::widths('Helvetica-Oblique'));
        self::assertSame($b, FontMetrics::widths('Helvetica-BoldOblique'));
        self::assertSame(600, FontMetrics::widths('Courier-Bold')[65]);
        self::assertSame(556, $h[0xE9]);
        self::assertSame(1000, $h[0x85]);
    }

    public function testStringWidth(): void
    {
        $pdf = new PdfDocument();
        $pdf->setFont('Helvetica', '', 10);
        // H 722 + e 556 + l 222 + l 222 + o 556 = 2278 units
        self::assertEqualsWithDelta(2278 / 1000 * 10 / self::K, $pdf->stringWidth('Hello'), 1e-9);

        $pdf->setFont('Courier', '', 10);
        self::assertEqualsWithDelta(5 * 6 / self::K, $pdf->stringWidth('Hello'), 1e-9);
    }

    public function testRightAlignedCellEndsAtBoxEdge(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->setFont('Helvetica', '', 11);
        $pdf->cell(40, 50, 100, 8, 'Total', 'R');
        $out = $pdf->output();

        self::assertSame(1, preg_match('/([\d.]+) ([\d.]+) Td \(Total\) Tj/', $out, $m));
        $expectedX = 40 + 100 - $pdf->stringWidth('Total');
        self::assertEqualsWithDelta($expectedX * self::K, (float) $m[1], 0.01);
        // y is flipped to the bottom-left origin
        self::assertLessThan(297 * self::K, (float) $m[2]);
    }

    public function testCenteredCell(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->cell(10, 10, 50, 8, 'Mid', 'C');
        preg_match('/([\d.]+) ([\d.]+) Td \(Mid\)/', $pdf->output(), $m);
        self::assertEqualsWithDelta((10 + (50 - $pdf->stringWidth('Mid')) / 2) * self::K, (float) $m[1], 0.01);
    }

    public function testMultiCellWrapsByWidth(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->setFont('Helvetica', '', 10);
        $text = 'The quick brown fox jumps over the lazy dog and keeps running through the forest';
        $lines = $pdf->wrap($text, 40);

        self::assertGreaterThan(1, \count($lines));

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(40.0, $pdf->stringWidth($line));
        }

        self::assertSame($text, implode(' ', $lines));
        $end = $pdf->multiCell(10, 20, 40, 5, $text);
        self::assertEqualsWithDelta(20 + 5 * \count($lines), $end, 1e-9);
        self::assertSame(\count($lines), substr_count($pdf->output(), ' Tj'));
    }

    public function testLongWordsAreBroken(): void
    {
        $pdf = new PdfDocument();
        $pdf->setFont('Helvetica', '', 10);
        $word  = str_repeat('W', 40);
        $lines = $pdf->wrap($word, 30);

        self::assertGreaterThan(1, \count($lines));
        self::assertSame($word, implode('', $lines));

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(30.0, $pdf->stringWidth($line));
        }
    }

    public function testNewlinesStartNewLines(): void
    {
        $pdf = new PdfDocument();
        self::assertSame(['a', '', 'b'], $pdf->wrap("a\n\nb", 100));
    }

    public function testWinAnsiEncoding(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->text(10, 10, 'café € –');
        $out = $pdf->output();

        self::assertStringContainsString("(caf\xE9 \x80 \x96)", $out);
    }

    public function testEncodingIsReflectedInWidth(): void
    {
        $pdf = new PdfDocument();
        self::assertEqualsWithDelta($pdf->stringWidth('a?b'), $pdf->stringWidth('a😀b'), 1e-9);
    }

    public function testLatinOneDocumentEmbedsNothing(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->setTitle('Receipt 000001');
        $pdf->setFont('Courier', 'B', 10);
        $pdf->text(10, 10, 'José Müller – €5 “quoted”');
        $out = $pdf->output();

        foreach (['/Type0', '/FontFile2', '/ToUnicode', 'Tz', 'ActualText'] as $absent) {
            self::assertStringNotContainsString($absent, $out, $absent);
        }

        self::assertStringContainsString('/Title (Receipt 000001)', $out);
        self::assertLessThan(1500, \strlen($out));
    }

    public function testOtherCharactersFallBackRunByRun(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->setFont('Courier', '', 10);
        $pdf->text(10, 10, 'Wyszyński Ж');
        $out = $pdf->output();

        // Latin-1 stays in Courier; only the two other letters use the embedded font, once.
        self::assertStringContainsString('(Wyszy) Tj', $out);
        self::assertStringContainsString('(ski ) Tj', $out);
        self::assertSame(1, preg_match_all('/\/Subtype \/CIDFontType2 \/BaseFont \/[A-P]{6}\+DejaVuSansMono /', $out));
        self::assertStringContainsString('/Encoding /Identity-H', $out);
        self::assertStringNotContainsString('THSarabunNew', $out);
        self::assertSame(['ń', 'Ж'], self::sorted(self::mappedText($out)));
    }

    public function testEmbeddedFontIsAValidSubset(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->text(10, 10, 'ń Đ');
        $out = $pdf->output();

        self::assertSame(1, preg_match('/<< \/Length1 (\d+) \/Length \1 >>\nstream\n/', $out, $m, PREG_OFFSET_CAPTURE));
        $program = substr($out, $m[0][1] + \strlen($m[0][0]), (int) $m[1][0]);
        self::assertLessThan(60_000, \strlen($program), 'the whole font has 335 kB');

        $dir = self::temporaryDirectory();
        file_put_contents($dir . '/subset.ttf', $program);

        // The whole-file checksum of a well-formed font.
        $sum = 0;

        foreach (str_split($program, 4) as $word) {
            $sum = ($sum + unpack('N', str_pad($word, 4, "\0"))[1]) & 0xFFFFFFFF;
        }

        self::assertSame(0xB1B0AFBA, $sum);

        // A composite glyph keeps the glyphs it is drawn from.
        $full = TrueTypeFont::load(\dirname(__DIR__, 2) . '/src/com_jsm/admin/fonts/DejaVuSansMono.ttf');
        self::assertNotNull($full);
        $subset = $full->subset([$full->glyph(0x0144)]);
        self::assertGreaterThan(\strlen($full->subset([])) + 100, \strlen($subset));
        unlink($dir . '/subset.ttf');
        rmdir($dir);
    }

    public function testThaiUsesPositionedMarksAndKeepsTheTextSearchable(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->setFont('Courier', '', 10);
        $pdf->text(10, 10, 'ป่า ญุ ก่ กี่');
        $out = $pdf->output();

        self::assertStringContainsString('+THSarabunNew ', $out);
        self::assertStringContainsString('13 Tf', $out, 'Thai is set larger than Courier');
        $text = self::mappedText($out);
        self::assertSame(self::sorted(['ป', '่', 'า', 'ญ', 'ุ', 'ก', 'ี']), self::sorted(array_values(array_unique($text))));
        // Three glyphs stand for mai ek: above an ascender, low over a plain consonant, high above a vowel.
        self::assertCount(3, array_keys($text, '่', true));
        self::assertStringNotContainsString('ActualText', $out);
    }

    public function testSaraAmIsSplitAroundTheToneMark(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->text(10, 10, 'น้ำ');
        $out = $pdf->output();

        self::assertStringContainsString('/Span << /ActualText <FEFF0E190E490E33> >> BDC', $out);
        self::assertSame(self::sorted(['น', 'ํ', '้', 'า']), self::sorted(self::mappedText($out)));
    }

    public function testChineseJapaneseAndKoreanUseViewerFonts(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->text(10, 10, '北京');
        $pdf->text(10, 20, '東京の山');
        $pdf->text(10, 30, '서울 1');
        $out = $pdf->output();

        foreach (['STSong-Light /CIDSystemInfo << /Registry (Adobe) /Ordering (GB1)', 'HeiseiMin-W3 /CIDSystemInfo << /Registry (Adobe) /Ordering (Japan1)', 'HYSMyeongJo-Medium /CIDSystemInfo << /Registry (Adobe) /Ordering (Korea1)'] as $font) {
            self::assertStringContainsString('/BaseFont /' . $font, $out);
        }

        self::assertStringContainsString('<53174EAC> Tj', $out, 'UCS-2 codes');
        self::assertStringContainsString('<67714EAC306E5C71> Tj', $out, 'ideographs of a Japanese string use the Japanese font');
        self::assertStringNotContainsString('/FontFile', $out);
        self::assertContains('서', self::mappedText($out));
    }

    public function testWrappedJapaneseLinesKeepTheJapaneseFont(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->multiCell(10, 10, 16, 5, '東京都千代田区丸の内');
        $out = $pdf->output();

        self::assertStringContainsString('UniJIS-UCS2-H', $out);
        self::assertStringNotContainsString('UniGB-UCS2-H', $out);
    }

    public function testWidthsOfMixedText(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->setFont('Courier', '', 10);

        // A DejaVu letter and a Courier letter are equally wide; an ideograph is one em.
        self::assertEqualsWithDelta($pdf->stringWidth('abcd'), $pdf->stringWidth('abńŁ'), 0.02);
        self::assertEqualsWithDelta(10 / self::K + $pdf->stringWidth('a'), $pdf->stringWidth('中a'), 1e-9);
        self::assertEqualsWithDelta(5 / self::K, $pdf->stringWidth('ｱ'), 1e-9);
        // Thai marks take no width, nor do combining accents that cannot be composed.
        self::assertEqualsWithDelta($pdf->stringWidth('กก'), $pdf->stringWidth('กี่ก้'), 1e-9);
        self::assertEqualsWithDelta($pdf->stringWidth('x'), $pdf->stringWidth("x\u{0304}"), 1e-9);

        $pdf->cell(40, 50, 100, 8, 'ab ไทย 中', 'R');
        self::assertSame(1, preg_match('/([\d.]+) [\d.]+ Td \(ab \) Tj/', $pdf->output(), $m));
        self::assertEqualsWithDelta((140 - $pdf->stringWidth('ab ไทย 中')) * self::K, (float) $m[1], 0.01);
    }

    public function testThaiWithoutSpacesIsWrappedBetweenSyllables(): void
    {
        $pdf = new PdfDocument();
        $pdf->setFont('Courier', '', 10);
        $text  = str_repeat('สถาบันวิจัยประชากรและสังคมน้ำใจที่ตั้งอยู่', 3);
        $lines = $pdf->wrap($text, 40);

        self::assertGreaterThan(3, \count($lines));
        self::assertSame($text, implode('', $lines));

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(40.0, $pdf->stringWidth($line));
            self::assertDoesNotMatchRegularExpression('/^[\p{M}ะาำๅๆ]/u', $line);
            self::assertDoesNotMatchRegularExpression('/[เแโใไั]$/u', $line);
        }
    }

    public function testChineseIsWrappedWithoutLeadingPunctuation(): void
    {
        $pdf = new PdfDocument();
        $pdf->setFont('Courier', '', 10);
        $text  = str_repeat('北京大学，社会学系。', 6);
        $lines = $pdf->wrap('Address: ' . $text, 37);

        self::assertGreaterThan(2, \count($lines));
        self::assertSame('Address: ' . $text, implode('', $lines));
        self::assertStringStartsWith('Address: 北', $lines[0], 'the line is filled, not broken before the first ideograph');

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(37.0, $pdf->stringWidth($line));
            self::assertDoesNotMatchRegularExpression('/^[，。]/u', $line);
        }
    }

    public function testUnicodeDocumentInformation(): void
    {
        $pdf = new PdfDocument();
        $pdf->setTitle('ใบเสร็จ');
        $pdf->setAuthor('José');
        $out = $pdf->output();

        self::assertStringContainsString('/Title <FEFF0E430E1A0E400E2A0E230E470E08>', $out);
        self::assertStringContainsString('/Author <FEFF004A006F007300E9>', $out);
    }

    public function testMissingOrDamagedFontsPrintQuestionMarks(): void
    {
        $dir  = self::temporaryDirectory();
        $font = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/com_jsm/admin/fonts/THSarabunNew.ttf');
        file_put_contents($dir . '/THSarabunNew.ttf', substr($font, 0, 5000));
        file_put_contents($dir . '/DejaVuSansMono.ttf', 'not a font');

        $pdf = new PdfDocument(compress: false, fontDir: $dir);
        $pdf->setFont('Courier', 'B', 10);
        $pdf->multiCell(10, 10, 100, 5, 'ab ไทย ń 中');
        $out = $pdf->output();

        self::assertStringContainsString('(ab ??? ? ) Tj', $out);
        self::assertStringNotContainsString('/FontFile2', $out);
        self::assertStringContainsString('STSong-Light', $out, 'viewer fonts need no file');
        self::assertFalse(PdfDocument::isPrintable('ไทย', $dir));
        self::assertFalse(PdfDocument::isPrintable('ń', $dir . '/nowhere'));
        self::assertTrue(PdfDocument::isPrintable('café 中', $dir));

        array_map(unlink(...), glob($dir . '/*') ?: []);
        rmdir($dir);
    }

    private static function temporaryDirectory(): string
    {
        $dir = sys_get_temp_dir() . '/jsm-fonts-' . bin2hex(random_bytes(6));
        mkdir($dir);

        return $dir;
    }

    /**
     * What the ToUnicode maps of an uncompressed document say its glyphs stand for.
     *
     * @return list<string>
     */
    private static function mappedText(string $pdf): array
    {
        preg_match_all('/beginbfchar\n(.*?)endbfchar/s', $pdf, $blocks);
        preg_match_all('/<[0-9A-F]{4}> <([0-9A-F]+)>/', implode('', $blocks[1]), $entries);

        return array_map(static fn (string $hex): string => (string) mb_convert_encoding((string) hex2bin($hex), 'UTF-8', 'UTF-16BE'), $entries[1]);
    }

    /**
     * @param list<string> $items
     *
     * @return list<string>
     */
    private static function sorted(array $items): array
    {
        sort($items);

        return $items;
    }

    public function testGraphicsOperators(): void
    {
        $pdf = new PdfDocument(compress: false);
        $pdf->setDrawColor(255, 0, 0);
        $pdf->setFillColor(0, 0, 255);
        $pdf->setLineWidth(0.5);
        $pdf->line(10, 10, 100, 10);
        $pdf->rect(10, 20, 50, 10, 'DF');
        $out = $pdf->output();

        self::assertStringContainsString('1 0 0 RG', $out);
        self::assertStringContainsString('0 0 1 rg', $out);
        self::assertStringContainsString(' re B Q', $out);
        self::assertStringContainsString(' l S Q', $out);
    }

    public function testPngWithAlphaCreatesSoftMask(): void
    {
        $png = $this->alphaPng();
        $pdf = new PdfDocument();
        $pdf->image($png, 10, 10, 20);
        $out = $pdf->output();

        self::assertSame(1, preg_match('/\/SMask (\d+) 0 R/', $out, $m));
        self::assertSame(1, preg_match('/^' . $m[1] . ' 0 obj\n<< (.*?) \/Length (\d+) >>\nstream\n/ms', $out, $o, PREG_OFFSET_CAPTURE));
        self::assertStringContainsString('/DeviceGray', $o[1][0]);

        $start = $o[0][1] + \strlen($o[0][0]);
        $alpha = gzuncompress(substr($out, $start, (int) $o[2][0]));
        // 3x2 image: opaque, opaque, transparent / transparent, opaque, opaque
        self::assertSame("\xFF\xFF\x00\x00\xFF\xFF", $alpha);
    }

    public function testOpaquePngEmbedsDirectly(): void
    {
        $im = imagecreatetruecolor(4, 4);
        imagefill($im, 0, 0, 0x336699);
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();

        $pdf = new PdfDocument();
        $pdf->image($png, 10, 10, 20);
        $out = $pdf->output();

        self::assertStringContainsString('/DeviceRGB', $out);
        self::assertStringContainsString('/Predictor 15 /Colors 3', $out);
        self::assertStringNotContainsString('/SMask', $out);
    }

    public function testJpegEmbeddingAndDeduplication(): void
    {
        $im = imagecreatetruecolor(30, 20);
        ob_start();
        imagejpeg($im);
        $jpg = (string) ob_get_clean();

        $pdf = new PdfDocument(compress: false);
        $pdf->image($jpg, 10, 10, 30);
        $pdf->image($jpg, 10, 60, 30, 10);
        $out = $pdf->output();

        self::assertSame(1, substr_count($out, '/Subtype /Image'));
        self::assertStringContainsString('/Width 30 /Height 20 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode', $out);
        self::assertSame(2, substr_count($out, '/I1 Do'));
        // aspect ratio kept: 30mm wide -> 20mm high
        self::assertStringContainsString(sprintf('%s 0 0 %s ', rtrim(rtrim(sprintf('%.3F', 30 * self::K), '0'), '.'), rtrim(rtrim(sprintf('%.3F', 20 * self::K), '0'), '.')), $out);
    }

    public function testUnsupportedImageThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PdfDocument())->image('GIF89a....', 0, 0, 10);
    }

    public function testUnsupportedFontThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PdfDocument())->setFont('Comic Sans');
    }

    /** 3x2 RGBA PNG exercising several scanline filters. */
    private function alphaPng(): string
    {
        $im = imagecreatetruecolor(3, 2);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        // GD alpha: 0 opaque .. 127 transparent
        $px = [[0, 0, 0xFF0000], [1, 0, 0x00FF00], [2, 0, 0x0000FF], [0, 1, 0x112233], [1, 1, 0x445566], [2, 1, 0x778899]];
        $alpha = [0, 0, 127, 127, 0, 0];

        foreach ($px as $i => [$x, $y, $rgb]) {
            imagesetpixel($im, $x, $y, $rgb | ($alpha[$i] << 24));
        }

        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }
}
