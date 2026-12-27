<?php

namespace Argos\Core\Payload;

use Argos\Core\Sanitizer;

/** Body of `POST /ingest/errors`. Only fields declared by the receiver. */
final class ErrorPayload
{
    /**
     * @param  array<string, mixed>  $extra  route, method, statusCode, userId, environment, release, context, traceId
     * @return array<string, mixed>
     */
    public static function fromThrowable(\Throwable $e, string $basePath, array $extra): array
    {
        $message = Sanitizer::message($e->getMessage());

        return self::clean(array_merge([
            'level' => $e instanceof \Error ? 'critical' : 'error',
            'message' => $message !== '' ? $message : get_class($e),
            'platform' => 'laravel',
            'exceptionClass' => Sanitizer::text(get_class($e), 200),
            'file' => Sanitizer::text(Sanitizer::path($e->getFile(), $basePath), 300),
            'line' => $e->getLine(),
            'stack' => Sanitizer::trace($e, $basePath),
            'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ], $extra));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function clean(array $payload): array
    {
        return array_filter($payload, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}
