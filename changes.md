# changes.md — refactor/unify-cross-app

Registro de cambios funcionales (no puramente estructurales) introducidos al
adoptar los paquetes compartidos 0.16.0 de maya_platform. Formato según §7 de
`maya_platform/PLAN-UNIFY-CROSS-APP.md`. Los refactors que preservan
comportamiento (JwtSubject, RegistersFdwBootstrap, CommonMiddleware con
`trustProxies => false`, borrado de duplicados FdwTeardown/GenerateSeedersFromDatabase)
NO se registran aquí salvo nota explícita.

---

## [FASE 2.4] Render JSON uniforme de excepciones en rutas api/*

- **Fecha**: 2026-06-12
- **Severidad**: HIGH
- **Qué cambió**: antes → render por defecto de Laravel (HTML o JSON según
  `Accept`, formato variable por tipo de excepción, mensajes 500 crudos con
  `debug=true`). Después → `Maya\Http\Exceptions\JsonExceptionRenderer`
  (shared-http-laravel): toda excepción en `api/*` o request `expectsJson()`
  devuelve `{"message": "..."}` (+ `{"errors": {...}}` en 422 de validación),
  con mapa de status uniforme (401/403/404/405/422/429/5xx) y mensajes 500
  genéricos en producción (no-debug).
- **Por qué**: unificación cross-app del contrato de errores (audit/dashboard/dms
  carecían de render uniforme; authz/logs ya lo tenían a mano).
- **Endpoint(s) afectado(s)**: todos los `api/v1/*` cuando lanzan excepción.
- **Impacto en cliente**: observable sí — cuerpos de error antes heterogéneos
  ahora siempre `{"message"}`; los 500 en producción dejan de filtrar el mensaje
  interno de la excepción.
- **Decidido por**: plan unify-cross-app (cambio previsto nº 2 de §7), agente dashboard.

## [FASE 2.5] Consumidor `notifications:consume` adopta la política robusta de errores

- **Fecha**: 2026-06-12
- **Severidad**: MEDIUM
- **Qué cambió**: antes → catch-all `\Throwable` con `report()` + ACK (todo
  mensaje se descartaba tras el primer fallo, incluidos fallos de BD).
  Después → `Maya\Messaging\Console\ConsumeQueueCommand` (shared-messaging-laravel,
  política derivada de maya_logs):
  - `UnrecoverableIngestionException` → warning + ACK/drop (payload inválido).
  - `QueryException` → log error + **NACK/retry** (fallo de infraestructura:
    el broker reintenta tras el delay configurado — antes se perdía el mensaje).
  - Otro `\Throwable` → log error + `report()` + ACK/drop (igual que antes).
- **Por qué**: unificación de los consumidores AMQP de las 3 apps worker en la
  política más robusta (cambio previsto nº 5 de §7, aplicado aquí a dashboard).
- **Endpoint(s) afectado(s)**: worker `notifications:consume` (cola
  `notifications.ingest`) — sin endpoint HTTP.
- **Impacto en cliente**: indirecto — notificaciones que antes se perdían ante
  caídas transitorias de Postgres ahora se reintentan y acaban entregándose.
  Riesgo: un `QueryException` permanente (p. ej. migración pendiente) provoca
  redelivery continuo en lugar de descarte silencioso.
- **Decidido por**: plan unify-cross-app, agente dashboard.

## [FASE 2.6] Búsqueda accent-insensitive (+escape de comodines) en listados con filtro `search`

- **Fecha**: 2026-06-12
- **Severidad**: MEDIUM
- **Qué cambió**: antes → `ilike '%term%'` literal: «María» NO encontraba
  «Maria» (y viceversa) y los caracteres `%`/`_` del término actuaban como
  comodines SQL. Después → `Maya\Search\AccentFold` (shared-http-laravel) vía
  helper local `App\Support\Search\AccentSearch`: folding de acentos/ligaduras
  en ambos lados (término y columna, `translate(lower(...))` en pgsql) y
  `%`/`_`/`\` escapados como literales.
- **Por qué**: unificación del comportamiento de búsqueda con maya_dms (origen
  del folding) — cambio previsto nº 1 de §7.
- **Endpoint(s) afectado(s)**:
  - `GET /api/v1/users/{user}/applications` (search en name/description)
  - `GET /api/v1/panel-alerts` (search en text)
  - `GET /api/v1/notifications` (search en title/body/title_key/body_key/params)
  - `GET /api/v1/notification-definitions` (search en label/key/source_app)
  - `GET /api/v1/notification-rules` (search en name/evaluator_key/source_app)
- **Impacto en cliente**: observable sí — los listados devuelven más resultados
  para términos con/sin acentos; búsquedas que abusaban de `%`/`_` como comodín
  dejan de funcionar como tal.
- **Decidido por**: plan unify-cross-app, agente dashboard.

## [FASE 2.3] Nota: HTTPS forzado en production/staging (RegistersFdwBootstrap)

- **Fecha**: 2026-06-12
- **Severidad**: LOW
- **Qué cambió**: antes → dashboard no llamaba a `URL::forceScheme('https')`.
  Después → `RegistersFdwBootstrap::register()` lo activa automáticamente
  cuando `APP_ENV` es `production` o `staging` (comportamiento integrado del
  helper, no desactivable por opción).
- **Por qué**: efecto colateral de adoptar el bootstrap compartido; detrás de
  Traefik con TLS terminado es el comportamiento deseado.
- **Endpoint(s) afectado(s)**: generación de URLs absolutas (links de
  paginación, redirects) en production/staging.
- **Impacto en cliente**: no observable en local/testing; en producción las
  URLs generadas pasan a `https://` (ya lo eran vía proxy).
- **Decidido por**: agente dashboard (anotado por transparencia).

## [F3.2] Navegación a "Mi perfil" — regresión RESUELTA con `onProfileNavigate`
- **Fecha**: 2026-06-12
- **Severidad**: MEDIUM (resuelta)
- **Qué cambió**: la migración al shell pasó "Mi perfil" de `navigate('/profile', { state: buildBackState(location) })` (SPA, con back-state) a `window.location.assign(dashboardUrl + '/profile')` (recarga completa). Ahora `MayaAppShell` expone la prop opcional `onProfileNavigate` (espejo de `onNotificationNavigate`); el dashboard la cablea con `navigate('/profile', { state: buildBackState(location) })`, restaurando la navegación SPA y el botón Volver. El fallback a recarga completa se mantiene para apps que no pasen la prop (retrocompatible).
- **Por qué**: cerrar la regresión UX introducida en F3.2 sin acoplar el shell a react-router.
- **Endpoint(s)/pantalla(s) afectados**: enlace "Mi perfil" del menú de usuario.
- **Impacto en cliente**: restaura la UX previa a la migración.
- **Dependencia**: requiere publicar maya_platform ≥0.16 con la nueva prop (mismo gating que el resto de la adopción 0.16).
- **Decidido por**: usuario (decisión post-informe F6).

## [V2.dashboard] BaseAuditObserver abstracto — dedup de 3 observers de auditoría

- **Fecha**: 2026-06-13
- **Severidad**: LOW (refactor interno, sin cambio de comportamiento)
- **Qué cambió**: Se extrajo la lógica común (~95% idéntica) de `NotificationObserver`, `UserFavoriteApplicationObserver` y `UserDashboardLayoutObserver` a una clase abstracta `app/Observers/BaseAuditObserver.php` (ctor con `AuditPublisher`, `created/updated/deleted` con `DB::afterCommit`, `publish()` privado con `Auth::id() ?? 'system'` y `APPLICATION_SLUG = 'maya-dashboard'`). Las 3 subclases ahora solo declaran `entityType()`. `PanelAlertObserver` NO se incluye (diverge: JwtSubject, ip/userAgent, re-notificación).
- **Por qué**: eliminar duplicación verbatim manteniendo idéntico el evento de auditoría emitido.
- **Endpoint(s)/pantalla(s) afectados**: ninguno directo — los observers se disparan en CRUD de Notification/UserFavoriteApplication/UserDashboardLayout; el payload de auditoría publicado al bus es byte-idéntico.
- **Impacto en cliente**: ninguno (sin pérdida de funcionalidad).

## [V2.dashboard] ApplicationRepository::withFavoriteFlag — dedup del JOIN de favoritos

- **Fecha**: 2026-06-13
- **Severidad**: LOW (refactor interno, sin cambio de SQL emitido)
- **Qué cambió**: El bloque `leftJoin('user_favorite_applications', …) + select('applications.*') + selectRaw('… IS NOT NULL as is_favorite')`, duplicado verbatim en `paginateActiveWithFilters` y `activeWithFavoriteFlagQuery`, se extrajo a un privado `withFavoriteFlag(Builder $q, string $userId): Builder`. Se preserva LITERAL el `selectRaw('user_favorite_applications.application_id IS NOT NULL as is_favorite')` (columna cruda consumida como `(bool)($m->is_favorite ?? false)` en `ApplicationDto.php`).
- **Por qué**: una sola fuente de verdad para la proyección de la flag de favorito.
- **Endpoint(s)/pantalla(s) afectados**: `GET /api/v1/applications` (listado con flag de favorito). SQL resultante idéntico.
- **Impacto en cliente**: ninguno.

## [V2.dashboard] MessagingConfig::appSlug() — elimina helper privado duplicado

- **Fecha**: 2026-06-13
- **Severidad**: LOW (refactor interno)
- **Qué cambió**: El privado idéntico `messagingAppSlug() => (string) config('messaging.app')` en `PanelAlertNotificationService` y `NotificationIngestionService` se reemplazó por la llamada estática del vendor `\Maya\Messaging\Support\MessagingConfig::appSlug()` (shared-messaging-laravel) y se eliminaron ambos privados.
- **Por qué**: reutilizar el accessor compartido del paquete en vez de re-declararlo por servicio.
- **Endpoint(s)/pantalla(s) afectados**: ingestión AMQP de notificaciones y notificación de panel-alerts (worker). Valor devuelto idéntico (mismo `config('messaging.app')`).
- **Impacto en cliente**: ninguno.

## [V2.dashboard] lib/dateUtils.formatYmd — dedup del formateador YYYY-MM-DD

- **Fecha**: 2026-06-13
- **Severidad**: LOW (refactor interno, sin cambio de comportamiento)
- **Qué cambió**: Se creó `frontend/src/lib/dateUtils.ts` con `formatYmd(date): string` (YYYY-MM-DD en hora local: `getFullYear` + `getMonth()+1` padStart + `getDate` padStart). Se eliminaron las copias `toDateString`/`toYmd` en `useDailyFichajes.ts`, `bookingsApi.ts`, `pairEntries.ts`, `useFichajeAlerts.ts` y `DailyFichajesWidget.tsx`, todas reapuntadas a `formatYmd`.
- **Por qué**: una sola fuente del formateo de fecha local; el helper estaba duplicado verbatim en 5 sitios.
- **Endpoint(s)/pantalla(s) afectados**: widget de fichaje diario, calendario de bookings, alertas de fichaje. Mismo string de fecha producido.
- **Impacto en cliente**: ninguno.

## [V2.dashboard] hooks/useDebounce — dedup del patrón manual setTimeout/clearTimeout

- **Fecha**: 2026-06-13
- **Severidad**: LOW (refactor interno; comportamiento de debounce preservado, 400ms)
- **Qué cambió**: Se creó `frontend/src/hooks/useDebounce.ts` (callback debounced estable con `.cancel()` y limpieza automática al desmontar). Se reemplazó el patrón manual `useRef<setTimeout> + clearTimeout + setTimeout` en 5 sitios: `SystemNotificationsTab.tsx`, `ScheduledRulesTab.tsx`, `ApplicationsListPage.tsx`, `PanelAlertsPage.tsx`, `NotificationsPage.tsx`. En `NotificationsPage` el `clearFilters` ahora llama `debouncedSetSearch.cancel()` (equivalente al `clearTimeout` previo) y se eliminó el `useEffect` de limpieza manual (lo cubre el hook).
- **Por qué**: eliminar la repetición del patrón de debounce y centralizar la cancelación/limpieza.
- **Endpoint(s)/pantalla(s) afectados**: cajas de búsqueda server-side de notificaciones, reglas programadas, panel-alerts y aplicaciones. Mismo retardo (400ms) y misma propagación del término.
- **Impacto en cliente**: ninguno (comportamiento idéntico).

## [V2.dashboard] applicationsApi — unificación del doble-fetch (getApplicationsData + listApplications)

- **Fecha**: 2026-06-13
- **Severidad**: MEDIUM (cambio de API interna del módulo + forma de retorno unificada)
- **Qué cambió**: `getApplicationsData(userId, _token?)` (retorno `{ applications, meta }`, sin query string, `_token` ignorado) y `listApplications(userId, params)` (retorno `{ data, meta }`) golpeaban el MISMO endpoint `GET /dashboard/user/{id}/applications`. Se unificaron en una sola función `listApplications(userId, params = {})` con `params` OPCIONAL y forma de retorno estándar `{ data, meta }`. Sin params no añade query string (idéntico al fetch previo del widget; `buildQueryString` con todo undefined devuelve `''`). Consumidor `useApplicationsData` actualizado (`res.applications` → `res.data`; la query sigue gateada por `!!token`). Tests `applicationsApi.test.ts` y `useApplicationsData.test.ts` reescritos al nuevo nombre/forma (+ test nuevo de query string con filtros).
- **Por qué**: eliminar dos funciones casi idénticas con shapes de retorno divergentes contra el mismo endpoint.
- **Endpoint(s)/pantalla(s) afectados**: `GET /dashboard/user/{id}/applications` — widget de aplicaciones (favoritos, sin filtros) y página de listado (server-side con filtros). URL emitida idéntica en ambos casos.
- **Impacto en cliente**: ninguno funcional; la forma de respuesta del módulo se homogeneiza a `{ data, meta }`.

## [2026-12] Correcciones de alertas, avisos, perfil y fichajes

- **Fecha**: 2026-12-28
- **Severidad**: HIGH
- **Qué cambia para quien llama a la API**:
  - `POST|PUT /panel-alerts` y `/notification-rules`: un cron que no se entiende o que no se cumple
    nunca da 422. Una alerta que se repite necesita `duration_minutes` o `visible_until`. Elegir un
    grupo sin `notify_all` acota la audiencia; antes iba a todos. Si no se puede consultar el contexto
    académico, 503 (antes, 422). `params: null` en una regla da 422 (antes, 500), y cada condición
    necesita un valor que sirva a su operador.
  - `PUT /panel-alerts/{id}`: se puede reenviar la fecha de inicio de una alerta ya empezada; `text`
    suelto conserva los demás idiomas; guardar sin cambios no vuelve a avisar.
  - `POST /notifications/fire-sample`: pide `dashboard.panel_alerts.update` y un tipo del catálogo.
  - `GET /notifications?scope=dashboard`: devuelve los avisos comunes a quien tiene
    `dashboard.panel_alerts.index`.
  - `GET /me`: añade `employee_status` (`ok | unavailable`).
  - `PATCH /me/employee`: el IBAN se valida por país y dígitos de control; vaciar un campo lo vacía.
  - `POST .../attendances`: ignora `source`; código `unconfirmed` (503) si Odoo registra el fichaje
    pero su respuesta no se entiende.
  - `POST .../favorites`: 404 si la aplicación no está activa o el usuario no la puede ver.
  - `PUT .../dashboard-layout`: admite un panel vacío, con 50 widgets como mucho.
  - `GET /health/ready`: 503 si Redis no responde.
- **Auditoría**: fechas en ISO 8601 y JSON decodificado en los dos lados de cada cambio; `notified` y
  `renotified` llevan `attempted_count` en vez de `recipient_count`; eventos nuevos para tipos de
  aviso, reglas, favoritos, datos de empleado (solo qué campo) y «marcar todas como leídas».
- **Base de datos**: columna nueva `panel_alerts.schedule_changed_at`.

## [2026-12] Seguridad de alertas, avisos, reglas y fichajes

- **Fecha**: 2026-12-28
- **Severidad**: HIGH
- **Qué cambia para quien llama a la API**:
  - `/notification-rules`: pide `dashboard.panel_alert_rules.*` en vez de `dashboard.panel_alerts.*`.
    `conditions` y `params.recipient_column` solo admiten las tablas, campos y columnas de
    `NotificationConditionCatalog`, los que ofrece el formulario; `params.max_rows`, de 1 a 1000. Fuera
    de eso, 422.
  - `GET /panel-alerts/active`: solo `id`, `text`, `default_locale`, `translations`, `severity`,
    `action_label`, `action_url`, `visible_from` y `visible_until`.
  - `POST|PUT /panel-alerts`: 5000 caracteres por idioma, 10 idiomas y enlace `http` o `https`.
  - `POST .../favorites`: 404 también si la aplicación no existe (antes, 422).
  - `GET .../attendances` y `.../bookings`: 422 con una fecha anterior a 1900.
  - `POST .../attendances` y `.../check-out`: `unconfirmed` en vez de `unavailable` si Odoo no contesta a
    tiempo, corta la conexión o da un 5xx.
- **Mensajes de `notifications.ingest`**: un tipo del catálogo solo lo envía su aplicación (`dms` vale por
  `maya-dms`); un enlace que no es una ruta ni `http(s)` se quita; un `message_id` ya recibido no cambia el
  aviso; con destinatario, el aviso solo se emite por su canal, sea cual sea `scope`.
- **Reverb**: nadie más que el servidor emite; 60 mensajes por minuto y conexión, y cada conexión dura como
  mucho 15 minutos (`REVERB_MAX_CONNECTION_SECONDS`).
- **Auditoría**: el autor sale del token, y cada cambio lleva dirección y navegador.
