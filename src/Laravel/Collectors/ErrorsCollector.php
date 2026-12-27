<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Payload\ErrorPayload;
use Argos\Core\Sanitizer;
use Illuminate\Http\Request;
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

            $userId = $request === null ? null : $argos->userId($request);
            $argos->send('errors', ErrorPayload::fromThrowable($e, $argos->app()->basePath(), [
                'route' => $route,
                'method' => $route === null ? null : $request->method(),
                'statusCode' => $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500,
                'userId' => $userId,
                'userName' => $userId === null ? null : $this->userName($request, (string) ($options['user_name_attribute'] ?? 'name')),
                'context' => $this->context($argos, $route === null ? null : $request),
                'environment' => mb_substr((string) $argos->config('environment'), 0, 100),
                'release' => mb_substr((string) $argos->config('release'), 0, 100),
                'traceId' => $argos->trace()->traceId(),
            ]));
        });
        $this->reporting = false;
    }

    private function userName(Request $request, string $attribute): ?string
    {
        try {
            $name = $attribute === '' ? null : data_get($request->user(), $attribute);

            return is_string($name) && strpos($name, '@') === false ? Sanitizer::text(trim($name), 120) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Where in the system it happened: the module, the route's name or the command.
     *
     * @return array<string, string>
     */
    private function context(Argos $argos, ?Request $request): array
    {
        $name = $request === null ? null : $request->route()->getName();
        $module = null;
        if ($request !== null) {
            $parts = $name === null || $name === ''
                ? explode('/', (string) preg_replace('#^/?(?:api/)?(?:v\d+/)?#', '', $request->route()->uri()))
                : array_values(array_diff(explode('.', $name), ['api']));
            $module = $parts[0] ?? null;
        }
        $command = $request === null && $argos->app()->runningInConsole() ? (string) ($_SERVER['argv'][1] ?? '') : '';

        return array_filter([
            'module' => $module,
            'route_name' => $name,
            'command' => preg_match('/^[A-Za-z0-9:_\-]{1,60}$/', $command) === 1 ? $command : null,
            'php_version' => PHP_VERSION,
            'framework' => 'laravel',
        ], fn ($v) => $v !== null && $v !== '');
    }
}
