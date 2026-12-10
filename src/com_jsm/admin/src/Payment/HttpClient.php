<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

/** Minimal HTTPS client used by provider adapters, so tests can replace the network. */
interface HttpClient
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws GatewayException on transport failure
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array;
}
