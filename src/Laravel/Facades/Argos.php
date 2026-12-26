<?php

namespace Argos\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool enabled()
 * @method static mixed measure(string $name, callable $callback)
 * @method static void permissionChanged(mixed $userId, ?string $detail = null)
 * @method static void securityEvent(string $type, mixed $userId = null, ?int $statusCode = null, ?string $detail = null)
 * @method static void send(string $endpoint, array $payload)
 * @method static int flush(bool $includeCurrent = false)
 */
final class Argos extends Facade
{
    protected static function getFacadeAccessor()
    {
        return \Argos\Laravel\Argos::class;
    }
}
