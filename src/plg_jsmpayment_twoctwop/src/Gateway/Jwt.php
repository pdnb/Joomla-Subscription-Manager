<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\TwoCTwoP\Gateway;

/**
 * The JSON Web Tokens 2C2P uses: compact JWS signed with HMAC SHA-256 (HS256) and the merchant secret key.
 * Only HS256 is accepted on decoding, so a token cannot choose a weaker algorithm (alg=none) for itself.
 */
final class Jwt
{
    /** @param array<string, mixed> $payload */
    public static function encode(array $payload, string $secret): string
    {
        $header = self::base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $body   = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $header . '.' . $body . '.' . self::base64UrlEncode(hash_hmac('sha256', $header . '.' . $body, $secret, true));
    }

    /**
     * @return array<string, mixed> the verified payload
     * @throws \UnexpectedValueException when the token is malformed, uses another algorithm or has a bad signature
     */
    public static function decode(string $token, string $secret): array
    {
        if ($secret === '') {
            throw new \UnexpectedValueException('no secret');
        }

        $parts = explode('.', trim($token));

        if (\count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new \UnexpectedValueException('malformed token');
        }

        $header = json_decode(self::base64UrlDecode($parts[0]), true);

        if (!\is_array($header) || ($header['alg'] ?? null) !== 'HS256') {
            throw new \UnexpectedValueException('unsupported algorithm');
        }

        $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);

        if (!hash_equals($expected, self::base64UrlDecode($parts[2]))) {
            throw new \UnexpectedValueException('invalid signature');
        }

        $payload = json_decode(self::base64UrlDecode($parts[1]), true);

        if (!\is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            throw new \UnexpectedValueException('malformed payload');
        }

        return $payload;
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** @throws \UnexpectedValueException */
    public static function base64UrlDecode(string $data): string
    {
        if (!preg_match('/^[A-Za-z0-9_\-]*={0,2}$/', $data)) {
            throw new \UnexpectedValueException('invalid base64url');
        }

        $decoded = base64_decode(strtr(rtrim($data, '='), '-_', '+/'), true);

        if ($decoded === false) {
            throw new \UnexpectedValueException('invalid base64url');
        }

        return $decoded;
    }
}
