<?php

namespace Argos\Tests\Core;

use Argos\Core\ArrayStore;
use Argos\Core\CircuitBreaker;
use Argos\Core\Client;
use Argos\Core\CurlTransport;
use Argos\Core\Outbox;
use Argos\Core\Buffer\PerformanceAggregator;
use Argos\Core\Buffer\SecurityBuffer;
use Argos\Core\TransportException;
use Argos\Tests\FakeTransport;
use PHPUnit\Framework\TestCase;

class ClientTest extends TestCase
{
    private function client(FakeTransport $transport, ?ArrayStore $store = null, string $token = 'argos_ing_t'): Client
    {
        $store = $store ?? new ArrayStore();

        return new Client($transport, new CircuitBreaker($store, 3, 60), 'https://argos.test/', $token);
    }

    public function test_sends_token_and_sdk_only_in_headers_with_short_timeouts(): void
    {
        $t = new FakeTransport();
        $this->assertSame(Client::OK, $this->client($t)->post('errors', ['level' => 'error']));

        $r = $t->sent[0];
        $this->assertSame('https://argos.test/api/v1/ingest/errors', $r['url']);
        $this->assertSame('argos_ing_t', $r['headers']['x-ingest-token']);
        $this->assertStringStartsWith('argos-laravel/', $r['headers']['User-Agent']);
        $this->assertStringStartsWith('t3zcadev/argos-laravel', $r['headers']['X-Argos-Sdk']);
        $this->assertSame(['level' => 'error'], $r['body']);
        $this->assertSame([1.0, 2.0], [$r['connect'], $r['timeout']]);
    }

    public function test_disabled_without_url_or_token(): void
    {
        $t = new FakeTransport();
        $this->client($t, null, '')->post('errors', ['a' => 1]);
        $this->assertSame([], $t->sent);
    }

    public function test_circuit_opens_after_failures_but_not_after_rejections(): void
    {
        $t = new FakeTransport();
        $c = $this->client($t);
        $t->status = 400;
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(Client::REJECTED, $c->post('errors', ['a' => 1]));
        }
        $this->assertCount(5, $t->sent);

        $t->status = 503;
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(Client::UNAVAILABLE, $c->post('errors', ['a' => 1]));
        }
        $this->assertCount(8, $t->sent);
    }

    public function test_never_throws_and_drops_oversized_bodies(): void
    {
        $t = new FakeTransport();
        $t->down = true;
        $this->assertSame(Client::UNAVAILABLE, $this->client($t)->post('errors', ['a' => 1]));

        $t->down = false;
        $this->assertSame(Client::REJECTED, $this->client($t)->post('errors', ['a' => str_repeat('x', 100000)]));
        $this->assertSame([], $t->sent);
    }

    public function test_outbox_batches_events_and_keeps_them_while_argos_is_down(): void
    {
        $t = new FakeTransport();
        $store = new ArrayStore();
        $buffer = new SecurityBuffer($store, 200);
        $outbox = new Outbox($this->client($t, $store), $buffer, new \Argos\Core\Buffer\MessageBuffer($store), 20);

        $t->down = true;
        $outbox->event(['type' => 'login_failed']);
        $outbox->event(['type' => 'forbidden']);
        $outbox->flush();

        $t->down = false;
        $this->assertSame(2, $buffer->drain($this->client($t, $store)));
        $this->assertCount(2, $t->bodies('security')[0]['events']);
        $this->assertSame(0, $buffer->drain($this->client($t, $store)));
    }

    public function test_performance_aggregates_per_route_and_hour(): void
    {
        $t = new FakeTransport();
        $now = strtotime('2026-12-19T14:10:00Z');
        $agg = new PerformanceAggregator(new ArrayStore(), 300, function () use (&$now) {
            return $now;
        });
        $agg->record('GET', '/a/:id', 40, false, 10, 4.0);
        $agg->record('GET', '/a/:id', 900, true, 30, 4.0);

        $this->assertSame(0, $agg->flush($this->client($t), false));
        $now += 3600;
        $this->assertSame(1, $agg->flush($this->client($t), false));

        $this->assertSame([
            'route' => '/a/:id', 'method' => 'GET', 'hourBucket' => '2026-12-19T14:00:00Z', 'count' => 8,
            'p50Ms' => 50, 'p95Ms' => 900, 'p99Ms' => 900, 'dbTimeMs' => 20, 'errorCount' => 4, 'sampleCount' => 2, 'maxMs' => 900,
        ], $t->bodies('performance')[0]['items'][0]);
        $this->assertSame(0, $agg->flush($this->client($t), true));
    }

    public function test_curl_transport_gives_up_quickly_on_a_dead_server(): void
    {
        $this->expectException(TransportException::class);
        (new CurlTransport())->post('http://127.0.0.1:1/x', [], '{}', 1.0, 2.0);
    }
}
