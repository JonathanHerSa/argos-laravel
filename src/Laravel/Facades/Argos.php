<?php

namespace Argos\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool enabled()
 * @method static mixed measure(string $name, callable $callback)
 * @method static void permissionChanged(mixed $userId, ?string $detail = null)
 * @method static void securityEvent(string $type, mixed $userId = null, ?int $statusCode = null, ?string $detail = null)
 * @method static void send(string $endpoint, array $payload)
 * @method static void count(string $name, int|float $value = 1, array $attributes = [])
 * @method static void gauge(string $name, int|float $value, array $attributes = [])
 * @method static void timing(string $name, int|float $milliseconds, array $attributes = [])
 * @method static int flush(bool $includeCurrent = false)
 */
final class Argos extends Facade
{
    protected static function getFacadeAccessor()
    {
        return \Argos\Laravel\Argos::class;
    }
}
