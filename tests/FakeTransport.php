<?php

namespace Argos\Tests;

use Argos\Core\Transport;
use Argos\Core\TransportException;

final class FakeTransport implements Transport
{
    /** @var list<array{url: string, headers: array<string, string>, body: array<string, mixed>, connect: float, timeout: float}> */
    public array $sent = [];

    public int $status = 202;

    public bool $down = false;

    public function post(string $url, array $headers, string $body, float $connectTimeout, float $timeout): int
    {
        if ($this->down) {
            throw new TransportException('down');
        }
        $this->sent[] = ['url' => $url, 'headers' => $headers, 'body' => json_decode($body, true), 'connect' => $connectTimeout, 'timeout' => $timeout];

        return $this->status;
    }

    /** @return list<array<string, mixed>> */
    public function bodies(string $endpoint): array
    {
        $matches = array_filter($this->sent, fn (array $r) => substr($r['url'], -strlen('/ingest/'.$endpoint)) === '/ingest/'.$endpoint);

        return array_values(array_map(fn (array $r) => $r['body'], $matches));
    }

    /** @return list<array<string, mixed>> */
    public function events(): array
    {
        return array_merge([], ...array_map(fn (array $b) => $b['events'], $this->bodies('security')));
    }
}
