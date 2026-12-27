<?php

namespace Argos\Laravel\Http;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory;

/** Stands in for Laravel's factory before 10.14, to put a middleware on every request. */
final class TracingFactory extends Factory
{
    /** @var callable */
    private $trace;

    public function __construct(Dispatcher $dispatcher, callable $trace)
    {
        parent::__construct($dispatcher);
        $this->trace = $trace;
    }

    protected function newPendingRequest()
    {
        return parent::newPendingRequest()->withMiddleware($this->trace);
    }
}
