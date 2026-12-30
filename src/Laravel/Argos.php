<?php

namespace Argos\Laravel;

use Argos\Core\Buffer\MessageBuffer;
use Argos\Core\Buffer\SecurityBuffer;
use Argos\Core\Client;
use Argos\Core\Outbox;
use Argos\Core\Payload\SecurityEvent;
use Argos\Core\Sanitizer;
use Argos\Core\TraceContext;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\Dispatches;
use Argos\Laravel\Contracts\Flushes;
use Argos\Laravel\Contracts\MeasuresSteps;
use Argos\Laravel\Contracts\ObservesRequests;
use Argos\Laravel\Contracts\RecordsMetrics;
use Argos\Laravel\Http\TracePropagation;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Route;

/** What collectors and the app talk to. Every public method is safe to call: it never throws. */
final class Argos
{
    private Application $app;

    /** @var list<Collector> */
    private array $collectors = [];

    private bool $active = false;

    private TraceContext $trace;

    public function __construct(Application $app)
    {
        $this->app = $app;
        $this->trace = new TraceContext();
    }

    public function trace(): TraceContext
    {
        return $this->trace;
    }

    public function enabled(): bool
    {
        return $this->active;
    }

    /** Called by the service provider when the SDK is on. */
    public function boot(bool $alongside = false): void
    {
        $this->active = true;
        // Before the collectors, so their listeners already find the ids.
        $this->safely(fn () => $this->traceWork());
        foreach ((array) $this->config('collectors') as $options) {
            $this->safely(function () use ($options, $alongside): void {
                if (! is_array($options) || empty($options['enabled']) || empty($options['class'])) {
                    return;
                }
                if ($alongside && empty($options['alongside'])) {
                    return;
                }
                $collector = $this->app->make($options['class']);
                $collector->register($this, $options);
                $this->collectors[] = $collector;
            });
        }
    }

    /** Gives each request and job its ids, whether or not traces are sent, and passes them on. */
    private function traceWork(): void
    {
        $events = $this->app['events'];
        $events->listen(JobProcessing::class, function (): void {
            $this->safely(fn () => $this->trace->startJob());
        });
        $events->listen([JobProcessed::class, JobExceptionOccurred::class], function ($event): void {
            $this->safely(fn () => $this->trace->endJob($event instanceof JobExceptionOccurred));
        });
        // A worker is about to take the next job.
        $events->listen(Looping::class, function (): void {
            $this->safely(fn () => $this->trace->reset());
        });
        TracePropagation::register($this);
    }

    public function app(): Application
    {
        return $this->app;
    }

    /** @return mixed */
    public function config(string $key)
    {
        return $this->app['config']->get('argos.'.$key);
    }

    /** Queues a payload; it is sent once the response, job or command is done. */
    public function send(string $endpoint, array $payload): void
    {
        $this->safely(function () use ($endpoint, $payload): void {
            if (! $this->active) {
                return;
            }
            $outbox = $this->app->make(Outbox::class);
            // Long-running commands never "finish": drain instead of dropping. Never inside a request.
            if ($outbox->full() && $this->app->runningInConsole() && ! $this->app->runningUnitTests()) {
                $outbox->flush();
            }
            $outbox->add($endpoint, $payload);
        });
    }

    /**
     * Security event of the current request. Dropped outside HTTP (the receiver requires an IP).
     *
     * @param  mixed  $userId
     */
    public function securityEvent(string $type, $userId = null, ?int $statusCode = null, ?string $detail = null, ?Request $request = null): void
    {
        $this->safely(function () use ($type, $userId, $statusCode, $detail, $request): void {
            if (! $this->active) {
                $this->debugLog("argos-laravel dropped a '{$type}' event: the SDK is not active.");

                return;
            }
            $request = $request ?? $this->request();
            if ($request === null) {
                $this->debugLog("argos-laravel dropped a '{$type}' event: no current request to read.");

                return;
            }
            $ip = $this->clientIp($request);
            $event = SecurityEvent::make($type, $ip, $userId, $request->userAgent(), $this->route($request), $statusCode, $detail);
            if ($event !== null) {
                $this->app->make(Outbox::class)->event($event);
            } elseif ($ip === null) {
                $this->debugLog("argos-laravel dropped a '{$type}' event: no public ip at hop {$this->config('client_ip_hops')} of X-Forwarded-For.");
            }
        });
    }

    /** For the app to report role or permission changes. */
    public function permissionChanged($userId, ?string $detail = null): void
    {
        $this->securityEvent('permission_changed', $userId, null, $detail);
    }

    public function request(): ?Request
    {
        return $this->app->bound('request') ? $this->app->make('request') : null;
    }

    /**
     * The visitor's address. On Cloud Run `$request->ip()` is Google's front end unless the app trusts it, so it is read
     * from the end of X-Forwarded-For, where Google appends it; whatever comes before is written by the caller and never
     * used. `client_ip_hops` counts from that end (0 = use `$request->ip()`). Null when that entry is not a public
     * address: Argos suspends networks, so no event is better than one that points at the platform.
     */
    public function clientIp(Request $request): ?string
    {
        $hops = (int) ($this->config('client_ip_hops') ?? 1);
        if ($hops < 1 || (string) getenv('K_SERVICE') === '') {
            return $request->ip();
        }
        $chain = array_map('trim', explode(',', implode(',', $request->headers->all('x-forwarded-for'))));
        $ip = filter_var(
            $chain[count($chain) - $hops] ?? null,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );

        return $ip === false ? null : $ip;
    }

    /** Route template, never the real URL. */
    public function route(?Request $request = null): ?string
    {
        $request = $request ?? $this->request();
        $route = $request === null ? null : $request->route();

        return $route instanceof Route ? Sanitizer::route($route->uri()) : null;
    }

    /** @param  mixed  $user */
    public function userIdOf($user): ?string
    {
        try {
            if (! is_object($user)) {
                return null;
            }
            $attribute = (string) $this->config('user_id_attribute');
            $id = $attribute !== '' ? data_get($user, $attribute) : null;

            return Sanitizer::userId($id ?? $user->getAuthIdentifier());
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function userId(?Request $request = null): ?string
    {
        try {
            $request = $request ?? $this->request();

            return $request === null ? null : $this->userIdOf($request->user());
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function requestStarted(Request $request): void
    {
        $this->safely(fn () => $this->trace->startRequest($request->headers->get('traceparent')));
        foreach ($this->collectors as $collector) {
            if ($collector instanceof ObservesRequests) {
                $this->safely(fn () => $collector->requestStarted($request));
            }
        }
    }

    public function requestFinished(Request $request, $response): void
    {
        foreach ($this->collectors as $collector) {
            if ($collector instanceof ObservesRequests) {
                $this->safely(fn () => $collector->requestFinished($request, $response));
            }
        }
    }

    /**
     * Times a call that nothing else sees (an SDK with its own HTTP client) as a step of the current trace. Runs
     * the callback even when Argos is off; its result and its exceptions pass through untouched.
     *
     * @return mixed
     */
    public function measure(string $name, callable $callback)
    {
        $measurers = array_filter($this->collectors, fn ($collector) => $collector instanceof MeasuresSteps);
        foreach ($measurers as $collector) {
            $this->safely(fn () => $collector->begin($name));
        }
        $failed = true;
        try {
            $result = $callback();
            $failed = false;

            return $result;
        } finally {
            foreach ($measurers as $collector) {
                $this->safely(fn () => $collector->end($failed));
            }
        }
    }

    /**
     * Adds to a counter.
     *
     * @param  int|float  $value
     * @param  array<string, scalar>  $attributes  few possible values, never ids or e-mails
     */
    public function count(string $name, $value = 1, array $attributes = []): void
    {
        $this->metric('count', $name, $value, $attributes);
    }

    /**
     * A reading; the last one before sending wins.
     *
     * @param  int|float  $value
     * @param  array<string, scalar>  $attributes
     */
    public function gauge(string $name, $value, array $attributes = []): void
    {
        $this->metric('gauge', $name, $value, $attributes);
    }

    /**
     * A duration, summarised as `<name>.count`, `.p50` and `.p95`.
     *
     * @param  int|float  $milliseconds
     * @param  array<string, scalar>  $attributes
     */
    public function timing(string $name, $milliseconds, array $attributes = []): void
    {
        $this->metric('timing', $name, $milliseconds, $attributes);
    }

    /**
     * @param  mixed  $value
     * @param  array<mixed>  $attributes
     */
    private function metric(string $type, string $name, $value, array $attributes): void
    {
        foreach ($this->collectors as $collector) {
            if ($collector instanceof RecordsMetrics) {
                $this->safely(fn () => $collector->record($type, $name, $value, $attributes));
            }
        }
    }

    /** Sends what was captured during the current unit of work. */
    public function dispatchPending(): void
    {
        foreach ($this->collectors as $collector) {
            if ($collector instanceof Dispatches) {
                $this->safely(fn () => $collector->dispatch());
            }
        }
        $this->safely(fn () => $this->app->make(Outbox::class)->flush());
    }

    /** Sends everything accumulated in the store. Returns items delivered. */
    public function flush(bool $includeCurrent = false): int
    {
        $sent = 0;
        $this->dispatchPending();
        $this->safely(function () use (&$sent): void {
            $sent += $this->app->make(SecurityBuffer::class)->drain($this->app->make(Client::class));
            $sent += $this->app->make(MessageBuffer::class)->drain($this->app->make(Client::class));
        });
        foreach ($this->collectors as $collector) {
            if ($collector instanceof Flushes) {
                $this->safely(function () use ($collector, $includeCurrent, &$sent): void {
                    $sent += $collector->flush($includeCurrent);
                });
            }
        }

        return $sent;
    }

    public function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            // Telemetry must never break the host app: never rethrow, never bubble the error. A debug log
            // only, so a swallowed failure can still be found without guessing at it from the outside.
            $this->debugLog('argos-laravel swallowed an error: '.$e->getMessage());
        }
    }

    /** Never throws; `safely()` protects the caller even when logging itself is misconfigured. */
    public function debugLog(string $message): void
    {
        try {
            if ($this->app->bound('log')) {
                $this->app->make('log')->debug($message);
            }
        } catch (\Throwable $e) {
            // ignored on purpose
        }
    }
}
