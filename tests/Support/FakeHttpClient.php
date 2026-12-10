<?php

declare(strict_types=1);

namespace Jsm\Tests\Support;

use Jsm\Component\Jsm\Administrator\Payment\HttpClient;

/** Records requests and answers from a queue (or a callback), so gateway tests never reach the network. */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    /** @var list<array{status: int, body: string}> */
    private array $queue = [];

    /** @param array<string, mixed>|string $body */
    public function respond(int $status, array|string $body): self
    {
        $this->queue[] = ['status' => $status, 'body' => \is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body];

        return $this;
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        return array_shift($this->queue) ?? throw new \LogicException('No fake response queued for ' . $method . ' ' . $url);
    }

    /** @return array<string, mixed> the decoded form body of request $i */
    public function form(int $i): array
    {
        parse_str((string) $this->requests[$i]['body'], $fields);

        return $fields;
    }
}
