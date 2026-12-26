<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Buffer\MessageBuffer;
use Argos\Core\Client;
use Argos\Core\Outbox;
use Argos\Core\Sanitizer;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\ObservesRequests;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;

/**
 * Tells Argos that scheduled jobs ran, so it can notice when they fail or stop running. Covers Laravel's scheduler
 * (with its cron expression) and requests made by Google Cloud Scheduler (their schedule is set in Argos).
 *
 * Unlike the rest of the telemetry these are sent right away: after the response Cloud Run takes the CPU away, and a
 * late signal reads as a job that did not run.
 */
final class JobsCollector implements Collector, ObservesRequests
{
    private Argos $argos;

    /** @var list<string> */
    private array $ignore = [];

    public function register(Argos $argos, array $options): void
    {
        $this->argos = $argos;
        $this->ignore = (array) ($options['ignore'] ?? []);
        $events = $argos->app()['events'];
        // Fires before the response leaves, unlike the terminable middleware.
        $events->listen(RequestHandled::class, function (RequestHandled $event): void {
            $this->argos->safely(fn () => $this->request($event->request, $event->response));
        });
        $events->listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $event): void {
            $this->argos->safely(fn () => $this->task($event->task, 'start'));
        });
        $events->listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
            $this->argos->safely(function () use ($event): void {
                // A background task has only been launched: its outcome arrives in the next event.
                if (! $event->task->runInBackground) {
                    $this->finished($event->task, (float) $event->runtime);
                }
            });
        });
        $events->listen(ScheduledBackgroundTaskFinished::class, function (ScheduledBackgroundTaskFinished $event): void {
            $this->argos->safely(fn () => $this->finished($event->task));
        });
        $events->listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            $this->argos->safely(fn () => $this->task($event->task, 'failed', null, get_class($event->exception)));
        });
    }

    public function requestStarted(Request $request): void
    {
        $request->attributes->set('argos.job.start', hrtime(true));
    }

    public function requestFinished(Request $request, $response): void {}

    /** @param  mixed  $response */
    private function request(Request $request, $response): void
    {
        $route = $this->argos->route($request);
        if ($route === null || stripos((string) $request->userAgent(), 'Google-Cloud-Scheduler') === false) {
            return;
        }
        $status = $response->getStatusCode();
        $start = $request->attributes->get('argos.job.start');
        $this->report(
            $request->method().' '.$route,
            $status >= 400 ? 'failed' : 'success',
            $start === null ? null : (hrtime(true) - $start) / 1e6,
            $status >= 400 ? 'HTTP '.$status : null
        );
    }

    /** @param  \Illuminate\Console\Scheduling\Event  $task */
    private function finished($task, ?float $seconds = null): void
    {
        $failed = (int) ($task->exitCode ?? 0) !== 0;
        $this->task($task, $failed ? 'failed' : 'success', $seconds, $failed ? 'Código de salida '.$task->exitCode : null);
    }

    /** @param  \Illuminate\Console\Scheduling\Event  $task */
    private function task($task, string $state, ?float $seconds = null, ?string $message = null): void
    {
        $name = (string) ($task->description ?: $this->commandName((string) $task->command));
        if ($name === '') {
            return;
        }
        foreach ($this->ignore as $pattern) {
            if (strpos($name, (string) $pattern) !== false) {
                return;
            }
        }
        $timezone = $task->timezone instanceof \DateTimeZone ? $task->timezone->getName() : $task->timezone;
        $this->report($name, $state, $seconds === null ? null : $seconds * 1000, $message, [
            'schedule' => (string) $task->expression,
            'timezone' => (string) ($timezone ?: $this->argos->app()['config']->get('app.timezone')),
        ]);
    }

    /** `'/usr/bin/php' 'artisan' inspire --force` becomes `inspire --force`. */
    private function commandName(string $command): string
    {
        $parts = preg_split('/artisan\S*\s+/', $command, 2);

        return Sanitizer::text(trim((string) end($parts)), 200);
    }

    /** @param  array<string, string>  $extra */
    private function report(string $name, string $state, ?float $ms, ?string $message, array $extra = []): void
    {
        $payload = array_filter([
            'name' => mb_substr($name, 0, 200),
            'state' => $state,
            // When it happened: a retry arrives later and must not count as now.
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
            'durationMs' => $ms === null ? null : (int) min(86400000, round($ms)),
            'message' => $message,
        ] + $extra, fn ($value) => $value !== null && $value !== '');

        // A start retried later would look like a run that never ended, so it is sent once.
        if ($state === 'start') {
            $this->argos->app()->make(Client::class)->post('jobs', $payload);

            return;
        }
        // Argos answered, so this is the moment to send what an earlier run could not.
        if ($this->argos->app()->make(Outbox::class)->deliver('jobs', $payload)) {
            $this->argos->app()->make(MessageBuffer::class)->drain($this->argos->app()->make(Client::class), 10);
        }
    }
}
