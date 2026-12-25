<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Payload\ErrorPayload;
use Argos\Core\Sanitizer;
use Argos\Core\Store;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Illuminate\Database\Events\QueryExecuted;

/** SQL with placeholders only; bindings are never read. */
final class SlowQueriesCollector implements Collector
{
    private bool $recording = false;

    public function register(Argos $argos, array $options): void
    {
        $argos->app()['events']->listen(QueryExecuted::class, function (QueryExecuted $query) use ($argos): void {
            // The cache itself may run queries (database store).
            if ($this->recording) {
                return;
            }
            $this->recording = true;
            $argos->safely(fn () => $this->record($argos, $query));
            $this->recording = false;
        });
    }

    private function record(Argos $argos, QueryExecuted $query): void
    {
        $threshold = (float) $argos->config('collectors.slow_queries.threshold_ms');
        if ($threshold <= 0 || $query->time < $threshold) {
            return;
        }

        $store = $argos->app()->make(Store::class);
        $key = 'argos:queries:'.gmdate('YmdHi');
        $count = (int) $store->get($key);
        if ($count >= (int) $argos->config('collectors.slow_queries.per_minute')) {
            return;
        }
        $store->put($key, $count + 1, 120);

        $argos->send('slow-queries', ErrorPayload::clean([
            'fingerprint' => Sanitizer::sql($query->sql, (string) $query->connection->getDriverName()),
            'durationMs' => (int) min(3600000, round($query->time)),
            'route' => $argos->route(),
            'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ]));
    }
}
