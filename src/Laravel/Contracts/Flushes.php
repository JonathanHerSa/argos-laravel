<?php

namespace Argos\Laravel\Contracts;

/** Collectors that accumulate data; `argos:flush` calls them. */
interface Flushes
{
    /** @return int items delivered */
    public function flush(bool $includeCurrent): int;
}
