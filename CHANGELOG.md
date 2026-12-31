# Cambios

## 0.8.5 - 2026-12-30

- Se quita el registro temporal de diagnóstico que quedó en la 0.8.4 al recibir el evento `Failed`.

## 0.8.3 - 2026-12-30

- `securityEvent()` deja rastro en el log de depuración también cuando el SDK está inactivo (antes se perdía en silencio, a diferencia de `suspicious_request`, que no pasa por esa comprobación).

## 0.8.2 - 2026-12-30

- `securityEvent()` también deja rastro en el log de depuración cuando se descarta por no haber una petición HTTP activa en ese momento (antes se perdía en silencio igual que el caso de la IP).

## 0.8.1 - 2026-12-30

- Cuando un evento de seguridad se descarta por no tener IP pública, o cuando algo del paquete falla y queda en silencio (nunca rompe la aplicación), ahora queda un registro en el log de depuración de la aplicación. Antes no quedaba ningún rastro.

## 0.8.0 - 2026-12-30

- En Cloud Run, los eventos de seguridad llevan la IP del visitante aunque la aplicación no confíe en el proxy (última entrada de `X-Forwarded-For`, `ARGOS_CLIENT_IP_HOPS`). Sin una IP pública el evento no se envía.
- `suspicious_request`: escaneos (rutas que la aplicación no tiene) e intentos de inyección en ruta o query, con tope por minuto. `ARGOS_SECURITY_SUSPICIOUS=false` lo apaga. Requiere que Argos conozca el tipo: actualiza el servidor antes que el paquete.

## 0.7.0 - 2026-12-27

- Métricas propias: `Argos::count()`, `gauge()` y `timing()`, enviadas al terminar la petición, el trabajo o el comando a `/ingest/metrics`. `ARGOS_METRICS=false` las apaga.
- Si la cola de reintento se llena, las métricas más antiguas se descartan antes que errores y logs.

## 0.6.0 - 2026-12-27

- Propagación W3C `traceparent`: cada petición y trabajo tiene `traceId`; se continúa el de la petición entrante y se añade a las llamadas del cliente Http de Laravel.
- Errores y logs llevan `traceId` (los logs también `spanId`). Requiere que Argos acepte `traceId` en `/ingest/errors`: actualiza el servidor antes que el paquete.
- El muestreo de trazas depende del `traceId` (igual en todos los servicios), con resolución de 1 %.
