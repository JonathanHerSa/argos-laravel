<?php

namespace Argos\Core\Buffer;

use Argos\Core\Sanitizer;

/**
 * Custom metrics of one process, added up until they are drained. Under PHP-FPM that is one request: nothing is
 * shared between processes, so `p50` and `p95` describe only the calls of that unit of work.
 */
final class MetricsBuffer
{
    /** The limits of `POST /ingest/metrics`: a batch outside them is refused as a whole. */
    private const NAME = '/^[A-Za-z][A-Za-z0-9_.\-\/]{0,119}$/D';

    private const MAX_POINTS = 500;

    private const MAX_LABELS = 8;

    private const MAX_LABEL_KEY = 60;

    private const MAX_LABEL_VALUE = 120;

    private const MAX_BATCH_BYTES = 80000;

    private const MAX_SAMPLES = 500;

    private const SECRET_KEY = '/passw|contrase|token|secret|authorization|cookie|api[_-]?key|signature|firma|llave/i';

    private int $maxSeries;

    /** @var callable(): int */
    private $clock;

    /** @var array<string, array{type: string, name: string, labels: array<string, mixed>, value: int|float, count: int, samples: list<int|float>}> */
    private array $series = [];

    private ?int $since = null;

    public function __construct(int $maxSeries = 100, ?callable $clock = null)
    {
        $this->maxSeries = max(1, $maxSeries);
        $this->clock = $clock ?? 'time';
    }

    /**
     * @param  mixed  $value
     * @param  array<mixed>  $attributes
     */
    public function count(string $name, $value = 1, array $attributes = []): void
    {
        $key = $this->series('count', $name, $value, $attributes);
        if ($key !== null) {
            $this->series[$key]['value'] += $value;
        }
    }

    /**
     * @param  mixed  $value
     * @param  array<mixed>  $attributes
     */
    public function gauge(string $name, $value, array $attributes = []): void
    {
        $key = $this->series('gauge', $name, $value, $attributes);
        if ($key !== null) {
            $this->series[$key]['value'] = $value;
        }
    }

    /**
     * @param  mixed  $milliseconds
     * @param  array<mixed>  $attributes
     */
    public function timing(string $name, $milliseconds, array $attributes = []): void
    {
        if ((is_int($milliseconds) || is_float($milliseconds)) && $milliseconds < 0) {
            return;
        }
        $key = $this->series('timing', $name, $milliseconds, $attributes);
        if ($key === null) {
            return;
        }
        $count = ++$this->series[$key]['count'];
        if ($count <= self::MAX_SAMPLES) {
            $this->series[$key]['samples'][] = $milliseconds;
        } elseif (($at = mt_rand(0, $count - 1)) < self::MAX_SAMPLES) {
            // Reservoir: every call of the window has the same chance of being in the sample.
            $this->series[$key]['samples'][$at] = $milliseconds;
        }
    }

    /** Seconds since the oldest metric still held. */
    public function age(): int
    {
        return $this->since === null ? 0 : ($this->clock)() - $this->since;
    }

    /**
     * Empties the buffer into batches of points ready to send.
     *
     * @return list<list<array<string, mixed>>>
     */
    public function drain(): array
    {
        $series = $this->series;
        $this->series = [];
        $this->since = null;
        $at = gmdate('Y-m-d\TH:i:s\Z', ($this->clock)());
        $points = [];
        foreach ($series as $one) {
            $add = function (string $name, $value, string $kind, ?string $unit = null) use (&$points, $one, $at): void {
                if (! is_finite((float) $value)) {
                    return;
                }
                $points[] = ['name' => $name, 'value' => $value, 'kind' => $kind, 'at' => $at]
                    + ($unit === null ? [] : ['unit' => $unit])
                    // An empty PHP array would travel as a list, which Argos refuses.
                    + ($one['labels'] === [] ? [] : ['attributes' => $one['labels']]);
            };
            if ($one['type'] === 'count') {
                $add($one['name'], $one['value'], 'sum');
            } elseif ($one['type'] === 'gauge') {
                $add($one['name'], $one['value'], 'gauge');
            } else {
                $sorted = $one['samples'];
                sort($sorted);
                $add($one['name'].'.count', $one['count'], 'sum');
                $add($one['name'].'.p50', $this->percentile($sorted, 50), 'gauge', 'ms');
                $add($one['name'].'.p95', $this->percentile($sorted, 95), 'gauge', 'ms');
            }
        }

        $batches = [];
        $batch = [];
        $bytes = 0;
        foreach ($points as $point) {
            $size = strlen((string) json_encode($point, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) + 1;
            if ($batch !== [] && (count($batch) >= self::MAX_POINTS || $bytes + $size > self::MAX_BATCH_BYTES)) {
                $batches[] = $batch;
                $batch = [];
                $bytes = 0;
            }
            $batch[] = $point;
            $bytes += $size;
        }
        if ($batch !== []) {
            $batches[] = $batch;
        }

        return $batches;
    }

    /**
     * The key of the series, or null when the reading is invalid or there is no room for a new one.
     *
     * @param  mixed  $value
     * @param  array<mixed>  $attributes
     */
    private function series(string $type, string $name, $value, array $attributes): ?string
    {
        $full = $type === 'timing' ? $name.'.count' : $name;
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || preg_match(self::NAME, $full) !== 1) {
            return null;
        }
        $labels = $this->labels($attributes);
        $key = (string) json_encode([$type, $name, $labels], JSON_INVALID_UTF8_SUBSTITUTE);
        if (! isset($this->series[$key])) {
            if (count($this->series) >= $this->maxSeries) {
                return null;
            }
            $this->series[$key] = ['type' => $type, 'name' => $name, 'labels' => $labels, 'value' => 0, 'count' => 0, 'samples' => []];
            $this->since = $this->since ?? ($this->clock)();
        }

        return $key;
    }

    /**
     * The same labels always in the same order, so they name the same series.
     *
     * @param  array<mixed>  $attributes
     * @return array<string, mixed>
     */
    private function labels(array $attributes): array
    {
        ksort($attributes, SORT_STRING);
        $labels = [];
        foreach ($attributes as $key => $value) {
            if (count($labels) >= self::MAX_LABELS) {
                break;
            }
            // Numeric keys would turn the object into a list.
            if (! is_string($key) || ! is_scalar($value) || (is_float($value) && ! is_finite($value))) {
                continue;
            }
            if (preg_match(self::SECRET_KEY, $key)) {
                $value = '[hidden]';
            } elseif (is_string($value)) {
                $value = Sanitizer::text($value, self::MAX_LABEL_VALUE);
            }
            $labels[mb_substr(mb_scrub($key, 'UTF-8'), 0, self::MAX_LABEL_KEY, 'UTF-8')] = $value;
        }

        return $labels;
    }

    /** @param  list<int|float>  $sorted */
    private function percentile(array $sorted, int $percent)
    {
        return $sorted[max(0, (int) ceil(count($sorted) * $percent / 100) - 1)];
    }
}
