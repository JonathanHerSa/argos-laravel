# argos-laravel

Emisor de telemetría de Laravel hacia Argos: errores, rendimiento, consultas lentas y actividad de seguridad. Se instala con `composer require` y variables de entorno, sin tocar el código de la aplicación.

Está **apagado** mientras falte `ARGOS_URL` o `ARGOS_INGEST_TOKEN`.

## Instalación

Declara el repositorio en el `composer.json` de la aplicación:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/JonathanHerSa/argos-laravel.git" }
]
```

```bash
composer require t3zcadev/argos-laravel:^0.8
```

```bash
ARGOS_URL=https://argos.example.com   # sin /api/v1; no tiene valor por omisión
ARGOS_INGEST_TOKEN=argos_ing_...      # secreto, uno por sistema
```

```bash
php artisan argos:test   # envía un aviso de prueba y dice si Argos lo aceptó
```

Si la aplicación cachea configuración, ejecute `php artisan config:cache` después de definir las variables.

## Versiones soportadas

Probado con la batería completa:

| Laravel | PHP |
| --- | --- |
| 9 | 8.0, 8.1 |
| 10 | 8.1, 8.2 |
| 11 | 8.2, 8.3, 8.4 |
| 12 | 8.2, 8.3, 8.4, 8.5 |
| 13 | 8.3, 8.4, 8.5 |

Requiere las extensiones `curl`, `json` y `mbstring`. Un Laravel mayor nuevo requiere ampliar las restricciones de `composer.json` y publicar una versión.

## Variables de entorno

| Variable | Por omisión | Uso |
| --- | --- | --- |
| `ARGOS_URL` | (vacío) | Dirección de Argos |
| `ARGOS_INGEST_TOKEN` | (vacío) | Token de ingesta |
| `ARGOS_ENABLED` | `true` | `false` apaga todo sin quitar credenciales |
| `ARGOS_ENVIRONMENT` | `APP_ENV` | Argos solo alerta `production` |
| `ARGOS_RELEASE` | `K_REVISION` | Versión desplegada |
| `ARGOS_ERRORS` | `true` | Errores |
| `ARGOS_METRICS` | `true` | Métricas propias |
| `ARGOS_LOGS` / `ARGOS_LOGS_LEVEL` | `true` / `warning` | Líneas de log desde ese nivel |
| `ARGOS_PERFORMANCE` | `true` | Rendimiento |
| `ARGOS_PERF_SAMPLE_RATE` | `0.25` | Fracción de peticiones medidas (0 a 1) |
| `ARGOS_SLOW_QUERIES` | `true` | Consultas lentas |
| `ARGOS_SLOW_QUERY_MS` | `500` | Umbral (0 = ninguna) |
| `ARGOS_SLOW_QUERY_PER_MINUTE` | `20` | Tope por minuto |
| `ARGOS_SECURITY` | `true` | Inicios de sesión, bloqueos, 401 y 403 |
| `ARGOS_SECURITY_DENIED_PER_MINUTE` | `30` | Tope de eventos 401/403 |
| `ARGOS_SECURITY_SUSPICIOUS` | `true` | Escaneos e intentos de inyección (`suspicious_request`) |
| `ARGOS_SECURITY_SUSPICIOUS_PER_MINUTE` | `30` | Tope de esos eventos |
| `ARGOS_SECURITY_PASSWORD_RESET` | `false` | Mandar restablecimientos como cambio de permisos |
| `ARGOS_SECURITY_HEARTBEAT` | `false` | Señal de actividad `session_active` |
| `ARGOS_CLIENT_IP_HOPS` | `1` | Solo en Cloud Run: entrada de `X-Forwarded-For`, contada desde el final, que lleva la IP del visitante (`0` = la de la petición) |
| `ARGOS_USER_ID_ATTRIBUTE` | (vacío) | Atributo del usuario a usar como id |
| `ARGOS_CACHE_STORE` | (vacío) | Almacén de caché |
| `ARGOS_LOG_CHANNEL` | (vacío) | Canal de los avisos del emisor |
| `ARGOS_SCHEDULE` | `true` | Programar `argos:flush` |
| `ARGOS_CONNECT_TIMEOUT` / `ARGOS_TIMEOUT` | `1` / `2` | Segundos |

Para cambiar listas (excepciones ignoradas, rutas, nombres de token):

```bash
php artisan vendor:publish --tag=argos-config
```

Deje en el archivo publicado solo lo que cambie: lo que falte toma el valor del paquete, así las señales nuevas llegan al actualizar. Una lista publicada reemplaza a la del paquete.

## Qué envía y qué no

| Señal | Cuándo sale |
| --- | --- |
| Errores | Excepciones que Laravel reporta (no validación, autenticación ni 4xx), al terminar la petición, el trabajo o el comando |
| Logs | Mensajes desde `warning`, limpios, en lotes al terminar la petición, el trabajo o el comando |
| Rendimiento | Resumen por ruta y hora: con la primera petición de la hora siguiente o con `argos:flush` |
| Consultas lentas | SQL sin valores, al terminar la petición |
| Métricas propias | Lo que la aplicación reporte, al terminar la petición, el trabajo o el comando |
| Trazas (`ARGOS_TRACES=true`) | Pasos de las peticiones que fallan, las lentas y un 5 % del resto: consultas sin valores, llamadas salientes (solo método, anfitrión y código), trabajos (también los de la cola `sync`, como los avisos en vivo) y correos. El resumen cuenta todos los pasos; en detalle viajan los primeros 100 |
| Tareas programadas | Inicio, éxito y fallo de las tareas del scheduler de Laravel (con su cron) y de las llamadas de Cloud Scheduler (`METHOD /ruta`; su horario se define en Argos). `ARGOS_JOBS=false` lo apaga. Desde 0.5.0; requiere Argos con `/ingest/jobs` |
| Seguridad | En un lote al terminar la petición; si Argos no responde, se guarda y se reintenta con `argos:flush` |

Los errores llevan el id y el nombre de la persona (`collectors.errors.user_name_attribute` vacío = sin nombre), el módulo y la ruta o comando. Nunca se mandan cuerpos, cabeceras, cookies, correos, tokens, argumentos de la traza ni valores de SQL. Las rutas van como plantilla (`/invoices/:id`) y la IP truncada (`/24` o `/48`). En seguridad viaja el navegador (`userAgent`). El mensaje de una excepción se limpia, pero un mensaje propio que incluya nombres de personas saldrá tal cual: no los ponga en los mensajes.

Las llamadas que hace un SDK con su propio cliente HTTP no se ven solas. Para medirlas como un paso de la traza:

```php
$respuesta = \Argos\Laravel\Facades\Argos::measure('google.drive.upload', fn () => $drive->files->create($archivo));
```

Cambios de roles o permisos no se pueden detectar solos. Si quiere reportarlos, es la única línea de código opcional:

```php
\Argos\Laravel\Facades\Argos::permissionChanged($user->id, 'rol: operador -> administrador');
```

### Señal de actividad

Como mucho una cada 30 minutos por persona, navegador y red. Antes de encenderla, el aviso de privacidad debe mencionarla. Cuentan las sesiones con cookie; los tokens de API solo si su nombre o habilidad está en `collectors.heartbeat.token_names` / `token_abilities`. Agregue a `collectors.heartbeat.ignore` las rutas que se refrescan solas o que no deben dejar rastro.

### Escaneos e inyecciones

Se manda `suspicious_request` cuando ninguna ruta coincide y la dirección es de escáner (`/.env`, `/.git/`, `/.aws/`, WordPress, phpunit, phpMyAdmin, cualquier `.php`), o cuando la ruta o la query traen un intento evidente (`..` en la ruta, `union select`, `<script`, `${jndi:`). Un 404 o un error de validación normales no cuentan. Solo viajan la red, el estado y la plantilla de la ruta (o el nombre de lo que se buscaba).

Si nginx entrega los `.php` a PHP-FPM sin comprobar que existan, los inexistentes no llegan a Laravel: añada `try_files $uri /index.php?$query_string;` al `location ~ \.php$`.

Requiere un Argos que conozca `suspicious_request`: actualice el servidor antes que el paquete.

## Métricas propias

```php
use Argos\Laravel\Facades\Argos;

Argos::count('pedidos.creados');                          // suma; el valor por omisión es 1
Argos::gauge('cola.pendientes', 12, ['cola' => 'correo']); // se queda con el último valor
Argos::timing('pdf.generar', $milisegundos);              // pdf.generar.count, .p50 y .p95 (ms)
```

PHP-FPM no conserva memoria entre peticiones, así que lo acumulado sale al terminar cada petición, trabajo o comando
(un envío más a `/ingest/metrics` por cada uno que reporte algo). Un comando que no termina envía además cada 60
segundos, al siguiente dato que reporte.

- `count` es exacto: Argos suma lo de todas las peticiones.
- `gauge` es el último valor de cada petición; Argos promedia los que lleguen en el mismo tramo de 5 minutos.
- `.p50` y `.p95` se calculan **solo con las llamadas de esa petición o trabajo**, no de todo el tráfico. Con una
  sola llamada ambos valen lo que tardó. Lo que Argos dibuja es el promedio de esos percentiles (y su mínimo y
  máximo), sin ponderar por número de llamadas: no es el percentil 95 del sistema. La latencia por ruta ya viene en
  la señal de rendimiento.

El nombre empieza con letra y solo lleva letras ASCII, números, `_`, `.`, `-` y `/` (hasta 120; en `timing`, 114).
Las etiquetas son un arreglo asociativo de texto, número o booleano, hasta 8; úsalas con pocos valores posibles, nunca
ids ni correos. Se guardan hasta 100 series distintas (nombre y etiquetas) por petición o trabajo
(`collectors.metrics.max_series`); lo que sobra o no cumple se descarta. Argos además limita las series por sistema.

Requiere Argos con `/ingest/metrics`.

## Trazas entre servicios

Cada petición y trabajo en cola tiene un `traceId` (W3C), aunque las trazas estén apagadas. Si la petición entrante trae un `traceparent` válido se continúa; las llamadas hechas con el cliente `Http` de Laravel lo llevan puesto (sin reemplazar uno que ya venga), y errores y logs incluyen `traceId`. El paquete debe estar encendido (`ARGOS_URL` y `ARGOS_INGEST_TOKEN`).

Las trazas se envían con `ARGOS_TRACES=true`: siempre las peticiones fallidas y las lentas (`ARGOS_TRACES_SLOW_MS`, 500) y del resto la fracción `ARGOS_TRACES_SAMPLE_RATE` (0.05, en pasos de 0.01), decidida a partir del `traceId` para que todos los servicios coincidan.

No se propaga en clientes HTTP propios (Guzzle directo, cURL, SDKs). Los trabajos en cola empiezan una traza nueva y no envían spans.

## Operación

- Lo que Argos no recibe se guarda una hora (hasta 100 mensajes) y se reintenta con `argos:flush` o con el siguiente envío que sí funcione. Si Argos lo recibió pero tardó en contestar, el reintento puede contarlo dos veces.
- El envío ocurre **después** de entregar la respuesta (con PHP-FPM). Con mod_php o `artisan serve` el cliente puede notar la espera, limitada por los timeouts y el circuito (5 fallos, 5 minutos de pausa).
- En plataformas que limitan la CPU fuera de la petición, ese envío puede retrasarse.
- Con varias instancias use una caché compartida (Redis); con `file` cada instancia acumula lo suyo y el receptor se queda con el último resumen de cada hora.
- El scheduler es opcional: sin él, los eventos pendientes de reintento y la última hora de rendimiento esperan o caducan (1 y 2 horas).
- En Cloud Run la IP del visitante se toma de la última entrada de `X-Forwarded-For` (la agrega Google), sin tocar los proxies de confianza. Si no es una IP pública, el evento de seguridad no se envía. Con un balanceador o CDN delante, ajuste `ARGOS_CLIENT_IP_HOPS`: con un valor de menos se reportaría la IP del balanceador y con uno de más, una que el visitante puede falsificar.
- Fuera de Cloud Run, detrás de un proxy, configure los proxies de confianza de Laravel; si no, la IP reportada es la del proxy.
- Si la aplicación detiene el reporte de una excepción (`return false` en un `reportable`, o un método `report()` en la excepción), Argos tampoco la recibe.

## Agregar un colector

Un colector es una señal. Implemente `Argos\Laravel\Contracts\Collector` y, según haga falta, `ObservesRequests` (inicio y fin de cada petición) o `Flushes` (acumula y entrega con `argos:flush`).

```php
use Argos\Laravel\Argos;
use Argos\Laravel\Contracts\Collector;
use Illuminate\Queue\Events\JobFailed;

final class FailedJobsCollector implements Collector
{
    public function register(Argos $argos, array $options): void
    {
        $argos->app()['events']->listen(JobFailed::class, function (JobFailed $e) use ($argos): void {
            $argos->safely(fn () => $argos->send('errors', [
                'level' => 'warning',
                'message' => 'Job failed: '.$e->job->resolveName(),
                'platform' => 'laravel',
            ]));
        });
    }
}
```

Actívelo en `config/argos.php`:

```php
'collectors' => [
    'failed_jobs' => ['class' => FailedJobsCollector::class, 'enabled' => true],
],
```

Para todos los sistemas, inclúyalo en el paquete (`src/Laravel/Collectors` y `config/argos.php`). Reglas: nunca lanzar, no bloquear la petición y mandar solo campos que Argos declare (rechaza campos desconocidos con `400`). Una señal con un endpoint nuevo necesita primero el soporte en Argos.

El núcleo (`src/Core`: transporte, circuito, sanitizado, payloads y acumulados) no depende de Laravel.

La versión del SDK viaja solo en cabeceras: `User-Agent: argos-laravel/<versión>` y `X-Argos-Sdk: t3zcadev/argos-laravel; version=<versión>`.

## Migrar desde un emisor copiado a mano

Mientras existan `App\Services\Argos\ArgosClient`, `App\Support\Argos\ArgosClient` o `App\Support\Argos`, **el paquete solo manda trazas, tareas programadas y métricas propias** (lo demás lo sigue mandando ese emisor) para no reportar dos veces. Así se pueden
sumar las trazas sin tocar lo que ya funciona: instala el paquete y define `ARGOS_TRACES=true`. Para reemplazar el
emisor, en un mismo cambio:

1. `composer require` del paquete.
2. Borrar el emisor: servicios o `Support/Argos`, middleware, job de envío, provider, comandos `argos:*`, `config/argos.php` y sus pruebas.
3. Quitar sus referencias: provider en `config/app.php` o `bootstrap/providers.php`, middleware en `Http/Kernel.php` o `bootstrap/app.php`, el reporte en `Exceptions/Handler.php` o `withExceptions`, y las líneas `argos:flush-*` del scheduler.
4. Si había listas propias (rutas ignoradas de la señal de actividad, nombres de token) o el id de usuario no era el de la sesión, pasarlos a la configuración publicada o a `ARGOS_USER_ID_ATTRIBUTE`.
5. `composer dump-autoload && php artisan config:clear && php artisan argos:test`.

Las variables `ARGOS_URL` y `ARGOS_INGEST_TOKEN` no cambian. Revise las demás contra la tabla. Si tiene otro emisor con otro nombre de clase, agréguelo a `legacy_classes`.

## Desarrollo

```bash
composer update
composer test
```

Para otra versión de Laravel: `composer require --dev orchestra/testbench:^7 --no-update && composer update` (7 = Laravel 9 ... 11 = Laravel 13).

## Licencia

[MPL-2.0](LICENSE).

## Versión del servidor

Desde la 0.4 el rendimiento incluye la duración máxima (`maxMs`) y las muestras reales (`sampleCount`). Argos rechaza campos que no conoce: actualiza el servidor antes que el paquete.
