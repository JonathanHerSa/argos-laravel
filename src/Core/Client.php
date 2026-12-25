<?php

namespace Argos\Core;

/** The only way out to Argos. Never throws, never retries. */
final class Client
{
    public const OK = 'ok';

    /** Argos refused this payload (4xx): sending it again is pointless. */
    public const REJECTED = 'rejected';

    /** Network error, 401, 429, 5xx or open circuit: worth keeping for later. */
    public const UNAVAILABLE = 'unavailable';

    public const DISABLED = 'disabled';

    /** The receiver rejects bodies over 100 kB. */
    private const MAX_BYTES = 90000;

    private Transport $transport;

    private CircuitBreaker $circuit;

    private string $url;

    private string $token;

    private float $connectTimeout;

    private float $timeout;

    /** @var (callable(string): void)|null */
    private $logger;

    /** Last HTTP status, 0 when there was no response. */
    private int $lastStatus = 0;

    private ?string $lastFailure = null;

    public function __construct(
        Transport $transport,
        CircuitBreaker $circuit,
        string $url,
        string $token,
        float $connectTimeout = 1.0,
        float $timeout = 2.0,
        ?callable $logger = null
    ) {
        $this->transport = $transport;
        $this->circuit = $circuit;
        $this->url = rtrim($url, '/');
        $this->token = $token;
        $this->connectTimeout = max(0.2, $connectTimeout);
        $this->timeout = max(0.2, $timeout);
        $this->logger = $logger;
    }

    public function enabled(): bool
    {
        return $this->url !== '' && $this->token !== '';
    }

    public function lastStatus(): int
    {
        return $this->lastStatus;
    }

    /** Why the last attempt failed and how long it took; null when it worked or nothing was attempted. */
    public function lastFailure(): ?string
    {
        return $this->lastFailure;
    }

    public function circuitOpen(): bool
    {
        return $this->circuit->isOpen();
    }

    /** @param  array<string, mixed>  $payload */
    public function post(string $endpoint, array $payload): string
    {
        $this->lastStatus = 0;
        $this->lastFailure = null;
        if (! $this->enabled()) {
            return self::DISABLED;
        }
        if ($this->circuit->isOpen()) {
            return self::UNAVAILABLE;
        }

        $started = microtime(true);
        try {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($body === false || strlen($body) > self::MAX_BYTES) {
                $this->log('payload dropped (size or encoding): '.$endpoint);

                return self::REJECTED;
            }

            $sdk = Version::current();
            $status = $this->transport->post($this->url.'/api/v1/ingest/'.$endpoint, [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'User-Agent' => 'argos-laravel/'.$sdk,
                'X-Argos-Sdk' => Version::PACKAGE.'; version='.$sdk,
                'x-ingest-token' => $this->token,
            ], $body, $this->connectTimeout, $this->timeout);
            $this->lastStatus = $status;

            if ($status >= 200 && $status < 300) {
                $this->circuit->success();

                return self::OK;
            }
            $this->log('status '.$status.' from '.$endpoint);
            if ($status === 401 || $status === 429 || $status >= 500) {
                $this->circuit->failure();
                $this->lastFailure = $endpoint.': status '.$status.' after '.$this->since($started).' ms';

                return self::UNAVAILABLE;
            }

            return self::REJECTED;
        } catch (\Throwable $e) {
            $this->circuit->failure();
            // Class only: the message may carry the URL or the token.
            $this->log(get_class($e).' sending to '.$endpoint);
            $this->lastFailure = $endpoint.': '.Sanitizer::text($e->getMessage(), 200).' after '.$this->since($started).' ms';

            return self::UNAVAILABLE;
        }
    }

    private function since(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }

    private function log(string $message): void
    {
        try {
            if ($this->logger !== null) {
                ($this->logger)('Argos: '.$message);
            }
        } catch (\Throwable $e) {
        }
    }
}
