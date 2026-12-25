<?php

namespace Argos\Core;

/** In-memory store, for use outside a framework. */
final class ArrayStore implements Store
{
    /** @var array<string, array{0: mixed, 1: int}> */
    private array $items = [];

    public function get(string $key)
    {
        return isset($this->items[$key]) && $this->items[$key][1] > time() ? $this->items[$key][0] : null;
    }

    public function put(string $key, $value, int $seconds): void
    {
        $this->items[$key] = [$value, time() + $seconds];
    }

    public function add(string $key, int $seconds): bool
    {
        if ($this->get($key) !== null) {
            return false;
        }
        $this->put($key, 1, $seconds);

        return true;
    }

    public function forget(string $key): void
    {
        unset($this->items[$key]);
    }

    public function locked(string $name, callable $callback): bool
    {
        $callback();

        return true;
    }
}
