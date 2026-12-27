<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Outbox;
use Argos\Core\Sanitizer;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\Dispatches;
use Illuminate\Log\Events\MessageLogged;

/** The application's own log lines, from a minimum level up. */
final class LogsCollector implements Collector, Dispatches
{
    private const BATCH = 40;

    private const BATCH_BYTES = 80000;

    private const LEVELS = [
        'debug' => [0, 'debug'], 'info' => [1, 'info'], 'notice' => [1, 'info'], 'warning' => [2, 'warn'],
        'error' => [3, 'error'], 'critical' => [4, 'fatal'], 'alert' => [4, 'fatal'], 'emergency' => [4, 'fatal'],
    ];

    private Argos $argos;

    /** @var array<string, mixed> */
    private array $options = [];

    /** @var list<array<string, mixed>> */
    private array $records = [];

    private int $bytes = 0;

    private bool $busy = false;

    public function register(Argos $argos, array $options): void
    {
        $this->argos = $argos;
        $this->options = $options;
        $argos->app()['events']->listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->capture($event);
        });
    }

    private function capture(MessageLogged $event): void
    {
        // Sending can log by itself, and so can Argos: neither may feed back into the buffer.
        if ($this->busy || preg_match('/^\W*argos/i', (string) $event->message)) {
            return;
        }
        $this->argos->safely(function () use ($event): void {
            [$weight, $level] = self::LEVELS[$event->level] ?? [3, 'error'];
            if ($weight < (self::LEVELS[(string) ($this->options['level'] ?? 'warning')][0] ?? 2)) {
                return;
            }
            $record = [
                'level' => $level,
                'message' => Sanitizer::message((string) $event->message),
                'at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            $traceId = $this->argos->trace()->traceId();
            if ($traceId !== null) {
                $record['traceId'] = $traceId;
                $record['spanId'] = $this->argos->trace()->spanId();
            }
            $attributes = $this->attributes((array) $event->context);
            if ($attributes !== []) {
                $record['attributes'] = $attributes;
            }
            $auth = $this->argos->app()['auth'];
            $userId = method_exists($auth->guard(), 'hasUser') && $auth->guard()->hasUser()
                ? $this->argos->userIdOf($auth->guard()->user())
                : null;
            if ($userId !== null) {
                $record['userId'] = $userId;
            }
            $bytes = strlen((string) json_encode($record, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            if ($this->records !== [] && $this->bytes + $bytes > self::BATCH_BYTES) {
                $this->dispatch();
            }
            $this->records[] = $record;
            $this->bytes += $bytes;
            if (count($this->records) >= self::BATCH) {
                $this->dispatch();
            }
        });
    }

    public function dispatch(): void
    {
        if ($this->records === [] || $this->busy) {
            return;
        }
        $this->busy = true;
        $records = $this->records;
        $this->records = [];
        $this->bytes = 0;
        $this->argos->safely(function () use ($records): void {
            $this->argos->app()->make(Outbox::class)->deliver('logs', array_filter([
                'records' => $records,
                'environment' => mb_substr((string) $this->argos->config('environment'), 0, 40),
                'release' => mb_substr((string) $this->argos->config('release'), 0, 80),
            ]));
        });
        $this->busy = false;
    }

    /**
     * @param  array<mixed>  $context
     * @return array<string, mixed>
     */
    private function attributes(array $context): array
    {
        $attributes = [];
        foreach ($context as $key => $value) {
            if (count($attributes) >= 15) {
                break;
            }
            $key = mb_substr((string) $key, 0, 60);
            if (preg_match('/passw|contrase|token|secret|authorization|cookie|api[_-]?key|signature|firma|llave/i', $key)) {
                $attributes[$key] = '[hidden]';
            } elseif ($value instanceof \Throwable) {
                $attributes[$key] = mb_substr(get_class($value).' at '.basename($value->getFile()).':'.$value->getLine(), 0, 300);
            } elseif (is_string($value)) {
                $attributes[$key] = Sanitizer::message($value, 300);
            } elseif (is_int($value) || is_float($value) || is_bool($value)) {
                $attributes[$key] = $value;
            }
        }

        return $attributes;
    }
}
