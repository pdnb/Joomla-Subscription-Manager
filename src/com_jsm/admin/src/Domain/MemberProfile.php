<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Whitelist + validation for member profile (billing) fields.
 * Only these keys can ever be written from a profile form; status, user_id and
 * suspension columns are not reachable through this path.
 */
final class MemberProfile
{
    public const FIELDS = ['phone', 'company', 'tax_id', 'address', 'city', 'postcode', 'country'];

    /** Admin-only additional field. */
    public const ADMIN_FIELDS = ['notes'];

    /**
     * @param array<string, mixed> $input
     * @return array<string, ?string>
     * @throws ValidationException
     */
    public static function normalise(array $input, bool $includeAdminFields = false): array
    {
        $allowed = $includeAdminFields ? [...self::FIELDS, ...self::ADMIN_FIELDS] : self::FIELDS;
        $out     = [];
        $errors  = [];

        foreach ($allowed as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            $out[$field] = $value === '' ? null : $value;
        }

        $rules = [
            'phone'    => ['/^\+?[0-9 ()\-]{6,30}$/', 'COM_JSM_ERROR_PHONE_INVALID'],
            'tax_id'   => ['/^[A-Za-z0-9\-]{5,50}$/', 'COM_JSM_ERROR_TAX_ID_INVALID'],
            'postcode' => ['/^[A-Za-z0-9 \-]{3,20}$/', 'COM_JSM_ERROR_POSTCODE_INVALID'],
            'country'  => ['/^[A-Z]{2}$/', 'COM_JSM_ERROR_COUNTRY_INVALID'],
        ];

        if ($out['country'] !== null) {
            $out['country'] = strtoupper($out['country']);
        }

        foreach ($rules as $field => [$pattern, $key]) {
            if ($out[$field] !== null && !preg_match($pattern, $out[$field])) {
                $errors[$field] = $key;
            }
        }

        $limits = ['company' => 255, 'address' => 1000, 'city' => 100, 'notes' => 5000];

        foreach ($limits as $field => $max) {
            if (\array_key_exists($field, $out) && $out[$field] !== null && mb_strlen($out[$field]) > $max) {
                $errors[$field] = 'COM_JSM_ERROR_FIELD_TOO_LONG';
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $out;
    }
}
