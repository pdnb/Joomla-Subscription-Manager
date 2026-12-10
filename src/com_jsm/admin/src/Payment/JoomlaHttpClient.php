<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

use Joomla\Http\HttpFactory;

/** HttpClient on top of Joomla's joomla/http package (curl or stream transport). */
final class JoomlaHttpClient implements HttpClient
{
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
    {
        if (!str_starts_with($url, 'https://')) {
            throw new GatewayException('Provider calls must use HTTPS');
        }

        try {
            $http     = (new HttpFactory())->getHttp([]);
            $response = match (strtoupper($method)) {
                'GET'   => $http->get($url, $headers, $timeout),
                'POST'  => $http->post($url, $body ?? '', $headers, $timeout),
                default => throw new GatewayException('Unsupported HTTP method ' . $method),
            };
        } catch (GatewayException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Transport messages can echo the URL but never the Authorization header.
            throw new GatewayException('Provider unreachable: ' . $e->getMessage(), 0, $e);
        }

        return ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
    }
}
