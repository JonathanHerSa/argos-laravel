<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Buffer\MetricsBuffer;
use Argos\Core\Outbox;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\Dispatches;
use Argos\Laravel\Contracts\RecordsMetrics;

/** The app's own metrics, sent at the end of each request, job or command. */
final class MetricsCollector implements Collector, Dispatches, RecordsMetrics
{
    /** A command that does not finish sends what it has this often. */
    private const EVERY_SECONDS = 60;

    private Argos $argos;

    private MetricsBuffer $buffer;

    public function register(Argos $argos, array $options): void
    {
        $this->argos = $argos;
        $this->buffer = new MetricsBuffer((int) ($options['max_series'] ?? 100), fn (): int => now()->getTimestamp());
    }

    public function record(string $type, string $name, $value, array $attributes): void
    {
        $this->buffer->{$type}($name, $value, $attributes);
        // Never inside a request: sending would delay the response.
        if ($this->argos->app()->runningInConsole() && $this->buffer->age() >= self::EVERY_SECONDS) {
            $this->dispatch();
        }
    }

    public function dispatch(): void
    {
        foreach ($this->buffer->drain() as $points) {
            $this->argos->app()->make(Outbox::class)->deliver('metrics', ['points' => $points]);
        }
    }
}
