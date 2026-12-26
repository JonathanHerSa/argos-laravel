<?php

namespace Argos\Core\Buffer;

use Argos\Core\Client;
use Argos\Core\Store;

/**
 * One latency histogram per route and hour. Percentiles are the upper bound of the bucket they fall in.
 * The receiver replaces (route, hour), so re-sending the current hour is safe.
 */
final class PerformanceAggregator
{
    private const BUCKETS = [5, 10, 25, 50, 75, 100, 150, 200, 300, 400, 500, 750, 1000, 1500, 2000, 3000, 5000, 10000, 30000, 60000, 120000, 300000, 600000];

    private const TTL = 7200;

    private const BATCH = 300;

    private Store $store;

    private int $maxRoutes;

    /** @var callable(): int */
    private $clock;

    public function __construct(Store $store, int $maxRoutes = 300, ?callable $clock = null)
    {
        $this->store = $store;
        $this->maxRoutes = max(1, $maxRoutes);
        $this->clock = $clock ?? 'time';
    }

    /** @param  float  $weight  1 / sample rate, to scale counts back up */
    public function record(string $method, string $route, float $ms, bool $error, float $dbMs, float $weight = 1.0): void
    {
        $hour = gmdate('YmdH', ($this->clock)());
        $entry = $method.' '.$route;

        $this->store->locked('argos:perf', function () use ($hour, $entry, $ms, $error, $dbMs, $weight): void {
            $data = $this->store->get($this->key($hour, $entry));
            if (! is_array($data)) {
                if (! $this->index($hour, $entry)) {
                    return;
                }
                $data = ['n' => 0.0, 's' => 0, 'e' => 0.0, 'd' => 0.0, 'b' => array_fill(0, count(self::BUCKETS), 0)];
            }
            // An hour stored by an older version has fewer buckets and no maximum.
            $data['b'] = array_replace(array_fill(0, count(self::BUCKETS), 0), $data['b']);
            $data['m'] = max($data['m'] ?? 0.0, $ms);
            $data['n'] += $weight;
            $data['s']++;
            $data['e'] += $error ? $weight : 0.0;
            $data['d'] += $dbMs;
            $data['b'][$this->bucket($ms)]++;
            $this->store->put($this->key($hour, $entry), $data, self::TTL);
        });
    }

    /** True once per hour across instances sharing the store: lets apps without a scheduler flush on traffic. */
    public function due(): bool
    {
        return $this->store->add('argos:perf:flushed:'.gmdate('YmdH', ($this->clock)()), 3600);
    }

    /** @return int routes delivered */
    public function flush(Client $client, bool $includeCurrent): int
    {
        if ($client->circuitOpen()) {
            return 0;
        }
        $current = gmdate('YmdH', ($this->clock)());
        $sent = 0;

        foreach ((array) $this->store->get('argos:perf:hours') as $hour) {
            $hour = (string) $hour;
            if ($hour === $current && ! $includeCurrent) {
                continue;
            }
            $delivered = true;
            foreach (array_chunk($this->summary($hour), self::BATCH) as $batch) {
                $result = $client->post('performance', ['items' => $batch]);
                $delivered = $delivered && $result !== Client::UNAVAILABLE;
                $sent += $result === Client::OK ? count($batch) : 0;
            }
            if ($delivered && $hour !== $current) {
                $this->discard($hour);
            }
        }

        return $sent;
    }

    /** @return list<array<string, mixed>> */
    private function summary(string $hour): array
    {
        $date = \DateTimeImmutable::createFromFormat('YmdH', $hour, new \DateTimeZone('UTC'));
        $items = [];
        foreach ((array) $this->store->get('argos:perf:index:'.$hour) as $entry) {
            $data = $this->store->get($this->key($hour, (string) $entry));
            if ($date === false || ! is_array($data)) {
                continue;
            }
            [$method, $route] = explode(' ', (string) $entry, 2);
            $max = (int) min(3600000, ceil($data['m'] ?? 0));
            $items[] = [
                'route' => $route,
                'method' => $method,
                'hourBucket' => $date->format('Y-m-d\TH:00:00\Z'),
                'count' => max(1, (int) round($data['n'])),
                'p50Ms' => $this->percentile($data['b'], 0.50, $max),
                'p95Ms' => $this->percentile($data['b'], 0.95, $max),
                'p99Ms' => $this->percentile($data['b'], 0.99, $max),
                'dbTimeMs' => (int) min(3600000, round($data['d'] / max(1, $data['s']))),
                'errorCount' => (int) round($data['e']),
                'sampleCount' => (int) $data['s'],
            ] + ($max > 0 ? ['maxMs' => $max] : []);
        }

        return $items;
    }

    private function index(string $hour, string $entry): bool
    {
        $routes = (array) $this->store->get('argos:perf:index:'.$hour);
        if (! in_array($entry, $routes, true)) {
            if (count($routes) >= $this->maxRoutes) {
                return false;
            }
            $routes[] = $entry;
            $this->store->put('argos:perf:index:'.$hour, $routes, self::TTL);
        }
        $hours = (array) $this->store->get('argos:perf:hours');
        if (! in_array($hour, $hours, true)) {
            $hours[] = $hour;
            // Only the last few hours can still hold data.
            $this->store->put('argos:perf:hours', array_slice($hours, -4), self::TTL);
        }

        return true;
    }

    private function discard(string $hour): void
    {
        $this->store->locked('argos:perf', function () use ($hour): void {
            foreach ((array) $this->store->get('argos:perf:index:'.$hour) as $entry) {
                $this->store->forget($this->key($hour, (string) $entry));
            }
            $this->store->forget('argos:perf:index:'.$hour);
            $hours = array_values(array_filter(
                (array) $this->store->get('argos:perf:hours'),
                fn ($h) => (string) $h !== $hour
            ));
            $this->store->put('argos:perf:hours', $hours, self::TTL);
        });
    }

    private function key(string $hour, string $entry): string
    {
        return 'argos:perf:'.$hour.':'.md5($entry);
    }

    private function bucket(float $ms): int
    {
        foreach (self::BUCKETS as $i => $limit) {
            if ($ms <= $limit) {
                return $i;
            }
        }

        return count(self::BUCKETS) - 1;
    }

    /**
     * The upper bound of the bucket, never above the slowest request seen.
     *
     * @param  array<int, int>  $buckets
     */
    private function percentile(array $buckets, float $quantile, int $max): int
    {
        $target = (int) ceil(array_sum($buckets) * $quantile);
        $seen = 0;
        $last = count(self::BUCKETS) - 1;
        foreach ($buckets as $i => $count) {
            $seen += $count;
            if ($seen >= $target) {
                break;
            }
        }
        $i = min($i ?? $last, $last);
        if ($max <= 0) {
            return self::BUCKETS[$i];
        }

        return $i === $last ? $max : min(self::BUCKETS[$i], $max);
    }
}
