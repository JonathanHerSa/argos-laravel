<?php

namespace Argos\Laravel\Contracts;

use Argos\Laravel\Argos;

/**
 * One signal. List it under `argos.collectors` with `class` and `enabled`; it is built by the container
 * and `register()` is only called when the SDK is on and the collector enabled.
 */
interface Collector
{
    /** @param  array<string, mixed>  $options  its own config block */
    public function register(Argos $argos, array $options): void;
}
