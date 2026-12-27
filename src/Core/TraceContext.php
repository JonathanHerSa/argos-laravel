<?php

namespace Argos\Core;

/** W3C trace context (`traceparent`) of the current request or job. */
final class TraceContext
{
    private ?string $traceId = null;

    private ?string $spanId = null;

    private ?string $parentSpanId = null;

    private bool $inRequest = false;

    private int $jobs = 0;

    /** @return array{0: string, 1: string}|null trace id and span id; null when invalid or all zeros */
    public static function parse(?string $header): ?array
    {
        if ($header === null || preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}$/D', trim($header), $m) !== 1) {
            return null;
        }

        return trim($m[1], '0') === '' || trim($m[2], '0') === '' ? null : [$m[1], $m[2]];
    }

    /** Every service takes the same decision for the same trace. `$rate` goes from 0 to 1, in steps of 0.01. */
    public static function sampled(string $traceId, float $rate): bool
    {
        return hexdec(substr($traceId, -8)) % 100 < (int) round($rate * 100);
    }

    public static function newSpanId(): string
    {
        return bin2hex(random_bytes(8));
    }

    public function startRequest(?string $traceparent): void
    {
        $this->reset();
        $this->inRequest = true;
        $this->start(self::parse($traceparent));
    }

    /** A job run inside a request (or another job) belongs to its trace. */
    public function startJob(): void
    {
        if (! $this->inRequest && $this->jobs === 0) {
            $this->start(null);
        }
        $this->jobs++;
    }

    /** A failed job keeps its ids: the worker reports the exception after this. */
    public function endJob(bool $failed): void
    {
        if ($this->jobs === 0) {
            return;
        }
        if (--$this->jobs === 0 && ! $this->inRequest && ! $failed) {
            $this->reset();
        }
    }

    public function reset(): void
    {
        $this->traceId = $this->spanId = $this->parentSpanId = null;
        $this->inRequest = false;
        $this->jobs = 0;
    }

    public function traceId(): ?string
    {
        return $this->traceId;
    }

    /** Of the server or job span. */
    public function spanId(): ?string
    {
        return $this->spanId;
    }

    public function parentSpanId(): ?string
    {
        return $this->parentSpanId;
    }

    /** Header for one outgoing call, with its own span id; null outside a request or job. */
    public function outgoing(float $rate): ?string
    {
        if ($this->traceId === null) {
            return null;
        }
        return '00-'.$this->traceId.'-'.self::newSpanId().'-'.(self::sampled($this->traceId, $rate) ? '01' : '00');
    }

    /** @param  array{0: string, 1: string}|null  $parent */
    private function start(?array $parent): void
    {
        $this->traceId = $parent[0] ?? bin2hex(random_bytes(16));
        $this->parentSpanId = $parent[1] ?? null;
        $this->spanId = self::newSpanId();
    }
}
