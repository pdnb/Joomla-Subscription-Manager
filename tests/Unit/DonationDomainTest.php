<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\Countries;
use Jsm\Component\Jsm\Administrator\Domain\DonationLimits;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\ThaiTaxId;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Pdf\DonationReceiptLayout;
use Jsm\Component\Jsm\Administrator\Pdf\PdfDocument;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use PHPUnit\Framework\TestCase;

final class DonationDomainTest extends TestCase
{
    public function testThaiTaxIdNeedsThirteenDigitsWithTheRightCheckDigit(): void
    {
        foreach (['1101700230708', '0994000158378', '1234567890121'] as $valid) {
            self::assertTrue(ThaiTaxId::isValid($valid), $valid);
        }

        foreach (['1101700230706', '1234567890123', '110170023070', '11017002307085', '1-1017-00230-70-8', '110170023070A', '', "1101700230708\n"] as $invalid) {
            self::assertFalse(ThaiTaxId::isValid($invalid), $invalid);
        }
    }

    public function testOnlyTextThePdfCanPrintIsPrintable(): void
    {
        foreach ([
            'Somchai Jaidee', 'José Müller', 'Renée O’Brien', 'Why?', '', "99 Road\nSalaya",
            'สมชาย ใจดี ๙๙', 'Jan Wyszyński', 'Đặng Thị Hương', "Jose\u{0301}", 'Пушкин', 'Ελλάδα',
            '山田太郎', 'やまだ タロウ ﾀﾛｳ', '서울특별시', '北京市，中关村（１号）', "❤\u{FE0F}", "a\u{200B}b",
        ] as $ok) {
            self::assertTrue(PdfDocument::isPrintable($ok), $ok);
        }

        // Right-to-left and Indic scripts need shaping; emoji and ideographs beyond the BMP have no font.
        foreach (['محمد', 'שלום', 'नमस्ते', 'বাংলা', 'Hi 😀', '𠮷野', "\u{F700}", "\xC3\x28"] as $bad) {
            self::assertFalse(PdfDocument::isPrintable($bad), $bad);
        }
    }

    public function testCountries(): void
    {
        self::assertSame('Thailand', Countries::name('TH'));
        self::assertSame('', Countries::name('ZZ'));
        self::assertSame(['TH', 'TH', 'ID', null], [Countries::codeFor('th'), Countries::codeFor('Thailand'), Countries::codeFor('indonesia'), Countries::codeFor('Narnia')]);
    }

    public function testOtherSpellingsOfCountryNames(): void
    {
        foreach (Countries::ALIASES as $alias => $code) {
            self::assertTrue(Countries::exists($code), $alias);
            self::assertSame(mb_strtolower($alias), $alias);
            self::assertSame($code, Countries::codeFor($alias), $alias);
        }

        self::assertSame(['US', 'KR', 'CI'], [Countries::codeFor('United States of America'), Countries::codeFor('  korea,   south '), Countries::codeFor("Cote d'Ivoire")]);
        self::assertSame([null, null, null], [Countries::codeFor('Kosovo'), Countries::codeFor('Serbia and Montenegro'), Countries::codeFor('South Korean')]);
    }

    public function testLimits(): void
    {
        $limits = DonationLimits::of('10', '500', [5, 25, 500, 1000], 'USD');

        self::assertSame(['25.00', '500.00'], array_map(static fn (Money $m): string => $m->toDecimal(), $limits->presets), 'buttons outside the limits are dropped');
        $limits->assertAmount($limits->parse(' 10.5 '));

        foreach (['9.99' => 'MIN', '500.01' => 'MAX'] as $amount => $which) {
            try {
                $limits->assertAmount($limits->parse((string) $amount));
                self::fail((string) $amount);
            } catch (ValidationException $e) {
                self::assertSame(['amount' => 'COM_JSM_ERROR_DONATION_AMOUNT_' . $which], $e->errors);
            }
        }

        self::assertSame('100.00', DonationLimits::of('100', '10', [], 'USD')->max->toDecimal(), 'the largest is never below the smallest');
    }

    public function testSettingsAreParsedAndClamped(): void
    {
        $d = Settings::fromArray([]);
        self::assertSame(
            [false, '10', '50000', [25, 50, 100, 500], ['twoctwop'], 'D', 1, ''],
            [$d->donationsEnabled, $d->donationMin, $d->donationMax, $d->donationPresets, $d->donationMethods, $d->donationReceiptPrefix, $d->donationReceiptStart, $d->donationIntro]
        );

        $s = Settings::fromArray([
            'donations_enabled' => '1', 'donation_min_amount' => '-5', 'donation_max_amount' => '2500.50', 'donation_presets' => '20, x, 40',
            'donation_methods' => ['bank', 'offline', 'bad name', 'bank', 'twoctwop'], 'donation_receipt_prefix' => 'dn-', 'donation_receipt_start' => '0',
        ]);
        self::assertSame(
            [true, '10.00', '2500.50', [20, 40], ['bank', 'twoctwop'], 'DN-', 1],
            [$s->donationsEnabled, $s->donationMin, $s->donationMax, $s->donationPresets, $s->donationMethods, $s->donationReceiptPrefix, $s->donationReceiptStart]
        );
        self::assertSame('D', Settings::fromArray(['donation_receipt_prefix' => '12'])->donationReceiptPrefix, 'digits could collide with membership numbers');
    }

    public function testReceiptLayoutPrintsTheTaxIdOnlyWhenThereIsOne(): void
    {
        $receipt = (object) [
            'receipt_number' => 'D000007', 'issued_on' => '2026-12-12', 'payer_name' => 'Somchai Jaidee', 'payer_tax_id' => '1101700230708',
            'payer_address' => "99 Road\nSalaya", 'payer_country' => 'Thailand', 'payer_email' => 's@example.test', 'description' => 'Donation',
            'amount' => '150.50', 'currency' => 'USD',
        ];
        $content = static function (object $r): string {
            preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', DonationReceiptLayout::render($r, null, '', 'Thank you'), $m);

            return implode('', array_map(static fn (string $s): string => (string) @gzuncompress($s), $m[1]));
        };
        $text = $content($receipt);

        foreach (['(DONATION RECEIPT)', '(Receipt REF. No. D000007)', '(Name & Surname:)', '(Somchai Jaidee)', '(Tax ID:)', '(1101700230708)', '(Address:)', '(99 Road)', '(Salaya)', '(Thailand)', '(Donation)', '(150.50)', '(Thank you)'] as $expected) {
            self::assertStringContainsString($expected, $text, $expected);
        }

        self::assertStringContainsString('Dollars', $text);
        self::assertStringNotContainsString('Member ID', $text);
        $receipt->payer_tax_id = '';
        self::assertStringNotContainsString('(Tax ID:)', $content($receipt));
    }
}
