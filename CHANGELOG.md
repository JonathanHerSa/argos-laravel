# Cambios

## 0.7.0 - 2026-12-27

- Métricas propias: `Argos::count()`, `gauge()` y `timing()`, enviadas al terminar la petición, el trabajo o el comando a `/ingest/metrics`. `ARGOS_METRICS=false` las apaga.
- Si la cola de reintento se llena, las métricas más antiguas se descartan antes que errores y logs.

## 0.6.0 - 2026-12-27

- Propagación W3C `traceparent`: cada petición y trabajo tiene `traceId`; se continúa el de la petición entrante y se añade a las llamadas del cliente Http de Laravel.
- Errores y logs llevan `traceId` (los logs también `spanId`). Requiere que Argos acepte `traceId` en `/ingest/errors`: actualiza el servidor antes que el paquete.
- El muestreo de trazas depende del `traceId` (igual en todos los servicios), con resolución de 1 %.
