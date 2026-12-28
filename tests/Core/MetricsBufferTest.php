<?php

namespace Argos\Tests\Core;

use Argos\Core\Buffer\MessageBuffer;
use Argos\Core\Buffer\MetricsBuffer;
use Argos\Core\ArrayStore;
use PHPUnit\Framework\TestCase;

class MetricsBufferTest extends TestCase
{
    public function test_adds_counts_keeps_the_last_gauge_and_summarises_timings(): void
    {
        $buffer = new MetricsBuffer();
        $buffer->count('orders');
        $buffer->count('orders', 4);
        $buffer->gauge('queue.size', 9, ['queue' => 'mail']);
        $buffer->gauge('queue.size', 3, ['queue' => 'mail']);
        for ($ms = 1; $ms <= 100; $ms++) {
            $buffer->timing('pdf', $ms);
        }

        $batches = $buffer->drain();
        $this->assertCount(1, $batches);
        $points = array_map(fn (array $p) => [$p['name'], $p['value'], $p['kind'], $p['unit'] ?? null], $batches[0]);
        $this->assertSame([
            ['orders', 5, 'sum', null],
            ['queue.size', 3, 'gauge', null],
            ['pdf.count', 100, 'sum', null],
            ['pdf.p50', 50, 'gauge', 'ms'],
            ['pdf.p95', 95, 'gauge', 'ms'],
        ], $points);
        $this->assertArrayNotHasKey('attributes', $batches[0][0]);
        $this->assertSame(['queue' => 'mail'], $batches[0][1]['attributes']);
        $this->assertSame([], $buffer->drain());
    }

    public function test_counts_every_timing_although_the_sample_is_bounded(): void
    {
        $buffer = new MetricsBuffer();
        for ($i = 0; $i < 3000; $i++) {
            $buffer->timing('pdf', 10);
        }

        $this->assertSame([3000, 10, 10], array_column($buffer->drain()[0], 'value'));
    }

    public function test_labels_name_the_series_and_only_what_argos_takes_travels(): void
    {
        $buffer = new MetricsBuffer();
        $buffer->count('a', 1, ['y' => true, 'x' => 'ana@example.com', 'token' => 'abc', 'z' => [1]]);
        $buffer->count('a', 1, ['token' => 'abc', 'x' => 'ana@example.com', 'y' => true]);
        $buffer->count('b', 1, ['sin-clave']);

        [$a, $b] = $buffer->drain()[0];
        $this->assertSame(2, $a['value']);
        $this->assertSame(['token' => '[hidden]', 'x' => '[email]', 'y' => true], $a['attributes']);
        $this->assertArrayNotHasKey('attributes', $b);
    }

    public function test_drops_bad_names_and_values_and_series_beyond_the_limit(): void
    {
        $buffer = new MetricsBuffer(3);
        foreach (['1bad', 'con espacio', "salto\n", str_repeat('n', 121)] as $name) {
            $buffer->count($name);
        }
        $buffer->timing(str_repeat('n', 115), 1);
        $buffer->gauge('g', NAN);
        $buffer->gauge('g', INF);
        $buffer->gauge('g', '3');
        $buffer->gauge('g', null);
        $buffer->timing('t', -1);
        foreach (['a', 'b', 'c', 'd', 'a'] as $name) {
            $buffer->count($name);
        }

        $points = $buffer->drain()[0];
        $this->assertSame(['a', 'b', 'c'], array_column($points, 'name'));
        $this->assertSame([2, 1, 1], array_column($points, 'value'));
    }

    public function test_splits_large_buffers_into_bodies_argos_accepts(): void
    {
        $buffer = new MetricsBuffer();
        $wide = [];
        for ($i = 0; $i < 8; $i++) {
            $wide[str_pad('k'.$i, 60, 'k')] = str_repeat('á', 120);
        }
        for ($i = 0; $i < 100; $i++) {
            $buffer->timing('t'.$i, 1, $wide);
        }

        $batches = $buffer->drain();
        $this->assertGreaterThan(1, count($batches));
        $this->assertSame(300, array_sum(array_map('count', $batches)));
        foreach ($batches as $batch) {
            $this->assertLessThan(90000, strlen(json_encode(['points' => $batch], JSON_UNESCAPED_UNICODE)));
        }
    }

    public function test_a_full_retry_queue_loses_metrics_before_anything_else(): void
    {
        $store = new ArrayStore();
        $queue = new MessageBuffer($store, 3);
        $queue->push([['errors', ['n' => 1]], ['metrics', ['n' => 2]], ['logs', ['n' => 3]]]);
        $queue->push([['metrics', ['n' => 4]]]);
        $queue->push([['errors', ['n' => 5]]]);

        $this->assertSame([1, 3, 5], array_map(fn (array $m) => $m[1]['n'], $store->get('argos:messages')));
    }
}
