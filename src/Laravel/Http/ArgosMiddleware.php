<?php

namespace Argos\Laravel\Http;

use Argos\Laravel\Argos;
use Closure;
use Illuminate\Http\Request;

/** Global and terminable: the work happens after the response. */
final class ArgosMiddleware
{
    private Argos $argos;

    public function __construct(Argos $argos)
    {
        $this->argos = $argos;
    }

    public function handle(Request $request, Closure $next)
    {
        $this->argos->requestStarted($request);

        return $next($request);
    }

    public function terminate(Request $request, $response): void
    {
        $this->argos->requestFinished($request, $response);
    }
}
