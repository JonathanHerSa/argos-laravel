<?php

namespace Argos\Core;

/** Minimal key/value store shared by the circuit breaker and the buffers. */
interface Store
{
    /** @return mixed */
    public function get(string $key);

    /** @param  mixed  $value */
    public function put(string $key, $value, int $seconds): void;

    /** Stores only if the key is missing; true when stored. */
    public function add(string $key, int $seconds): bool;

    public function forget(string $key): void;

    /** Runs $callback under a short lock. Returns false (without running it) if the lock is busy. */
    public function locked(string $name, callable $callback): bool;
}
