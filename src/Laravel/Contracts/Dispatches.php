<?php

namespace Argos\Laravel\Contracts;

/** A collector that holds things back and sends them once the response is out. */
interface Dispatches
{
    public function dispatch(): void;
}
