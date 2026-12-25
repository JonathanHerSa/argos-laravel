<?php

namespace Argos\Laravel;

use Argos\Core\Store;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;

/** Argos state kept in the app's cache. */
final class CacheStore implements Store
{
    private Factory $cache;

    private ?string $name;

    public function __construct(Factory $cache, ?string $name)
    {
        $this->cache = $cache;
        $this->name = $name;
    }

    public function get(string $key)
    {
        return $this->repository()->get($key);
    }

    public function put(string $key, $value, int $seconds): void
    {
        $this->repository()->put($key, $value, $seconds);
    }

    public function add(string $key, int $seconds): bool
    {
        return (bool) $this->repository()->add($key, 1, $seconds);
    }

    public function forget(string $key): void
    {
        $this->repository()->forget($key);
    }

    public function locked(string $name, callable $callback): bool
    {
        $store = $this->repository()->getStore();
        if (! $store instanceof LockProvider) {
            $callback();

            return true;
        }

        $lock = $store->lock($name.':lock', 5);
        // Wait at most ~50 ms: losing a sample is better than holding a worker.
        for ($attempt = 0; ! $lock->get(); $attempt++) {
            if ($attempt >= 10) {
                return false;
            }
            usleep(5000);
        }
        try {
            $callback();
        } finally {
            $lock->release();
        }

        return true;
    }

    private function repository(): Repository
    {
        return $this->cache->store($this->name);
    }
}
