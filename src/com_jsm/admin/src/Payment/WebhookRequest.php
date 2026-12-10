<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

/** A raw provider notification. The body is kept byte-for-byte: signatures are computed over it. */
final class WebhookRequest
{
    /** @var array<string, string> lower-cased header names */
    public readonly array $headers;

    /** @param array<string, string> $headers */
    public function __construct(public readonly string $rawBody, array $headers, public readonly \DateTimeImmutable $receivedAt)
    {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
