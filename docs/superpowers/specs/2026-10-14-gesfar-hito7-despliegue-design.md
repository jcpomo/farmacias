# Gesfar — Hito 7: despliegue, copias y seguridad para producción

> Amplía la especificación de fase 1 (`2026-10-06-gesfar-fase1-design.md`, §6 y §7) y resuelve la sección «Hito 7» de `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`. Cumple el protocolo de datos de las instrucciones globales (copias, recuperación y seguridad). Donde este documento concreta o cambia algo, manda este documento.

## 1. Objetivo

Poner Gesfar en producción con garantías: la API en Dokploy y la web en Vercel, con staging previo; datos copiados, cifrados y recuperables (también a un momento exacto y por cliente); acceso reforzado (verificación en dos pasos, límites, CAPTCHA); y procedimientos escritos para operar.

El hito se divide en tres partes:
- **7A, código:** cambios en la API y la web que exige producción (planes 7A-1 API y 7A-2 web).
- **7B, infraestructura y operación:** imagen Docker, compose de Dokploy, integración continua, copias y procedimientos (plan 7B).
- **7C, puesta en producción:** pasos con cuentas reales que ejecuta el usuario con guías (§8); no es un plan de código.

**Fuera de 7:** pruebas de extremo a extremo con Playwright (después del lanzamiento; se anotan en el backlog), auditoría de acciones del Super-administrador y pulido menor de hitos anteriores (sigue en el backlog).

## 2. Decisiones

| Tema | Decisión |
|---|---|
| Servidor | El mismo servidor con Dokploy que Activadosis. Gesfar en su propio proyecto, con red, base de datos y límites de recursos propios. |
| Entornos | Producción (`main`) y staging ligero (`develop`) en el mismo servidor. Staging: base y bucket propios, Stripe en modo de pruebas, emails a Mailtrap, sin copias, recursos bajos. |
| Web | Vercel: producción desde `main`, Preview con dominio propio desde `develop`. |
| Dominio | Aún sin decidir: `<dominio>` en este documento. Subdominios `app`, `api`, `staging-app`, `staging-api`. |
| Runtime de la API | PHP 8.4 con FrankenPHP en modo clásico (sin worker persistente: no hace falta resetear Spatie entre peticiones). |
| Cola, caché y bloqueos | Driver `database` (sin Redis). Cubre el almacén compartido del limitador de Nominatim. |
| Archivos y copias | AWS S3 en `eu-south-2` (Madrid). Buckets separados por entorno y uno de copias con otra clave. Réplica de archivos en `eu-west-3` (París). |
| Copias de la base | Contenedor propio: volcado diario cifrado con `age` + binlogs cada 15 min (RPO 15 min), retención 7/4/12 con Object Lock. |
| Verificación en dos pasos | TOTP (app de autenticación) con 10 códigos de recuperación. Opcional para todos (decisión del 2026-10-14, que se aparta del protocolo global de datos); la obligatoriedad para Titular, Super-administrador y `roles.manage` queda implementada tras `gesfar.app.two_factor_enforced` (desactivada). |
| CAPTCHA | Cloudflare Turnstile en alta, solicitud de demostración y envío de la invitación pública. |
| Email | Proveedor transaccional en la UE: Amazon SES (`eu-west-1`) por defecto; configurable. SPF, DKIM y DMARC en el dominio. |
| Imágenes | Construidas en GitHub Actions y publicadas en GitHub Container Registry (GHCR), etiquetadas por commit. Dokploy despliega una etiqueta concreta (vuelta atrás = etiqueta anterior). |

## 3. Arquitectura

### 3.1 Servicios por entorno (Docker Compose en Dokploy)

| Servicio | Imagen | Función |
|---|---|---|
| `api` | `ghcr.io/<org>/gesfar-api:<sha>` | FrankenPHP sirve `public/`. No migra al arrancar. Healthcheck sobre `/up`. |
| `migrate` | misma | Una vez por despliegue: `php artisan migrate --force && php artisan gesfar:sync-permissions`, con el usuario de base de datos de migraciones. Si falla, `api`, `worker` y `scheduler` no arrancan (`depends_on: service_completed_successfully`). |
| `worker` | misma | `php artisan queue:work --tries=3 --max-time=3600`, `restart: unless-stopped`. |
| `scheduler` | misma | `php artisan schedule:work`. |
| `mariadb` | `mariadb:11.4` | Volumen persistente, binlogs activados (`log_bin`, `binlog_format=ROW`, `expire_logs_days=8`), sin puerto publicado, `character-set-server=utf8mb4`. |
| `backup` | `ghcr.io/<org>/gesfar-backup:<sha>` | Solo producción (§5.1). |

- Red interna propia por entorno; solo `api` se une a la red de Traefik de Dokploy.
- Límites (`deploy.resources.limits`): producción `api` 1 GB / 1 CPU, `worker` 512 MB, `scheduler` 256 MB, `mariadb` 1 GB, `backup` 256 MB; staging, la mitad.
- Usuarios de MariaDB: `gesfar_app` (SELECT, INSERT, UPDATE, DELETE, LOCK TABLES sobre la base), `gesfar_migrate` (además ALTER, CREATE, DROP, INDEX, REFERENCES), `gesfar_backup` (SELECT, LOCK TABLES, SHOW VIEW, EVENT, TRIGGER, RELOAD, REPLICATION CLIENT, BINLOG MONITOR). Un script de inicialización los crea en el primer arranque.

### 3.2 Imagen de la API

- `api/Dockerfile` multi-etapa: dependencias de Composer sin dev (`--no-dev --optimize-autoloader`), extensiones `pdo_mysql`, `intl`, `gd`, `zip`, `bcmath`, `pcntl`, `exif`, `opcache` y `fileinfo` con libmagic del sistema; usuario sin privilegios; `config:cache`, `route:cache`, `event:cache` y `view:cache` al arrancar (las variables llegan en ejecución, no en el build).
- La comprobación de libmagic sobre DOCX, XLSX, ODT y ODS (backlog) se hace en la integración continua dentro de la imagen.

### 3.3 Proxy y red

- `trustProxies` restringido a la red de Traefik (`TRUSTED_PROXIES` por variable, rango de la red Docker), con `X-Forwarded-For`, `-Host`, `-Port` y `-Proto`. Sin él, los limitadores verían la IP del proxy.
- HTTPS con Let's Encrypt en Traefik. `APP_URL` y `FRONT_URL` reales (Nominatim exige `APP_URL` en el User-Agent).

### 3.4 Comprobación de salud

- `GET /up` (ruta de Laravel ampliada): 200 si responde la base de datos y la cola no tiene trabajos con más de 15 minutos de antigüedad; 503 si no. Sin datos de clientes en la respuesta. Ruta pública con su limitador; entra en `PUBLIC_API_ROUTES`.

## 4. Cambios de código (7A)

### 4.1 Verificación en dos pasos (API)

- Columnas en `users`: `two_factor_secret` (cast `encrypted`), `two_factor_recovery_codes` (JSON de hashes), `two_factor_confirmed_at`. Ninguna en `$fillable`.
- Librería: `pragmarx/google2fa` (TOTP RFC 6238, ventana ±1 intervalo). Códigos de recuperación: 10, de 10 caracteres, guardados con `Hash::make`; cada uno sirve una vez.
- **Configurar (usuario autenticado):** `POST /me/two-factor` genera el secreto (no confirmado) y devuelve la URI `otpauth://` y el secreto para el QR; `POST /me/two-factor/confirm {code}` lo confirma y devuelve los códigos de recuperación (única vez que salen en claro); `POST /me/two-factor/recovery-codes` los regenera (pide contraseña); `DELETE /me/two-factor` lo desactiva (pide contraseña; prohibido si es obligatorio para su rol).
- **Login en dos pasos:** si el usuario tiene 2FA confirmado, `POST /auth/login` correcto no emite token: devuelve `{data: {two_factor: true, challenge: <token>}}`, con un token de reto opaco (aleatorio, guardado como hash, 5 minutos, un solo uso, ligado al usuario). `POST /auth/two-factor {challenge, code | recovery_code}` emite el token de Sanctum y la sesión. Limitador propio (`throttle:two-factor`, 5/min por reto y por IP). Fallos y éxitos se auditan (`auth.two_factor_failed`, `auth.login` como hoy).
- **Obligatoria:** `TwoFactorPolicy::required($user)`: Super-administrador, rol Titular o permiso `roles.manage`. Si es obligatoria y no está confirmada, el login emite un token con la habilidad Sanctum `two-factor-setup` solamente; el middleware `EnsureTwoFactor` (en los grupos `tenant`, `tenant.billing` y `platform`) responde 403 `TWO_FACTOR_REQUIRED` a todo salvo `/auth/me`, `/auth/logout` y `/me/two-factor*`. La sesión (`/auth/me`) incluye `two_factor: {enabled, required}`.
- **Restablecer:** `DELETE /users/{user}/two-factor` (Titular, mismo cliente; techo de privilegios) borra el secreto y los códigos, revoca los tokens del usuario y se audita (`user.two_factor_reset`). Super-administrador: comando `gesfar:reset-two-factor {email}`.
- Auditoría: `user.two_factor_enabled`, `user.two_factor_disabled`, `user.two_factor_reset`, `auth.two_factor_failed` (catálogo de `config/gesfar/audit.php`).

### 4.2 Límites y CAPTCHA (API)

- **Login por IP:** el limitador `login` añade un límite global por IP (30/min y 200/hora sumando todos los emails) al actual por email+IP.
- **Turnstile:** contrato `App\Contracts\CaptchaVerifier` (real `TurnstileVerifier` contra `challenges.cloudflare.com/turnstile/v0/siteverify`; pruebas `Tests\Support\FakeCaptchaVerifier`, enlazado en `TestCase`). Regla `ValidCaptcha` en `POST /public/signup`, `POST /public/demo-requests` y `POST /public/center-invitations/{token}` (campo `captcha_token`). Sin `TURNSTILE_SECRET_KEY` fuera de local/testing, la API responde 500 al arrancar esas rutas (como el secreto del webhook de Stripe). Si Cloudflare no responde: 503 `CAPTCHA_UNAVAILABLE`.

### 4.3 Integridad de datos (API)

- Migración: `roles.team_id` NOT NULL con FK a `tenants` (restrict). Antes, una comprobación aborta la migración si hay roles sin `team_id` (no corrige datos sola).
- `CHECK (is_superadmin = 0 OR tenant_id IS NULL)` en `users` (y su inversa: un usuario no superadmin tiene cliente).
- `DB_CONNECTION=mysql` documentado como obligatorio en producción.

### 4.4 Exportación de un cliente (API)

- `php artisan gesfar:export-tenant {tenant} {--output=}`: genera un ZIP con un JSON por tabla de cliente (todas las que registran purgador, descubiertas por el tag `gesfar.purgers` o una lista explícita probada contra el esquema), los campos cifrados ya descifrados, y la carpeta `files/` con todos sus archivos. El ZIP se cifra con `age` (clave pública por opción `--recipient` o `EXPORT_AGE_RECIPIENT`) y se sube a `s3://<bucket-copias>/exports/` o al disco local indicado. Se audita en el propio cliente (`tenant.exported`, sin autor).
- Prueba: contiene todas las tablas con `tenant_id` del esquema (comparando con `information_schema`) y ningún registro de otro cliente.
- `gesfar:purge-tenants` exporta antes de purgar (si `EXPORT_BEFORE_PURGE=true`, por defecto en producción).

### 4.5 Stripe (API)

- `afterCommit()` en el constructor de `BillingNotification` (backlog 6A).
- Errores de Stripe (`ApiErrorException`, conexión) en `StripeBillingGateway` → `ApiException` 502 `PAYMENT_PROVIDER_ERROR` o 503 `PAYMENT_PROVIDER_UNAVAILABLE`.
- Eventos fuera de orden: `TenantBillingSync` ignora un evento de suscripción cuyo `created` sea anterior al último aplicado a esa suscripción (`subscriptions.stripe_event_at`).

### 4.6 Web

- **Login en dos pasos:** si la API devuelve `two_factor: true`, el formulario pide el código (o un código de recuperación) y completa con `POST /auth/two-factor` desde el `authorize` de next-auth.
- **Perfil, «Verificación en dos pasos»:** activar (QR generado en el navegador con `qrcode`, secreto visible para copiar), confirmar, ver los códigos de recuperación una vez (descargar o copiar), regenerar y desactivar (si no es obligatoria).
- **Obligatoria:** si la sesión trae `two_factor.required && !enabled`, el layout `(app)` y el de plataforma llevan a `/configurar-verificacion` y no dejan salir hasta confirmarla.
- **Usuarios:** «Restablecer verificación en dos pasos» en la ficha (Titular), con confirmación.
- **Turnstile:** widget en alta, solicitud de demostración e invitación pública (`@marsidev/react-turnstile`); el token viaja como `captcha_token`.
- **Cabeceras:** CSP en `next.config.ts` (`default-src 'self'`; `connect-src` la API, Turnstile y Stripe; `img-src` self, data:, blob:, las teselas de OpenStreetMap y el bucket de archivos; `frame-src` Turnstile y Stripe; `script-src` self y Turnstile, con nonce si Next lo exige), `Strict-Transport-Security: max-age=31536000; includeSubDomains` (sin `preload`), `X-Content-Type-Options`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` mínima.
- `NEXT_PUBLIC_API_URL` obligatoria: el build falla sin ella.
- `sharp` como dependencia de producción.
- `SessionGuard` no expulsa al login en las rutas de `(public)` (backlog 4).

### 4.7 Integración continua

- `api.yml`: servicio MariaDB, `composer audit`, Pint, Larastan, Pest.
- `web.yml`: `pnpm audit --prod`, lint, format:check, typecheck, test, build.
- `docker.yml`: al fusionar en `develop` o `main`, construye las imágenes `gesfar-api` y `gesfar-backup`, arranca `api` con un MariaDB de servicio, migra contra él y comprueba `/up` y la detección de tipos de archivo; publica en GHCR con la etiqueta del commit y `develop`/`main`.

## 5. Copias y recuperación (7B)

### 5.1 Contenedor `backup`

- Imagen mínima con `mariadb-client`, `zstd`, `age`, `aws-cli` y `supercronic`; scripts en `ops/backup/`.
- `03:30` (Europe/Madrid): `mariadb-dump --single-transaction --routines --triggers --events --master-data=2 --hex-blob` → `zstd` → `age -r <AGE_RECIPIENT>` → `s3://gesfar-backups/db/daily/<fecha>.sql.zst.age`; domingos también `weekly/`, día 1 también `monthly/`. Manifiesto con tamaño, SHA-256 y posición del binlog.
- Cada 15 min: `FLUSH BINARY LOGS`, cifrado y subida de los binlogs cerrados a `binlogs/`.
- Credenciales: usuario IAM que solo puede `PutObject` en el bucket de copias (sin leer ni borrar).
- Alertas: si un paso falla, email a `OPS_ALERT_EMAIL` (SES); `heartbeat` a un monitor externo (Better Stack o UptimeRobot) después de cada copia correcta, que avisa si pasan más de 26 h.

### 5.2 Retención

- Reglas de ciclo de vida: `daily/` 7 días, `weekly/` 35, `monthly/` 400, `binlogs/` 8. Object Lock en modo «compliance» con la misma retención por prefijo (por objeto al subir).

### 5.3 Archivos

- Bucket de archivos de producción: versionado, SSE-KMS, versiones no actuales 90 días, Block Public Access, replicación a `eu-west-3`. Staging: bucket propio, sin réplica.
- Se comprueban la URL firmada con `ResponseContentDisposition` en S3 real y la descarga desde la web (backlog).

### 5.4 Claves

- `APP_KEY` y `APP_PREVIOUS_KEYS`, la clave privada de `age`, las claves raíz de AWS y sus códigos de recuperación: fuera del servidor y aparte de las copias (gestor de contraseñas y copia offline). El runbook lo exige antes del primer despliegue.

## 6. Procedimientos escritos (`docs/superpowers/runbooks/`)

1. `despliegue.md`: desplegar una etiqueta, migraciones, vuelta atrás, vaciar la cola si cambia una clase encolada.
2. `instalacion-produccion.md`: variables por servicio, usuarios de la base, Super-administrador, Stripe real, DNS, SES, Turnstile, Vercel.
3. `restauracion-prueba.md` y `ops/backup/restore-test.sh`: restaura la última copia y binlogs en un MariaDB temporal, comprueba tablas y recuentos, lo destruye y registra el resultado (`docs/superpowers/runbooks/registro-restauraciones.md`). Mensual.
4. `recuperar-cliente.md` y `ops/backup/restore-tenant.sh {tenant_id}`: restaura en una base temporal y copia solo las filas del cliente (orden de tablas por FK), sin tocar a los demás.
5. `recuperar-momento.md`: volcado + binlogs hasta una hora concreta (`mariadb-binlog --stop-datetime`).
6. `rotar-claves.md`: `APP_KEY` con `APP_PREVIOUS_KEYS` (y re-cifrado), claves AWS, clave `age`.
7. `incidente-seguridad.md`: revocar tokens y claves, avisar a clientes y a la AEPD en 72 h, conservar pruebas.

Staging se rellena con un seeder de datos ficticios (`StagingDemoSeeder`), nunca con datos de producción.

## 7. Pruebas

- **API:** 2FA (activar, confirmar, login en dos pasos, reto caducado o reutilizado, códigos de recuperación de un solo uso, obligatoria por rol con 403 `TWO_FACTOR_REQUIRED`, restablecer con techo de privilegios, límites, auditoría); limitador de login por IP; CAPTCHA con `FakeCaptchaVerifier` en las tres rutas; restricciones de la base; exportación (todas las tablas de cliente, cifrado, nada de otro cliente); errores y orden de eventos de Stripe; `/up` (200, 503 con cola atascada); `RouteAuditTest` con las rutas nuevas.
- **Web:** login con código, configuración en el perfil, bloqueo hasta configurarla, restablecer desde la ficha, Turnstile en los formularios públicos, cabeceras.
- **Infraestructura:** build y arranque de la imagen con prueba de humo en CI; los scripts de copia y restauración se prueban con un MariaDB desechable en Docker (`ops/backup/test.sh`) y un S3 local (MinIO) desechable; nunca contra la base `gesfar`. En staging se ejecuta una restauración real.

## 8. Puesta en producción (7C)

Pasos del usuario, cada uno con su guía (en `instalacion-produccion.md`); Claude verifica lo verificable sin credenciales (DNS, cabeceras, `/up`, TLS):

1. Dominio y DNS (`app`, `api`, `staging-app`, `staging-api`), SPF, DKIM y DMARC.
2. AWS: cuenta con 2FA, buckets y políticas, KMS, réplica, SES fuera del sandbox, usuarios IAM (API, copias).
3. Dokploy: proyecto, entornos, variables, acceso a GHCR.
4. Vercel: proyecto, producción y Preview, variables.
5. Staging completo: runbook de Stripe en modo de pruebas, emails, S3, Turnstile, 2FA, restauración de prueba.
6. Revisión legal de `web/src/content/legal.ts` y decisión sobre Verifactu (bloquea abrir el alta pública, no el despliegue).
7. Producción: Stripe real (precios, Tax Rate, portal sin cambio de plan, webhook), primera copia y restauración de prueba, Super-administrador con 2FA, abrir el alta.

## 9. Planes

- **7A-1, API:** 2FA, límites, CAPTCHA, integridad, exportación, Stripe, `/up`, `trustProxies`.
- **7A-2, web:** login y perfil 2FA, bloqueo obligatorio, Turnstile, cabeceras, `NEXT_PUBLIC_API_URL`, `sharp`, `SessionGuard`.
- **7B, infraestructura:** Dockerfile, compose de producción y staging, CI (`docker.yml` y auditorías), contenedor y scripts de copias con sus pruebas, runbooks.

Van en la rama `feature/hito7-despliegue` y se fusionan juntos. Ninguna tarea ejecuta comandos destructivos contra la base de desarrollo (`gesfar`); las pruebas de copias usan contenedores desechables.
