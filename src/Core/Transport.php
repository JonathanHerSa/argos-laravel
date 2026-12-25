<?php

namespace Argos\Core;

interface Transport
{
    /**
     * @param  array<string, string>  $headers
     * @return int HTTP status
     *
     * @throws TransportException when there is no response
     */
    public function post(string $url, array $headers, string $body, float $connectTimeout, float $timeout): int;
}
