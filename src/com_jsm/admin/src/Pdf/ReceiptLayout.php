<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Pdf;

use Jsm\Component\Jsm\Administrator\Domain\AmountInWords;
use Jsm\Component\Jsm\Administrator\Domain\Money;

/**
 * Draws a receipt on one A4 page, laid out like the receipts of the J3 com_membership component: logo at the top
 * right, reference number and date on the right, a blue "RECEIPT" title, the payer block and a bordered
 * "Chargeable items" table with the amount in words. Everything is set in Courier, as the J3 PDFs were.
 */
class ReceiptLayout
{
    protected const LEFT   = 15.5;
    protected const RIGHT  = 195.0;
    protected const MARGIN = 17.0;
    protected const PT     = 10.0;
    private const GREY   = [207, 207, 207];

    /**
     * @param object      $receipt receipt_number, issued_on (Y-m-d), user_id, payer_name, payer_affiliation, payer_country,
     *                             payer_email, description, amount (decimal string), currency
     * @param string|null $logo    JPEG or PNG file bytes; unusable images are skipped
     * @param string      $issuer  header lines printed at the top left
     * @param string      $footer  centred italic line below the table
     */
    public static function render(object $receipt, ?string $logo = null, string $issuer = '', string $footer = ''): string
    {
        return self::document('RECEIPT', $receipt, self::payerRows($receipt), $logo, $issuer, $footer);
    }

    /**
     * The whole page: header, reference, title, payer block, items table and footer.
     *
     * @param array<string, string> $payer label => value
     */
    protected static function document(string $title, object $receipt, array $payer, ?string $logo, string $issuer, string $footer): string
    {
        $pdf = new PdfDocument();
        $pdf->setTitle('Receipt ' . (string) $receipt->receipt_number);
        $pdf->addPage();
        $pdf->setFont('Courier', '', self::PT);

        $headerBottom = self::header($pdf, $logo, $issuer);

        // Reference number and date, right aligned.
        $y = $headerBottom + 19.0;
        $pdf->setFont('Courier', 'B', self::PT);
        $pdf->cell(self::MARGIN, $y, self::RIGHT - self::MARGIN - 2.0, 5.0, 'Receipt REF. No. ' . (string) $receipt->receipt_number, 'R');
        $pdf->cell(self::MARGIN, $y + 4.4, self::RIGHT - self::MARGIN - 2.0, 5.0, 'Date: ' . self::date((string) $receipt->issued_on), 'R');

        // Title.
        $y += 28.0;
        $pdf->setFont('Courier', 'B', 12.0);
        $pdf->setTextColor(0, 121, 187);
        $pdf->cell(0.0, $y, PdfDocument::PAGE_WIDTH, 6.0, $title, 'C');
        $pdf->setTextColor(0, 0, 0);

        $y = self::payer($pdf, $payer, $y + 12.0);

        $tableBottom = self::table($pdf, $receipt, $y + 5.0);

        if (trim($footer) !== '') {
            $pdf->setFont('Courier', 'I', self::PT);
            $pdf->multiCell(self::LEFT, $tableBottom + 2.0, self::RIGHT - self::LEFT, 4.6, trim($footer), 'C');
        }

        return $pdf->output();
    }

    /** Logo (top right) and issuer lines (top left); returns the y coordinate below both. */
    private static function header(PdfDocument $pdf, ?string $logo, string $issuer): float
    {
        $top    = 15.0;
        $bottom = $top;
        $logoX  = self::RIGHT;

        if ($logo !== null && $logo !== '') {
            $size = @getimagesizefromstring($logo);

            if ($size !== false && $size[0] > 0 && $size[1] > 0) {
                $w = min(110.0, 28.0 * $size[0] / $size[1]);
                $h = $w * $size[1] / $size[0];

                try {
                    $pdf->image($logo, self::RIGHT - $w, $top, $w, $h);
                    $bottom = $top + $h;
                    $logoX  = self::RIGHT - $w;
                } catch (\Throwable) {
                    // Unsupported image (interlaced PNG, CMYK JPEG ...): print the receipt without the logo.
                }
            }
        }

        $issuer = trim($issuer);

        if ($issuer !== '') {
            $pdf->setFont('Courier', '', 9.0);
            $width = max(40.0, min(75.0, $logoX - self::MARGIN - 4.0));
            $end   = $pdf->multiCell(self::MARGIN, $top, $width, 4.0, $issuer);
            $bottom = max($bottom, $end);
            $pdf->setFont('Courier', '', self::PT);
        }

        return $bottom;
    }

    /** @return array<string, string> name, affiliation, country and e-mail */
    private static function payerRows(object $receipt): array
    {
        return [
            'Name & Surname:' => trim((string) $receipt->payer_name) . ' (Member ID: ' . (int) $receipt->user_id . ')',
            'Affiliation:'    => (string) $receipt->payer_affiliation,
            'Country:'        => (string) $receipt->payer_country,
            'E-mail:'         => (string) $receipt->payer_email,
        ];
    }

    /**
     * Labelled payer lines; returns the y coordinate below the block.
     *
     * @param array<string, string> $rows label => value
     */
    private static function payer(PdfDocument $pdf, array $rows, float $y): float
    {
        $labelX = 32.0;
        $valueX = 65.0;
        $width  = self::RIGHT - $valueX - 2.0;

        foreach ($rows as $label => $value) {
            $pdf->setFont('Courier', 'B', self::PT);
            $pdf->cell($labelX, $y, 33.0, 4.6, $label);
            $pdf->setFont('Courier', '', self::PT);
            $lines = $pdf->wrap($value, $width);

            foreach ($lines as $line) {
                $pdf->cell($valueX, $y, $width, 4.6, $line);
                $y += 4.6;
            }

            // A blank value still takes its row.
            $y += $lines === [] || $value === '' ? 4.6 : 0.0;
            $y += 1.2;
        }

        return $y;
    }

    /** The chargeable items table; returns the y coordinate of its bottom edge. */
    private static function table(PdfDocument $pdf, object $receipt, float $y): float
    {
        $currency = strtoupper((string) $receipt->currency);
        $amount   = number_format((float) $receipt->amount, 2);
        $width    = self::RIGHT - self::LEFT;
        $pad      = 1.8;

        $pdf->setLineWidth(0.26);
        $pdf->setDrawColor(0, 0, 0);

        $pdf->setFont('Courier', 'B', self::PT);
        $moneyW = max($pdf->stringWidth('Amount'), $pdf->stringWidth($currency), $pdf->stringWidth($amount) + 0.0) + 2 * $pad;
        $unitW  = $pdf->stringWidth('Unit') + 2 * $pad;
        $itemW  = $width - $unitW - 2 * $moneyW;
        $x1     = self::LEFT + $itemW;
        $x2     = $x1 + $unitW;
        $x3     = $x2 + $moneyW;

        // Header row: "Chargeable items" over three columns, "Amount" over the last.
        $h = 7.4;
        $pdf->cell(self::LEFT, $y, $x3 - self::LEFT, $h, 'Chargeable items', 'C', true, self::GREY);
        $pdf->cell($x3, $y, $moneyW, $h, 'Amount', 'C', true, self::GREY);
        $y += $h;

        // Sub-header: Unit / currency / currency.
        $h = 7.2;
        $pdf->cell(self::LEFT, $y, $itemW, $h, '', 'L', true);
        $pdf->cell($x1, $y, $unitW, $h, 'Unit', 'C', true);
        $pdf->cell($x2, $y, $moneyW, $h, $currency, 'C', true);
        $pdf->cell($x3, $y, $moneyW, $h, $currency, 'C', true);
        $y += $h;

        // Item row: the description wraps inside its column.
        $pdf->setFont('Courier', '', self::PT);
        $lines = $pdf->wrap((string) $receipt->description, $itemW - 2 * $pad);
        $h     = max(6.4, \count($lines) * 4.4 + 2.4);
        $pdf->cell(self::LEFT, $y, $itemW, $h, '', 'L', true);

        foreach ($lines as $i => $line) {
            $pdf->cell(self::LEFT + $pad, $y + 1.2 + $i * 4.4, $itemW - 2 * $pad, 4.4, $line);
        }

        $pdf->cell($x1, $y, $unitW, $h, '1', 'C', true);
        $pdf->cell($x2, $y, $moneyW, $h, $amount, 'C', true);
        $pdf->cell($x3, $y, $moneyW, $h, $amount, 'C', true);
        $y += $h;

        // Total row and amount in words, both on grey.
        $pdf->setFont('Courier', 'B', 10.5);
        $h = 7.4;
        $pdf->cell(self::LEFT, $y, $x3 - self::LEFT, $h, '', 'L', true, self::GREY);
        $pdf->cell(self::LEFT, $y, $x3 - self::LEFT - $pad, $h, 'Total Amount', 'R');
        $pdf->cell($x3, $y, $moneyW, $h, $amount, 'C', true, self::GREY);
        $y += $h;

        $pdf->cell(self::LEFT, $y, $width, $h, '', 'L', true, self::GREY);
        $pdf->cell(self::LEFT, $y, $width - $pad, $h, self::inWords($amount, $currency), 'R');

        $pdf->setFont('Courier', '', self::PT);

        return $y + $h;
    }

    private static function inWords(string $amount, string $currency): string
    {
        try {
            return AmountInWords::of(Money::of(str_replace(',', '', $amount), $currency));
        } catch (\InvalidArgumentException) {
            return '';
        }
    }

    private static function date(string $ymd): string
    {
        $time = strtotime($ymd);

        return $time === false ? $ymd : date('d-m-Y', $time);
    }
}
