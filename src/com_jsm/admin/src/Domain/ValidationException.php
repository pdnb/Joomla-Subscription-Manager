<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Business validation failure. Errors are language keys (or key + sprintf args) per field,
 * so the presentation layer translates them; services never echo raw input back.
 */
final class ValidationException extends \DomainException
{
    /** @param array<string, string> $errors field => language key */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Validation failed: ' . implode(', ', array_keys($errors)));
    }
}
