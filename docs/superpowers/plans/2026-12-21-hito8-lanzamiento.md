# Hito 8: lanzamiento — plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** aviso de errores con Sentry (API y web), monitores de cron, y la web desplegable en Dokploy con configuración en ejecución.

**Architecture:** la API añade `sentry/sentry-laravel` con un *scrubber* propio; la web pasa de variables `NEXT_PUBLIC_*` incrustadas al compilar a una configuración leída al arrancar (servidor: `process.env`; navegador: `window.__GESFAR_ENV__` inyectado con nonce), añade `@sentry/nextjs` y se empaqueta en una imagen `standalone` publicada por `docker.yml`; Dokploy la despliega con su propio compose (`ops/dokploy/gestor/`).

**Tech Stack:** Laravel 12 / PHP 8.4, Pest; Next.js 16, Vitest, pnpm 11; Docker, GitHub Actions; Sentry SaaS (UE).

**Spec:** `docs/superpowers/specs/2026-12-21-gesfar-hito8-lanzamiento-design.md` (manda sobre este plan).

## Global Constraints

- Reglas de `CLAUDE.md` (raíz): textos al usuario en español, código en inglés, commits convencionales en español con `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- **Variable nueva de la API**: en `api/.env.example`, en el ancla `x-api-environment` de `ops/dokploy/compose.production.yml` y `compose.staging.yml`, en `production.env.example`/`staging.env.example` y en `instalacion-produccion.md`; `ops/dokploy/check-env.sh` debe pasar.
- Sin DSN de Sentry no se envía nada (local, pruebas, CI). Nunca se envían emails, nombres, IP, tokens, cookies, cuerpos de petición ni cadenas de consulta; sin Session Replay.
- La CSP nunca lleva `'unsafe-inline'` en `script-src`; todo origen nuevo va en `buildCsp` y `headers.test.ts`.
- Pruebas de infraestructura solo con contenedores desechables; nunca contra la base `gesfar` de desarrollo.
- Nunca ejecutar `migrate:fresh`/`db:wipe`/seeders contra la base `gesfar`. Las pruebas de la API usan `gesfar_test`: `php -d memory_limit=1G vendor/bin/pest` (la suite completa tarda ~150 s).
- Web: `pnpm lint && pnpm typecheck && pnpm test && pnpm build` y `pnpm format:check` deben pasar. React Compiler: nada de `setState` síncrono en efectos.

## Review Focus

1. Un error de la API dentro de una petición con cuerpo (contraseña, firma en base64, HTML de incidencias) no debe llegar a Sentry con ese cuerpo.
2. La URL de una invitación pública (`/invitacion-centro/<token>`) no debe llegar a Sentry con el token.
3. Una imagen de la web construida sin ninguna variable debe arrancar en local con los valores por defecto y negarse a arrancar en producción sin `API_URL`.
4. Cambiar `API_URL` en el contenedor (sin reconstruir) debe cambiar la API usada por el navegador, por next-auth y por la CSP.
5. Los compose de `gestor` no reciben ninguna credencial de la API.

---

### Task 1: Sentry en la API

**Files:**
- Modify: `api/composer.json`/`composer.lock` (`sentry/sentry-laravel`), `api/bootstrap/app.php` (integración de excepciones de Sentry), `api/routes/console.php` (`->sentryMonitor()` en cada tarea), `api/Dockerfile` (`ARG GIT_SHA` → `ENV SENTRY_RELEASE`), `api/.env.example`, `ops/dokploy/compose.production.yml`, `ops/dokploy/compose.staging.yml`, `ops/dokploy/production.env.example`, `ops/dokploy/staging.env.example`, `docs/superpowers/runbooks/instalacion-produccion.md` (solo la tabla de variables).
- Create: `api/config/sentry.php` (publicado y ajustado), `api/app/Support/Monitoring/SentryScrubber.php`, `api/tests/Feature/Monitoring/SentryTest.php`.

**Requisitos (spec §3.1):**
- Variables: `SENTRY_LARAVEL_DSN` (vacía por defecto), `SENTRY_ENVIRONMENT` (por defecto `APP_ENV`), `SENTRY_RELEASE` (de la imagen; vacía en local), `SENTRY_TRACES_SAMPLE_RATE` (0). En los compose: `SENTRY_LARAVEL_DSN: ${SENTRY_LARAVEL_DSN:-}`, `SENTRY_ENVIRONMENT: production|staging`, `SENTRY_TRACES_SAMPLE_RATE: ${SENTRY_TRACES_SAMPLE_RATE:-0}`; `SENTRY_RELEASE` lo pone la imagen (no va en el compose, pero `check-env.sh` exige todas las de `.env.example`: si hace falta, que `check-env.sh` admita una lista explícita de variables que vienen de la imagen, con comentario).
- `config/sentry.php`: `send_default_pii => false`, `before_send => [SentryScrubber::class, 'scrub']`, `traces_sample_rate` de la variable, breadcrumbs de SQL sin bindings (`sql_bindings => false`).
- `SentryScrubber::scrub(Event $event, ?EventHint $hint): ?Event`: vacía `request.data`, `request.cookies`, `request.query_string`; quita de `request.headers` `authorization`, `cookie`, `x-xsrf-token`, `x-csrf-token` (sin distinguir mayúsculas); deja en `user` solo `id`; añade etiquetas `tenant_id` (de `TenantContext` si hay cliente) y `user_id` (de `auth()->id()` si hay). Sustituye en la URL del evento cualquier segmento tras `center-invitations/` por `[token]`.
- No reportar errores esperados: `ApiException` con estado < 500 debe no llegar a Sentry (revisar cómo lo trata hoy `bootstrap/app.php`; si `ApiException` ya se renderiza sin `report`, comprobarlo con prueba). `Integration::handles($exceptions)` de sentry-laravel en `withExceptions`.
- Prueba (Pest) con un transporte falso de Sentry (`Sentry\Transport\TransportInterface` que guarda los eventos; configurarlo con un DSN de prueba `https://public@example.invalid/1` en la prueba): un 500 provocado con cuerpo `{"password":"x"}`, cookie y cabecera `Authorization` genera un evento sin esos datos y con `tenant_id`/`user_id`; un 422 de validación, un 404 y un `ApiException` 409 no generan evento; sin DSN no se envía nada; todas las tareas de `Schedule` (`app(Schedule::class)->events()`) tienen monitor de Sentry (comprobar el mecanismo real de `sentryMonitor()`: macro que añade callbacks `before`/`onSuccess`/`onFailure`; la prueba puede verificar que cada evento tiene callbacks registrados o que se llamó a la macro, según lo que exponga el paquete).
- `RouteAuditTest` y la suite completa siguen pasando; Pint y Larastan limpios; `ops/dokploy/check-env.sh` OK.

- [ ] Escribir las pruebas, verlas fallar, implementar, verlas pasar, suite completa, `composer lint`, `composer analyse`, `check-env.sh`, commit `feat(api): aviso de errores con Sentry y monitores de las tareas programadas`.

### Task 2: configuración de la web en ejecución

**Files:**
- Modify: `web/src/lib/api/url.ts` (→ `apiUrl()`), `web/src/lib/api/client.ts`, `web/src/lib/auth/options.ts`, `web/src/lib/auth/refreshAccount.ts`, `web/src/proxy.ts`, `web/src/lib/security/headers.ts` (quitar `requireApiUrl` del build; nueva validación de arranque), `web/next.config.ts` (`output: 'standalone'`, sin `requireApiUrl`), `web/src/features/captcha/CaptchaField.tsx`, `web/src/app/layout.tsx`, `web/.env.example` si existe, pruebas afectadas.
- Create: `web/src/lib/runtimeEnv.ts` (+ prueba), `web/src/components/RuntimeEnvScript.tsx` (o equivalente dentro del layout), `web/src/instrumentation.ts` (solo la validación de arranque en este task; Sentry en el task 3).

**Requisitos (spec §4.2):**
- `runtimeEnv.ts` exporta `publicEnv(): PublicEnv` (`{ apiUrl, turnstileSiteKey, sentryDsn, sentryEnvironment, release }`): en servidor lee `process.env.API_URL`, `TURNSTILE_SITE_KEY`, `SENTRY_DSN`, `SENTRY_ENVIRONMENT`, `SENTRY_RELEASE`; en navegador lee `window.__GESFAR_ENV__`. Valores por defecto de local: `http://localhost:8001/api` y la clave de pruebas de Turnstile que ya usa `CaptchaField`. `apiUrl()` = `publicEnv().apiUrl`.
- El layout raíz (servidor) pinta `<script nonce={nonce}>window.__GESFAR_ENV__=…</script>` antes de los proveedores, con `JSON.stringify` escapando `<` (`<`) para que un valor no pueda cerrar el `<script>`. El nonce sale de la cabecera `x-nonce` (`headers()`).
- Nada en el navegador lee `API_URL` antes de que exista `window.__GESFAR_ENV__` (el script va en `<head>` o primero en `<body>`; las peticiones de Axios se hacen en efectos/queries, después). Axios: `baseURL` resuelto en cada petición (interceptor o `apiUrl()` al crear la instancia en `useApi`, que ya se crea en render del cliente).
- `instrumentation.ts` `register()`: en `NODE_ENV=production`, si `API_URL` falta, no es URL válida o no es https (salvo `localhost`/`127.0.0.1`), lanza un `Error` con el mismo texto en español que hoy usa `requireApiUrl` (cambiando `NEXT_PUBLIC_API_URL` por `API_URL`). Reutilizar la función de validación (moverla a `headers.ts` o `runtimeEnv.ts`, sin alias `@/` si la importa `next.config.ts`).
- Quitar todo uso de `NEXT_PUBLIC_API_URL` y `NEXT_PUBLIC_TURNSTILE_SITE_KEY` (código, pruebas, `.env.example`, CI `web.yml`). `pnpm dev` en local sigue funcionando sin variables; el comando de `CLAUDE.md` pasa a `API_URL=… pnpm dev`.
- Pruebas: `publicEnv` en servidor y navegador; el script escapa `</script>`; validación de arranque (falta, inválida, http no local → error; https y localhost → ok); las suites existentes que simulaban `NEXT_PUBLIC_API_URL` usan la nueva vía.
- `pnpm lint && pnpm typecheck && pnpm test && pnpm build` (el build ya no exige variables) y `pnpm format:check`.

- [ ] Pruebas primero, implementar, verificación completa de la web, commit `feat(web): configuración leída al arrancar (una imagen para staging y producción)`.

### Task 3: Sentry en la web

**Files:**
- Modify: `web/package.json`/`pnpm-lock.yaml` (`@sentry/nextjs`), `web/next.config.ts` (`withSentryConfig`, subida de mapas solo con `SENTRY_AUTH_TOKEN`, `sourcemaps.deleteSourcemapsAfterUpload`, sin telemetría, `widenClientFileUpload` no necesario), `web/src/instrumentation.ts` (registro de Sentry en `nodejs` y `edge` + `onRequestError`), `web/src/lib/security/headers.ts` (`connect-src` con el origen de ingesta solo si hay DSN), `web/src/proxy.ts`, `web/src/app/global-error.tsx` (`Sentry.captureException`).
- Create: `web/src/instrumentation-client.ts`, `web/src/lib/monitoring/sentry.ts` (opciones comunes y `scrubEvent`), pruebas.

**Requisitos (spec §3.2):**
- Opciones comunes: `dsn` de `publicEnv().sentryDsn` (sin DSN, `enabled: false`), `environment`, `release`, `sendDefaultPii: false`, `tracesSampleRate: 0`, sin Replay, `beforeSend: scrubEvent`.
- `scrubEvent`: borra `request.data`, `request.cookies`, `request.query_string`, cabeceras `authorization`/`cookie`; sustituye en `request.url` y en las migas de navegación el segmento tras `/invitacion-centro/` y tras `center-invitations/` por `[token]`; `user` solo `id` (y `tenant_id` como etiqueta).
- Usuario: un componente cliente dentro de `Providers` llama a `Sentry.setUser({ id })` y `Sentry.setTag('tenant_id', …)` desde la sesión (y lo limpia al cerrar sesión). Sin email ni nombre.
- CSP: `connect-src` añade el origen del DSN (`new URL(dsn).origin` de la ingesta, p. ej. `https://o123.ingest.de.sentry.io`) solo si hay DSN válido; `headers.test.ts` lo prueba con y sin DSN.
- El build sin `SENTRY_AUTH_TOKEN` no falla ni sube nada.
- Pruebas: `scrubEvent` (cuerpo, cookies, consulta, token de invitación en URL y migas, usuario), CSP con y sin DSN, `enabled: false` sin DSN.
- Verificación completa de la web.

- [ ] Pruebas primero, implementar, verificación completa, commit `feat(web): aviso de errores con Sentry`.

### Task 4: imagen de la web, compose de gestor y CI

**Files:**
- Create: `web/Dockerfile`, `web/.dockerignore`, `ops/dokploy/gestor/compose.production.yml`, `ops/dokploy/gestor/compose.staging.yml`, `ops/dokploy/gestor/production.env.example`, `ops/dokploy/gestor/staging.env.example`.
- Modify: `ops/dokploy/check-env.sh`, `ops/dokploy/smoke.sh`, `.github/workflows/docker.yml` (construir, probar y publicar `gesfar-web` como `gesfar-api`), `ops/dokploy/production.env.example`/`staging.env.example` de la API (`FRONT_URL=https://gestor.<dominio>` / `https://staging-gestor.<dominio>`).

**Requisitos (spec §4.1, §4.3):**
- Dockerfile multi-etapa: `node:22-bookworm-slim` (fijar versión menor), `corepack` con el `packageManager` de `package.json`, `pnpm install --frozen-lockfile`, `next build` (`output: 'standalone'` ya puesto en el task 2), etapa final solo con `standalone`, `.next/static` y `public`, usuario `node`, `ENV NODE_ENV=production PORT=3000 HOSTNAME=0.0.0.0`, `ARG GIT_SHA` → `ENV SENTRY_RELEASE=$GIT_SHA`, `HEALTHCHECK NONE`, `CMD ["node", "server.js"]`. `sharp` debe funcionar en la imagen.
- Compose de `gestor`: servicio `web` con `ghcr.io/${GHCR_OWNER:?}/gesfar-web:${WEB_IMAGE_TAG:?}`, variables `API_URL`, `NEXTAUTH_URL`, `NEXTAUTH_SECRET`, `FILES_ORIGIN`, `TURNSTILE_SITE_KEY`, `SENTRY_DSN`, `SENTRY_ENVIRONMENT` (obligatorias con `:?` salvo `FILES_ORIGIN` y `SENTRY_DSN`), red `dokploy-network` externa, sin `ports`, `mem_limit: 512m`, `restart: unless-stopped`, sin `name:`; cabecera de comentarios como los compose de la API.
- `check-env.sh`: comprueba que los compose de `gestor` llevan esas variables y ninguna de la API (`DB_*`, `AWS_*`, `STRIPE_*`, `APP_KEY`, `MAIL_*`, `TURNSTILE_SECRET_KEY`, contraseñas); mismo estilo y mensajes que las comprobaciones actuales.
- `smoke.sh`: además de la API, construye o usa `gesfar-web:local` y arranca el compose de producción de `gestor` con un `API_URL` de ejemplo; comprueba `/login` 200, que la CSP contiene el origen de ese `API_URL` y que el HTML contiene `__GESFAR_ENV__` con esa URL; y que el contenedor no arranca sin `API_URL` (o `docker compose config` falla por `:?`, y además `node server.js` sin `API_URL` termina con error).
- `docker.yml`: paso «Construir gesfar-web» (con `GIT_SHA`), su prueba de humo (como arriba, si `smoke.sh` no la cubre ya), publicación con la etiqueta del SHA probado y etiqueta de rama con `imagetools`, acciones fijadas por SHA (reutilizar los mismos SHA que ya usa el archivo). `actionlint` y `shellcheck` limpios.
- Ejecutar en local: `docker build -t gesfar-web:local web`, `ops/dokploy/check-env.sh`, `ops/dokploy/smoke.sh`, shellcheck y actionlint (comandos en `CLAUDE.md`).

- [ ] Implementar, ejecutar todas las comprobaciones, commit `feat(ops): imagen de la web y compose de gestor para Dokploy`.

### Task 5: documentación

**Files:**
- Modify: `docs/superpowers/runbooks/instalacion-produccion.md`, `docs/superpowers/runbooks/despliegue.md`, `docs/superpowers/runbooks/rotar-claves.md`, `docs/superpowers/runbooks/incidente-seguridad.md`, `CLAUDE.md`, `.github/workflows/web.yml` si aún menciona variables antiguas.

**Requisitos (spec §4.4):**
- Guía de instalación: dominios `gestor.`/`staging-gestor.` (registros A al servidor, ya no CNAME de Vercel); el paso «4. Vercel» pasa a «4. Dokploy: aplicación gestor» (crear aplicación Docker Compose en el mismo proyecto, Compose Path `./ops/dokploy/gestor/compose.production.yml`, variables de la plantilla, dominio `gestor.<dominio>` → servicio `web`, puerto 3000, HTTPS; `NEXTAUTH_SECRET` con `openssl rand -base64 32`; despliegue por SHA como la API); paso nuevo «Sentry» (cuenta en región UE; proyectos `gesfar-api` (Laravel) y `gesfar-web` (Next.js); en ambos: desactivar «Send default PII», alertas por email de incidencias nuevas; monitores de disponibilidad sobre `https://api.<dominio>/up` y `https://gestor.<dominio>/login` cada minuto; los monitores de cron se crean solos con el primer *check-in*; DSN en Dokploy; `SENTRY_AUTH_TOKEN` opcional como secreto de GitHub para subir mapas de código); comprobaciones **[sin credenciales]** actualizadas (`curl -sI https://gestor.<dominio>/login`). Ninguna mención a Vercel.
- `despliegue.md`: desplegar `gestor` igual que la API (`WEB_IMAGE_TAG` = SHA), orden: API primero, después web.
- `rotar-claves.md`: `NEXTAUTH_SECRET` en Dokploy (aplicación gestor); fila de los DSN de Sentry.
- `incidente-seguridad.md`: sin Vercel; Sentry como fuente de errores.
- `CLAUDE.md`: estructura (`web/` se despliega en Dokploy), comandos de la web (`API_URL=… pnpm dev`, `docker build -t gesfar-web:local web`), reglas nuevas en una línea cada una: configuración en ejecución (`publicEnv()`/`apiUrl()`, nunca `NEXT_PUBLIC_*` para valores que cambian por entorno), Sentry (sin PII; `scrubEvent`/`SentryScrubber`; tarea programada nueva con `->sentryMonitor()`), compose de `gestor` y variable nueva de la web (compose de `gestor`, plantillas, `check-env.sh`, guía).

- [ ] Editar, revisar que no queda «Vercel» ni `NEXT_PUBLIC_API_URL` (`grep -rn`), commit `docs: despliegue de la web en Dokploy y Sentry`.
