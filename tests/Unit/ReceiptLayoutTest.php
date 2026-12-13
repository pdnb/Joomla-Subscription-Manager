<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Pdf\ReceiptLayout;
use Jsm\Component\Jsm\Administrator\Service\ReceiptService;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use PHPUnit\Framework\TestCase;

final class ReceiptLayoutTest extends TestCase
{
    private const FOOTER = 'This official receipt is a computer-generated advice and requires no signature.';

    private static function receipt(string $affiliation = 'Center for Population and Policy Studies'): object
    {
        return (object) [
            'receipt_number' => '001085', 'issued_on' => '2026-12-10', 'user_id' => 1530, 'payer_name' => 'Agus Pitoyo',
            'payer_affiliation' => $affiliation, 'payer_country' => 'Indonesia', 'payer_email' => 'agus@ugm.ac.id',
            'description' => 'Membership fee for 3 years (2026 - 2028)', 'amount' => '75.00', 'currency' => 'USD',
        ];
    }

    /** All drawn text operators of the (Flate-compressed) page content. */
    private static function content(string $pdf): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);
        $text = '';

        foreach ($m[1] as $stream) {
            $plain = (string) @gzuncompress($stream);

            // Page content only: every operator group of PdfDocument starts with "q"; font files and maps do not.
            if (str_starts_with($plain, 'q ')) {
                $text .= $plain;
            }
        }

        return $text;
    }

    private static function image(string $format): string
    {
        $img = imagecreatetruecolor(40, 10);
        imagefill($img, 0, 0, 0x0079BB);
        ob_start();
        $format === 'png' ? imagepng($img) : imagejpeg($img);

        return (string) ob_get_clean();
    }

    public function testRendersTheJ3Layout(): void
    {
        $pdf = ReceiptLayout::render(self::receipt(), null, '', self::FOOTER);
        $c   = self::content($pdf);

        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertStringEndsWith("%%EOF\n", $pdf);

        foreach ([
            '(Receipt REF. No. 001085)', '(Date: 10-12-2026)', '(RECEIPT)', '(Name & Surname:)', '(Agus Pitoyo \(Member ID: 1530\))',
            '(Affiliation:)', '(Country:)', '(Indonesia)', '(E-mail:)', '(agus@ugm.ac.id)', '(Chargeable items)', '(Amount)', '(Unit)',
            '(USD)', '(75.00)', '(Total Amount)', '(Seventy-Five Dollars)', '(' . self::FOOTER . ')',
        ] as $expected) {
            self::assertStringContainsString($expected, $c, $expected);
        }

        self::assertStringContainsString('0 0.475 0.733 rg', $c, 'blue title');
    }

    public function testLongAffiliationAndDescriptionWrap(): void
    {
        $long = 'Center for Population and Policy Studies Universitas Gadjah Mada and the National Institute of Demography and Social Statistics Research';
        $c    = self::content(ReceiptLayout::render(self::receipt($long), null, '', self::FOOTER));

        self::assertStringNotContainsString('(' . $long . ')', $c);
        self::assertStringContainsString('(Center for Population and Policy Studies Universitas Gadjah', $c);
        self::assertStringContainsString('Statistics Research)', $c);

        $r              = self::receipt();
        $r->description = 'Membership fee for a very long named plan that cannot possibly fit into one line of the item column (01-01-2026 - 31-12-2026)';
        $c              = self::content(ReceiptLayout::render($r, null, '', ''));

        self::assertStringNotContainsString('(' . $r->description . ')', $c);
        self::assertStringContainsString('(01-01-2026 - 31-12-2026\))', $c);
        self::assertStringNotContainsString('computer-generated', $c, 'empty footer prints nothing');
    }

    public function testLogoAndIssuerLines(): void
    {
        foreach (['png', 'jpg'] as $format) {
            $pdf = ReceiptLayout::render(self::receipt(), self::image($format), "Asian Population Association\nSalaya, Nakhon Pathom", self::FOOTER);

            self::assertStringStartsWith('%PDF-', $pdf);
            self::assertStringContainsString('/Subtype /Image', $pdf, $format);
            self::assertStringContainsString('(Asian Population Association)', self::content($pdf));
            self::assertStringContainsString('(Salaya, Nakhon Pathom)', self::content($pdf));
        }
    }

    public function testUnusableLogoIsSkippedSilently(): void
    {
        foreach (['not an image', "\x89PNG\r\n\x1a\nbroken"] as $logo) {
            $pdf = ReceiptLayout::render(self::receipt(), $logo, '', self::FOOTER);

            self::assertStringStartsWith('%PDF-', $pdf);
            self::assertStringNotContainsString('/Subtype /Image', $pdf);
        }
    }

    public function testNamesOutsideLatin1ArePrinted(): void
    {
        $r                    = self::receipt('สถาบันวิจัยประชากรและสังคม 東京大学の研究所');
        $r->payer_name        = 'สมชาย Wyszyński';
        $pdf                  = ReceiptLayout::render($r, null, "Университет\n서울대학교", '');
        $c                    = self::content($pdf);

        self::assertStringContainsString('( Wyszy) Tj', $c);
        self::assertStringContainsString('(ski \(Member ID: 1530\)) Tj', $c);
        self::assertStringNotContainsString('?', $c);

        foreach (['DejaVuSansMono', 'THSarabunNew', 'HeiseiMin-W3', 'HYSMyeongJo-Medium'] as $font) {
            self::assertStringContainsString($font, $pdf, $font);
        }

        self::assertStringNotContainsString('STSong', $pdf);
        self::assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $m));
        self::assertSame('xref', substr($pdf, (int) $m[1], 4));
        preg_match_all('/^(\d{10}) 00000 n $/m', $pdf, $entries);

        foreach ($entries[1] as $i => $offset) {
            self::assertStringStartsWith(($i + 1) . ' 0 obj', substr($pdf, (int) $offset, 12));
        }
    }

    public function testReceiptSettingsAreParsedAndClamped(): void
    {
        $d = Settings::fromArray([]);
        self::assertSame([true, 1, '', 'affiliation', 'country_of_citizenship'], [$d->receiptsEnabled, $d->receiptStart, $d->receiptLogo, $d->fieldAffiliation, $d->fieldCountry]);
        self::assertSame(self::FOOTER, $d->receiptFooter);

        $s = Settings::fromArray([
            'receipts_enabled' => '0', 'receipt_start' => '-4', 'field_affiliation' => 'bad name!', 'field_country' => 'country', 'receipt_footer' => '',
            'receipt_logo' => 'images/logos/my%20logo.png#joomlaImage://local-images/logos/my%20logo.png?width=10&height=5',
        ]);
        self::assertSame([false, 1, 'images/logos/my%20logo.png', 'affiliation', 'country', ''], [$s->receiptsEnabled, $s->receiptStart, $s->receiptLogo, $s->fieldAffiliation, $s->fieldCountry, $s->receiptFooter]);
        self::assertSame('', Settings::fromArray(['receipt_logo' => '../configuration.php'])->receiptLogo);
    }

    public function testDescriptionOfYearAndRollingPlans(): void
    {
        $zone = new \DateTimeZone('Asia/Bangkok');
        $year = static fn (int $n): object => (object) ['plan_title' => 'Annual', 'interval_unit' => 'year', 'interval_count' => $n, 'is_lifetime' => 0];
        $sub  = (object) ['start_date' => '2025-12-31 17:00:00', 'end_date' => '2028-12-31 16:59:59']; // 1 Jan 2026 - 31 Dec 2028 in Bangkok

        self::assertSame('Membership fee for 3 years (2026 - 2028)', ReceiptService::describe($year(3), $sub, $zone));
        self::assertSame('Membership fee for 1 year (2028)', ReceiptService::describe($year(1), $sub, $zone));
        self::assertSame('Membership fee for 1 year (2029)', ReceiptService::describe($year(1), (object) ['end_date' => '2029-06-30 12:00:00'], $zone));

        $monthly = (object) ['plan_title' => 'Monthly', 'interval_unit' => 'month', 'interval_count' => 1, 'is_lifetime' => 0];
        self::assertSame('Monthly (01-01-2026 - 01-01-2029)', ReceiptService::describe($monthly, (object) ['start_date' => '2025-12-31 17:00:00', 'end_date' => '2028-12-31 17:00:00'], $zone));

        self::assertSame('Monthly', ReceiptService::describe($monthly, null, $zone), 'no subscription');
        self::assertSame('Monthly', ReceiptService::describe($monthly, (object) ['start_date' => '2026-01-01 00:00:00', 'end_date' => null], $zone), 'no end date (lifetime)');
        self::assertSame('Annual', ReceiptService::describe((object) ['plan_title' => 'Annual', 'interval_unit' => 'year', 'interval_count' => 1, 'is_lifetime' => 1], $sub, $zone));
    }
}
