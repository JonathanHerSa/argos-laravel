<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Sanitizer;
use Argos\Core\TraceContext;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\MeasuresSteps;
use Argos\Laravel\Contracts\ObservesRequests;
use Argos\Laravel\Http\TracePropagation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

/**
 * The steps of one request (queries, outgoing calls, sync jobs, mail and whatever the app measures), as an
 * OpenTelemetry trace. Sent only when the request failed, was slow, or fell in the sample. No bindings, bodies,
 * headers or outgoing paths. Every step counts in the summary; only the first ones travel in detail.
 */
final class TracesCollector implements Collector, ObservesRequests, MeasuresSteps
{
    /** Keeps the payload under the size the receiver accepts. */
    private const MAX_STEPS = 100;

    /** Steps that wrap others (jobs, mail, measured calls) end last: they keep some room. */
    private const MAX_WRAPPERS = 20;

    /** Distinct steps told apart; the rest add up as "other". */
    private const MAX_GROUPS = 500;

    private const SENT_GROUPS = 25;

    private const SQL_MAX = 600;

    private Argos $argos;

    /** @var list<array<string, mixed>> */
    private array $steps = [];

    /** Microseconds since the epoch; null outside a request, so long consoles do not pile up steps. */
    private ?int $start = null;

    /** @var array<string, array<string, mixed>> */
    private array $groups = [];

    /** @var list<array{name: string, start: int}> steps still open, outermost first */
    private array $open = [];

    /** Time inside some step, without counting nested ones twice. */
    private float $coveredMs = 0.0;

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
                ], null, $event->response->header(TracePropagation::SPAN_HEADER) ?: null);
            });
        });
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->argos->safely(fn () => $this->begin($event->job->resolveName()));
        });
        $events->listen([JobProcessed::class, JobExceptionOccurred::class], function ($event): void {
            $this->argos->safely(fn () => $this->end($event instanceof JobExceptionOccurred, 'job'));
        });
        $events->listen(MessageSending::class, function (): void {
            $this->argos->safely(fn () => $this->begin('mail.send'));
        });
        $events->listen(MessageSent::class, function (): void {
            $this->argos->safely(fn () => $this->end(false, 'mail'));
        });
    }

    public function begin(string $name): void
    {
        if ($this->start !== null) {
            $this->open[] = ['name' => mb_substr($name, 0, 200), 'start' => self::now()];
        }
    }

    public function end(bool $failed, string $kind = 'custom'): void
    {
        $step = array_pop($this->open);
        if ($this->start === null || $step === null) {
            return;
        }
        $this->step($step['name'], (self::now() - $step['start']) / 1000, $failed, [], $kind);
    }

    public function requestStarted(Request $request): void
    {
        $this->steps = [];
        $this->groups = [];
        $this->open = [];
        $this->coveredMs = 0.0;
        $this->start = self::now();
    }

    public function requestFinished(Request $request, $response): void
    {
        $start = $this->start;
        $steps = $this->steps;
        $groups = $this->groups;
        $coveredMs = $this->coveredMs;
        $this->start = null;
        $this->steps = [];
        $this->groups = [];
        $this->open = [];
        $route = $this->argos->route($request);
        if ($start === null || $route === null) {
            return;
        }

        $trace = $this->argos->trace();
        $traceId = $trace->traceId();
        $rootId = $trace->spanId();
        $end = self::now();
        $status = $response->getStatusCode();
        if ($traceId === null || $rootId === null) {
            return;
        }
        if ($status < 500
            && ($end - $start) / 1000 < (float) ($this->argos->config('collectors.traces.slow_ms'))
            && ! TraceContext::sampled($traceId, (float) $this->argos->config('collectors.traces.sample_rate'))
        ) {
            return;
        }

        $root = [
            'http.request.method' => $request->method(),
            'http.route' => $route,
            'http.response.status_code' => (string) $status,
            'argos.steps' => (string) json_encode(
                $this->summary($groups, min($coveredMs, ($end - $start) / 1000)),
                JSON_INVALID_UTF8_SUBSTITUTE
            ),
        ];
        if (stripos((string) $request->userAgent(), 'Google-Cloud-Scheduler') !== false) {
            $root['argos.trigger'] = 'scheduler';
        }
        $spans = [$this->span($traceId, $rootId, $trace->parentSpanId(), $request->method().' '.$route, 2, $start, $end, $status >= 500, $root)];
        foreach ($steps as $step) {
            if (isset($step['attributes']['db.statement'])) {
                $step['attributes']['db.statement'] = Sanitizer::sql($step['attributes']['db.statement'], $step['attributes']['db.system'], self::SQL_MAX);
            }
            $spans[] = $this->span($traceId, $step['id'] ?? TraceContext::newSpanId(), $rootId, $step['name'], 3, $step['start'], $step['end'], $step['failed'], $step['attributes']);
        }

        $this->argos->send('otlp/v1/traces', ['resourceSpans' => [['scopeSpans' => [['spans' => $spans]]]]]);
    }

    /** @param  array<string, string>  $attributes  A step is reported when it ends, so it started that long ago. */
    private function step(string $name, float $milliseconds, bool $failed, array $attributes, ?string $kind = null, ?string $id = null): void
    {
        if ($this->start === null) {
            return;
        }
        $wrapper = $kind !== null;
        $kind = $kind ?? (isset($attributes['db.statement']) ? 'db' : 'http');
        $this->count($kind, $kind === 'db' ? $attributes['db.statement'] : $name, $attributes['db.system'] ?? '', $milliseconds, $failed);
        if ($this->open === []) {
            $this->coveredMs += $milliseconds;
        }
        if (count($this->steps) >= self::MAX_STEPS + ($wrapper ? self::MAX_WRAPPERS : 0)) {
            return;
        }
        $end = self::now();
        $this->steps[] = [
            'id' => $id,
            'name' => $name,
            'start' => max($this->start, $end - (int) ($milliseconds * 1000)),
            'end' => $end,
            'failed' => $failed,
            'attributes' => $attributes,
        ];
    }

    private function count(string $kind, string $name, string $system, float $milliseconds, bool $failed): void
    {
        $key = $kind.' '.$name;
        if (! isset($this->groups[$key]) && count($this->groups) >= self::MAX_GROUPS) {
            $key = $kind = $name = 'other';
        }
        $group = $this->groups[$key] ?? ['kind' => $kind, 'name' => $name, 'system' => $system, 'count' => 0, 'totalMs' => 0.0, 'maxMs' => 0.0, 'errors' => 0];
        $group['count']++;
        $group['totalMs'] += $milliseconds;
        $group['maxMs'] = max($group['maxMs'], $milliseconds);
        $group['errors'] += $failed ? 1 : 0;
        $this->groups[$key] = $group;
    }

    /**
     * The costliest groups, with statements cleaned and merged; the rest add up.
     *
     * @param  array<string, array<string, mixed>>  $raw
     * @return array<string, mixed>
     */
    private function summary(array $raw, float $coveredMs): array
    {
        $groups = [];
        foreach ($raw as $group) {
            if ($group['kind'] === 'db') {
                $group['name'] = Sanitizer::sql($group['name'], $group['system'], self::SQL_MAX);
            }
            unset($group['system']);
            $key = $group['kind'].' '.$group['name'];
            if (isset($groups[$key])) {
                $group['count'] += $groups[$key]['count'];
                $group['totalMs'] += $groups[$key]['totalMs'];
                $group['maxMs'] = max($group['maxMs'], $groups[$key]['maxMs']);
                $group['errors'] += $groups[$key]['errors'];
            }
            $groups[$key] = $group;
        }
        usort($groups, fn (array $a, array $b) => $b['totalMs'] <=> $a['totalMs']);
        $rest = array_slice($groups, self::SENT_GROUPS);

        return [
            'groups' => array_map(function (array $group): array {
                $group['totalMs'] = round($group['totalMs'], 2);
                $group['maxMs'] = round($group['maxMs'], 2);

                return $group;
            }, array_slice($groups, 0, self::SENT_GROUPS)),
            'otherCount' => array_sum(array_column($rest, 'count')),
            'otherMs' => round(array_sum(array_column($rest, 'totalMs')), 2),
            'coveredMs' => round($coveredMs, 2),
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
