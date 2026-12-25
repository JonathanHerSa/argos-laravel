<?php

namespace Argos\Core;

use Argos\Core\Buffer\MessageBuffer;
use Argos\Core\Buffer\SecurityBuffer;

/** Holds what was captured while the app was busy, to send it once the work is done. */
final class Outbox
{
    private Client $client;

    private SecurityBuffer $buffer;

    private MessageBuffer $pending;

    private int $max;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $messages = [];

    /** @var list<array<string, mixed>> */
    private array $events = [];

    public function __construct(Client $client, SecurityBuffer $buffer, MessageBuffer $pending, int $max = 20)
    {
        $this->client = $client;
        $this->buffer = $buffer;
        $this->pending = $pending;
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

    /** Sends one message now; kept for later when Argos cannot be reached. */
    public function deliver(string $endpoint, array $payload): bool
    {
        $result = $this->client->post($endpoint, $payload);
        if ($result === Client::UNAVAILABLE) {
            $this->pending->push([[$endpoint, $payload]]);
            $this->note();
        }

        return $result === Client::OK;
    }

    public function flush(): void
    {
        $messages = $this->messages;
        $events = $this->events;
        $this->messages = $this->events = [];
        $delivered = false;
        foreach ($messages as [$endpoint, $payload]) {
            $delivered = $this->deliver($endpoint, $payload) || $delivered;
        }
        if ($events !== []) {
            $result = $this->client->post('security', ['events' => $events]);
            if ($result === Client::UNAVAILABLE) {
                $this->buffer->push($events);
                $this->note();
            }
            $delivered = $delivered || $result === Client::OK;
        }
        // Argos is answering: take a few of the pending ones along, for apps without a scheduler.
        if ($delivered) {
            $this->pending->drain($this->client, 5);
        }
    }

    /** Leaves the reason in Argos itself, sent with the retry: not every host lets one read the application log. */
    private function note(): void
    {
        $reason = $this->client->lastFailure();
        if ($reason !== null) {
            $this->pending->push([['logs', ['records' => [[
                'level' => 'warn',
                'message' => 'Envío a Argos fallido (se reintenta) '.$reason,
                'at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]]]]]);
        }
    }
}
