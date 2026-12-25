<?php

namespace Argos\Laravel\Contracts;

use Illuminate\Http\Request;

interface ObservesRequests
{
    public function requestStarted(Request $request): void;

    /**
     * Runs after the response was handed over.
     *
     * @param  \Symfony\Component\HttpFoundation\Response  $response
     */
    public function requestFinished(Request $request, $response): void;
}
