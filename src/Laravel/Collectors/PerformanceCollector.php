<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Buffer\PerformanceAggregator;
use Argos\Core\Client;
use Argos\Core\Store;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\Flushes;
use Argos\Laravel\Contracts\ObservesRequests;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;

/** Duration, database time and 5xx count per route template and hour. */
final class PerformanceCollector implements Collector, ObservesRequests, Flushes
{
    private Argos $argos;

    /** @var array<string, mixed> */
    private array $options = [];

    private float $dbMs = 0.0;

    public function register(Argos $argos, array $options): void
    {
        $this->argos = $argos;
        $this->options = $options;
        $argos->app()['events']->listen(QueryExecuted::class, function (QueryExecuted $query): void {
            $this->dbMs += (float) $query->time;
        });
    }

    public function requestStarted(Request $request): void
    {
        $this->dbMs = 0.0;
        $request->attributes->set('argos.start', hrtime(true));
    }

    public function requestFinished(Request $request, $response): void
    {
        $start = $request->attributes->get('argos.start');
        $route = $this->argos->route($request);
        $dbMs = $this->dbMs;
        $rate = min(1.0, max(0.0, (float) ($this->options['sample_rate'] ?? 1.0)));

        $ignore = (array) ($this->options['ignore'] ?? []);
        if ($start !== null && $route !== null && $rate > 0
            && ! ($ignore !== [] && $request->is(...$ignore))
            && mt_rand() / mt_getrandmax() <= $rate
        ) {
            $status = $response->getStatusCode();
            $this->aggregator()->record($request->method(), $route, (hrtime(true) - $start) / 1e6, $status >= 500, $dbMs, 1 / $rate);
        }

        // Works without a scheduler: the first request of each hour sends the closed ones.
        if ($this->aggregator()->due()) {
            $this->flush(false);
        }
    }

    public function flush(bool $includeCurrent): int
    {
        return $this->aggregator()->flush($this->argos->app()->make(Client::class), $includeCurrent);
    }

    private function aggregator(): PerformanceAggregator
    {
        return new PerformanceAggregator(
            $this->argos->app()->make(Store::class),
            (int) ($this->options['max_routes'] ?? 300),
            fn (): int => now()->getTimestamp()
        );
    }
}
