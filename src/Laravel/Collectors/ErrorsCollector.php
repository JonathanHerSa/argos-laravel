<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Payload\ErrorPayload;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Hooks the handler's `reportable()`, so Laravel's own "do not report" list applies (validation, auth, 404...).
 */
final class ErrorsCollector implements Collector
{
    private bool $reporting = false;

    public function register(Argos $argos, array $options): void
    {
        $hook = function ($handler) use ($argos, $options): void {
            if (! method_exists($handler, 'reportable')) {
                return;
            }
            // Must return nothing: `false` would stop the app's own reporting.
            $handler->reportable(function (\Throwable $e) use ($argos, $options): void {
                $this->report($argos, $options, $e);
            });
        };

        $app = $argos->app();
        $app->afterResolving(ExceptionHandler::class, $hook);
        if ($app->resolved(ExceptionHandler::class)) {
            $hook($app->make(ExceptionHandler::class));
        }
    }

    private function report(Argos $argos, array $options, \Throwable $e): void
    {
        if ($this->reporting) {
            return;
        }
        $this->reporting = true;
        $argos->safely(function () use ($argos, $options, $e): void {
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
                return;
            }
            foreach ((array) ($options['ignore'] ?? []) as $class) {
                if ($e instanceof $class) {
                    return;
                }
            }

            $request = $argos->app()->runningInConsole() && ! $argos->app()->runningUnitTests() ? null : $argos->request();
            $route = $request === null ? null : $argos->route($request);

            $argos->send('errors', ErrorPayload::fromThrowable($e, $argos->app()->basePath(), [
                'route' => $route,
                'method' => $route === null ? null : $request->method(),
                'statusCode' => $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500,
                'userId' => $route === null ? null : $argos->userId($request),
                'environment' => mb_substr((string) $argos->config('environment'), 0, 100),
                'release' => mb_substr((string) $argos->config('release'), 0, 100),
            ]));
        });
        $this->reporting = false;
    }
}
