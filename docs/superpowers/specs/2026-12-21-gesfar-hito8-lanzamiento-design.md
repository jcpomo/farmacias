# Hito 8: lanzamiento (aviso de errores propio y web en Dokploy)

Fecha: 2026-12-21. Decisiones tomadas con el usuario en la conversación del mismo día.

## 1. Objetivo

Dejar la aplicación lista para publicarse esa misma semana:

1. Enterarse de los errores de producción sin mirar registros: **aviso por email propio** (SMTP de la aplicación) y un panel de errores en la plataforma. **Sin servicios externos** (el usuario descartó Sentry).
2. Enterarse si las tareas programadas dejan de ejecutarse.
3. Desplegar la web (`web/`) en Dokploy, junto a la API, en vez de en Vercel.

Fuera de este hito:
- La web pública (`<dominio>`: portada, precios, noticias, panel propio): **proyecto aparte** (Next.js + Prisma + PostgreSQL propia, repositorio y proyecto de Dokploy separados); su «Registrarse» y «Entrar» llevan a `gestor.<dominio>`.
- La vigilancia de que el servidor entero siga vivo: la hará más adelante una **aplicación de monitorización propia en otro servidor**, que comprobará todos los dominios del usuario y se conectará a cada aplicación por API. Este hito deja `/up` como punto de consulta para ella.

## 2. Decisiones

| Tema | Decisión |
|---|---|
| Hospedaje | Todo en Dokploy (mismo servidor que Activadosis). Vercel desaparece. |
| Dominios | `gestor.<dominio>` (web: farmacias y panel del Super-administrador, sin cambios) y `api.<dominio>`. Staging: `staging-gestor.<dominio>` y `staging-api.<dominio>`. Un único subdominio para todos los clientes. |
| Errores | Propios: la API los guarda agrupados (`error_reports`) y avisa por email (`ERROR_ALERT_EMAIL`) por el SMTP de la aplicación, con límite por error y global. La web envía los suyos a la API. Panel «Errores» en la plataforma. |
| Tareas programadas | El *scheduler* deja una marca cada minuto; la comprobación de salud la vigila y avisa por email si se para. |
| Configuración de la web | La URL de la API y la clave del CAPTCHA se leen **al arrancar** el contenedor, no al compilar: una sola imagen sirve para staging y producción. |

> **Cambio del 2026-12-24:** la web va en el dominio raíz (`<dominio>`, staging `staging.<dominio>`), no en `gestor.`; la API sigue en `api.`/`staging-api.`. Las páginas comerciales (portada, precios) irán en esta misma web, no en un proyecto aparte.

## 3. Aviso de errores

### 3.1 Registro (API)

- Tabla `error_reports` (de plataforma, sin `tenant_id` como columna de cliente): `id`, `fingerprint` (único), `source` (`api`, `web-browser`, `web-server`), `exception_class` (o `Error` para la web), `message` (≤ 1000, una línea), `file`, `line`, `trace` (≤ 10 000; solo rutas y funciones), `last_context` (JSON: `method`, `path`, `route`, `tenant_id`, `user_id`, `release`, `user_agent` resumido), `occurrences`, `first_seen_at`, `last_seen_at`, `resolved_at` (nullable), `last_alerted_at`, `occurrences_since_alert`.
- Huella: `sha1(source|clase|archivo|línea)` en la API; en la web, `sha1(source|mensaje normalizado|primer marco de la pila)` (números y UUID del mensaje se normalizan).
- `App\Services\Monitoring\ErrorReporter::capture(Throwable)` y `::captureClient(array)`: suman la ocurrencia (`upsert` atómico por huella), reabren un error resuelto, y deciden el aviso. **Nunca lanzan** (todo en `try/catch`, sin recursión: un fallo del propio reporter solo va al registro `stderr`). Si la base no responde, el aviso sale igual (sin agrupar) con el límite de la caché de archivos local.
- Engancho: `withExceptions()->report(...)` en `bootstrap/app.php`, después de los filtros de Laravel; no se registran los errores esperados: `ApiException` con estado < 500, validación, autenticación, autorización, 404, limitadores, CSRF.
- Contexto sin datos personales: nunca cuerpo de la petición, cabeceras, cookies, cadena de consulta, email, nombre ni IP. La ruta de la invitación pública sustituye el token por `[token]`.
- Limpieza: `gesfar:prune-error-reports` a diario (borra los que no se han visto en 90 días).

### 3.2 Avisos por email

- Destino `ERROR_ALERT_EMAIL` (vacío = solo se registra, sin email; en local y pruebas vacío). Envío **síncrono** (`Mail::send`, no la cola: la cola vive en la base, que puede ser la que falla), por el SMTP de la aplicación.
- Por huella: el primer error avisa al momento; después, como mucho un email cada 15 minutos con «se ha repetido N veces desde el último aviso». Un error resuelto que vuelve avisa al momento.
- Global: como mucho 20 emails por hora; al superarlo, un único email «Demasiados errores: revisa el panel» y silencio hasta la hora siguiente.
- Contenido (español): entorno, versión (`APP_RELEASE`), origen, clase, mensaje, archivo:línea, ruta y método, `tenant_id`/`user_id`, número de veces, enlace al panel (`FRONT_URL/platform/errores/{id}`) y las primeras líneas de la pila.

### 3.3 Errores de la web

- `POST /api/client-errors` (ruta pública, `throttle:client-errors` 10/min por IP, en `PUBLIC_API_ROUTES`): `source` (`web-browser`/`web-server`), `message`, `stack` (opcional), `path` (solo ruta), `release`. Con un token de Sanctum válido añade `user_id`/`tenant_id`; sin él también se acepta. Responde 204. Validación estricta de longitudes; nunca se guarda el cuerpo tal cual fuera de esos campos.
- Navegador: `window.onerror`, `unhandledrejection` y los límites de error de Next (`error.tsx`, `global-error.tsx`) llaman a `reportClientError()`: como mucho 5 por carga de página, sin repetir el mismo, `fetch` con `keepalive`, nunca lanza. La ruta se limpia (token de `/invitacion-centro/` → `[token]`) y no se envía la cadena de consulta.
- Servidor de Next: `onRequestError` de `instrumentation.ts` hace lo mismo con `source: web-server`.

### 3.4 Panel «Errores» (plataforma)

- API: `GET /api/platform/error-reports` (paginado, `filter[status]=open|resolved`, `filter[source]`, búsqueda por mensaje o clase, orden `-last_seen_at` por defecto), `GET /api/platform/error-reports/{id}`, `PATCH /api/platform/error-reports/{id}` con `{resolved: true|false}`. Solo Super-administrador (grupo `platform`).
- Web: `/platform/errores` (listado con `useServerList` + `DataTable`: mensaje, origen, veces, última vez, estado) y `/platform/errores/[id]` (detalle con contexto y pila, botón «Marcar como resuelto»/«Reabrir»). Entrada en el menú de plataforma.

### 3.5 Tareas programadas

- `Schedule::call(...)->everyMinute()` guarda la marca `scheduler:heartbeat` (caché `database`).
- Con `SCHEDULER_HEARTBEAT_CHECK=true` (compose), `GET /up` comprueba la marca: si tiene más de 10 minutos (o no existe y la API lleva más de 10 minutos respondiendo a `/up`), manda el aviso por `ErrorReporter` (huella fija, con el límite normal) y añade `"scheduler": "stale"` al JSON. El estado HTTP sigue dependiendo solo de la base y la cola (el compose usa `/up` como comprobación de salud del contenedor `api`).

## 4. Web en Dokploy

### 4.1 Imagen

- `web/Dockerfile`: Node 22 LTS, `pnpm` (versión de `packageManager`), `next build` con `output: 'standalone'`, imagen final con solo `.next/standalone`, `.next/static` y `public`, usuario sin privilegios, `HEALTHCHECK NONE`, puerto 3000.
- `GIT_SHA` como argumento de build → `APP_RELEASE` (versión en los avisos). La API recibe lo mismo en su Dockerfile.
- Publicada por `docker.yml` como `ghcr.io/<org>/gesfar-web:<sha>` con las mismas reglas que la API: se construye, se prueba y solo se publica la imagen probada; después la etiqueta de rama con `imagetools`.

### 4.2 Configuración en ejecución

- Variables del contenedor: `API_URL` (`https://api.<dominio>/api`), `NEXTAUTH_URL`, `NEXTAUTH_SECRET`, `FILES_ORIGIN`, `TURNSTILE_SITE_KEY`.
- El servidor las lee de `process.env`. El navegador las recibe del layout raíz en un `<script>` con el nonce de la CSP (`window.__GESFAR_ENV__`, solo valores públicos: `apiUrl`, `turnstileSiteKey`, `release`). `API_URL` pasa de constante a función (`apiUrl()`).
- Desaparecen `NEXT_PUBLIC_API_URL`, `NEXT_PUBLIC_TURNSTILE_SITE_KEY` y la comprobación del build (`requireApiUrl`): ahora el **arranque** falla sin `API_URL` en producción (URL válida, https salvo localhost). En local, `pnpm dev` sigue funcionando con los valores por defecto.

### 4.3 Compose y Dokploy

- `ops/dokploy/gestor/compose.production.yml` y `compose.staging.yml`: un servicio `web` con `ghcr.io/${GHCR_OWNER}/gesfar-web:${WEB_IMAGE_TAG}`, en `dokploy-network`, sin puertos publicados, 512 MB, `unless-stopped`. Plantillas `gestor/production.env.example` y `gestor/staging.env.example`.
- En Dokploy es una aplicación aparte («gestor») en el mismo proyecto que la API; dominio `gestor.<dominio>`, puerto 3000, HTTPS.
- `check-env.sh`: los compose de `gestor` reciben las variables de §4.2 y ninguna credencial de la API. `smoke.sh` arranca también la web.
- API: `FRONT_URL` y `CORS_ALLOWED_ORIGINS` pasan a `https://gestor.<dominio>`; variables nuevas `ERROR_ALERT_EMAIL`, `SCHEDULER_HEARTBEAT_CHECK`; `APP_RELEASE` la pone la imagen.

### 4.4 Documentación

- `instalacion-produccion.md`: el paso «Vercel» pasa a «Dokploy: aplicación gestor»; DNS con registros A de `gestor` y `staging-gestor`; `ERROR_ALERT_EMAIL` en la tabla de variables; comprobación del aviso de errores en staging.
- `despliegue.md`, `rotar-claves.md` (`NEXTAUTH_SECRET` en Dokploy), `incidente-seguridad.md` (sin Vercel; el panel de errores como fuente), `CLAUDE.md`.

## 5. Protocolo de datos

- Los errores se guardan en la propia base (copias incluidas) solo con identificadores internos y trazas de código; nunca datos de salud, emails, nombres, IP ni contenido de formularios. Retención de 90 días desde la última vez que se vio.
- La web no guarda datos: sin base de datos ni volúmenes.

## 6. Pruebas

- API: un 500 con cuerpo `{"password":…}`, cookie y `Authorization` se registra sin esos datos y con `tenant_id`/`user_id`; los errores esperados no se registran; la misma huella suma ocurrencias y respeta el límite de 15 minutos; el límite global de 20/h y su email único; un error resuelto que vuelve se reabre y avisa; sin `ERROR_ALERT_EMAIL` no hay email; un fallo del reporter no rompe la respuesta; `POST /client-errors` (validación, límite, con y sin token, token de invitación limpiado); endpoints de plataforma (solo Super-administrador, filtros, resolver/reabrir); marca del *scheduler* y `/up` con ella vieja (aviso, JSON, estado 200); limpieza de 90 días; `RouteAuditTest`.
- Web: `reportClientError` (límite por página, sin repetir, ruta limpia, nunca lanza), `onRequestError`, configuración en ejecución en servidor y navegador, el arranque falla sin `API_URL` en producción, páginas de errores de plataforma, las suites existentes con `apiUrl()`.
- Infraestructura: `check-env.sh` y `smoke.sh` con los compose de `gestor`; prueba de la imagen de la web en `docker.yml`; actionlint y shellcheck.

## 7. Lo que hace el usuario

Elegir el email que recibe los avisos (`ERROR_ALERT_EMAIL`) y crear la aplicación «gestor» en Dokploy siguiendo la guía.
