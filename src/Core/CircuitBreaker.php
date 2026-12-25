<?php

namespace Argos\Core;

/** After N consecutive failures, stop trying for a while. A broken store means "closed". */
final class CircuitBreaker
{
    private Store $store;

    private int $failures;

    private int $cooldown;

    public function __construct(Store $store, int $failures, int $cooldown)
    {
        $this->store = $store;
        $this->failures = max(1, $failures);
        $this->cooldown = max(1, $cooldown);
    }

    public function isOpen(): bool
    {
        try {
            return $this->store->get('argos:sdk:circuit:open') !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function failure(): void
    {
        try {
            $count = (int) $this->store->get('argos:sdk:circuit:failures') + 1;
            if ($count >= $this->failures) {
                $this->store->put('argos:sdk:circuit:open', 1, $this->cooldown);
                $this->store->forget('argos:sdk:circuit:failures');

                return;
            }
            $this->store->put('argos:sdk:circuit:failures', $count, 600);
        } catch (\Throwable $e) {
        }
    }

    public function success(): void
    {
        try {
            $this->store->forget('argos:sdk:circuit:failures');
        } catch (\Throwable $e) {
        }
    }
}
