<?php

namespace Argos\Laravel\Contracts;

/** A collector that keeps the metrics the app reports by itself. */
interface RecordsMetrics
{
    /**
     * @param  'count'|'gauge'|'timing'  $type
     * @param  mixed  $value
     * @param  array<mixed>  $attributes
     */
    public function record(string $type, string $name, $value, array $attributes): void;
}
