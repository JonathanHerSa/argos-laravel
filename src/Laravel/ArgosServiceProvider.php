<?php

namespace Argos\Laravel;

use Argos\Core\Buffer\MessageBuffer;
use Argos\Core\Buffer\SecurityBuffer;
use Argos\Core\CircuitBreaker;
use Argos\Core\Client;
use Argos\Core\CurlTransport;
use Argos\Core\Outbox;
use Argos\Core\Store;
use Argos\Core\Transport;
use Argos\Laravel\Console\FlushCommand;
use Argos\Laravel\Console\TestCommand;
use Argos\Laravel\Http\ArgosMiddleware;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\ServiceProvider;

class ArgosServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeDeep();

        if (! $this->app->bound(Transport::class)) {
            $this->app->singleton(Transport::class, CurlTransport::class);
        }
        $this->app->singleton(Store::class, function ($app) {
            return new CacheStore($app->make('cache'), $app['config']->get('argos.cache_store') ?: null);
        });
        $this->app->singleton(CircuitBreaker::class, function ($app) {
            return new CircuitBreaker(
                $app->make(Store::class),
                (int) $app['config']->get('argos.circuit.failures'),
                (int) $app['config']->get('argos.circuit.cooldown')
            );
        });
        $this->app->singleton(Client::class, function ($app) {
            $config = $app['config'];

            return new Client(
                $app->make(Transport::class),
                $app->make(CircuitBreaker::class),
                (string) $config->get('argos.url'),
                (string) $config->get('argos.token'),
                (float) $config->get('argos.connect_timeout'),
                (float) $config->get('argos.timeout'),
                function (string $message) use ($app): void {
                    // At most one line a minute.
                    if ($app->make(Store::class)->add('argos:log:'.gmdate('YmdHi'), 120)) {
                        $app->make('log')->channel($app['config']->get('argos.log_channel') ?: null)->warning($message);
                    }
                }
            );
        });
        $this->app->singleton(SecurityBuffer::class, function ($app) {
            return new SecurityBuffer($app->make(Store::class));
        });
        $this->app->singleton(MessageBuffer::class, function ($app) {
            return new MessageBuffer($app->make(Store::class));
        });
        $this->app->singleton(Outbox::class, function ($app) {
            return new Outbox($app->make(Client::class), $app->make(SecurityBuffer::class), $app->make(MessageBuffer::class));
        });
        $this->app->singleton(Argos::class, fn ($app) => new Argos($app));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../../config/argos.php' => $this->app->configPath('argos.php')], 'argos-config');
            $this->commands([FlushCommand::class, TestCommand::class]);
        }

        try {
            if ($this->shouldRun()) {
                $this->hook($this->app->make(Argos::class));
            }
        } catch (\Throwable $e) {
            // A broken SDK leaves the app untouched.
        }
    }

    private function shouldRun(): bool
    {
        $config = $this->app['config'];
        if (! filter_var($config->get('argos.enabled'), FILTER_VALIDATE_BOOLEAN)
            || (string) $config->get('argos.url') === ''
            || (string) $config->get('argos.token') === ''
        ) {
            return false;
        }
        return true;
    }

    /** Whether the app still carries its own emitter. Then only what it does not send may run. */
    private function alongside(): bool
    {
        foreach ((array) $this->app['config']->get('argos.legacy_classes') as $class) {
            if (class_exists($class)) {
                return true;
            }
        }

        return false;
    }

    private function hook(Argos $argos): void
    {
        $alongside = $this->alongside();
        $argos->boot($alongside);

        if ($this->app->bound(Kernel::class)) {
            $kernel = $this->app->make(Kernel::class);
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(ArgosMiddleware::class);
            }
        }

        // End of a request or of an artisan process.
        $this->app->terminating(fn () => $argos->dispatchPending());

        // Queue workers and long-lived consoles never terminate between units of work.
        $events = $this->app['events'];
        $events->listen([Looping::class, WorkerStopping::class, CommandFinished::class], function () use ($argos): void {
            $argos->dispatchPending();
        });

        if (! $alongside && $this->app['config']->get('argos.schedule')) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('argos:flush')->everyMinute()->withoutOverlapping(10);
            });
        }
    }

    /**
     * Like mergeConfigFrom, but recursive for associative arrays, so a published config that predates a new
     * collector or option still gets its defaults. Lists are replaced, not mixed.
     */
    private function mergeDeep(): void
    {
        if ($this->app instanceof \Illuminate\Contracts\Foundation\CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }
        $config = $this->app['config'];
        $config->set('argos', self::merge(require __DIR__.'/../../config/argos.php', (array) $config->get('argos', [])));
    }

    private static function merge(array $defaults, array $custom): array
    {
        foreach ($custom as $key => $value) {
            $current = $defaults[$key] ?? null;
            $defaults[$key] = is_array($value) && is_array($current) && self::associative($current)
                ? self::merge($current, $value)
                : $value;
        }

        return $defaults;
    }

    private static function associative(array $array): bool
    {
        return $array !== [] && array_keys($array) !== range(0, count($array) - 1);
    }
}
