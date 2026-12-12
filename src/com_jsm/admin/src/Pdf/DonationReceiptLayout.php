<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Pdf;

/**
 * The donation receipt: the page of ReceiptLayout with the donor's tax details instead of the member's.
 */
final class DonationReceiptLayout extends ReceiptLayout
{
    /**
     * @param object      $receipt receipt_number, issued_on (Y-m-d), payer_name, payer_tax_id, payer_address,
     *                             payer_country, payer_email, description, amount (decimal string), currency
     * @param string|null $logo    JPEG or PNG file bytes; unusable images are skipped
     * @param string      $issuer  header lines printed at the top left
     * @param string      $footer  centred italic line below the table
     */
    public static function render(object $receipt, ?string $logo = null, string $issuer = '', string $footer = ''): string
    {
        $donor = ['Name & Surname:' => trim((string) $receipt->payer_name)];

        // Only Thai donors give one.
        if ((string) $receipt->payer_tax_id !== '') {
            $donor['Tax ID:'] = (string) $receipt->payer_tax_id;
        }

        $donor += [
            'Address:' => (string) $receipt->payer_address,
            'Country:' => (string) $receipt->payer_country,
            'E-mail:'  => (string) $receipt->payer_email,
        ];

        return self::document('DONATION RECEIPT', $receipt, $donor, $logo, $issuer, $footer);
    }
}
