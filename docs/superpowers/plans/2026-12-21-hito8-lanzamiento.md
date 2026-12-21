# Hito 8: lanzamiento — plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** aviso de errores propio (registro agrupado, email por SMTP, panel de plataforma, vigilancia del scheduler) y la web desplegable en Dokploy con configuración en ejecución. Sin servicios externos.

**Architecture:** la API registra los errores en `error_reports` con `ErrorReporter` y avisa por email síncrono con límites; la web envía los suyos a `POST /client-errors`; la web pasa de variables `NEXT_PUBLIC_*` incrustadas al compilar a una configuración leída al arrancar (servidor: `process.env`; navegador: `window.__GESFAR_ENV__` inyectado con nonce) y se empaqueta en una imagen `standalone` publicada por `docker.yml`; Dokploy la despliega con su propio compose (`ops/dokploy/gestor/`).

**Tech Stack:** Laravel 12 / PHP 8.4, Pest; Next.js 16, Vitest, pnpm 11; Docker, GitHub Actions; sin servicios externos.

**Spec:** `docs/superpowers/specs/2026-12-21-gesfar-hito8-lanzamiento-design.md` (manda sobre este plan).

## Global Constraints

- Reglas de `CLAUDE.md` (raíz): textos al usuario en español, código en inglés, commits convencionales en español con `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- **Variable nueva de la API**: en `api/.env.example`, en el ancla `x-api-environment` de `ops/dokploy/compose.production.yml` y `compose.staging.yml`, en `production.env.example`/`staging.env.example` y en `instalacion-produccion.md`; `ops/dokploy/check-env.sh` debe pasar.
- **Ningún servicio externo nuevo** (decisión del usuario). Los errores nunca guardan ni envían emails, nombres, IP, tokens, cookies, cuerpos de petición ni cadenas de consulta. Sin `ERROR_ALERT_EMAIL` no se envía ningún email.
- La CSP nunca lleva `'unsafe-inline'` en `script-src`; todo origen nuevo va en `buildCsp` y `headers.test.ts`.
- Pruebas de infraestructura solo con contenedores desechables; nunca contra la base `gesfar` de desarrollo.
- Nunca ejecutar `migrate:fresh`/`db:wipe`/seeders contra la base `gesfar`. Las pruebas de la API usan `gesfar_test`: `php -d memory_limit=1G vendor/bin/pest` (la suite completa tarda ~150 s).
- Web: `pnpm lint && pnpm typecheck && pnpm test && pnpm build` y `pnpm format:check` deben pasar. React Compiler: nada de `setState` síncrono en efectos.

## Review Focus

1. Un error de la API dentro de una petición con cuerpo (contraseña, firma en base64, HTML de incidencias) no debe guardarse ni enviarse con ese cuerpo.
2. La ruta de una invitación pública (`/invitacion-centro/<token>`, `center-invitations/<token>`) nunca se guarda con el token.
6. Un bucle de errores (cientos por minuto) no debe mandar cientos de emails ni tumbar la respuesta: límites por huella (15 min) y global (20/h); el reporter nunca lanza.
3. Una imagen de la web construida sin ninguna variable debe arrancar en local con los valores por defecto y negarse a arrancar en producción sin `API_URL`.
4. Cambiar `API_URL` en el contenedor (sin reconstruir) debe cambiar la API usada por el navegador, por next-auth y por la CSP.
5. Los compose de `gestor` no reciben ninguna credencial de la API.

---

### Task 1: registro y aviso de errores en la API

**Files:**
- Create: migración `error_reports`, `api/app/Models/ErrorReport.php`, `api/app/Services/Monitoring/ErrorReporter.php`, `api/app/Mail/ErrorAlertMail.php` (+ vista Blade en `resources/views/mail/`), `api/config/gesfar/monitoring.php`, comando `gesfar:prune-error-reports`, `api/tests/Feature/Monitoring/ErrorReporterTest.php`, `api/tests/Feature/Monitoring/PruneErrorReportsTest.php`.
- Modify: `api/bootstrap/app.php` (`withExceptions`: enganchar `ErrorReporter::capture` en `report`, y no reportar `ApiException` < 500), `api/routes/console.php` (limpieza diaria), `api/Dockerfile` (`ARG GIT_SHA` → `ENV APP_RELEASE=$GIT_SHA`), `api/.env.example` (`ERROR_ALERT_EMAIL=`, `APP_RELEASE=`), ancla `x-api-environment` de `ops/dokploy/compose.production.yml` y `compose.staging.yml` (`ERROR_ALERT_EMAIL: ${ERROR_ALERT_EMAIL:?}` en producción, `${ERROR_ALERT_EMAIL:-}` en staging), `ops/dokploy/production.env.example`/`staging.env.example`, `ops/dokploy/check-env.sh` (lista explícita y comentada de variables que pone la imagen, como `APP_RELEASE`, que no van en el compose), tabla de variables de `docs/superpowers/runbooks/instalacion-produccion.md`, `CLAUDE.md` no (task 6).

**Requisitos:** spec §3.1, §3.2 y §5 al pie de la letra (columnas, huella, límites 15 min por huella y 20/h global con su email único, envío síncrono con `Mail::send` y nunca en cola, reabrir resueltos, nunca lanzar, sin datos personales, `[token]` en rutas de invitación, limpieza de 90 días). La configuración (`alert_email`, `per_fingerprint_minutes` 15, `global_per_hour` 20, `retention_days` 90) en `config/gesfar/monitoring.php`. Los contadores de los límites en la caché de archivos local (`Cache::store('file')`), que funciona aunque la base caiga; el registro en la base con `upsert`/consulta atómica (`occurrences = occurrences + 1`). El mailer real es el SMTP de la aplicación; en las pruebas `Mail::fake()`.
- Pruebas (spec §6, parte del registro y los emails): un 500 provocado en una ruta de prueba con cuerpo `{"password":"x"}`, cookie y `Authorization` se registra sin esos datos y con `tenant_id`/`user_id`/`method`/`path`/`release`; 422, 404, 401, 403, 429 y `ApiException` 409 no se registran; repeticiones suman y respetan los 15 minutos (`travel`); el límite global; un resuelto que vuelve se reabre y avisa; sin `ERROR_ALERT_EMAIL` no hay email; si `ErrorReporter` falla por dentro (base caída simulada) la respuesta sigue siendo el 500 normal y sale el email sin agrupar; el comando de limpieza.
- `error_reports` no es tabla de cliente: no lleva columna `tenant_id` (el id va en `last_context`), así que no entra en `TENANT_TABLES`, purgadores ni exportación.

- [ ] Pruebas primero, implementar, suite completa (`php -d memory_limit=1G vendor/bin/pest`), Pint, Larastan, `ops/dokploy/check-env.sh`; commit `feat(api): registro y aviso por email de errores`.

### Task 2: errores de la web, panel de plataforma y vigilancia del scheduler (API)

**Files:**
- Create: `api/app/Http/Controllers/ClientErrorController.php` + FormRequest, `api/app/Http/Controllers/Platform/ErrorReportController.php` + Resource, pruebas en `api/tests/Feature/Monitoring/`.
- Modify: `api/routes/api.php`, `api/app/Providers/AppServiceProvider.php` (limitador `client-errors` 10/min por IP), `api/tests/Feature/Security/RouteAuditTest.php` (`PUBLIC_API_ROUTES`), `api/routes/console.php` (marca `scheduler:heartbeat` cada minuto), `api/app/Http/Controllers/HealthController.php`, `api/.env.example` + compose + plantillas + guía (`SCHEDULER_HEARTBEAT_CHECK`: `true` en los dos compose, `false` en `.env.example`).

**Requisitos:** spec §3.3, §3.4 y §3.5. `POST /api/client-errors` usa `ErrorReporter::captureClient` (Task 1); con token de Sanctum válido en `Authorization` toma `user_id`/`tenant_id` (sin exigirlo y sin fallar con uno inválido). Endpoints de plataforma en el grupo `platform` (Super-administrador), listados con `ListQuery`/`ApiResponse::paginated()` según `CLAUDE.md`, `PATCH` con `resolved` booleano (resolver pone `resolved_at`, reabrir lo vacía). `/up`: con `SCHEDULER_HEARTBEAT_CHECK` activa y la marca vieja (> 10 min), o ausente cuando la API lleva > 10 min respondiendo a `/up` (marca `health:first_seen` en caché), avisa por `ErrorReporter` con huella fija y añade `"scheduler": "stale"`; el estado HTTP no cambia por esto. Con la marca al día, `"scheduler": "ok"`; sin la comprobación activa, el JSON no cambia (`{"status":"up"}`).
- Pruebas: spec §6 (parte de estos endpoints y `/up`), aislamiento (un usuario de cliente recibe 403/404 en los de plataforma), `RouteAuditTest`.

- [ ] Pruebas primero, implementar, suite completa, Pint, Larastan, `check-env.sh`; commit `feat(api): errores de la web, panel de errores de plataforma y vigilancia del scheduler`.

### Task 3: configuración de la web en ejecución

**Files:**
- Modify: `web/src/lib/api/url.ts` (→ `apiUrl()`), `web/src/lib/api/client.ts`, `web/src/lib/auth/options.ts`, `web/src/lib/auth/refreshAccount.ts`, `web/src/proxy.ts`, `web/src/lib/security/headers.ts` (quitar `requireApiUrl` del build; nueva validación de arranque), `web/next.config.ts` (`output: 'standalone'`, sin `requireApiUrl`), `web/src/features/captcha/CaptchaField.tsx`, `web/src/app/layout.tsx`, `web/.env.example` si existe, pruebas afectadas.
- Create: `web/src/lib/runtimeEnv.ts` (+ prueba), `web/src/components/RuntimeEnvScript.tsx` (o equivalente dentro del layout), `web/src/instrumentation.ts` (validación de arranque; `onRequestError` llega en el task 4).

**Requisitos (spec §4.2):**
- `runtimeEnv.ts` exporta `publicEnv(): PublicEnv` (`{ apiUrl, turnstileSiteKey, release }`): en servidor lee `process.env.API_URL`, `TURNSTILE_SITE_KEY`, `APP_RELEASE`; en navegador lee `window.__GESFAR_ENV__`. Valores por defecto de local: `http://localhost:8001/api` y la clave de pruebas de Turnstile que ya usa `CaptchaField`. `apiUrl()` = `publicEnv().apiUrl`.
- El layout raíz (servidor) pinta `<script nonce={nonce}>window.__GESFAR_ENV__=…</script>` antes de los proveedores, con `JSON.stringify` escapando `<` (`<`) para que un valor no pueda cerrar el `<script>`. El nonce sale de la cabecera `x-nonce` (`headers()`).
- Nada en el navegador lee `API_URL` antes de que exista `window.__GESFAR_ENV__` (el script va en `<head>` o primero en `<body>`; las peticiones de Axios se hacen en efectos/queries, después). Axios: `baseURL` resuelto en cada petición (interceptor o `apiUrl()` al crear la instancia en `useApi`, que ya se crea en render del cliente).
- `instrumentation.ts` `register()`: en `NODE_ENV=production`, si `API_URL` falta, no es URL válida o no es https (salvo `localhost`/`127.0.0.1`), lanza un `Error` con el mismo texto en español que hoy usa `requireApiUrl` (cambiando `NEXT_PUBLIC_API_URL` por `API_URL`). Reutilizar la función de validación (moverla a `headers.ts` o `runtimeEnv.ts`, sin alias `@/` si la importa `next.config.ts`).
- Quitar todo uso de `NEXT_PUBLIC_API_URL` y `NEXT_PUBLIC_TURNSTILE_SITE_KEY` (código, pruebas, `.env.example`, CI `web.yml`). `pnpm dev` en local sigue funcionando sin variables; el comando de `CLAUDE.md` pasa a `API_URL=… pnpm dev`.
- Pruebas: `publicEnv` en servidor y navegador; el script escapa `</script>`; validación de arranque (falta, inválida, http no local → error; https y localhost → ok); las suites existentes que simulaban `NEXT_PUBLIC_API_URL` usan la nueva vía.
- `pnpm lint && pnpm typecheck && pnpm test && pnpm build` (el build ya no exige variables) y `pnpm format:check`.

- [ ] Pruebas primero, implementar, verificación completa de la web, commit `feat(web): configuración leída al arrancar (una imagen para staging y producción)`.

### Task 4: errores de la web y panel «Errores» (web)

**Files:**
- Create: `web/src/lib/monitoring/reportClientError.ts` (+ prueba), `web/src/components/ErrorReporter.tsx` (cliente: `onerror`/`unhandledrejection`), `web/src/features/errorReports/{api.ts,ErrorReportsTable.tsx,ErrorReportDetail.tsx}` (+ pruebas), `web/src/app/(platform)/platform/errores/page.tsx`, `web/src/app/(platform)/platform/errores/[id]/page.tsx`.
- Modify: `web/src/instrumentation.ts` (`onRequestError` → `source: web-server`), `web/src/app/error.tsx` y `global-error.tsx` (llamar a `reportClientError`), `web/src/app/providers.tsx` (montar `ErrorReporter`), menú de plataforma (`src/features/navigation/nav.ts`), `web/src/i18n/es.ts`, fixtures de prueba.

**Requisitos:** spec §3.3 (parte web) y §3.4 (parte web), reglas de la web de `CLAUDE.md` (listados con `useServerList` + `DataTable`, `LinkCell`, `LoadError`, textos en `es.ts`, `formatDateTime`/`formatRelative`). `reportClientError({ source, message, stack, path })`: como mucho 5 por carga, sin repetir el mismo mensaje+pila, ruta sin consulta y con `[token]` tras `/invitacion-centro/`, `fetch(apiUrl() + '/client-errors', { method: 'POST', keepalive: true, … })` con el token de la sesión si lo hay, nunca lanza ni registra en consola más de una vez. Detalle: contexto (`method`, `path`, `tenant_id`, `user_id`, `release`), pila en `<pre>`, veces, primera y última vez, botón «Marcar como resuelto»/«Reabrir» (`PATCH`, invalida listado y detalle). Filtros del listado: estado (abiertos por defecto) y origen; búsqueda con debounce.
- Verificación completa de la web.

- [ ] Pruebas primero, implementar, `pnpm lint && pnpm typecheck && pnpm test && pnpm build && pnpm format:check`; commit `feat(web): aviso de errores de la web y panel de errores de plataforma`.

### Task 5: imagen de la web, compose de gestor y CI

**Files:**
- Create: `web/Dockerfile`, `web/.dockerignore`, `ops/dokploy/gestor/compose.production.yml`, `ops/dokploy/gestor/compose.staging.yml`, `ops/dokploy/gestor/production.env.example`, `ops/dokploy/gestor/staging.env.example`.
- Modify: `ops/dokploy/check-env.sh`, `ops/dokploy/smoke.sh`, `.github/workflows/docker.yml` (construir, probar y publicar `gesfar-web` como `gesfar-api`), `ops/dokploy/production.env.example`/`staging.env.example` de la API (`FRONT_URL=https://gestor.<dominio>` / `https://staging-gestor.<dominio>`).

**Requisitos (spec §4.1, §4.3):**
- Dockerfile multi-etapa: `node:22-bookworm-slim` (fijar versión menor), `corepack` con el `packageManager` de `package.json`, `pnpm install --frozen-lockfile`, `next build` (`output: 'standalone'` ya puesto en el task 3), etapa final solo con `standalone`, `.next/static` y `public`, usuario `node`, `ENV NODE_ENV=production PORT=3000 HOSTNAME=0.0.0.0`, `ARG GIT_SHA` → `ENV APP_RELEASE=$GIT_SHA`, `HEALTHCHECK NONE`, `CMD ["node", "server.js"]`. `sharp` debe funcionar en la imagen.
- Compose de `gestor`: servicio `web` con `ghcr.io/${GHCR_OWNER:?}/gesfar-web:${WEB_IMAGE_TAG:?}`, variables `API_URL`, `NEXTAUTH_URL`, `NEXTAUTH_SECRET`, `FILES_ORIGIN`, `TURNSTILE_SITE_KEY` (obligatorias con `:?` salvo `FILES_ORIGIN`), red `dokploy-network` externa, sin `ports`, `mem_limit: 512m`, `restart: unless-stopped`, sin `name:`; cabecera de comentarios como los compose de la API.
- `check-env.sh`: comprueba que los compose de `gestor` llevan esas variables y ninguna de la API (`DB_*`, `AWS_*`, `STRIPE_*`, `APP_KEY`, `MAIL_*`, `TURNSTILE_SECRET_KEY`, contraseñas); mismo estilo y mensajes que las comprobaciones actuales.
- `smoke.sh`: además de la API, construye o usa `gesfar-web:local` y arranca el compose de producción de `gestor` con un `API_URL` de ejemplo; comprueba `/login` 200, que la CSP contiene el origen de ese `API_URL` y que el HTML contiene `__GESFAR_ENV__` con esa URL; y que el contenedor no arranca sin `API_URL` (o `docker compose config` falla por `:?`, y además `node server.js` sin `API_URL` termina con error).
- `docker.yml`: paso «Construir gesfar-web» (con `GIT_SHA`), su prueba de humo (como arriba, si `smoke.sh` no la cubre ya), publicación con la etiqueta del SHA probado y etiqueta de rama con `imagetools`, acciones fijadas por SHA (reutilizar los mismos SHA que ya usa el archivo). `actionlint` y `shellcheck` limpios.
- Ejecutar en local: `docker build -t gesfar-web:local web`, `ops/dokploy/check-env.sh`, `ops/dokploy/smoke.sh`, shellcheck y actionlint (comandos en `CLAUDE.md`).

- [ ] Implementar, ejecutar todas las comprobaciones, commit `feat(ops): imagen de la web y compose de gestor para Dokploy`.

### Task 6: documentación

**Files:**
- Modify: `docs/superpowers/runbooks/instalacion-produccion.md`, `docs/superpowers/runbooks/despliegue.md`, `docs/superpowers/runbooks/rotar-claves.md`, `docs/superpowers/runbooks/incidente-seguridad.md`, `CLAUDE.md`, `.github/workflows/web.yml` si aún menciona variables antiguas.

**Requisitos (spec §4.4):**
- Guía de instalación: dominios `gestor.`/`staging-gestor.` (registros A al servidor, ya no CNAME de Vercel); el paso «4. Vercel» pasa a «4. Dokploy: aplicación gestor» (aplicación Docker Compose en el mismo proyecto, Compose Path `./ops/dokploy/gestor/compose.production.yml`, variables de la plantilla, dominio `gestor.<dominio>` → servicio `web`, puerto 3000, HTTPS; `NEXTAUTH_SECRET` con `openssl rand -base64 32`; despliegue por SHA como la API); `ERROR_ALERT_EMAIL` y `SCHEDULER_HEARTBEAT_CHECK` en la tabla de variables; en el paso de staging, comprobar el aviso de errores (provocar uno con `gesfar api php artisan tinker --execute 'report(new RuntimeException("prueba de aviso"));'` y ver el email y el panel `/platform/errores`). Ninguna mención a Vercel.
- `despliegue.md`: desplegar `gestor` igual que la API (`WEB_IMAGE_TAG` = SHA), orden: API primero, después web.
- `rotar-claves.md`: `NEXTAUTH_SECRET` en Dokploy (aplicación gestor).
- `incidente-seguridad.md`: sin Vercel; el panel «Errores» y los emails como fuente.
- `CLAUDE.md`: estructura (`web/` se despliega en Dokploy), comandos de la web (`API_URL=… pnpm dev`, `docker build -t gesfar-web:local web`), reglas nuevas en una línea cada una: configuración en ejecución (`publicEnv()`/`apiUrl()`, nunca `NEXT_PUBLIC_*` para valores que cambian por entorno); errores (`ErrorReporter`, sin datos personales, límites, `POST /client-errors`, panel de plataforma; ningún servicio externo); tarea programada nueva (la marca del scheduler la cubre); compose de `gestor` y variable nueva de la web (compose de `gestor`, plantillas, `check-env.sh`, guía).

- [ ] Editar, comprobar con `grep -rn` que no queda «Vercel», «Sentry» ni `NEXT_PUBLIC_API_URL`, commit `docs: despliegue de la web en Dokploy y aviso de errores propio`.
