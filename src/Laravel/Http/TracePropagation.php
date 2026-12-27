<?php

namespace Argos\Laravel\Http;

use Argos\Core\TraceContext;
use Argos\Laravel\Argos;
use Illuminate\Http\Client\Factory;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** Adds `traceparent` to the calls made through Laravel's Http client. */
final class TracePropagation
{
    /**
     * Set on the response with the span id that was sent, for the step of that call. The response, because before
     * Laravel 11 the request its events carry is captured before any middleware runs.
     */
    public const SPAN_HEADER = 'X-Argos-Span';

    public static function register(Argos $argos): void
    {
        $app = $argos->app();
        $middleware = self::middleware($argos);

        if (method_exists(Factory::class, 'globalMiddleware')) {
            $hook = static function ($factory) use ($middleware): void {
                $factory->globalMiddleware($middleware);
            };
            $app->afterResolving(Factory::class, $hook);
            if ($app->resolved(Factory::class) && $app->isShared(Factory::class)) {
                $hook($app->make(Factory::class));
            }

            return;
        }

        // Before Laravel 10.14 there is no global middleware. A factory the app already replaced is left alone.
        $app->extend(Factory::class, static function ($factory, $app) use ($middleware) {
            return get_class($factory) === Factory::class
                ? new TracingFactory($app->make('events'), $middleware)
                : $factory;
        });
    }

    private static function middleware(Argos $argos): callable
    {
        return static function (callable $handler) use ($argos): callable {
            return static function (RequestInterface $request, array $options) use ($handler, $argos) {
                $spanId = null;
                $argos->safely(function () use ($argos, &$request, &$spanId): void {
                    if ($request->hasHeader('traceparent')) {
                        return;
                    }
                    $header = $argos->trace()->outgoing((float) $argos->config('collectors.traces.sample_rate'));
                    if ($header !== null) {
                        $request = $request->withHeader('traceparent', $header);
                        $spanId = TraceContext::parse($header)[1] ?? null;
                    }
                });
                $promise = $handler($request, $options);

                return $spanId === null ? $promise : $promise->then(
                    static fn (ResponseInterface $response) => $response->withHeader(self::SPAN_HEADER, $spanId)
                );
            };
        };
    }
}
