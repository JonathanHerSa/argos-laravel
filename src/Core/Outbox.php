<?php

namespace Argos\Core;

use Argos\Core\Buffer\SecurityBuffer;

/** Holds what was captured while the app was busy, to send it once the work is done. */
final class Outbox
{
    private Client $client;

    private SecurityBuffer $buffer;

    private int $max;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $messages = [];

    /** @var list<array<string, mixed>> */
    private array $events = [];

    public function __construct(Client $client, SecurityBuffer $buffer, int $max = 20)
    {
        $this->client = $client;
        $this->buffer = $buffer;
        $this->max = max(1, $max);
    }

    /** @param  array<string, mixed>  $payload */
    public function add(string $endpoint, array $payload): void
    {
        if (count($this->messages) < $this->max) {
            $this->messages[] = [$endpoint, $payload];
        }
    }

    public function full(): bool
    {
        return count($this->messages) >= $this->max;
    }

    /** @param  array<string, mixed>  $event */
    public function event(array $event): void
    {
        if (count($this->events) < 200) {
            $this->events[] = $event;
        }
    }

    public function flush(): void
    {
        $messages = $this->messages;
        $events = $this->events;
        $this->messages = $this->events = [];

        foreach ($messages as [$endpoint, $payload]) {
            $this->client->post($endpoint, $payload);
        }
        if ($events !== [] && $this->client->post('security', ['events' => $events]) === Client::UNAVAILABLE) {
            $this->buffer->push($events);
        }
    }
}
