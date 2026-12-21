# Hito 8: lanzamiento (aviso de errores, alerta de caída y web en Dokploy)

Fecha: 2026-12-21. Decisiones tomadas con el usuario en la conversación del mismo día.

## 1. Objetivo

Dejar la aplicación lista para publicarse esa misma semana:

1. Enterarse de los errores de producción sin mirar registros: aviso por email con el error, la página y la versión.
2. Enterarse si la API o la web dejan de responder, o si una tarea programada deja de ejecutarse.
3. Desplegar la web (`web/`) en Dokploy, junto a la API, en vez de en Vercel.

Fuera de este hito: la web pública (`<dominio>`: portada, precios, noticias, panel propio). Será un **proyecto aparte** (Next.js + Prisma + PostgreSQL propia, repositorio y proyecto de Dokploy separados) cuyo «Registrarse» y «Entrar» llevan a `gestor.<dominio>`.

## 2. Decisiones

| Tema | Decisión |
|---|---|
| Hospedaje | Todo en Dokploy (mismo servidor que Activadosis). Vercel desaparece. |
| Dominios | `gestor.<dominio>` (web: farmacias y panel del Super-administrador, sin cambios) y `api.<dominio>`. Staging: `staging-gestor.<dominio>` y `staging-api.<dominio>`. Un único subdominio para todos los clientes. |
| Errores | Sentry (SaaS, región UE `de.sentry.io`), un proyecto para la API (`sentry/sentry-laravel`) y otro para la web (`@sentry/nextjs`). |
| Caída | Monitores de disponibilidad de Sentry (Uptime) sobre `https://api.<dominio>/up` y `https://gestor.<dominio>/login`, cada minuto, alerta por email. Se configuran en Sentry (runbook), no en código. |
| Tareas programadas | Monitores de cron de Sentry: cada `Schedule::command` de `routes/console.php` envía su *check-in* (`->sentryMonitor()`). |
| Configuración de la web | La URL de la API, la clave del CAPTCHA y el DSN de Sentry se leen **al arrancar** el contenedor, no al compilar: una sola imagen sirve para staging y producción (la que se prueba en staging es la que pasa a producción). |

## 3. Aviso de errores

### 3.1 API

- `sentry/sentry-laravel` con `SENTRY_LARAVEL_DSN`. Sin DSN (local, pruebas, CI) no envía nada.
- `SENTRY_ENVIRONMENT` (`production`/`staging`) y `SENTRY_RELEASE` (SHA de la imagen, que el Dockerfile recibe como `GIT_SHA` y deja en el entorno).
- `send_default_pii` desactivado. Un `before_send` propio (`App\Support\Monitoring\SentryScrubber`) quita del evento: cuerpo de la petición, cookies, cabeceras `Authorization`/`Cookie`/`X-XSRF-TOKEN`, cadena de consulta, y datos del usuario salvo `id`. Etiquetas añadidas: `tenant_id` (si hay cliente en el contexto) y `user_id`. Nunca email, nombre, IP, tokens ni contenido de formularios.
- No se envían los errores esperados: `ApiException` con estado < 500, `ValidationException`, `AuthenticationException`, `AuthorizationException`, `ModelNotFoundException`/`NotFoundHttpException`, `ThrottleRequestsException`, `TokenMismatchException` (lista de Laravel `dontReport` más las propias).
- Trazas de rendimiento: `SENTRY_TRACES_SAMPLE_RATE` (0 por defecto; el plan gratuito tiene cupo).
- Monitores de cron: cada tarea del `Schedule` lleva `->sentryMonitor()` (sin DSN es inocuo).

### 3.2 Web

- `@sentry/nextjs` en navegador, servidor y *edge* (`instrumentation.ts`, `instrumentation-client.ts`), con el DSN leído en ejecución (§5).
- `sendDefaultPii: false`; `beforeSend` quita `request.data`, cookies, cabeceras y la cadena de consulta (las URL de invitación llevan el token en la ruta: se sustituye el segmento por `[token]`). Usuario: solo `id` y `tenant_id` de la sesión.
- Sin *Session Replay* (graba pantallas con datos de pacientes y centros).
- CSP: el origen de ingesta (`https://*.ingest.de.sentry.io`) en `connect-src` solo si hay DSN; `headers.test.ts` lo cubre.
- Mapas de código fuente: se suben en CI solo si existe el secreto `SENTRY_AUTH_TOKEN`; sin él, el build no falla. No se sirven al navegador (`hideSourceMaps`/`sourcemaps.deleteSourcemapsAfterUpload`).

## 4. Web en Dokploy

### 4.1 Imagen

- `web/Dockerfile`: Node 22 LTS, `pnpm` (versión de `packageManager`), `next build` con `output: 'standalone'`, imagen final con solo `.next/standalone`, `.next/static` y `public`, usuario sin privilegios, `HEALTHCHECK NONE` (como la API; Dokploy/Traefik no lo necesita), puerto 3000.
- `GIT_SHA` como argumento de build → `SENTRY_RELEASE`.
- Publicada por `docker.yml` como `ghcr.io/<org>/gesfar-web:<sha>` con las mismas reglas que la API: se construye, se prueba y solo se publica la imagen probada; después la etiqueta de rama con `imagetools`.
- Prueba en CI: arrancar la imagen con `API_URL` de ejemplo y comprobar que `/login` responde 200, que la cabecera CSP incluye esa API y que el HTML trae la configuración en ejecución con esa URL.

### 4.2 Configuración en ejecución

- Variables del contenedor: `API_URL` (`https://api.<dominio>/api`), `NEXTAUTH_URL`, `NEXTAUTH_SECRET`, `FILES_ORIGIN`, `TURNSTILE_SITE_KEY`, `SENTRY_DSN`, `SENTRY_ENVIRONMENT`.
- El servidor las lee de `process.env` en cada petición. El navegador las recibe del layout raíz en un `<script>` con el nonce de la CSP (`window.__GESFAR_ENV__`, solo valores públicos: `apiUrl`, `turnstileSiteKey`, `sentryDsn`, `sentryEnvironment`, `release`). `API_URL` pasa de constante a función (`apiUrl()`) usada por el cliente Axios, next-auth, el refresco de sesión y la CSP.
- Desaparecen `NEXT_PUBLIC_API_URL` y `NEXT_PUBLIC_TURNSTILE_SITE_KEY` y la comprobación del build (`requireApiUrl`): ahora el **arranque** falla sin `API_URL` en producción (mismas reglas: URL válida, https salvo localhost). En local, `pnpm dev` sigue funcionando con los valores por defecto (`http://localhost:8001/api` y la clave de pruebas de Turnstile).

### 4.3 Compose y Dokploy

- `ops/dokploy/gestor/compose.production.yml` y `compose.staging.yml`: un servicio `web` con la imagen `ghcr.io/${GHCR_OWNER}/gesfar-web:${WEB_IMAGE_TAG}`, en `dokploy-network`, sin puertos publicados, límites de memoria (512 MB) y reinicio `unless-stopped`. Variables con `:?` en las obligatorias. Plantillas `gestor/production.env.example` y `gestor/staging.env.example`.
- En Dokploy es una aplicación aparte («gestor») dentro del mismo proyecto que la API; dominio `gestor.<dominio>` en su pestaña Domains, puerto 3000, HTTPS con Let's Encrypt.
- `check-env.sh` se amplía: los compose de `gestor` reciben todas las variables de §4.2 y ninguna credencial de la API (base de datos, AWS, Stripe, `APP_KEY`). `smoke.sh` arranca también la web.
- `FRONT_URL` y `CORS_ALLOWED_ORIGINS` de la API pasan a `https://gestor.<dominio>`.

### 4.4 Documentación

- `instalacion-produccion.md`: el paso 4 («Vercel») se sustituye por «Dokploy: aplicación gestor»; DNS con registros A de `gestor` y `staging-gestor` al servidor; paso nuevo de Sentry (cuenta UE, dos proyectos, alertas por email, monitores de disponibilidad, DSN en Dokploy).
- `despliegue.md`, `rotar-claves.md` (`NEXTAUTH_SECRET` en Dokploy), `incidente-seguridad.md` (sin Vercel, con Sentry), `CLAUDE.md` (estructura, comandos y reglas nuevas).

## 5. Protocolo de datos

- Sentry recibe solo identificadores internos y trazas de código; nunca datos de salud, emails, nombres ni contenido de formularios (§3). Región UE. Retención por defecto de Sentry (90 días en el plan gratuito).
- La web no guarda datos: sin base de datos ni volúmenes.

## 6. Pruebas

- API: el *scrubber* quita cuerpo, cookies, cabeceras sensibles, consulta y datos de usuario; añade `tenant_id`/`user_id`; los errores esperados no se envían y un 500 sí (con un transporte falso de Sentry); sin DSN no se envía nada; todas las tareas del `Schedule` llevan monitor.
- Web: `beforeSend` quita lo sensible y sustituye el token de la invitación; la configuración en ejecución se lee en servidor y navegador; el arranque falla sin `API_URL` en producción; la CSP incluye la ingesta de Sentry solo con DSN; las suites existentes siguen pasando con `apiUrl()`.
- Infraestructura: `check-env.sh` y `smoke.sh` con los compose de `gestor`; la prueba de la imagen de la web en `docker.yml`; actionlint y shellcheck.

## 7. Lo que hace el usuario

Crear la cuenta de Sentry en la región UE, dos proyectos (Laravel y Next.js) y pasar sus DSN a Dokploy; crear la aplicación «gestor» en Dokploy siguiendo la guía.
