<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Outbox;
use Argos\Core\Payload\SecurityEvent;
use Argos\Core\Store;
use Argos\Core\Suspicious;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\ObservesRequests;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/** Logins, lockouts, 401/403 responses and scanner or injection attempts. Credentials are never read. */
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
            $argos->debugLog('argos-laravel: Failed event received, reporting login_failed.');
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
        if ($this->reportSuspicious($request, $status)) {
            return;
        }
        if (($status !== 401 && $status !== 403) || ($status === 401 && $this->loginFailed)) {
            return;
        }

        // A burst of denials must not become a burst towards Argos.
        if (! $this->underLimit('argos:denied:', (int) ($this->options['denied_per_minute'] ?? 30))) {
            return;
        }

        $this->argos->securityEvent(
            $status === 401 ? 'unauthorized' : 'forbidden',
            $this->argos->userId($request),
            $status,
            null,
            $request
        );
    }

    /** No user, browser or query travels: only the network, the route template or probe name, and the status. */
    private function reportSuspicious(Request $request, int $status): bool
    {
        if (empty($this->options['suspicious'])) {
            return false;
        }
        $route = $request->route();
        $routed = $route instanceof Route && ! $route->isFallback;
        // Unrouted responses other than these (maintenance, preflight) say nothing about the path.
        if (! $routed && $status !== 404 && $status !== 405) {
            return false;
        }
        $found = Suspicious::match($request->getPathInfo(), (string) $request->server->get('QUERY_STRING'), $routed);
        if ($found === null) {
            return false;
        }

        if ($this->underLimit('argos:suspicious:', (int) ($this->options['suspicious_per_minute'] ?? 30))) {
            $event = SecurityEvent::make(
                'suspicious_request',
                $this->argos->clientIp($request),
                null,
                null,
                $routed ? $this->argos->route($request) : $found['route'],
                $status
            );
            if ($event !== null) {
                $this->argos->app()->make(Outbox::class)->event($event);
            } else {
                $this->argos->debugLog("argos-laravel dropped a 'suspicious_request' event: no public ip at hop {$this->argos->config('client_ip_hops')} of X-Forwarded-For.");
            }
        }

        return true;
    }

    private function underLimit(string $prefix, int $perMinute): bool
    {
        $store = $this->argos->app()->make(Store::class);
        $key = $prefix.gmdate('YmdHi');
        $count = (int) $store->get($key);
        if ($count >= $perMinute) {
            return false;
        }
        $store->put($key, $count + 1, 120);

        return true;
    }
}
