<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\PromptPay\Gateway;

use Jsm\Component\Jsm\Administrator\Domain\Money;

/**
 * PromptPay "Thai QR Payment" payload (EMVCo merchant-presented QR, tag-length-value):
 *
 *   00 payload format "01" | 01 initiation "11" static / "12" with amount | 29 merchant account
 *   (00 AID A000000677010111, then 01 mobile / 02 national or tax ID / 03 e-wallet) | 58 "TH" | 53 "764"
 *   | 54 amount with two decimals (optional) | 63 CRC-16/CCITT-FALSE over everything up to and including "6304".
 *
 * Mobile numbers become 13 digits: the leading 0 is replaced by country code 66 and the result is left-padded
 * with zeros (0812345678 -> 0066812345678). Verified against the test vectors of the widely used open-source
 * generator github.com/dtinth/promptpay-qr (see tests/Unit/PromptPayPayloadTest.php).
 */
final class PromptPayPayload
{
    public const MOBILE      = 'mobile';
    public const NATIONAL_ID = 'national_id';
    public const EWALLET     = 'ewallet';

    private const AID = 'A000000677010111';

    public static function build(string $proxyType, string $proxyId, ?Money $amount = null): string
    {
        $digits = self::digits($proxyType, $proxyId);

        [$subTag, $value] = match ($proxyType) {
            self::MOBILE      => ['01', substr('0000000000000' . preg_replace('/^0/', '66', $digits), -13)],
            self::NATIONAL_ID => ['02', $digits],
            self::EWALLET     => ['03', $digits],
            default           => throw new \InvalidArgumentException('Unknown PromptPay proxy type'),
        };

        if ($amount !== null && $amount->currency !== 'THB') {
            throw new \InvalidArgumentException('PromptPay amounts are in THB');
        }

        $withAmount = $amount !== null && !$amount->isZero();

        $data = self::field('00', '01')
            . self::field('01', $withAmount ? '12' : '11')
            . self::field('29', self::field('00', self::AID) . self::field($subTag, $value))
            . self::field('58', 'TH')
            . self::field('53', '764')
            . ($withAmount ? self::field('54', $amount->toDecimal()) : '')
            . '6304';

        return $data . sprintf('%04X', self::crc16($data));
    }

    /** Normalised digits of a proxy id, or an exception when it cannot be a PromptPay id of that type. */
    public static function digits(string $proxyType, string $proxyId): string
    {
        $digits = (string) preg_replace('/\D/', '', $proxyId);

        $valid = match ($proxyType) {
            self::MOBILE      => (bool) preg_match('/^(0\d{9}|66\d{9})$/', $digits),
            self::NATIONAL_ID => \strlen($digits) === 13,
            self::EWALLET     => \strlen($digits) === 15,
            default           => false,
        };

        if (!$valid) {
            throw new \InvalidArgumentException('Invalid PromptPay id');
        }

        return $proxyType === self::MOBILE && str_starts_with($digits, '66') ? '0' . substr($digits, 2) : $digits;
    }

    /** CRC-16/CCITT-FALSE: polynomial 0x1021, initial value 0xFFFF, no reflection, no final XOR. */
    public static function crc16(string $data): int
    {
        $crc = 0xFFFF;

        for ($i = 0, $n = \strlen($data); $i < $n; $i++) {
            $crc ^= \ord($data[$i]) << 8;

            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) !== 0 ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return $crc;
    }

    private static function field(string $id, string $value): string
    {
        return $id . sprintf('%02d', \strlen($value)) . $value;
    }
}
