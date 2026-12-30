<?php

namespace Argos\Laravel\Collectors;

use Argos\Core\Sanitizer;
use Argos\Core\Store;
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Argos\Laravel\Contracts\ObservesRequests;
use Illuminate\Http\Request;

/**
 * `session_active`: at most one per person, browser and network every 30 minutes, and only when a person is
 * actually there. Off by default.
 */
final class HeartbeatCollector implements Collector, ObservesRequests
{
    private Argos $argos;

    /** @var array<string, mixed> */
    private array $options = [];

    public function register(Argos $argos, array $options): void
    {
        $this->argos = $argos;
        $this->options = $options;
    }

    public function requestStarted(Request $request): void
    {
    }

    public function requestFinished(Request $request, $response): void
    {
        $ignore = (array) ($this->options['ignore'] ?? []);
        if ($response->getStatusCode() >= 400 || ($ignore !== [] && $request->is(...$ignore))) {
            return;
        }
        $user = $request->user();
        $id = $this->argos->userIdOf($user);
        if ($id === null || ! $this->isPerson($request, $user)) {
            return;
        }

        $store = $this->argos->app()->make(Store::class);
        $network = (string) Sanitizer::ip($this->argos->clientIp($request));
        $networkKey = 'argos:beat:network:'.$id;
        $previous = $store->get($networkKey);
        // Partial reloads are automatic, unless they come from a new network (the header is client controlled).
        $header = (string) ($this->options['partial_header'] ?? '');
        if ($header !== '' && $request->hasHeader($header) && ($previous === null || $previous === $network)) {
            return;
        }
        $store->put($networkKey, $network, 30 * 86400);
        if (! $store->add('argos:beat:'.$id.':'.sha1($network.'|'.$request->userAgent()), 1800)) {
            return;
        }

        $this->argos->securityEvent('session_active', $id, null, null, $request);
    }

    /** Cookie sessions count. API tokens only when listed by name or ability (`*` does not match). */
    private function isPerson(Request $request, object $user): bool
    {
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        if ($token === null || is_a($token, 'Laravel\Sanctum\TransientToken')) {
            return $request->bearerToken() === null;
        }

        return in_array(data_get($token, 'name'), (array) ($this->options['token_names'] ?? []), true)
            || array_intersect((array) data_get($token, 'abilities'), (array) ($this->options['token_abilities'] ?? [])) !== [];
    }
}
