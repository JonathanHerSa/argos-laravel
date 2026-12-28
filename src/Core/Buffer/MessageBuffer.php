<?php

namespace Argos\Core\Buffer;

use Argos\Core\Client;
use Argos\Core\Store;

/** What Argos did not receive, kept for an hour to try again: errors, logs, traces, slow queries and metrics. */
final class MessageBuffer
{
    private const KEY = 'argos:messages';

    private const TTL = 3600;

    private Store $store;

    private int $max;

    public function __construct(Store $store, int $max = 100)
    {
        $this->store = $store;
        $this->max = max(1, $max);
    }

    /** @param list<array{0: string, 1: array<string, mixed>}> $messages */
    public function push(array $messages): void
    {
        try {
            $this->store->locked(self::KEY, function () use ($messages): void {
                $all = array_merge((array) $this->store->get(self::KEY), $messages);
                // When full, the oldest metrics go first: one batch per request must not push errors out.
                $excess = count($all) - $this->max;
                foreach ($all as $i => $message) {
                    if ($excess <= 0) {
                        break;
                    }
                    if ($message[0] === 'metrics') {
                        unset($all[$i]);
                        $excess--;
                    }
                }
                $this->store->put(self::KEY, array_slice(array_values($all), -$this->max), self::TTL);
            });
        } catch (\Throwable $e) {
        }
    }

    /** Sends the oldest first and stops at the first one that cannot be delivered. */
    public function drain(Client $client, int $limit = PHP_INT_MAX): int
    {
        if ($client->circuitOpen() || ! $this->store->get(self::KEY)) {
            return 0;
        }
        $messages = [];
        $this->store->locked(self::KEY, function () use (&$messages, $limit): void {
            $all = (array) $this->store->get(self::KEY);
            $messages = array_slice($all, 0, $limit);
            $rest = array_slice($all, count($messages));
            $rest === [] ? $this->store->forget(self::KEY) : $this->store->put(self::KEY, $rest, self::TTL);
        });
        $sent = 0;
        foreach ($messages as $i => [$endpoint, $payload]) {
            $result = $client->post($endpoint, $payload);
            if ($result === Client::UNAVAILABLE) {
                $this->push(array_slice($messages, $i));
                break;
            }
            $sent += $result === Client::OK ? 1 : 0;
        }

        return $sent;
    }
}
