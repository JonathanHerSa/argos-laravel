<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Payload\ErrorPayload;
use Argos\Core\Sanitizer;
use Argos\Core\Store;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;

/** SQL with placeholders only; bindings are never read. */
final class SlowQueriesCollector implements Collector
{
    private bool $recording = false;

    private bool $worker = false;

    private int $jobs = 0;

    public function register(Argos $argos, array $options): void
    {
        $this->watchWorker($argos->app()['events']);
        $argos->app()['events']->listen(QueryExecuted::class, function (QueryExecuted $query) use ($argos): void {
            // The cache itself may run queries (database store).
            if ($this->recording || $this->idle()) {
                return;
            }
            $this->recording = true;
            $argos->safely(fn () => $this->record($argos, $query));
            $this->recording = false;
        });
    }

    /** A queue worker polls between jobs; on request-billed hosts those queries look slow only because the CPU stops. */
    private function idle(): bool
    {
        return $this->worker && $this->jobs === 0;
    }

    private function watchWorker(Dispatcher $events): void
    {
        $events->listen(Looping::class, function (): void {
            $this->worker = true;
            $this->jobs = 0;
        });
        $events->listen(JobProcessing::class, function (): void {
            $this->jobs++;
        });
        $events->listen([JobProcessed::class, JobExceptionOccurred::class], function (): void {
            $this->jobs = max(0, $this->jobs - 1);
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
