<?php

use Argos\Laravel\Collectors\ErrorsCollector;
use Argos\Laravel\Collectors\HeartbeatCollector;
use Argos\Laravel\Collectors\JobsCollector;
use Argos\Laravel\Collectors\LogsCollector;
use Argos\Laravel\Collectors\MetricsCollector;
use Argos\Laravel\Collectors\PerformanceCollector;
use Argos\Laravel\Collectors\SecurityCollector;
use Argos\Laravel\Collectors\SlowQueriesCollector;
use Argos\Laravel\Collectors\TracesCollector;

/*
| Telemetría hacia Argos. APAGADA mientras falte ARGOS_URL o ARGOS_INGEST_TOKEN.
| Las listas publicadas reemplazan a las del paquete; lo demás se combina con los valores por omisión.
*/
return [
    'enabled' => env('ARGOS_ENABLED', true),
    'url' => env('ARGOS_URL'),                  // sin /api/v1
    'token' => env('ARGOS_INGEST_TOKEN'),
    'environment' => env('ARGOS_ENVIRONMENT', env('APP_ENV')),
    'release' => env('ARGOS_RELEASE', env('K_REVISION')),

    'connect_timeout' => env('ARGOS_CONNECT_TIMEOUT', 1),
    'timeout' => env('ARGOS_TIMEOUT', 2),
    'circuit' => ['failures' => env('ARGOS_CIRCUIT_FAILURES', 5), 'cooldown' => env('ARGOS_CIRCUIT_COOLDOWN', 300)],

    'cache_store' => env('ARGOS_CACHE_STORE'),  // vacío = la caché por omisión
    'log_channel' => env('ARGOS_LOG_CHANNEL'),
    'schedule' => env('ARGOS_SCHEDULE', true),  // programa argos:flush cada minuto

    // Solo en Cloud Run (K_SERVICE): posición de la IP del visitante contada desde el final de X-Forwarded-For.
    // 1 = sin nada delante; 2 = detrás de un balanceador; 0 = usar la de la petición.
    'client_ip_hops' => env('ARGOS_CLIENT_IP_HOPS', 1),

    // Atributo del usuario que se manda como id (vacío = getAuthIdentifier()).
    'user_id_attribute' => env('ARGOS_USER_ID_ATTRIBUTE'),

    // Si alguna de estas clases existe, solo corren los colectores marcados `alongside`, para no reportar dos veces.
    'legacy_classes' => [
        'App\\Services\\Argos\\ArgosClient',
        'App\\Support\\Argos\\ArgosClient',
        'App\\Support\\Argos',
    ],

    'collectors' => [
        'errors' => [
            'class' => ErrorsCollector::class,
            'enabled' => env('ARGOS_ERRORS', true),
            'ignore' => [],                     // clases de excepción que no se reportan
            'user_name_attribute' => 'name',    // vacío = no mandar el nombre
        ],
        'logs' => [
            'class' => LogsCollector::class,
            'enabled' => env('ARGOS_LOGS', true),
            'level' => env('ARGOS_LOGS_LEVEL', 'warning'),
        ],
        // Métricas propias: Argos::count(), gauge() y timing().
        'metrics' => [
            'class' => MetricsCollector::class,
            'alongside' => true,           // ningún emisor hecho a mano las manda
            'enabled' => env('ARGOS_METRICS', true),
            'max_series' => 100,           // por petición, trabajo o comando
        ],
        'performance' => [
            'class' => PerformanceCollector::class,
            'enabled' => env('ARGOS_PERFORMANCE', true),
            'sample_rate' => env('ARGOS_PERF_SAMPLE_RATE', 0.25),
            'max_routes' => 300,
            'ignore' => ['up', 'health', 'healthz', '_ignition/*', 'telescope/*', 'horizon/*', 'livewire/*', 'storage/*', 'build/*'],
        ],
        'slow_queries' => [
            'class' => SlowQueriesCollector::class,
            'enabled' => env('ARGOS_SLOW_QUERIES', true),
            'threshold_ms' => env('ARGOS_SLOW_QUERY_MS', 500),
            'per_minute' => env('ARGOS_SLOW_QUERY_PER_MINUTE', 20),
        ],
        // Los pasos de cada petición. Apagado hasta que Argos reciba trazas.
        'traces' => [
            'class' => TracesCollector::class,
            'alongside' => true,           // puede convivir con un emisor hecho a mano
            'enabled' => env('ARGOS_TRACES', false),
            'slow_ms' => env('ARGOS_TRACES_SLOW_MS', 500),
            'sample_rate' => env('ARGOS_TRACES_SAMPLE_RATE', 0.05),
        ],
        // Tareas programadas: el scheduler de Laravel y las llamadas de Cloud Scheduler.
        'jobs' => [
            'class' => JobsCollector::class,
            'alongside' => true,
            'enabled' => env('ARGOS_JOBS', true),
            'ignore' => ['argos:flush'],
        ],
        'security' => [
            'class' => SecurityCollector::class,
            'enabled' => env('ARGOS_SECURITY', true),
            'password_reset' => env('ARGOS_SECURITY_PASSWORD_RESET', false),
            'denied_per_minute' => env('ARGOS_SECURITY_DENIED_PER_MINUTE', 30),
            // Escaneos e intentos de inyección (`suspicious_request`). Requiere un Argos que conozca el tipo.
            'suspicious' => env('ARGOS_SECURITY_SUSPICIOUS', true),
            'suspicious_per_minute' => env('ARGOS_SECURITY_SUSPICIOUS_PER_MINUTE', 30),
        ],
        // Señal de actividad. El aviso de privacidad debe mencionarla antes de encenderla.
        'heartbeat' => [
            'class' => HeartbeatCollector::class,
            'enabled' => env('ARGOS_SECURITY_HEARTBEAT', false),
            'ignore' => ['up', 'health', 'healthz', 'broadcasting/auth', 'api/broadcasting/auth', 'livewire/*'],
            'partial_header' => 'X-Inertia-Partial-Data',
            'token_names' => [],                // tokens de API que son sesiones de una persona
            'token_abilities' => [],
        ],
    ],
];
