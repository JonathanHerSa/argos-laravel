<?php

namespace Argos\Laravel\Contracts;

/** A collector that can time a block the app runs itself, for calls nothing else sees. */
interface MeasuresSteps
{
    public function begin(string $name): void;

    public function end(bool $failed): void;
}
