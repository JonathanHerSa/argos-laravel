<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Store;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\ObservesRequests;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;

/** Logins, lockouts and 401/403 responses. Credentials are never read. */
final class SecurityCollector implements Collector, ObservesRequests
{
    private Argos $argos;

    /** @var array<string, mixed> */
    private array $options = [];

    private bool $loginFailed = false;

    public function register(Argos $argos, array $options): void
    {
        $this->argos = $argos;
        $this->options = $options;
        $events = $argos->app()['events'];

        $events->listen(Login::class, function (Login $e) use ($argos): void {
            $argos->securityEvent('login_success', $argos->userIdOf($e->user));
        });
        $events->listen(Failed::class, function (Failed $e) use ($argos): void {
            $this->loginFailed = true;
            $argos->securityEvent('login_failed', $argos->userIdOf($e->user), 401);
        });
        $events->listen(Lockout::class, function (Lockout $e) use ($argos): void {
            $argos->securityEvent('login_failed', null, 429, 'lockout', $e->request);
        });
        if (! empty($options['password_reset'])) {
            $events->listen(PasswordReset::class, function (PasswordReset $e) use ($argos): void {
                $argos->securityEvent('permission_changed', $argos->userIdOf($e->user), null, 'password_reset');
            });
        }
    }

    public function requestStarted(Request $request): void
    {
        $this->loginFailed = false;
    }

    public function requestFinished(Request $request, $response): void
    {
        $status = $response->getStatusCode();
        if (($status !== 401 && $status !== 403) || ($status === 401 && $this->loginFailed)) {
            return;
        }

        // A burst of denials must not become a burst towards Argos.
        $store = $this->argos->app()->make(Store::class);
        $key = 'argos:denied:'.gmdate('YmdHi');
        $count = (int) $store->get($key);
        if ($count >= (int) ($this->options['denied_per_minute'] ?? 30)) {
            return;
        }
        $store->put($key, $count + 1, 120);

        $this->argos->securityEvent(
            $status === 401 ? 'unauthorized' : 'forbidden',
            $this->argos->userId($request),
            $status,
            null,
            $request
        );
    }
}
