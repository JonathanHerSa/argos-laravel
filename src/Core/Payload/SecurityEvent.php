<?php

namespace Argos\Core\Payload;

use Argos\Core\Sanitizer;

/** One item of `POST /ingest/security`. */
final class SecurityEvent
{
    public const TYPES = ['login_success', 'login_failed', 'permission_changed', 'forbidden', 'unauthorized', 'ip_changed', 'session_started', 'session_active', 'suspicious_request'];

    /**
     * @param  mixed  $userId
     * @return array<string, mixed>|null  null when it cannot be sent (unknown type or no IP)
     */
    public static function make(
        string $type,
        ?string $ip,
        $userId = null,
        ?string $userAgent = null,
        ?string $route = null,
        ?int $statusCode = null,
        ?string $detail = null
    ): ?array {
        $ip = Sanitizer::ip($ip);
        if ($ip === null || ! in_array($type, self::TYPES, true)) {
            return null;
        }

        return ErrorPayload::clean([
            'type' => $type,
            'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'ip' => $ip,
            'userId' => Sanitizer::userId($userId),
            'userAgent' => Sanitizer::text($userAgent, 200),
            'route' => $route,
            'statusCode' => $statusCode,
            'detail' => $detail === null ? null : Sanitizer::text($detail, 200),
        ]);
    }
}
