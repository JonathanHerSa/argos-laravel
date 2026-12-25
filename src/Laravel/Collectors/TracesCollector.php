<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Sanitizer;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\ObservesRequests;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;

/**
 * The steps of one request (its queries and outgoing calls), as an OpenTelemetry trace. Sent only when the request
 * failed, was slow, or fell in the sample. No bindings, bodies, headers or outgoing paths.
 */
final class TracesCollector implements Collector, ObservesRequests
{
    /** Keeps the payload under the size the receiver accepts. */
    private const MAX_STEPS = 100;

    private const SQL_MAX = 600;

    private Argos $argos;

    /** @var list<array<string, mixed>> */
    private array $steps = [];

    /** Microseconds since the epoch; null outside a request, so long consoles do not pile up steps. */
    private ?int $start = null;

    public function register(Argos $argos, array $options): void
    {
        $this->argos = $argos;
        $events = $argos->app()['events'];
        $events->listen(QueryExecuted::class, function (QueryExecuted $query): void {
            $this->argos->safely(function () use ($query): void {
                // Cleaned only if the trace is sent: most requests are thrown away.
                $this->step(strtok(ltrim($query->sql), ' ').' '.$query->connectionName, (float) $query->time, false, [
                    'db.system' => (string) $query->connection->getDriverName(),
                    'db.statement' => $query->sql,
                ]);
            });
        });
        $events->listen(ResponseReceived::class, function (ResponseReceived $event): void {
            $this->argos->safely(function () use ($event): void {
                $host = (string) parse_url($event->request->url(), PHP_URL_HOST);
                $status = $event->response->status();
                $seconds = (float) ($event->response->handlerStats()['total_time'] ?? 0);
                $this->step($event->request->method().' '.$host, $seconds * 1000, $status >= 500, [
                    'http.request.method' => $event->request->method(),
                    'server.address' => $host,
                    'http.response.status_code' => (string) $status,
                ]);
            });
        });
    }

    public function requestStarted(Request $request): void
    {
        $this->steps = [];
        $this->start = self::now();
    }

    public function requestFinished(Request $request, $response): void
    {
        $start = $this->start;
        $steps = $this->steps;
        $this->start = null;
        $this->steps = [];
        $route = $this->argos->route($request);
        if ($start === null || $route === null) {
            return;
        }

        $end = self::now();
        $status = $response->getStatusCode();
        if ($status < 500
            && ($end - $start) / 1000 < (float) ($this->argos->config('collectors.traces.slow_ms'))
            && mt_rand() / mt_getrandmax() >= (float) ($this->argos->config('collectors.traces.sample_rate'))
        ) {
            return;
        }

        $traceId = bin2hex(random_bytes(16));
        $rootId = bin2hex(random_bytes(8));
        $spans = [$this->span($traceId, $rootId, null, $request->method().' '.$route, 2, $start, $end, $status >= 500, [
            'http.request.method' => $request->method(),
            'http.route' => $route,
            'http.response.status_code' => (string) $status,
        ])];
        foreach ($steps as $step) {
            if (isset($step['attributes']['db.statement'])) {
                $step['attributes']['db.statement'] = Sanitizer::sql($step['attributes']['db.statement'], $step['attributes']['db.system'], self::SQL_MAX);
            }
            $spans[] = $this->span($traceId, bin2hex(random_bytes(8)), $rootId, $step['name'], 3, $step['start'], $step['end'], $step['failed'], $step['attributes']);
        }

        $this->argos->send('otlp/v1/traces', ['resourceSpans' => [['scopeSpans' => [['spans' => $spans]]]]]);
    }

    /** @param  array<string, string>  $attributes  A step is reported when it ends, so it started that long ago. */
    private function step(string $name, float $milliseconds, bool $failed, array $attributes): void
    {
        if ($this->start === null || count($this->steps) >= self::MAX_STEPS) {
            return;
        }
        $end = self::now();
        $this->steps[] = [
            'name' => $name,
            'start' => max($this->start, $end - (int) ($milliseconds * 1000)),
            'end' => $end,
            'failed' => $failed,
            'attributes' => $attributes,
        ];
    }

    /**
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>
     */
    private function span(string $traceId, string $id, ?string $parent, string $name, int $kind, int $start, int $end, bool $failed, array $attributes): array
    {
        $list = [];
        foreach ($attributes as $key => $value) {
            $list[] = ['key' => $key, 'value' => ['stringValue' => $value]];
        }

        return array_filter([
            'traceId' => $traceId,
            'spanId' => $id,
            'parentSpanId' => $parent,
            'name' => $name,
            'kind' => $kind,
            'startTimeUnixNano' => $start.'000',
            'endTimeUnixNano' => $end.'000',
            'status' => ['code' => $failed ? 2 : 1],
            'attributes' => $list,
        ], fn ($value) => $value !== null);
    }

    private static function now(): int
    {
        return (int) (microtime(true) * 1000000);
    }
}
