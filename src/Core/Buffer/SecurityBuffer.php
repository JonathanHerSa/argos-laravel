<?php

namespace Argos\Core\Buffer;

use Argos\Core\Client;
use Argos\Core\Store;

/** Security events that could not be delivered, kept for a later flush. */
final class SecurityBuffer
{
    private const KEY = 'argos:security';

    private Store $store;

    private int $max;

    public function __construct(Store $store, int $max = 200)
    {
        $this->store = $store;
        $this->max = max(1, min(1000, $max));
    }

    /** @param  list<array<string, mixed>>  $events */
    public function push(array $events): void
    {
        try {
            $this->store->locked(self::KEY, function () use ($events): void {
                $all = array_merge((array) $this->store->get(self::KEY), $events);
                $this->store->put(self::KEY, array_slice($all, 0, $this->max), 3600);
            });
        } catch (\Throwable $e) {
        }
    }

    /** @return int events delivered */
    public function drain(Client $client): int
    {
        if ($client->circuitOpen()) {
            return 0;
        }
        $events = [];
        $this->store->locked(self::KEY, function () use (&$events): void {
            $events = (array) $this->store->get(self::KEY);
            $this->store->forget(self::KEY);
        });

        $sent = 0;
        foreach (array_chunk($events, 200) as $i => $batch) {
            $result = $client->post('security', ['events' => $batch]);
            if ($result === Client::UNAVAILABLE) {
                $this->push(array_slice($events, $i * 200));
                break;
            }
            $sent += $result === Client::OK ? count($batch) : 0;
        }

        return $sent;
    }
}
