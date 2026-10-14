# Hito 7B: Plan de implementación de la infraestructura y la operación

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo (Goal):** dejar listo todo lo necesario para operar Gesfar en producción y staging sin tocar el código de la aplicación: la imagen Docker de la API, los compose de Dokploy, el contenedor de copias cifradas con sus scripts de restauración (completa, a un momento exacto y de un solo cliente) probados con contenedores desechables, la integración continua de imágenes y auditorías, el seeder de staging y los siete procedimientos escritos.

**Arquitectura (Architecture):**
- `api/Dockerfile`: FrankenPHP 1.13 con PHP 8.4 en modo clásico, extensiones de la spec, `age`, usuario `www-data`, cachés de Laravel al arrancar (`docker/entrypoint.sh`). La misma imagen sirve para `api`, `migrate`, `worker` y `scheduler`.
- `ops/dokploy/`: un compose por entorno (`compose.production.yml`, `compose.staging.yml`) con red interna propia, `migrate` como servicio de un solo uso del que dependen `api`, `worker` y `scheduler`, MariaDB 11.4 con binlogs y tres usuarios creados por `mariadb/10-gesfar-users.sh`; `check-env.sh` (variables y redes) y `smoke.sh` (arranque real en local).
- `ops/backup/`: imagen Alpine con `mariadb-client`, `mariadb-binlog`, `zstd`, `age`, `aws-cli` y `supercronic`; scripts dentro de la imagen (`bin/`: copia diaria, binlogs, restaurar, verificar, extraer y aplicar un cliente) y envoltorios para el anfitrión (`restore-test.sh`, `restore-tenant.sh`) que crean y destruyen un MariaDB temporal. `test.sh` lo prueba todo con MariaDB, MinIO (Object Lock) y Mailpit desechables.
- `.github/workflows/docker.yml`: construye las dos imágenes, comprueba libmagic, `age`, migraciones, `/up` (200 y 503), los compose, las copias, y publica en GHCR con la etiqueta del commit y de la rama. `web.yml` añade `pnpm audit --prod`.
- `docs/superpowers/runbooks/`: despliegue, instalación (con la guía de 7C), prueba de restauración (y su registro), recuperar un cliente, recuperar a un momento, rotar claves e incidente de seguridad.

**Stack técnico (Tech Stack):** Docker 29 y Compose v5 (comprobados en local), `dunglas/frankenphp:1.13-php8.4-trixie`, `composer:2.10`, `mariadb:11.4`, `alpine:3.22` (mariadb-client 11.4.12, age 1.2.1, aws-cli 2.27, supercronic 0.2.33), `pgsty/minio:RELEASE.2026-08-04T00-00-00Z` (las imágenes oficiales de MinIO ya no se publican en Docker Hub), `axllent/mailpit:v1.31`, `koalaman/shellcheck:v0.11.0` y `rhysd/actionlint:1.7.12` (no hay `shellcheck` ni `actionlint` instalados: se usan sus imágenes), GitHub Actions, Laravel 12 y Pest para el seeder. Sin dependencias nuevas de Composer ni de pnpm.

**Especificación (Spec):** `docs/superpowers/specs/2026-10-14-gesfar-hito7-despliegue-design.md`: §3.1 y §3.2 completos, §4.7 (`docker.yml` y `pnpm audit --prod` en `web.yml`; `api.yml` es del plan 7A-1), §5, §6 completos (con el `StagingDemoSeeder`) y la guía de §8 dentro de `instalacion-produccion.md`. Es el tercero de los planes del hito 7 en la rama `feature/hito7-despliegue` y se ejecuta **después** de 7A-1 (`docs/superpowers/plans/2026-10-14-hito7a1-produccion-api.md`) y 7A-2: da por hechos `GET /up` en JSON (`{"status":"up"}` 200 / `{"status":"down"}` 503, cola atascada si un trabajo tiene `available_at` de hace más de 15 minutos), `gesfar:export-tenant`, `two_factor_challenges` y las variables de entorno de su sección «Variables de entorno nuevas (para 7B)».

## Desviaciones del contrato

Concreciones o cambios respecto a la spec, todos comprobados con prototipos en local (Docker 29) antes de escribir este plan:

1. **Binlogs en el directorio de datos** (`--log-bin=mysql-bin`, sin volumen aparte): el contenedor de MariaDB solo da permisos al directorio de datos; un volumen propio para binlogs no arranca (`Permission denied`). El servicio `backup` monta `mariadb-data` en solo lectura y corre como `999:999` (el usuario `mysql` de la imagen oficial) para leer los `mysql-bin.*` (0660).
2. **El usuario IAM de copias necesita `s3:PutObject` y `s3:PutObjectRetention`** (la spec dice solo `PutObject`): el bloqueo «compliance» se pone por objeto al subirlo y S3 exige ese permiso. Sigue sin poder leer, listar ni borrar (lo prueba `test.sh` con una política equivalente en MinIO).
3. **Nombres de las copias `db/<daily|weekly|monthly>/<YYYY-MM-DD_HHMMSS>.sql.zst.age`** con su `…manifest.json` al lado (la spec dice `<fecha>`): con la hora, una copia manual no pisa la de las 03:30 y la restauración a un momento elige la última anterior. Binlogs en `binlogs/<época>/mysql-bin.NNNNNN.zst.age`: la época cambia si MariaDB vuelve a numerar desde `000001` (volumen nuevo), para que nunca se mezclen dos series.
4. **Email por SMTP de SES** en la API (`MAIL_MAILER=smtp`, `email-smtp.eu-west-1.amazonaws.com:587`) y en las alertas del contenedor de copias (`curl` SMTP): el mailer `ses` de Laravel usa `AWS_DEFAULT_REGION`, que es `eu-south-2` (S3), y SES está en `eu-west-1`.
5. **`fileinfo` usa la libmagic que trae PHP** (la spec dice «la del sistema»): las imágenes oficiales de PHP compilan `fileinfo` con su base de datos propia y no hay opción para cambiarla. Lo que importa (DOCX, XLSX, ODT y ODS con su MIME y un ZIP cualquiera como `application/zip`) se comprueba dentro de la imagen en la CI (`api/docker/check-mimes.php`); con FrankenPHP 1.13 / PHP 8.4.26 pasa.
6. **Staging con el servicio `backup` bajo el perfil `copias`** (apagado por defecto): la spec dice «staging sin copias» y, a la vez, «en staging se ejecuta una restauración real». Se enciende solo para el ensayo de 7C con un bucket `gesfar-backups-staging`.
7. **La imagen de la API lleva `age`** (Debian 1.2.1): lo necesita `gesfar:export-tenant` de 7A-1.
8. **`APP_MAINTENANCE_DRIVER=cache` con `APP_MAINTENANCE_STORE=database`** en los compose: con el driver `file`, `php artisan down` solo afectaría al contenedor donde se ejecuta.
9. **Sin `HEALTHCHECK` en la imagen** (`HEALTHCHECK NONE`): la imagen base trae uno contra la API de administración de Caddy, que se desactiva, y `worker`/`scheduler` saldrían «unhealthy». El compose declara el de `api` sobre `/up`.
10. **Recuperar un cliente inserta solo las filas que faltan** (`INSERT IGNORE` en una transacción con comprobación de huérfanas y `SIGNAL`), no revierte filas modificadas ni restaura tokens, enlaces de contraseña o retos de dos pasos. Es lo seguro sin tocar a los demás clientes; el runbook explica cómo revertir un cambio a mano con el SQL generado.
11. **Límites de CPU** en `worker` (0,5) y `scheduler` (0,25) además de los de memoria de la spec; `migrate` 512 MB / 1 CPU. Staging, la mitad.
12. **No hay interruptor del alta pública**: «abrir el alta» (§8.7) es enlazar y anunciar `/registro`; la ruta existe desde el despliegue. Queda escrito en `instalacion-produccion.md`.
13. **`exports/` caduca a los 400 días** (ciclo de vida del bucket de copias); la spec no lo fija y es el mismo plazo que las copias mensuales, que ya contienen esos datos.

## Global Constraints (restricciones globales)

- Todas las reglas de `CLAUDE.md` siguen vigentes. Este plan **no cambia código de la aplicación** salvo el seeder (`api/database/seeders/StagingDemoSeeder.php`), una clave de configuración (`gesfar.app.staging_demo_password`) y una línea de `api/.env.example`. Nada de 2FA, CAPTCHA, `/up` ni web (planes 7A-1 y 7A-2).
- **Ningún comando destructivo contra la base de desarrollo `gesfar`:** prohibidos siempre `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe` y `DROP` sobre ella. **Ninguna tarea ejecuta `php artisan migrate` contra `gesfar` ni se conecta a ella.** Las pruebas de PHP van contra `gesfar_test` (`composer test` / `./vendor/bin/pest`, `RefreshDatabase`); las de infraestructura (`ops/backup/test.sh`, `ops/dokploy/smoke.sh`, la prueba de humo de la tarea 1, `docker.yml`) crean y destruyen sus propios contenedores (MariaDB, MinIO, Mailpit), sin puertos de base publicados y nunca contra AWS real.
- **Nada de credenciales reales en el repositorio:** solo plantillas (`*.env.example`) con marcadores `<…>`; el dominio es `<dominio>` y la organización de GitHub `<org>`. `.gitignore` excluye `ops/**/*.env` y `*age-identity*`.
- Versiones fijadas (comprobadas con `docker pull` el 2026-10-14): `dunglas/frankenphp:1.13-php8.4-trixie`, `composer:2.10`, `mariadb:11.4`, `alpine:3.22`, `pgsty/minio:RELEASE.2026-08-04T00-00-00Z`, `axllent/mailpit:v1.31`, `koalaman/shellcheck:v0.11.0`, `rhysd/actionlint:1.7.12`, acciones `actions/checkout@v4`, `docker/setup-buildx-action@v3`, `docker/build-push-action@v6`, `docker/login-action@v3`.
- Valores literales de la spec: servicios `api`, `migrate`, `worker`, `scheduler`, `mariadb`, `backup`; `migrate` = `php artisan migrate --force && php artisan gesfar:sync-permissions`; `worker` = `php artisan queue:work --tries=3 --max-time=3600`; `scheduler` = `php artisan schedule:work`; MariaDB `log_bin`, `binlog_format=ROW`, `expire_logs_days=8`, `character-set-server=utf8mb4`; límites de producción `api` 1 GB / 1 CPU, `worker` 512 MB, `scheduler` 256 MB, `mariadb` 1 GB, `backup` 256 MB (staging, la mitad); usuarios `gesfar_app` (SELECT, INSERT, UPDATE, DELETE, LOCK TABLES), `gesfar_migrate` (además ALTER, CREATE, DROP, INDEX, REFERENCES), `gesfar_backup` (SELECT, LOCK TABLES, SHOW VIEW, EVENT, TRIGGER, RELOAD, REPLICATION CLIENT, BINLOG MONITOR); copia a las `03:30` Europe/Madrid con `mariadb-dump --single-transaction --routines --triggers --events --master-data=2 --hex-blob`; binlogs cada 15 minutos; retención 7/35/400 días y binlogs 8, Object Lock «compliance»; heartbeat tras cada copia correcta (aviso a las 26 h); extensiones `pdo_mysql`, `intl`, `gd`, `zip`, `bcmath`, `pcntl`, `exif`, `opcache`, `fileinfo`; `config:cache`, `route:cache`, `event:cache` y `view:cache` al arrancar.
- Scripts del anfitrión (`ops/backup/*.sh`, `ops/dokploy/*.sh`) compatibles con **bash 3.2** (el de macOS): sin `mapfile`, sin `${var,,}`, arrays vacíos con `${a[@]+"${a[@]}"}` y nada de `comando | grep -q` con `pipefail` (usar `grep -q … <<<"$(comando)"`). Los de la imagen (`ops/backup/bin/*.sh`) usan bash 5 de Alpine. Todos pasan `shellcheck -x --source-path=SCRIPTDIR` sin avisos.
- Textos para personas en español; código, nombres de ficheros y variables en inglés. Commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Comandos desde la raíz del repositorio salvo que se indique `cd api`. En zsh (la shell local) los bloques con arrays van dentro de `bash <<'SH' … SH`.

## Review Focus

1. **Una restauración que «funciona» con datos incompletos:** si falta un binlog entre la copia y el momento pedido (o el primero, el que contiene la posición de la copia), `restore-db.sh` se detiene con `falta el binlog …` / `hueco en los binlogs` en vez de restaurar en silencio un estado más antiguo; y `--stop-datetime` incluye lo de justo antes y excluye lo de justo después. Lo prueban las comprobaciones «Hueco en los binlogs» y «Recuperación a un momento exacto» de `test.sh` (tarea 4).
2. **Recuperar un cliente sin tocar a los demás ni dejar basura:** el cliente 2 recupera incidencias, comentarios, albaranes y líneas borrados mientras el cliente 1 conserva su cambio posterior; una fila huérfana (`incident_comments.incident_id` que no existe) hace `SIGNAL`, el cliente `mariadb` sale con error y no queda nada insertado. Lo prueban «Recuperar un solo cliente» y «Una fila huérfana deshace toda la inserción» (tarea 5).
3. **Copias que el atacante del servidor no puede leer ni borrar:** el objeto está cifrado (cabecera `age-encryption.org/v1`, sin `CREATE TABLE` legible), bloqueado en «compliance» con 7 y 400 días según el prefijo, y el usuario de copias no puede leerlo. Lo prueban las comprobaciones 4 a 7 de `test.sh` (tarea 3).
4. **Una copia que falla en silencio:** con una contraseña mala, `backup-daily.sh` termina con error y llega un email `[Gesfar prueba] Fallo en backup-daily` a `OPS_ALERT_EMAIL`; el heartbeat solo se envía tras una copia correcta. Lo prueban «Alerta por email» y «heartbeat enviado tras la copia» (tarea 3).
5. **Derivas silenciosas entre código e infraestructura:** una variable nueva en `api/.env.example` que no llega a los contenedores (`check-env.sh`, tarea 6, con su prueba negativa en el paso 2) y una tabla nueva con `tenant_id` que la recuperación por cliente no conoce (`extract-tenant.sh --check-schema`, comprobación «--check-schema detecta tablas de cliente nuevas», tarea 5).

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `api/Dockerfile`, `api/.dockerignore`, `api/docker/Caddyfile`, `api/docker/php.ini`, `api/docker/entrypoint.sh` | Imagen de la API | 1 |
| `api/docker/check-mimes.php` | Comprobación de libmagic dentro de la imagen | 1 |
| `api/database/seeders/StagingDemoSeeder.php`, `api/config/gesfar/app.php`, `api/.env.example` | Datos ficticios de staging | 2 |
| `api/tests/Feature/Console/StagingDemoSeederTest.php` | Pruebas del seeder | 2 |
| `ops/dokploy/mariadb/10-gesfar-users.sh` | Usuarios de MariaDB (primer arranque y rotación) | 3 |
| `ops/backup/Dockerfile`, `ops/backup/crontab` | Imagen y horario de las copias | 3 |
| `ops/backup/bin/lib.sh` | Funciones comunes (alertas, S3 con Object Lock, época, tablas de cliente) | 3, 5 |
| `ops/backup/bin/backup-daily.sh`, `ops/backup/bin/backup-binlogs.sh` | Copia diaria y binlogs | 3 |
| `ops/backup/test.sh` | Prueba de extremo a extremo con contenedores desechables | 3, 4, 5 |
| `ops/backup/bin/restore-db.sh`, `ops/backup/bin/verify-restore.sh` | Restaurar (con `--stop-datetime`) y comprobar | 4 |
| `ops/backup/host-lib.sh`, `ops/backup/restore-test.sh` | MariaDB temporal y prueba de restauración en el anfitrión | 4 |
| `docs/superpowers/runbooks/restauracion-prueba.md`, `registro-restauraciones.md`, `recuperar-momento.md`, `.gitignore` | Procedimientos 3 y 5 | 4 |
| `ops/backup/bin/extract-tenant.sh`, `ops/backup/bin/apply-tenant.sh`, `ops/backup/restore-tenant.sh` | Recuperar un cliente | 5 |
| `docs/superpowers/runbooks/recuperar-cliente.md` | Procedimiento 4 (y exportación de un cliente) | 5 |
| `ops/dokploy/compose.production.yml`, `ops/dokploy/compose.staging.yml`, `ops/dokploy/production.env.example`, `ops/dokploy/staging.env.example` | Compose de Dokploy y plantillas de variables | 6 |
| `ops/dokploy/check-env.sh`, `ops/dokploy/smoke.sh` | Comprobaciones de los compose | 6 |
| `.github/workflows/docker.yml`, `.github/workflows/web.yml` | Integración continua | 7 |
| `docs/superpowers/runbooks/despliegue.md`, `instalacion-produccion.md`, `rotar-claves.md`, `incidente-seguridad.md` | Procedimientos 1, 2 (con 7C), 6 y 7 | 8 |
| `CLAUDE.md` | Reglas nuevas de infraestructura | 9 |

## Decisiones donde la especificación no concreta

1. **Scripts de restauración dentro de la imagen de copias** (mismas versiones de `mariadb-client`, `mariadb-binlog`, `age` y `aws-cli` que al copiar) y **envoltorios en el anfitrión** que crean el MariaDB temporal y ejecutan la imagen con el usuario del anfitrión (`--user $(id -u):$(id -g)`), para leer la clave de `age` y escribir los informes sin problemas de permisos.
2. **El manifiesto** (`created_at`, `database`, `key`, `size`, `sha256` del fichero cifrado, `binlog.{epoch,file,position}`) se sube junto a la copia; la restauración comprueba el SHA-256 antes de descifrar. La posición del binlog sale de la línea `-- CHANGE MASTER TO` del volcado (`awk` en la tubería, sin escribir el SQL en claro a disco).
3. **La cuenta de binlogs subidos vive en el volumen `backup-state`** (el usuario de S3 no puede listar). Se sube cada binlog cerrado una vez; la lista se poda con los que siguen en `SHOW BINARY LOGS`.
4. **Alertas por email solo de los scripts programados** (`ALERT_ON_FAILURE=true` en la imagen; los envoltorios de restauración lo ponen a `false`): cualquier salida con error, también `set -e` y `die`.
5. **Prueba de restauración**: «comprueba tablas y recuentos» = existen `migrations`, `tenants`, `users`, `roles` y `permissions`, hay migraciones y se imprime `tabla<TAB>filas` (`COUNT(*)`) de todas; en `test.sh` el recuento debe coincidir exactamente con el origen. El registro (`--record`) añade una fila Markdown a `registro-restauraciones.md`, también si falla.
6. **Tablas de un cliente** (`TENANT_TABLES` en `ops/backup/bin/lib.sh`, 30 entradas): `tenants`, las 21 tablas con `tenant_id`, `roles` y `model_has_*` (`team_id`), `role_has_permissions`, `pharmacy_user`, `center_pharmacy`, `center_user` y `subscription_items` (por su padre), en orden de claves ajenas. Fuera: `personal_access_tokens`, `password_set_tokens`, `two_factor_challenges` y `sessions`. `--check-schema` falla si aparece otra tabla con `tenant_id` o `team_id`.
7. **Seeder de staging sin Faker** (la imagen se construye con `--no-dev`): datos fijos, `CenterFactory::payload()` (método estático, no instancia la factoría), clientes de cortesía (`complimentary`), contraseña común `STAGING_DEMO_PASSWORD` (12+ caracteres) con `password_set_at`, sin emails ni avisos; solo con `APP_ENV` `staging` o `testing`; idempotente por el email de contacto del primer cliente.
8. **`smoke.sh` crea `dokploy-network` si no existe** (y la borra al salir) para arrancar el compose de producción tal cual en local con imágenes etiquetadas `ghcr.io/gesfar-smoke/…`.
9. **Las imágenes se construyen para `linux/amd64`** (el runner de GitHub Actions). Si el servidor de Dokploy fuera ARM, se añadiría `platforms: linux/arm64` a los pasos de `docker/build-push-action`.

---

### Task 1: Imagen Docker de la API

**Files:**
- Create: `api/docker/check-mimes.php`
- Create: `api/Dockerfile`
- Create: `api/.dockerignore`
- Create: `api/docker/Caddyfile`
- Create: `api/docker/php.ini`
- Create: `api/docker/entrypoint.sh`

**Interfaces:**
- Consumes: `GET /up` de 7A-1 (`{"status":"up"}`), `php artisan gesfar:sync-permissions`, `config/gesfar/files.php` (`mimes`).
- Produces: imagen `gesfar-api` (etiqueta local `gesfar-api:local`) que escucha en `:8080` como `www-data`, con `ENTRYPOINT ["gesfar-entrypoint"]` (cachés y `exec "$@"`), `CMD` FrankenPHP, binario `age` en el `PATH` y `docker/check-mimes.php` en `/app/docker/check-mimes.php`. Sin `HEALTHCHECK`. La usan las tareas 3 (`test.sh`), 6 (`smoke.sh`) y 7 (`docker.yml`).

- [ ] **Step 1: Escribir la comprobación de tipos de archivo**

Crear `api/docker/check-mimes.php`:

```php
<?php

declare(strict_types=1);

// Comprueba, dentro de la imagen, que finfo detecta por el contenido los ofimáticos que admite la API
// (config/gesfar/files.php). Si libmagic los viera como application/zip, la API los rechazaría.
// Uso: docker run --rm --entrypoint php <imagen> docker/check-mimes.php

$dir = sys_get_temp_dir().'/gesfar-mimes-'.bin2hex(random_bytes(4));
mkdir($dir);

/** @param array<string, string> $entries */
function makeZip(string $path, array $entries, bool $storeFirst = false): void
{
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $first = true;
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
        if ($first && $storeFirst) {
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }
        $first = false;
    }
    $zip->close();
}

$ooxmlTypes = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>';
$rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>';

$cases = [
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', ['[Content_Types].xml' => $ooxmlTypes, '_rels/.rels' => $rels, 'word/document.xml' => '<w:document/>'], false],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ['[Content_Types].xml' => $ooxmlTypes, '_rels/.rels' => $rels, 'xl/workbook.xml' => '<workbook/>'], false],
    'odt' => ['application/vnd.oasis.opendocument.text', ['mimetype' => 'application/vnd.oasis.opendocument.text', 'content.xml' => '<office:document-content/>'], true],
    'ods' => ['application/vnd.oasis.opendocument.spreadsheet', ['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet', 'content.xml' => '<office:document-content/>'], true],
    // Un ZIP cualquiera no debe pasar por ofimático (la API lo rechaza).
    'zip' => ['application/zip', ['notas.txt' => 'hola'], false],
];

$finfo = new finfo(FILEINFO_MIME_TYPE);
$failed = 0;

foreach ($cases as $extension => [$expected, $entries, $storeFirst]) {
    $path = "{$dir}/muestra.{$extension}";
    makeZip($path, $entries, $storeFirst);
    $detected = (string) $finfo->file($path);
    $ok = $detected === $expected;
    $failed += $ok ? 0 : 1;
    printf("%s %s: %s%s\n", $ok ? 'OK ' : 'MAL', $extension, $detected, $ok ? '' : " (se esperaba {$expected})");
}

array_map('unlink', glob("{$dir}/*") ?: []);
rmdir($dir);

exit($failed === 0 ? 0 : 1);
```

- [ ] **Step 2: Comprobar que aún no hay imagen**

Run: `docker build -t gesfar-api:local api`
Expected: FAIL con `failed to read dockerfile: open Dockerfile: no such file or directory`.

- [ ] **Step 3: Escribir el Dockerfile y sus ficheros**

Crear `api/Dockerfile`:

```dockerfile
# syntax=docker/dockerfile:1.7
# Imagen de la API de Gesfar (spec del hito 7, §3.2): FrankenPHP 1.13 con PHP 8.4 en modo clásico (sin worker
# persistente). La misma imagen sirve para api, migrate, worker y scheduler (cambia el comando). Las variables llegan en
# ejecución: las cachés de Laravel se generan al arrancar (docker/entrypoint.sh), nunca en el build.

FROM dunglas/frankenphp:1.13-php8.4-trixie AS base

# fileinfo viene compilada con la libmagic de PHP; la CI comprueba que detecta DOCX, XLSX, ODT y ODS (check-mimes.php).
# age cifra las exportaciones de clientes (gesfar:export-tenant).
RUN install-php-extensions pdo_mysql intl gd zip bcmath pcntl exif opcache \
 && apt-get update \
 && apt-get install -y --no-install-recommends age \
 && rm -rf /var/lib/apt/lists/* \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-gesfar.ini"
WORKDIR /app

FROM base AS vendor
COPY --from=composer:2.10 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

FROM base AS app
COPY --from=composer:2.10 /usr/bin/composer /usr/bin/composer
COPY --from=vendor /app/vendor ./vendor
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-interaction \
 && rm /usr/bin/composer \
 && mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views \
    storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache /data /config
COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/gesfar-entrypoint

USER www-data
ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr
EXPOSE 8080
# La imagen base trae un HEALTHCHECK contra la API de administración de Caddy (desactivada aquí). La comprobación de
# salud de api la declara el compose sobre /up; worker, scheduler y migrate no sirven HTTP.
HEALTHCHECK NONE
ENTRYPOINT ["gesfar-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
```

Crear `api/.dockerignore`:

```
# Contexto de api/Dockerfile: nada de secretos, dependencias de la máquina ni ficheros generados.
.git
.env
.env.*
!.env.example
vendor
node_modules
tests
phpunit.xml
.phpunit.cache
.phpunit.result.cache
storage/logs/*
storage/framework/cache/*
storage/framework/sessions/*
storage/framework/testing
storage/framework/views/*
storage/app/private/*
storage/app/public/*
storage/pail
bootstrap/cache/*.php
```

Crear `api/docker/Caddyfile`:

```
# FrankenPHP en modo clásico detrás de Traefik (que termina el TLS). Sin API de administración ni HTTPS propio.
{
	admin off
	auto_https off
	skip_install_trust
	frankenphp
}

:8080 {
	root * /app/public
	encode zstd gzip
	php_server
}
```

Crear `api/docker/php.ini`:

```ini
; Ajustes de producción de Gesfar (se cargan después de php.ini-production).
expose_php = Off
memory_limit = 256M
; Archivos de hasta 10 MB (config/gesfar/files.php) y hasta 10 adjuntos por incidencia en una petición.
upload_max_filesize = 12M
post_max_size = 130M
max_file_uploads = 20
opcache.enable = 1
opcache.enable_cli = 0
opcache.validate_timestamps = 0
opcache.memory_consumption = 128
opcache.max_accelerated_files = 20000
```

Crear `api/docker/entrypoint.sh` (y darle permiso de ejecución: `chmod +x api/docker/entrypoint.sh`):

```sh
#!/bin/sh
# Arranque de todos los contenedores de la API (api, migrate, worker, scheduler): las cachés se generan aquí porque
# dependen de las variables de entorno, que no existen al construir la imagen.
set -eu

php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan event:cache --no-interaction
php artisan view:cache --no-interaction

exec "$@"
```

- [ ] **Step 4: Construir y comprobar libmagic, `age` y el usuario**

Run: `docker build -t gesfar-api:local api`
Expected: termina con `naming to docker.io/library/gesfar-api:local` (la primera vez tarda unos minutos).

Run: `docker run --rm --entrypoint php gesfar-api:local docker/check-mimes.php`
Expected:
```
OK  docx: application/vnd.openxmlformats-officedocument.wordprocessingml.document
OK  xlsx: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet
OK  odt: application/vnd.oasis.opendocument.text
OK  ods: application/vnd.oasis.opendocument.spreadsheet
OK  zip: application/zip
```

Run: `docker run --rm --entrypoint sh gesfar-api:local -c 'age --version && id -un && php -m | grep -cE "^(pdo_mysql|intl|gd|zip|bcmath|pcntl|exif|fileinfo)$"'`
Expected: `1.2.1`, `www-data` y `8`.

Run: `docker image inspect gesfar-api:local --format '{{json .Config.Healthcheck}}'`
Expected: `{"Test":["NONE"]}`.

- [ ] **Step 5: Prueba de humo con un MariaDB desechable (nunca la base local)**

Run:

```bash
bash <<'SH'
set -euo pipefail
NET="gesfar-img-$$"
DB="${NET}-db"
docker network create "$NET" >/dev/null
trap 'docker rm -f -v "$DB" "${NET}-api" >/dev/null 2>&1; docker network rm "$NET" >/dev/null 2>&1' EXIT
docker run -d --name "$DB" --network "$NET" -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=gesfar mariadb:11.4 >/dev/null
until docker exec "$DB" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do sleep 2; done
ENV=(-e APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" -e APP_URL=http://localhost:8080
    -e DB_CONNECTION=mysql -e DB_HOST="$DB" -e DB_DATABASE=gesfar -e DB_USERNAME=root -e DB_PASSWORD=root)
docker run --rm --network "$NET" "${ENV[@]}" gesfar-api:local \
    sh -c 'php artisan migrate --force >/dev/null && php artisan gesfar:sync-permissions'
docker run -d --name "${NET}-api" --network "$NET" -p 18080:8080 "${ENV[@]}" gesfar-api:local >/dev/null
for _ in $(seq 1 30); do curl -fsS http://127.0.0.1:18080/up && break; sleep 1; done
echo
SH
```

Expected: `… permisos sincronizados.` y `{"status":"up"}` (y la salida de las cuatro cachés: `Configuration cached successfully.`, `Routes cached…`, `Events cached…`, `Blade templates cached…`). Si el puerto 18080 está ocupado, cambiarlo por otro libre.

- [ ] **Step 6: Commit**

```bash
git add api/Dockerfile api/.dockerignore api/docker
git commit -m "$(cat <<'MSG'
feat(api): imagen Docker con FrankenPHP, cachés al arrancar y comprobación de libmagic

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 2: `StagingDemoSeeder` (datos ficticios de staging)

**Files:**
- Create: `api/tests/Feature/Console/StagingDemoSeederTest.php`
- Create: `api/database/seeders/StagingDemoSeeder.php`
- Modify: `api/config/gesfar/app.php`
- Modify: `api/.env.example`

**Interfaces:**
- Consumes: `TenantRoleProvisioner::provision(Tenant)`, `PermissionCatalog::sync()`, `TenantContext::runAs()`/`id()`, `ShipmentCodes::next()`, `IncidentCodes::next()` (dentro de `DB::transaction`), `CenterFactory::payload()` (estático), `BaseRole::*`, `BillingStatus::Complimentary`, helpers de prueba `inTenant()`.
- Produces: `Database\Seeders\StagingDemoSeeder` con `TENANTS` (`[['slug' => 'norte', …], ['slug' => 'sur', …]]`), `DOMAIN = 'demo.gesfar.test'` y `static email(string $tenantSlug, string $user): string` (`titular.norte@demo.gesfar.test`); configuración `gesfar.app.staging_demo_password` (`STAGING_DEMO_PASSWORD`). La usan `ops/backup/test.sh` (tarea 3) y el compose de staging (tarea 6).

- [ ] **Step 1: Escribir las pruebas**

Crear `api/tests/Feature/Console/StagingDemoSeederTest.php`:

```php
<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Models\Center;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\StagingDemoSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

const STAGING_TEST_PASSWORD = 'staging-demo-password';

beforeEach(function () {
    config(['gesfar.app.staging_demo_password' => STAGING_TEST_PASSWORD]);
});

function stagingSeed(): void
{
    test()->artisan('db:seed', ['--class' => StagingDemoSeeder::class, '--force' => true])->assertSuccessful();
}

it('crea dos clientes de cortesía con farmacias, centros, usuarios de cada rol, albaranes e incidencias', function () {
    Notification::fake();
    Mail::fake();

    stagingSeed();

    $tenants = Tenant::query()->orderBy('id')->get();
    expect($tenants->pluck('name')->all())->toBe(['Farmacias Demo Norte', 'Farmacias Demo Sur']);

    $year = now()->timezone((string) config('gesfar.app.display_timezone'))->year;

    foreach ($tenants as $index => $tenant) {
        $slug = StagingDemoSeeder::TENANTS[$index]['slug'];
        expect($tenant->billing_status)->toBe(BillingStatus::Complimentary)
            ->and($tenant->max_users)->toBe(10);

        inTenant($tenant, function () use ($slug, $year): void {
            $pharmacyIds = Pharmacy::query()->pluck('id')->all();
            expect($pharmacyIds)->toHaveCount(2)
                ->and(Center::query()->count())->toBe(2)
                ->and(Shipment::query()->orderBy('id')->pluck('code')->all())->toBe(["ALB-{$year}-0001", "ALB-{$year}-0002"])
                ->and(Shipment::query()->orderBy('id')->pluck('status')->all())->toBe([Shipment::STATUS_DRAFT, Shipment::STATUS_PENDING])
                ->and(Shipment::query()->whereNotIn('pharmacy_id', $pharmacyIds)->count())->toBe(0)
                ->and(Incident::query()->pluck('code')->all())->toBe(["INC-{$year}-0001"])
                ->and(Incident::query()->firstOrFail()->description)->toContain('no enfría')
                ->and(IncidentComment::query()->count())->toBe(1);

            $users = User::inCurrentTenant()->orderBy('id')->get();
            expect($users->pluck('email')->all())->toBe(array_map(
                fn (string $handle): string => StagingDemoSeeder::email($slug, $handle),
                ['titular', 'farmaceutico', 'tecnico', 'conductor'],
            ))
                ->and($users->map(fn (User $user): array => $user->getRoleNames()->all())->all())
                ->toBe([['Titular'], ['Farmacéutico'], ['Técnico'], ['Conductor']])
                ->and($users[2]->centers()->count())->toBe(1);

            foreach ($users as $user) {
                expect(Hash::check(STAGING_TEST_PASSWORD, $user->password))->toBeTrue()
                    ->and($user->password_set_at)->not->toBeNull()
                    ->and($user->active)->toBeTrue();
            }
        });
    }

    Notification::assertNothingSent();
    Mail::assertNothingSent();
});

it('no duplica nada si se ejecuta otra vez', function () {
    stagingSeed();
    stagingSeed();

    expect(Tenant::query()->count())->toBe(2)
        ->and(User::query()->count())->toBe(8);
});

it('se niega a ejecutarse fuera de staging', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => $this->artisan('db:seed', ['--class' => StagingDemoSeeder::class, '--force' => true])->run())
        ->toThrow(RuntimeException::class, 'StagingDemoSeeder solo puede ejecutarse en staging.');
    expect(Tenant::query()->count())->toBe(0);
});

it('exige STAGING_DEMO_PASSWORD de 12 caracteres como mínimo', function (?string $password) {
    config(['gesfar.app.staging_demo_password' => $password]);

    expect(fn () => $this->artisan('db:seed', ['--class' => StagingDemoSeeder::class, '--force' => true])->run())
        ->toThrow(RuntimeException::class, 'STAGING_DEMO_PASSWORD');
    expect(Tenant::query()->count())->toBe(0);
})->with([null, 'corta']);
```

- [ ] **Step 2: Ejecutarlas y ver que fallan**

Run: `cd api && ./vendor/bin/pest tests/Feature/Console/StagingDemoSeederTest.php`
Expected: FAIL en las cinco (`Target class [Database\Seeders\StagingDemoSeeder] does not exist.` o equivalente).

- [ ] **Step 3: Configuración**

En `api/config/gesfar/app.php`, sustituir

```php
    'demo_notify_email' => env('DEMO_NOTIFY_EMAIL'),
```

por

```php
    'demo_notify_email' => env('DEMO_NOTIFY_EMAIL'),
    // Contraseña común de los usuarios de StagingDemoSeeder (solo staging).
    'staging_demo_password' => env('STAGING_DEMO_PASSWORD'),
```

En `api/.env.example`, justo después de la línea `SUPERADMIN_PASSWORD=`, añadir:

```
# Solo staging: contraseña de los usuarios de StagingDemoSeeder (12 caracteres como mínimo).
STAGING_DEMO_PASSWORD=
```

- [ ] **Step 4: Escribir el seeder**

Crear `api/database/seeders/StagingDemoSeeder.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BillingStatus;
use App\Enums\TenantStatus;
use App\Models\Center;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Incidents\IncidentCodes;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Permissions\TenantRoleProvisioner;
use App\Support\Shipments\ShipmentCodes;
use App\Support\Tenancy\TenantContext;
use Database\Factories\CenterFactory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Datos ficticios para staging (spec del hito 7, §6): dos clientes con farmacias, centros, usuarios de cada rol base,
 * albaranes e incidencias. Nunca datos de producción. Sin Faker (la imagen se construye sin dependencias de desarrollo).
 * Idempotente: si ya existe el primer cliente de demostración, no hace nada.
 */
class StagingDemoSeeder extends Seeder
{
    public const DOMAIN = 'demo.gesfar.test';

    /** @var list<array{slug: string, name: string, city: string}> */
    public const TENANTS = [
        ['slug' => 'norte', 'name' => 'Farmacias Demo Norte', 'city' => 'Valencia'],
        ['slug' => 'sur', 'name' => 'Farmacias Demo Sur', 'city' => 'Alicante'],
    ];

    public function run(PermissionCatalog $catalog, TenantRoleProvisioner $roles, TenantContext $context): void
    {
        if (! app()->environment(['staging', 'testing'])) {
            throw new RuntimeException('StagingDemoSeeder solo puede ejecutarse en staging.');
        }

        $password = (string) config('gesfar.app.staging_demo_password');
        if (mb_strlen($password) < 12) {
            throw new RuntimeException('Define STAGING_DEMO_PASSWORD (12 caracteres como mínimo) antes de sembrar staging.');
        }

        if (Tenant::query()->where('contact_email', self::email('norte', 'contacto'))->exists()) {
            $this->command->info('Los clientes de demostración ya existen: no se cambia nada.');

            return;
        }

        $catalog->sync();

        foreach (self::TENANTS as $definition) {
            DB::transaction(function () use ($definition, $password, $roles, $context): void {
                $tenant = new Tenant(['name' => $definition['name'], 'contact_email' => self::email($definition['slug'], 'contacto')]);
                $tenant->status = TenantStatus::Active;
                $tenant->forceFill([
                    'billing_status' => BillingStatus::Complimentary,
                    'trial_ends_at' => null,
                    'max_pharmacies' => 5,
                    'max_centers' => 5,
                    'max_users' => 10,
                ]);
                $tenant->save();

                $roles->provision($tenant);
                $context->runAs($tenant, function () use ($definition, $password): void {
                    $this->seedTenant($definition, $password);
                });
            });
        }

        $this->command->info('Clientes de demostración creados. Usuarios: titular|farmaceutico|tecnico|conductor.{norte|sur}@'.self::DOMAIN);
    }

    public static function email(string $tenantSlug, string $user): string
    {
        return "{$user}.{$tenantSlug}@".self::DOMAIN;
    }

    /**
     * @param  array{slug: string, name: string, city: string}  $definition
     */
    private function seedTenant(array $definition, string $password): void
    {
        $slug = $definition['slug'];
        $city = $definition['city'];

        $pharmacies = [
            Pharmacy::query()->create(['name' => "Farmacia {$city} Centro", 'city' => $city, 'province' => $city, 'zip_code' => '46001']),
            Pharmacy::query()->create(['name' => "Farmacia {$city} Puerto", 'city' => $city, 'province' => $city, 'zip_code' => '46002']),
        ];

        $owner = $this->user($slug, 'titular', 'Olga', BaseRole::OWNER, $password, $pharmacies);
        $this->user($slug, 'farmaceutico', 'Luis', BaseRole::PHARMACIST, $password, $pharmacies);
        $technician = $this->user($slug, 'tecnico', 'Ana', BaseRole::TECHNICIAN, $password, [$pharmacies[0]]);
        $driver = $this->user($slug, 'conductor', 'Pablo', BaseRole::DRIVER, $password, $pharmacies);

        $centers = [];
        foreach (['Los Olivos', 'El Pinar'] as $index => $name) {
            $center = Center::query()->create(array_replace(CenterFactory::payload(), [
                'nombre_centro' => "Residencia {$name} ({$city})",
                'ciudad' => $city,
                'provincia' => $city,
            ]));
            $center->forceFill(['created_by' => $owner->id])->save();
            $center->pharmacies()->attach($pharmacies[$index]->id);
            $centers[] = $center;
        }

        $technician->centers()->attach($centers[0]->id);

        $this->shipment($pharmacies[0], $centers[0], $owner, null, Shipment::STATUS_DRAFT);
        $this->shipment($pharmacies[1], $centers[1], $owner, $driver, Shipment::STATUS_PENDING);

        $incident = new Incident([
            'incident_date' => now()->toDateString(),
            'title' => 'Nevera de la planta 2 sin frío',
            'description' => '<p>La nevera de la planta 2 no enfría desde esta mañana.</p>',
        ]);
        $incident->forceFill([
            'code' => IncidentCodes::next(),
            'center_id' => $centers[0]->id,
            'status' => Incident::STATUS_OPEN,
            'created_by' => $technician->id,
            'updated_by' => $technician->id,
        ])->save();

        $incident->timeline()->create([
            'user_id' => $owner->id,
            'type' => IncidentComment::TYPE_COMMENT,
            'body' => '<p>Avisado el servicio técnico.</p>',
        ]);
    }

    /**
     * @param  list<Pharmacy>  $pharmacies
     */
    private function user(string $tenantSlug, string $handle, string $name, string $role, string $password, array $pharmacies): User
    {
        $user = new User([
            'name' => $name,
            'last_name' => 'Demo '.Str::ucfirst($tenantSlug),
            'email' => self::email($tenantSlug, $handle),
        ]);
        $user->tenant_id = app(TenantContext::class)->id();
        $user->password = $password;
        $user->password_set_at = now();
        $user->save();

        $user->assignRole($role);
        $user->pharmacies()->attach(array_map(fn (Pharmacy $pharmacy): int => $pharmacy->id, $pharmacies));

        return $user;
    }

    private function shipment(Pharmacy $pharmacy, Center $center, User $creator, ?User $driver, string $status): void
    {
        $shipment = new Shipment([
            'type' => Shipment::TYPE_RESIDENCIA,
            'pharmacy_id' => $pharmacy->id,
            'center_id' => $center->id,
            'driver_id' => $driver?->id,
            'scheduled_at' => now()->addDay()->setTime(8, 0),
            'num_packages' => 2,
            'num_containers' => 1,
        ]);
        $shipment->forceFill([
            'uuid' => (string) Str::uuid(),
            'code' => ShipmentCodes::next(),
            'status' => $status,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ])->save();

        $shipment->items()->create([
            'position' => 1,
            'name' => 'Omeprazol 20 mg',
            'national_code' => '123456',
            'quantity' => 2,
        ]);
    }
}
```

- [ ] **Step 5: Ejecutar las pruebas y el estilo**

Run: `cd api && ./vendor/bin/pest tests/Feature/Console/StagingDemoSeederTest.php`
Expected: PASS (5 pruebas).

Run: `cd api && composer lint`
Expected: PASS (si falla, `composer format` y repetir).

- [ ] **Step 6: Commit**

```bash
git add api/database/seeders/StagingDemoSeeder.php api/config/gesfar/app.php api/.env.example api/tests/Feature/Console/StagingDemoSeederTest.php
git commit -m "$(cat <<'MSG'
feat(api): StagingDemoSeeder con datos ficticios para staging

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 3: Usuarios de MariaDB y contenedor de copias (copia diaria, binlogs y alertas)

**Files:**
- Create: `ops/backup/test.sh`
- Create: `ops/dokploy/mariadb/10-gesfar-users.sh`
- Create: `ops/backup/Dockerfile`
- Create: `ops/backup/crontab`
- Create: `ops/backup/bin/lib.sh`
- Create: `ops/backup/bin/backup-daily.sh`
- Create: `ops/backup/bin/backup-binlogs.sh`

**Interfaces:**
- Consumes: imagen de la tarea 1 (`API_IMAGE`, migraciones y `StagingDemoSeeder` de la tarea 2).
- Produces:
  - `10-gesfar-users.sh`: lee `MARIADB_DATABASE`, `MARIADB_ROOT_PASSWORD`, `GESFAR_APP_PASSWORD`, `GESFAR_MIGRATE_PASSWORD`, `GESFAR_BACKUP_PASSWORD`; idempotente (`CREATE USER IF NOT EXISTS` + `ALTER USER`).
  - Imagen `gesfar-backup` (usuario `999:999`, `TZ=Europe/Madrid`, `PATH` con `/opt/gesfar-backup/bin`, `STATE_DIR=TMPDIR=/var/lib/gesfar-backup`, `ALERT_ON_FAILURE=true`, `CMD` supercronic).
  - `lib.sh`: `log`, `die`, `require_env NOMBRE…`, `write_defaults fichero host puerto usuario contraseña`, `send_alert asunto cuerpo`, `start_work` (crea `WORK_DIR`, borra y alerta al salir), `heartbeat`, `s3_put fichero clave días`, `binlog_epoch`; variables `RETENTION_DAILY_DAYS=7`, `RETENTION_WEEKLY_DAYS=35`, `RETENTION_MONTHLY_DAYS=400`, `RETENTION_BINLOG_DAYS=8`, `OBJECT_LOCK=true`.
  - Entorno de `backup-daily.sh`/`backup-binlogs.sh`: `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `BACKUP_BUCKET`, `AGE_RECIPIENT`, `AWS_*` (y `AWS_ENDPOINT_URL` en pruebas), `SMTP_URL`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_REQUIRE_TLS`, `ALERT_FROM`, `OPS_ALERT_EMAIL`, `HEARTBEAT_URL`, `BACKUP_ENV`, `BINLOG_DIR` (`/var/lib/mysql`) y, solo en pruebas, `BACKUP_TODAY`.
  - Objetos: `db/{daily,weekly,monthly}/<YYYY-MM-DD_HHMMSS>.sql.zst.age` + `.manifest.json` (`{created_at, database, key, size, sha256, binlog: {epoch, file, position}}`) y `binlogs/<época>/mysql-bin.NNNNNN.zst.age`.
  - `test.sh`: helpers `step`, `ok`, `fail`, `secret`, `db_root`, `backup_run volumen bucket [VAR=valor…] script`, `s3_admin cmd…`; variables `NET`, `DB`, `S3`, `WORK`, `AGE_KEY`, `RECIPIENT`, `APP_PW`, `ROOT_PW`, `READER_PW`; buckets `gesfar-backups` (Object Lock) y `gesfar-backups-nolock`; usuarios de MinIO `backup-writer` (solo `PutObject`/`PutObjectRetention`) y `backup-reader` (`ListBucket`/`GetObject`). Las tareas 4 y 5 insertan sus bloques **antes de la línea** `step "Alerta por email cuando falla una copia"`.

- [ ] **Step 1: Escribir la prueba de extremo a extremo**

Crear `ops/backup/test.sh` (y `chmod +x ops/backup/test.sh`):

```bash
#!/usr/bin/env bash
# Prueba de extremo a extremo de las copias (spec del hito 7, §7) con contenedores desechables: MariaDB 11.4 con la
# configuración y los usuarios de producción, MinIO con Object Lock, Mailpit y un receptor de heartbeat. Nunca usa la
# base local `gesfar` ni AWS. Todo lo que crea lleva el prefijo gesfar-backup-test-<pid> y se borra al salir.
#
#   ops/backup/test.sh                      construye las imágenes y ejecuta todas las comprobaciones
#   API_IMAGE=… BACKUP_IMAGE=… ops/backup/test.sh   usa imágenes ya construidas (CI)
set -Eeuo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
P="gesfar-backup-test-$$"
NET="${P}-net"
DB="${P}-db"
S3="${P}-minio"
MAIL="${P}-mail"
HB="${P}-heartbeat"
MINIO_IMAGE=pgsty/minio:RELEASE.2026-08-04T00-00-00Z
MAILPIT_IMAGE=axllent/mailpit:v1.31
WORK=$(mktemp -d)
PASSED=0

cleanup() {
    if [[ "${KEEP_TEST_ENV:-0}" == "1" ]]; then
        printf 'KEEP_TEST_ENV=1: se conservan %s* y %s\n' "$P" "$WORK" >&2
        return 0
    fi
    docker rm -f -v "$DB" "$S3" "$MAIL" "$HB" >/dev/null 2>&1 || true
    for leftover in $(docker ps -aq --filter "name=gesfar-restore-" --filter "network=${NET}"); do
        docker rm -f -v "$leftover" >/dev/null 2>&1 || true
    done
    docker volume rm "${P}-data" "${P}-state" "${P}-state2" >/dev/null 2>&1 || true
    docker network rm "$NET" >/dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT

step() { printf '\n== %s\n' "$*"; }
ok() {
    PASSED=$((PASSED + 1))
    printf 'ok %d - %s\n' "$PASSED" "$*"
}
fail() {
    printf 'FALLO - %s\n' "$*" >&2
    exit 1
}
secret() { head -c 512 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9' | cut -c1-24; }

if [[ -z "${API_IMAGE:-}" || -z "${BACKUP_IMAGE:-}" ]]; then
    step "Construyendo las imágenes"
    API_IMAGE=gesfar-api:backup-test
    BACKUP_IMAGE=gesfar-backup:backup-test
    docker build -q -t "$API_IMAGE" "$ROOT/api" >/dev/null
    docker build -q -t "$BACKUP_IMAGE" "$ROOT/ops/backup" >/dev/null
fi
export GESFAR_BACKUP_IMAGE=$BACKUP_IMAGE

ROOT_PW=$(secret)
APP_PW=$(secret)
MIGRATE_PW=$(secret)
BACKUP_PW=$(secret)
S3_ROOT_PW=$(secret)
WRITER_PW=$(secret)
READER_PW=$(secret)

db_root() { docker exec -i "$DB" mariadb -uroot -p"$ROOT_PW" --batch --skip-column-names gesfar "$@"; }

step "Arrancando MariaDB (producción), MinIO, Mailpit y heartbeat"
docker network create "$NET" >/dev/null
docker volume create "${P}-data" >/dev/null
docker volume create "${P}-state" >/dev/null
docker volume create "${P}-state2" >/dev/null
docker run -d --name "$DB" --network "$NET" -v "${P}-data:/var/lib/mysql" \
    -v "$ROOT/ops/dokploy/mariadb/10-gesfar-users.sh:/docker-entrypoint-initdb.d/10-gesfar-users.sh:ro" \
    -e MARIADB_ROOT_PASSWORD="$ROOT_PW" -e MARIADB_DATABASE=gesfar \
    -e GESFAR_APP_PASSWORD="$APP_PW" -e GESFAR_MIGRATE_PASSWORD="$MIGRATE_PW" -e GESFAR_BACKUP_PASSWORD="$BACKUP_PW" \
    mariadb:11.4 --log-bin=mysql-bin --binlog-format=ROW --expire-logs-days=8 --server-id=1 \
    --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci >/dev/null
docker run -d --name "$S3" --network "$NET" -e MINIO_ROOT_USER=gesfar-root -e MINIO_ROOT_PASSWORD="$S3_ROOT_PW" \
    "$MINIO_IMAGE" server /data >/dev/null
docker run -d --name "$MAIL" --network "$NET" "$MAILPIT_IMAGE" >/dev/null
docker run -d --name "$HB" --network "$NET" alpine:3.22 \
    sh -c 'while true; do printf "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n" | nc -l -p 8080; done' >/dev/null

for _ in $(seq 1 60); do
    docker exec "$DB" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break
    sleep 2
done
docker exec "$DB" healthcheck.sh --connect --innodb_initialized >/dev/null || fail "MariaDB no arranca"

cat >"$WORK/writer.json" <<'JSON'
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["s3:PutObject","s3:PutObjectRetention"],"Resource":["arn:aws:s3:::gesfar-backups/*","arn:aws:s3:::gesfar-backups-nolock/*"]}]}
JSON
cat >"$WORK/reader.json" <<'JSON'
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["s3:ListBucket"],"Resource":["arn:aws:s3:::gesfar-backups","arn:aws:s3:::gesfar-backups-nolock"]},{"Effect":"Allow","Action":["s3:GetObject"],"Resource":["arn:aws:s3:::gesfar-backups/*","arn:aws:s3:::gesfar-backups-nolock/*"]}]}
JSON
docker run --rm --network "$NET" -v "$WORK:/w:ro" --entrypoint sh "$MINIO_IMAGE" -c "
    for i in \$(seq 1 30); do mc alias set t http://${S3}:9000 gesfar-root '${S3_ROOT_PW}' >/dev/null 2>&1 && break; sleep 1; done
    mc mb --with-lock t/gesfar-backups >/dev/null && mc mb t/gesfar-backups-nolock >/dev/null &&
    mc admin user add t backup-writer '${WRITER_PW}' >/dev/null && mc admin user add t backup-reader '${READER_PW}' >/dev/null &&
    mc admin policy create t backup-writer /w/writer.json >/dev/null && mc admin policy create t backup-reader /w/reader.json >/dev/null &&
    mc admin policy attach t backup-writer --user backup-writer >/dev/null && mc admin policy attach t backup-reader --user backup-reader >/dev/null" \
    || fail "no se pudo preparar MinIO"
ok "servicios desechables listos"

step "Usuarios de MariaDB (script de inicialización)"
docker exec "$DB" mariadb -ugesfar_app -p"$APP_PW" gesfar -e 'CREATE TABLE zz_probe (id INT)' >/dev/null 2>&1 \
    && fail "gesfar_app no debería poder crear tablas"
docker exec "$DB" mariadb -ugesfar_backup -p"$BACKUP_PW" gesfar -e 'CREATE TABLE zz_probe (id INT)' >/dev/null 2>&1 \
    && fail "gesfar_backup no debería poder crear tablas"
ok "gesfar_app y gesfar_backup no pueden crear tablas"

step "Migraciones (gesfar_migrate) y StagingDemoSeeder (gesfar_app) con la imagen de la API"
APP_ENV_ARGS=(-e APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" -e APP_ENV=staging -e APP_URL=http://localhost
    -e DB_CONNECTION=mysql -e DB_HOST="$DB" -e DB_DATABASE=gesfar -e QUEUE_CONNECTION=database -e MAIL_MAILER=log
    -e STAGING_DEMO_PASSWORD=staging-demo-password)
docker run --rm --network "$NET" "${APP_ENV_ARGS[@]}" -e DB_USERNAME=gesfar_migrate -e DB_PASSWORD="$MIGRATE_PW" \
    "$API_IMAGE" sh -c 'php artisan migrate --force && php artisan gesfar:sync-permissions' >/dev/null
docker run --rm --network "$NET" "${APP_ENV_ARGS[@]}" -e DB_USERNAME=gesfar_app -e DB_PASSWORD="$APP_PW" \
    "$API_IMAGE" php artisan db:seed --class=StagingDemoSeeder --force >/dev/null
[[ "$(db_root -e 'SELECT COUNT(*) FROM tenants')" == "2" ]] || fail "el seeder debería crear 2 clientes"
ok "base migrada y sembrada con 2 clientes"

AGE_KEY="$WORK/age-identity.txt"
docker run --rm "$BACKUP_IMAGE" age-keygen 2>/dev/null >"$AGE_KEY"
chmod 600 "$AGE_KEY"
RECIPIENT=$(docker run --rm -i "$BACKUP_IMAGE" age-keygen -y <"$AGE_KEY")

backup_run() { # volumen-de-estado bucket [VAR=valor...] script
    local state=$1 bucket=$2
    shift 2
    local extra=()
    while [[ "$1" == *=* ]]; do
        extra+=(-e "$1")
        shift
    done
    docker run --rm --network "$NET" -v "${P}-data:/var/lib/mysql:ro" -v "${state}:/var/lib/gesfar-backup" \
        -e DB_HOST="$DB" -e DB_DATABASE=gesfar -e DB_USERNAME=gesfar_backup -e DB_PASSWORD="$BACKUP_PW" \
        -e BACKUP_BUCKET="$bucket" -e AGE_RECIPIENT="$RECIPIENT" -e BACKUP_ENV=prueba \
        -e AWS_ACCESS_KEY_ID=backup-writer -e AWS_SECRET_ACCESS_KEY="$WRITER_PW" -e AWS_DEFAULT_REGION=eu-south-2 \
        -e AWS_ENDPOINT_URL="http://${S3}:9000" \
        -e SMTP_URL="smtp://${MAIL}:1025" -e SMTP_REQUIRE_TLS=false -e ALERT_FROM=copias@gesfar.test -e OPS_ALERT_EMAIL=ops@gesfar.test \
        -e HEARTBEAT_URL="http://${HB}:8080/ping" \
        ${extra[@]+"${extra[@]}"} "$BACKUP_IMAGE" "$@"
}

s3_admin() {
    docker run --rm --network "$NET" -e AWS_ACCESS_KEY_ID=gesfar-root -e AWS_SECRET_ACCESS_KEY="$S3_ROOT_PW" \
        -e AWS_DEFAULT_REGION=eu-south-2 -e AWS_ENDPOINT_URL="http://${S3}:9000" -e HOME=/tmp "$BACKUP_IMAGE" "$@"
}

step "Copia diaria de un domingo día 1 (BACKUP_TODAY=2026-11-01)"
backup_run "${P}-state" gesfar-backups BACKUP_TODAY=2026-11-01 backup-daily.sh
keys=$(s3_admin aws s3api list-objects-v2 --bucket gesfar-backups --query 'Contents[].Key' --output text | tr '\t' '\n')
for prefix in daily weekly monthly; do
    grep -Eq "^db/${prefix}/[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{6}\.sql\.zst\.age$" <<<"$keys" || fail "falta la copia ${prefix}"
    grep -Eq "^db/${prefix}/[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{6}\.manifest\.json$" <<<"$keys" || fail "falta el manifiesto ${prefix}"
done
ok "copia en daily/, weekly/ y monthly/ con su manifiesto"

daily_key=$(grep '^db/daily/.*\.sql\.zst\.age$' <<<"$keys" | head -n 1)
monthly_key=$(grep '^db/monthly/.*\.sql\.zst\.age$' <<<"$keys" | head -n 1)
retention=$(s3_admin aws s3api get-object-retention --bucket gesfar-backups --key "$daily_key" --query 'Retention.[Mode,RetainUntilDate]' --output text)
[[ "$retention" == COMPLIANCE* ]] || fail "la copia diaria no tiene Object Lock compliance (${retention})"
until_daily=$(cut -f2 <<<"$retention" | cut -c1-10)
[[ "$until_daily" == "$(date -u -d '+7 days' +%F 2>/dev/null || date -u -v+7d +%F)" ]] || fail "retención diaria inesperada: ${until_daily}"
until_monthly=$(s3_admin aws s3api get-object-retention --bucket gesfar-backups --key "$monthly_key" --query 'Retention.RetainUntilDate' --output text | cut -c1-10)
[[ "$until_monthly" == "$(date -u -d '+400 days' +%F 2>/dev/null || date -u -v+400d +%F)" ]] || fail "retención mensual inesperada: ${until_monthly}"
ok "Object Lock compliance: 7 días la diaria y 400 la mensual"

s3_admin aws s3 cp --only-show-errors "s3://gesfar-backups/${daily_key}" - >"$WORK/raw.age"
grep -q 'age-encryption.org/v1' <<<"$(head -c 64 "$WORK/raw.age")" || fail "la copia no está cifrada con age"
if grep -aq 'CREATE TABLE' "$WORK/raw.age"; then
    fail "la copia se puede leer sin la clave privada"
fi
ok "la copia está cifrada (sin la clave no se lee)"

if docker run --rm --network "$NET" -e AWS_ACCESS_KEY_ID=backup-writer -e AWS_SECRET_ACCESS_KEY="$WRITER_PW" \
    -e AWS_DEFAULT_REGION=eu-south-2 -e AWS_ENDPOINT_URL="http://${S3}:9000" -e HOME=/tmp "$BACKUP_IMAGE" \
    aws s3api get-object --bucket gesfar-backups --key "$daily_key" /tmp/x >/dev/null 2>&1; then
    fail "el usuario de copias no debería poder leer"
fi
ok "el usuario de copias solo escribe (no lee)"

grep -q 'GET /ping' <<<"$(docker logs "$HB" 2>&1)" || fail "no llegó el heartbeat"
ok "heartbeat enviado tras la copia"

step "Cambios después de la copia y subida de binlogs"
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Tras Copia', NOW(), NOW())"
backup_run "${P}-state" gesfar-backups backup-binlogs.sh
binlog_keys=$(s3_admin aws s3api list-objects-v2 --bucket gesfar-backups --prefix binlogs/ --query 'Contents[].Key' --output text | tr '\t' '\n')
grep -q '^binlogs/[0-9TZ]*/mysql-bin\.[0-9]*\.zst\.age$' <<<"$binlog_keys" || fail "no se subieron binlogs"
backup_run "${P}-state" gesfar-backups backup-binlogs.sh
[[ "$(s3_admin aws s3api list-objects-v2 --bucket gesfar-backups --prefix binlogs/ --query 'length(Contents)' --output text)" \
    == "$(($(wc -l <<<"$binlog_keys") + 1))" ]] || fail "la segunda pasada debería subir solo el binlog nuevo"
ok "binlogs cerrados subidos y cifrados; una segunda pasada solo sube el nuevo"

step "Alerta por email cuando falla una copia"
if backup_run "${P}-state" gesfar-backups DB_PASSWORD=incorrecta backup-daily.sh >/dev/null 2>&1; then
    fail "la copia debería fallar con una contraseña incorrecta"
fi
subjects=$(docker run --rm --network "$NET" "$BACKUP_IMAGE" curl -fsS "http://${MAIL}:8025/api/v1/messages" | \
    docker run --rm -i "$BACKUP_IMAGE" jq -r '.messages[].Subject')
grep -q '^\[Gesfar prueba\] Fallo en backup-daily$' <<<"$subjects" || fail "no llegó la alerta (asuntos: ${subjects})"
ok "alerta enviada a OPS_ALERT_EMAIL"

printf '\nOK: %d comprobaciones de copias y restauración\n' "$PASSED"
```

- [ ] **Step 2: Ejecutarla y ver que falla**

Run: `ops/backup/test.sh`
Expected: FAIL al construir `gesfar-backup` (`failed to read dockerfile`), sin dejar contenedores (`docker ps -a --filter name=gesfar-backup-test` vacío).

- [ ] **Step 3: Script de usuarios de MariaDB**

Crear `ops/dokploy/mariadb/10-gesfar-users.sh` (y `chmod +x`):

```bash
#!/bin/bash
set -euo pipefail
: "${MARIADB_DATABASE:?}" "${MARIADB_ROOT_PASSWORD:?}" "${GESFAR_APP_PASSWORD:?}" "${GESFAR_MIGRATE_PASSWORD:?}" "${GESFAR_BACKUP_PASSWORD:?}"
sql_quote() { printf "'%s'" "${1//\'/\'\'}"; }
db="\`${MARIADB_DATABASE}\`"
mariadb --protocol=socket -uroot -p"${MARIADB_ROOT_PASSWORD}" <<SQL
CREATE USER IF NOT EXISTS 'gesfar_app'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_APP_PASSWORD");
ALTER USER 'gesfar_app'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_APP_PASSWORD");
GRANT SELECT, INSERT, UPDATE, DELETE, LOCK TABLES ON ${db}.* TO 'gesfar_app'@'%';
CREATE USER IF NOT EXISTS 'gesfar_migrate'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_MIGRATE_PASSWORD");
ALTER USER 'gesfar_migrate'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_MIGRATE_PASSWORD");
GRANT SELECT, INSERT, UPDATE, DELETE, LOCK TABLES, ALTER, CREATE, DROP, INDEX, REFERENCES ON ${db}.* TO 'gesfar_migrate'@'%';
CREATE USER IF NOT EXISTS 'gesfar_backup'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_BACKUP_PASSWORD");
ALTER USER 'gesfar_backup'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_BACKUP_PASSWORD");
GRANT SELECT, LOCK TABLES, SHOW VIEW, EVENT, TRIGGER ON ${db}.* TO 'gesfar_backup'@'%';
GRANT RELOAD, REPLICATION CLIENT, BINLOG MONITOR ON *.* TO 'gesfar_backup'@'%';
FLUSH PRIVILEGES;
SQL
```

- [ ] **Step 4: Imagen de copias**

Crear `ops/backup/Dockerfile`:

```dockerfile
# Imagen de copias de Gesfar (spec del hito 7, §5.1): volcado diario y binlogs cifrados con age hacia S3.
# Las versiones de los paquetes las fija la rama de Alpine; mariadb-client y mariadb (por mariadb-binlog) son la 11.4,
# la misma serie que el servidor.
FROM alpine:3.22

RUN apk add --no-cache bash coreutils curl jq tzdata util-linux-misc zstd age aws-cli mariadb-client mariadb supercronic \
 && mkdir -p /var/lib/gesfar-backup \
 && chown 999:999 /var/lib/gesfar-backup

COPY --chmod=0755 bin/ /opt/gesfar-backup/bin/
COPY crontab /opt/gesfar-backup/crontab

ENV TZ=Europe/Madrid \
    PATH=/opt/gesfar-backup/bin:$PATH \
    STATE_DIR=/var/lib/gesfar-backup \
    TMPDIR=/var/lib/gesfar-backup \
    ALERT_ON_FAILURE=true \
    HOME=/tmp

# 999 es el usuario mysql de la imagen oficial de MariaDB: así puede leer los binlogs (0660) del volumen de datos.
USER 999:999
WORKDIR /var/lib/gesfar-backup
VOLUME /var/lib/gesfar-backup

CMD ["/usr/bin/supercronic", "-passthrough-logs", "/opt/gesfar-backup/crontab"]
```

Crear `ops/backup/crontab`:

```
# Hora de Europe/Madrid (TZ de la imagen).
30 3 * * * backup-daily.sh
*/15 * * * * backup-binlogs.sh
```

- [ ] **Step 5: Funciones comunes**

Crear `ops/backup/bin/lib.sh`:

```bash
#!/usr/bin/env bash
# Funciones comunes de los scripts de copias de Gesfar. Se carga con `source`; no se ejecuta sola.
set -Eeuo pipefail

: "${STATE_DIR:=/var/lib/gesfar-backup}"
: "${BACKUP_ENV:=produccion}"
: "${RETENTION_DAILY_DAYS:=7}"
: "${RETENTION_WEEKLY_DAYS:=35}"
: "${RETENTION_MONTHLY_DAYS:=400}"
: "${RETENTION_BINLOG_DAYS:=8}"
: "${OBJECT_LOCK:=true}"

log() {
    printf '%s [%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "${SCRIPT_NAME:-gesfar-backup}" "$*" >&2
}

die() {
    log "ERROR: $*"
    exit 1
}

require_env() {
    local name
    for name in "$@"; do
        [[ -n "${!name:-}" ]] || die "falta la variable ${name}"
    done
}

# Fichero de opciones del cliente (0600) para no pasar la contraseña por la línea de órdenes.
write_defaults() { # fichero host puerto usuario contraseña
    local file=$1
    (umask 077 && printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' "$2" "$3" "$4" "$5" >"$file")
}

send_alert() { # asunto cuerpo
    if [[ -z "${OPS_ALERT_EMAIL:-}" || -z "${SMTP_URL:-}" || -z "${ALERT_FROM:-}" ]]; then
        log "AVISO: sin SMTP_URL, ALERT_FROM u OPS_ALERT_EMAIL; no se envía la alerta «$1»"
        return 0
    fi

    local message
    message=$(mktemp)
    printf 'From: %s\r\nTo: %s\r\nSubject: [Gesfar %s] %s\r\nDate: %s\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n%s\r\n' \
        "$ALERT_FROM" "$OPS_ALERT_EMAIL" "$BACKUP_ENV" "$1" "$(date -R)" "$2" >"$message"

    local args=(--silent --show-error --max-time 30 --url "$SMTP_URL" --mail-from "$ALERT_FROM" --mail-rcpt "$OPS_ALERT_EMAIL" --upload-file "$message")
    if [[ -n "${SMTP_USERNAME:-}" ]]; then
        args+=(--user "${SMTP_USERNAME}:${SMTP_PASSWORD:-}")
    fi
    if [[ "${SMTP_REQUIRE_TLS:-true}" == "true" ]]; then
        args+=(--ssl-reqd)
    fi

    curl "${args[@]}" || log "AVISO: no se pudo enviar la alerta por email"
    rm -f "$message"
}

# Directorio de trabajo que se borra al salir y, en los scripts programados (ALERT_ON_FAILURE=true), alerta por
# email si terminan con error (incluidos los de `set -e` y `die`).
start_work() {
    WORK_DIR=$(mktemp -d "${TMPDIR:-/tmp}/gesfar-${SCRIPT_NAME:-backup}.XXXXXX")
    trap 'finish $?' EXIT
}

finish() {
    local code=$1
    [[ -n "${WORK_DIR:-}" ]] && rm -rf "$WORK_DIR"
    if ((code != 0)) && [[ "${ALERT_ON_FAILURE:-false}" == "true" ]]; then
        send_alert "Fallo en ${SCRIPT_NAME:-gesfar-backup}" \
            "El script ${SCRIPT_NAME:-gesfar-backup} ha terminado con el código ${code} a las $(date '+%F %T %Z'). Revisa los logs del servicio backup en Dokploy."
    fi
    exit "$code"
}

heartbeat() {
    [[ -n "${HEARTBEAT_URL:-}" ]] || return 0
    curl --silent --show-error --fail --max-time 10 --retry 3 --retry-connrefused --output /dev/null "$HEARTBEAT_URL" \
        || log "AVISO: no se pudo enviar el heartbeat"
}

# Sube un fichero al bucket de copias. Con OBJECT_LOCK=true lo bloquea en modo compliance hasta dentro de N días.
# Solo necesita s3:PutObject y s3:PutObjectRetention: nunca lee, lista ni borra.
s3_put() { # fichero clave días
    local args=(s3api put-object --bucket "$BACKUP_BUCKET" --key "$2" --body "$1" --checksum-algorithm SHA256 --output text --query VersionId)
    if [[ "$OBJECT_LOCK" == "true" ]]; then
        args+=(--object-lock-mode COMPLIANCE --object-lock-retain-until-date "$(date -u -d "+$3 days" +%Y-%m-%dT%H:%M:%SZ)")
    fi
    aws "${args[@]}" >/dev/null
}

# Época de los binlogs: cambia si el servidor vuelve a numerarlos desde 000001 (volumen nuevo, restauración).
binlog_epoch() {
    local file="$STATE_DIR/binlog-epoch"
    if [[ ! -s "$file" ]]; then
        date -u +%Y%m%dT%H%M%SZ >"$file"
    fi
    cat "$file"
}
```

- [ ] **Step 6: Copia diaria y binlogs**

Crear `ops/backup/bin/backup-daily.sh`:

```bash
#!/usr/bin/env bash
# Copia diaria (spec del hito 7, §5.1): mariadb-dump → zstd → age → s3://BACKUP_BUCKET/db/daily/ con su manifiesto.
# Los domingos también en weekly/ y el día 1 también en monthly/, cada una con su retención (Object Lock).
SCRIPT_NAME=backup-daily
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

require_env DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD BACKUP_BUCKET AGE_RECIPIENT
start_work

exec 9>"$STATE_DIR/backup-daily.lock"
flock -n 9 || die "ya hay una copia diaria en curso"

stamp=$(date +%F_%H%M%S)
# BACKUP_TODAY (YYYY-MM-DD) solo lo usan las pruebas para simular un domingo o un día 1; el nombre usa la fecha real.
today=${BACKUP_TODAY:-$(date +%F)}
defaults="$WORK_DIR/client.cnf"
write_defaults "$defaults" "$DB_HOST" "${DB_PORT:-3306}" "$DB_USERNAME" "$DB_PASSWORD"

dump="$WORK_DIR/${stamp}.sql.zst.age"
position="$WORK_DIR/position"

log "volcando ${DB_DATABASE}"
mariadb-dump --defaults-extra-file="$defaults" --single-transaction --routines --triggers --events \
    --master-data=2 --hex-blob "$DB_DATABASE" \
    | awk -v out="$position" 'NR <= 60 && /^-- CHANGE MASTER TO/ { print > out } { print }' \
    | zstd --quiet -T0 -10 \
    | age -r "$AGE_RECIPIENT" >"$dump"

[[ -s "$position" ]] || die "el volcado no trae la posición del binlog (¿binlogs desactivados en MariaDB?)"
binlog_file=$(sed -E "s/.*MASTER_LOG_FILE='([^']+)'.*/\1/" "$position")
binlog_position=$(sed -E 's/.*MASTER_LOG_POS=([0-9]+).*/\1/' "$position")

manifest="$WORK_DIR/${stamp}.manifest.json"
jq -n \
    --arg created_at "$(date -Iseconds)" \
    --arg database "$DB_DATABASE" \
    --arg key "db/daily/${stamp}.sql.zst.age" \
    --argjson size "$(stat -c %s "$dump")" \
    --arg sha256 "$(sha256sum "$dump" | cut -d' ' -f1)" \
    --arg epoch "$(binlog_epoch)" \
    --arg binlog_file "$binlog_file" \
    --argjson binlog_position "$binlog_position" \
    '{created_at: $created_at, database: $database, key: $key, size: $size, sha256: $sha256,
      binlog: {epoch: $epoch, file: $binlog_file, position: $binlog_position}}' >"$manifest"

upload_copy() { # prefijo días
    s3_put "$dump" "db/$1/${stamp}.sql.zst.age" "$2"
    s3_put "$manifest" "db/$1/${stamp}.manifest.json" "$2"
    log "subida db/$1/${stamp}.sql.zst.age ($(stat -c %s "$dump") bytes, retención $2 días)"
}

upload_copy daily "$RETENTION_DAILY_DAYS"
if [[ "$(date -d "$today" +%u)" == "7" ]]; then
    upload_copy weekly "$RETENTION_WEEKLY_DAYS"
fi
if [[ "$(date -d "$today" +%d)" == "01" ]]; then
    upload_copy monthly "$RETENTION_MONTHLY_DAYS"
fi

heartbeat
log "copia diaria terminada (binlog ${binlog_file}:${binlog_position})"
```

Crear `ops/backup/bin/backup-binlogs.sh`:

```bash
#!/usr/bin/env bash
# Cada 15 minutos (spec del hito 7, §5.1): FLUSH BINARY LOGS y subida cifrada de los binlogs cerrados que aún no se
# han subido a s3://BACKUP_BUCKET/binlogs/<época>/. Lleva la cuenta en STATE_DIR (el usuario de S3 no puede listar).
SCRIPT_NAME=backup-binlogs
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

require_env DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD BACKUP_BUCKET AGE_RECIPIENT
: "${BINLOG_DIR:=/var/lib/mysql}"
start_work

exec 9>"$STATE_DIR/backup-binlogs.lock"
if ! flock -n 9; then
    log "otra subida de binlogs sigue en curso; se salta esta"
    exit 0
fi

defaults="$WORK_DIR/client.cnf"
write_defaults "$defaults" "$DB_HOST" "${DB_PORT:-3306}" "$DB_USERNAME" "$DB_PASSWORD"

mariadb --defaults-extra-file="$defaults" --batch --skip-column-names -e 'FLUSH BINARY LOGS'
mapfile -t binlogs < <(mariadb --defaults-extra-file="$defaults" --batch --skip-column-names -e 'SHOW BINARY LOGS' | cut -f1)
((${#binlogs[@]} >= 2)) || {
    log "no hay binlogs cerrados"
    exit 0
}

uploaded="$STATE_DIR/binlogs-uploaded"
touch "$uploaded"
last_uploaded=$(sort "$uploaded" | tail -n 1)
current_last=${binlogs[-1]}

# Los nombres llevan el índice con ceros a la izquierda: se comparan como texto.
if [[ -n "$last_uploaded" && "$last_uploaded" > "$current_last" ]]; then
    date -u +%Y%m%dT%H%M%SZ >"$STATE_DIR/binlog-epoch"
    : >"$uploaded"
    send_alert "Binlogs renumerados" \
        "MariaDB ha vuelto a numerar los binlogs (último subido ${last_uploaded}, actual ${current_last}). Se suben en la época $(binlog_epoch). Haz una copia diaria manual (backup-daily.sh) cuanto antes."
fi

epoch=$(binlog_epoch)
closed=("${binlogs[@]:0:${#binlogs[@]}-1}")
count=0

for name in "${closed[@]}"; do
    if grep -qxF "$name" "$uploaded"; then
        continue
    fi
    [[ -r "$BINLOG_DIR/$name" ]] || die "no se puede leer ${BINLOG_DIR}/${name}"

    encrypted="$WORK_DIR/${name}.zst.age"
    zstd --quiet -c "$BINLOG_DIR/$name" | age -r "$AGE_RECIPIENT" >"$encrypted"
    s3_put "$encrypted" "binlogs/${epoch}/${name}.zst.age" "$RETENTION_BINLOG_DAYS"
    echo "$name" >>"$uploaded"
    rm -f "$encrypted"
    count=$((count + 1))
done

# Olvida los binlogs que MariaDB ya ha borrado (expire_logs_days) para que la lista no crezca sin fin.
grep -xF -f <(printf '%s\n' "${binlogs[@]}") "$uploaded" >"$WORK_DIR/uploaded" || true
cp "$WORK_DIR/uploaded" "$uploaded"

log "binlogs subidos: ${count} (época ${epoch})"
```

Run: `chmod +x ops/backup/bin/*.sh ops/dokploy/mariadb/10-gesfar-users.sh`

- [ ] **Step 7: Shellcheck**

Run: `docker run --rm -v "$PWD:/mnt" -w /mnt koalaman/shellcheck:v0.11.0 -x --source-path=SCRIPTDIR ops/backup/*.sh ops/backup/bin/*.sh ops/dokploy/mariadb/*.sh`
Expected: sin salida (código 0).

- [ ] **Step 8: Ejecutar la prueba**

Run: `ops/backup/test.sh`
Expected (unos 2 minutos; la primera vez descarga MinIO y Mailpit):
```
ok 1 - servicios desechables listos
ok 2 - gesfar_app y gesfar_backup no pueden crear tablas
ok 3 - base migrada y sembrada con 2 clientes
ok 4 - copia en daily/, weekly/ y monthly/ con su manifiesto
ok 5 - Object Lock compliance: 7 días la diaria y 400 la mensual
ok 6 - la copia está cifrada (sin la clave no se lee)
ok 7 - el usuario de copias solo escribe (no lee)
ok 8 - heartbeat enviado tras la copia
ok 9 - binlogs cerrados subidos y cifrados; una segunda pasada solo sube el nuevo
ok 10 - alerta enviada a OPS_ALERT_EMAIL
OK: 10 comprobaciones de copias y restauración
```
y después `docker ps -a --filter name=gesfar-backup-test` vacío. Para depurar un fallo, `KEEP_TEST_ENV=1 ops/backup/test.sh` conserva contenedores y carpeta (borrarlos a mano después).

- [ ] **Step 9: Commit**

```bash
git add ops/backup ops/dokploy/mariadb
git commit -m "$(cat <<'MSG'
feat(ops): usuarios de MariaDB y contenedor de copias cifradas con binlogs, Object Lock y alertas

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 4: Restauración completa y a un momento exacto (con la prueba mensual)

**Files:**
- Modify: `ops/backup/test.sh` (bloque nuevo antes de la alerta)
- Create: `ops/backup/bin/restore-db.sh`
- Create: `ops/backup/bin/verify-restore.sh`
- Create: `ops/backup/host-lib.sh`
- Create: `ops/backup/restore-test.sh`
- Create: `docs/superpowers/runbooks/restauracion-prueba.md`
- Create: `docs/superpowers/runbooks/registro-restauraciones.md`
- Create: `docs/superpowers/runbooks/recuperar-momento.md`
- Modify: `.gitignore`

**Interfaces:**
- Consumes: objetos y manifiestos de la tarea 3, `lib.sh` (`log`, `die`, `require_env`, `write_defaults`, `start_work`), helpers de `test.sh`.
- Produces:
  - `restore-db.sh [--manifest clave] [--stop-datetime 'YYYY-MM-DD HH:MM:SS'] [--no-binlogs]` con `BACKUP_BUCKET`, `AGE_IDENTITY_FILE`, `DB_DATABASE`, `TARGET_DB_HOST`, `TARGET_DB_PORT`, `TARGET_DB_USER`, `TARGET_DB_PASSWORD`; imprime `manifest=…`, `binlogs=N`, `last_binlog=…`, `stop_datetime=…`; errores `falta el binlog …`, `hueco en los binlogs …`, `el SHA-256 … no coincide`.
  - `verify-restore.sh` (mismo `TARGET_DB_*`): imprime `tabla<TAB>filas` de todas las tablas; falla si falta `migrations`, `tenants`, `users`, `roles` o `permissions`.
  - `host-lib.sh`: `GESFAR_BACKUP_IMAGE` (por defecto `gesfar-backup:local`), `start_temp_db red|"" base` (deja `TEMP_DB`, `TEMP_DB_PASSWORD`, `TEMP_NETWORK`), `cleanup_temp` (respeta `KEEP_TEMP=true`), `run_job env-file identidad|"" dir|"" script args…` (ejecuta la imagen con el usuario del anfitrión y `TARGET_DB_*`/`SOURCE_DB_*` apuntando al temporal), `host_log`, `host_die`, `random_secret`.
  - `restore-test.sh --env-file f --identity f [--stop-datetime …] [--network red] [--report f.tsv] [--record registro.md] [--keep]`; la fila del registro es `| fecha | manifiesto | binlogs | tablas | filas | duración | OK/FALLO | usuario |`.

- [ ] **Step 1: Añadir las comprobaciones de restauración a la prueba**

En `ops/backup/test.sh`, insertar justo antes de la línea `step "Alerta por email cuando falla una copia"`:

```bash
step "Hora de parada y un cambio posterior"
sleep 2
STOP_AT=$(TZ=Europe/Madrid date '+%F %T')
sleep 2
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Tras Parada', NOW(), NOW())"
backup_run "${P}-state" gesfar-backups backup-binlogs.sh

cat >"$WORK/restore.env" <<ENV
BACKUP_BUCKET=gesfar-backups
DB_DATABASE=gesfar
AWS_ACCESS_KEY_ID=backup-reader
AWS_SECRET_ACCESS_KEY=${READER_PW}
AWS_DEFAULT_REGION=eu-south-2
AWS_ENDPOINT_URL=http://${S3}:9000
ENV

docker run --rm --network "$NET" -e DB_DATABASE=gesfar -e TARGET_DB_HOST="$DB" -e TARGET_DB_USER=root \
    -e TARGET_DB_PASSWORD="$ROOT_PW" -e TMPDIR=/tmp "$BACKUP_IMAGE" verify-restore.sh >"$WORK/source.tsv"

step "Prueba de restauración completa (restore-test.sh)"
"$ROOT/ops/backup/restore-test.sh" --env-file "$WORK/restore.env" --identity "$AGE_KEY" --network "$NET" \
    --report "$WORK/restored.tsv" --record "$WORK/registro.md" >/dev/null
diff -u "$WORK/source.tsv" "$WORK/restored.tsv" || fail "la restauración no coincide con el origen"
grep -q '| OK |' "$WORK/registro.md" || fail "no se registró el resultado"
ok "volcado + binlogs = mismo recuento de filas en todas las tablas; resultado registrado"

step "Recuperación a un momento exacto (--stop-datetime)"
"$ROOT/ops/backup/restore-test.sh" --env-file "$WORK/restore.env" --identity "$AGE_KEY" --network "$NET" \
    --stop-datetime "$STOP_AT" --report "$WORK/pitr.tsv" >/dev/null
full=$(awk -F'\t' '$1 == "pharmacies" { print $2 }' "$WORK/restored.tsv")
pitr=$(awk -F'\t' '$1 == "pharmacies" { print $2 }' "$WORK/pitr.tsv")
[[ "$pitr" == "$((full - 1))" ]] || fail "a las ${STOP_AT} debería haber $((full - 1)) farmacias y hay ${pitr}"
ok "restaurar hasta ${STOP_AT} incluye el cambio anterior y no el posterior"

step "Hueco en los binlogs (bucket sin Object Lock)"
backup_run "${P}-state2" gesfar-backups-nolock OBJECT_LOCK=false backup-daily.sh
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Hueco 1', NOW(), NOW())"
backup_run "${P}-state2" gesfar-backups-nolock OBJECT_LOCK=false backup-binlogs.sh
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Hueco 2', NOW(), NOW())"
backup_run "${P}-state2" gesfar-backups-nolock OBJECT_LOCK=false backup-binlogs.sh
manifest_key=$(s3_admin aws s3api list-objects-v2 --bucket gesfar-backups-nolock --prefix db/daily/ --query 'Contents[].Key' --output text | tr '\t' '\n' | grep 'manifest' | head -n 1)
dump_binlog=$(s3_admin aws s3 cp --only-show-errors "s3://gesfar-backups-nolock/${manifest_key}" - | docker run --rm -i "$BACKUP_IMAGE" jq -r '.binlog.epoch + "/" + .binlog.file')
s3_admin aws s3api delete-object --bucket gesfar-backups-nolock --key "binlogs/${dump_binlog}.zst.age" >/dev/null
sed 's/^BACKUP_BUCKET=.*/BACKUP_BUCKET=gesfar-backups-nolock/' "$WORK/restore.env" >"$WORK/restore-nolock.env"
if "$ROOT/ops/backup/restore-test.sh" --env-file "$WORK/restore-nolock.env" --identity "$AGE_KEY" --network "$NET" \
    >/dev/null 2>"$WORK/gap.err"; then
    fail "restore-test.sh debería fallar si falta un binlog"
fi
grep -q 'falta el binlog' "$WORK/gap.err" || fail "el error no explica el binlog que falta"
ok "un binlog que falta detiene la restauración"
```

- [ ] **Step 2: Ejecutarla y ver que falla**

Run: `ops/backup/test.sh`
Expected: `ok 1` a `ok 9` y después un error de Docker al ejecutar `verify-restore.sh` (`executable file not found in $PATH`): la imagen aún no tiene los scripts de restauración.

- [ ] **Step 3: Restaurar y verificar dentro de la imagen**

Crear `ops/backup/bin/restore-db.sh`:

```bash
#!/usr/bin/env bash
# Restaura una copia diaria y, encima, sus binlogs en la base TARGET_DB_* (siempre un MariaDB temporal, nunca el de
# producción). Uso:
#   restore-db.sh [--manifest db/daily/<stamp>.manifest.json] [--stop-datetime 'YYYY-MM-DD HH:MM:SS'] [--no-binlogs]
# Sin --manifest usa la última copia diaria (o la última anterior a --stop-datetime). La hora es la de Europe/Madrid.
SCRIPT_NAME=restore-db
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

manifest_key=""
stop_datetime=""
with_binlogs=true
while (($#)); do
    case $1 in
        --manifest) manifest_key=$2; shift 2 ;;
        --stop-datetime) stop_datetime=$2; shift 2 ;;
        --no-binlogs) with_binlogs=false; shift ;;
        *) die "opción desconocida: $1" ;;
    esac
done

require_env BACKUP_BUCKET AGE_IDENTITY_FILE DB_DATABASE TARGET_DB_HOST TARGET_DB_USER TARGET_DB_PASSWORD
[[ -r "$AGE_IDENTITY_FILE" ]] || die "no se puede leer la identidad de age (${AGE_IDENTITY_FILE})"
if [[ -n "$stop_datetime" ]]; then
    [[ "$stop_datetime" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\ [0-9]{2}:[0-9]{2}:[0-9]{2}$ ]] \
        || die "--stop-datetime debe tener el formato 'YYYY-MM-DD HH:MM:SS'"
fi
start_work

target="$WORK_DIR/target.cnf"
write_defaults "$target" "$TARGET_DB_HOST" "${TARGET_DB_PORT:-3306}" "$TARGET_DB_USER" "$TARGET_DB_PASSWORD"

list_keys() { # prefijo
    aws s3api list-objects-v2 --bucket "$BACKUP_BUCKET" --prefix "$1" --query 'Contents[].Key' --output text \
        | tr '\t' '\n' | grep -v '^None$' | sort || true
}

if [[ -z "$manifest_key" ]]; then
    limit=""
    if [[ -n "$stop_datetime" ]]; then
        # db/daily/2026-10-14_033000.manifest.json → 2026-10-14_033000, comparable con la hora de parada.
        limit="${stop_datetime:0:10}_${stop_datetime:11:2}${stop_datetime:14:2}${stop_datetime:17:2}"
    fi
    manifest_key=$(list_keys db/daily/ | grep '\.manifest\.json$' \
        | awk -v limit="$limit" '{ stamp = $0; sub(/^.*\//, "", stamp); sub(/\.manifest\.json$/, "", stamp); if (limit == "" || stamp <= limit) print }' \
        | tail -n 1)
    [[ -n "$manifest_key" ]] || die "no hay ninguna copia diaria${limit:+ anterior a ${stop_datetime}}"
fi

manifest="$WORK_DIR/manifest.json"
aws s3 cp --only-show-errors "s3://${BACKUP_BUCKET}/${manifest_key}" "$manifest"
dump_key=$(jq -r .key "$manifest")
expected_sha=$(jq -r .sha256 "$manifest")
epoch=$(jq -r .binlog.epoch "$manifest")
first_binlog=$(jq -r .binlog.file "$manifest")
start_position=$(jq -r .binlog.position "$manifest")

dump="$WORK_DIR/dump.sql.zst.age"
log "descargando ${dump_key}"
aws s3 cp --only-show-errors "s3://${BACKUP_BUCKET}/${dump_key}" "$dump"
actual_sha=$(sha256sum "$dump" | cut -d' ' -f1)
[[ "$actual_sha" == "$expected_sha" ]] || die "el SHA-256 de ${dump_key} no coincide con el manifiesto"

log "cargando el volcado en ${TARGET_DB_HOST}/${DB_DATABASE}"
age -d -i "$AGE_IDENTITY_FILE" "$dump" | zstd --quiet -dc | mariadb --defaults-extra-file="$target" "$DB_DATABASE"
rm -f "$dump"

replayed=0
last_binlog="-"
if [[ "$with_binlogs" == "true" ]]; then
    mapfile -t keys < <(list_keys "binlogs/${epoch}/" | grep '\.zst\.age$')
    files=()
    expected_index=""
    for key in "${keys[@]}"; do
        name=$(basename "$key" .zst.age)
        [[ "$name" < "$first_binlog" ]] && continue
        index=$((10#${name##*.}))
        if [[ -z "$expected_index" ]]; then
            [[ "$name" == "$first_binlog" ]] || die "falta el binlog ${first_binlog} (el primero subido es ${name})"
        elif ((index != expected_index)); then
            die "hueco en los binlogs: falta el índice ${expected_index} antes de ${name}"
        fi
        expected_index=$((index + 1))
        aws s3 cp --only-show-errors "s3://${BACKUP_BUCKET}/${key}" "$WORK_DIR/${name}.zst.age"
        age -d -i "$AGE_IDENTITY_FILE" "$WORK_DIR/${name}.zst.age" | zstd --quiet -dc >"$WORK_DIR/${name}"
        rm -f "$WORK_DIR/${name}.zst.age"
        files+=("$WORK_DIR/${name}")
        last_binlog=$name
    done

    if ((${#files[@]} == 0)); then
        log "AVISO: no hay binlogs subidos desde ${first_binlog}: solo se restaura el volcado"
    else
        args=(--database="$DB_DATABASE" --start-position="$start_position")
        if [[ -n "$stop_datetime" ]]; then
            args+=(--stop-datetime="$stop_datetime")
        fi
        log "aplicando ${#files[@]} binlogs (${first_binlog}:${start_position} → ${last_binlog})${stop_datetime:+ hasta ${stop_datetime}}"
        mariadb-binlog "${args[@]}" "${files[@]}" | mariadb --defaults-extra-file="$target" "$DB_DATABASE"
        replayed=${#files[@]}
    fi
fi

printf 'manifest=%s\nbinlogs=%s\nlast_binlog=%s\nstop_datetime=%s\n' "$manifest_key" "$replayed" "$last_binlog" "${stop_datetime:--}"
```

Crear `ops/backup/bin/verify-restore.sh`:

```bash
#!/usr/bin/env bash
# Comprueba una base restaurada (TARGET_DB_*): que existen las tablas básicas y hay migraciones, e imprime
# «tabla<TAB>filas» de todas las tablas por orden alfabético (recuento exacto, COUNT(*)).
SCRIPT_NAME=verify-restore
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

require_env DB_DATABASE TARGET_DB_HOST TARGET_DB_USER TARGET_DB_PASSWORD
start_work
target="$WORK_DIR/target.cnf"
write_defaults "$target" "$TARGET_DB_HOST" "${TARGET_DB_PORT:-3306}" "$TARGET_DB_USER" "$TARGET_DB_PASSWORD"

query() {
    mariadb --defaults-extra-file="$target" --batch --skip-column-names "$DB_DATABASE" -e "$1"
}

mapfile -t tables < <(query "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")

for required in migrations tenants users roles permissions; do
    grep -qxF "$required" <<<"$(printf '%s\n' "${tables[@]}")" || die "falta la tabla ${required}"
done
(($(query 'SELECT COUNT(*) FROM migrations') > 0)) || die "la tabla migrations está vacía"

for table in "${tables[@]}"; do
    printf '%s\t%s\n' "$table" "$(query "SELECT COUNT(*) FROM \`${table}\`")"
done
```

- [ ] **Step 4: Envoltorios del anfitrión**

Crear `ops/backup/host-lib.sh`:

```bash
#!/usr/bin/env bash
# Funciones de los scripts que se ejecutan en el anfitrión (con Docker): MariaDB temporal y ejecución de la imagen de
# copias. Se carga con `source`.
set -Eeuo pipefail

: "${GESFAR_BACKUP_IMAGE:=gesfar-backup:local}"
: "${MARIADB_IMAGE:=mariadb:11.4}"

host_log() {
    printf '%s %s\n' "$(date '+%F %T')" "$*" >&2
}

host_die() {
    host_log "ERROR: $*"
    exit 1
}

random_secret() {
    head -c 1024 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9' | cut -c1-32
}

# Crea (si no se indica) la red y arranca un MariaDB 11.4 vacío sin volumen con nombre ni puerto publicado.
# Deja en TEMP_DB, TEMP_DB_PASSWORD y TEMP_NETWORK lo necesario para conectarse y para cleanup_temp.
start_temp_db() { # red|"" base
    TEMP_DB="gesfar-restore-$(date +%Y%m%d%H%M%S)-$$"
    TEMP_DB_PASSWORD=$(random_secret)
    if [[ -n "$1" ]]; then
        TEMP_NETWORK=$1
        TEMP_NETWORK_CREATED=false
    else
        TEMP_NETWORK="${TEMP_DB}-net"
        docker network create "$TEMP_NETWORK" >/dev/null
        TEMP_NETWORK_CREATED=true
    fi

    docker run -d --name "$TEMP_DB" --network "$TEMP_NETWORK" \
        -e MARIADB_ROOT_PASSWORD="$TEMP_DB_PASSWORD" -e MARIADB_DATABASE="$2" \
        "$MARIADB_IMAGE" --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci >/dev/null

    local attempt
    for attempt in $(seq 1 60); do
        if docker exec "$TEMP_DB" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then
            host_log "MariaDB temporal ${TEMP_DB} listo"
            return 0
        fi
        sleep 2
    done
    host_die "el MariaDB temporal ${TEMP_DB} no arranca (intento ${attempt})"
}

cleanup_temp() {
    if [[ "${KEEP_TEMP:-false}" == "true" && -n "${TEMP_DB:-}" ]]; then
        host_log "se conserva ${TEMP_DB} (red ${TEMP_NETWORK}). Para entrar: docker exec -it ${TEMP_DB} mariadb -uroot -p\"\$(docker exec ${TEMP_DB} printenv MARIADB_ROOT_PASSWORD)\""
        host_log "para borrarlo: docker rm -f -v ${TEMP_DB}$([[ "${TEMP_NETWORK_CREATED:-false}" == "true" ]] && printf ' && docker network rm %s' "$TEMP_NETWORK")"
        return 0
    fi
    [[ -n "${TEMP_DB:-}" ]] && docker rm -f -v "$TEMP_DB" >/dev/null 2>&1 || true
    if [[ "${TEMP_NETWORK_CREATED:-false}" == "true" ]]; then
        docker network rm "$TEMP_NETWORK" >/dev/null 2>&1 || true
    fi
}

# Ejecuta un script de la imagen de copias con el usuario del anfitrión (lee la identidad y escribe en --out sin
# problemas de permisos), en la red del MariaDB temporal y con el MariaDB temporal como TARGET y SOURCE.
run_job() { # env-file identidad|"" directorio|"" script args...
    local env_file=$1 identity=$2 out=$3
    shift 3
    local args=(--rm --network "$TEMP_NETWORK" --user "$(id -u):$(id -g)" -e HOME=/tmp -e TMPDIR=/tmp -e ALERT_ON_FAILURE=false
        --env-file "$env_file"
        -e TARGET_DB_HOST="$TEMP_DB" -e TARGET_DB_USER=root -e TARGET_DB_PASSWORD="$TEMP_DB_PASSWORD"
        -e SOURCE_DB_HOST="$TEMP_DB" -e SOURCE_DB_USER=root -e SOURCE_DB_PASSWORD="$TEMP_DB_PASSWORD")
    if [[ -n "$identity" ]]; then
        args+=(-v "${identity}:/run/secrets/age-identity:ro" -e AGE_IDENTITY_FILE=/run/secrets/age-identity)
    fi
    if [[ -n "$out" ]]; then
        args+=(-v "${out}:/out")
    fi
    docker run "${args[@]}" "$GESFAR_BACKUP_IMAGE" "$@"
}
```

Crear `ops/backup/restore-test.sh`:

```bash
#!/usr/bin/env bash
# Prueba de restauración (runbook docs/superpowers/runbooks/restauracion-prueba.md): descarga la última copia diaria y
# sus binlogs, los carga en un MariaDB temporal, comprueba tablas y recuentos, lo destruye y registra el resultado.
#
#   ops/backup/restore-test.sh --env-file restore.env --identity age-identity.txt \
#       [--stop-datetime 'YYYY-MM-DD HH:MM:SS'] [--network red] [--report informe.tsv] [--record registro.md] [--keep]
#
# restore.env: BACKUP_BUCKET, DB_DATABASE, AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_DEFAULT_REGION (credenciales
# de solo lectura del bucket de copias) y, solo en pruebas, AWS_ENDPOINT_URL. Imagen: GESFAR_BACKUP_IMAGE.
# Nunca toca la base de producción ni la de desarrollo: todo ocurre en el MariaDB temporal.
HERE=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=host-lib.sh
source "$HERE/host-lib.sh"

env_file=""
identity=""
stop_datetime=""
network=""
report=""
record=""
export KEEP_TEMP=false
while (($#)); do
    case $1 in
        --env-file) env_file=$2; shift 2 ;;
        --identity) identity=$2; shift 2 ;;
        --stop-datetime) stop_datetime=$2; shift 2 ;;
        --network) network=$2; shift 2 ;;
        --report) report=$2; shift 2 ;;
        --record) record=$2; shift 2 ;;
        --keep) export KEEP_TEMP=true; shift ;;
        *) host_die "opción desconocida: $1" ;;
    esac
done
[[ -r "$env_file" ]] || host_die "falta --env-file (credenciales de solo lectura del bucket de copias)"
[[ -r "$identity" ]] || host_die "falta --identity (clave privada de age)"
env_file=$(cd "$(dirname "$env_file")" && pwd)/$(basename "$env_file")
identity=$(cd "$(dirname "$identity")" && pwd)/$(basename "$identity")
database=$(grep -E '^DB_DATABASE=' "$env_file" | cut -d= -f2-)
[[ -n "$database" ]] || host_die "el env-file no define DB_DATABASE"

started=$(date +%s)
result="FALLO"
summary=""
tables=0
rows=0
counts=$(mktemp)

finish_test() {
    local code=$?
    cleanup_temp
    if [[ -n "$record" ]]; then
        printf '| %s | %s | %s | %s | %s | %ss | %s | %s |\n' "$(date '+%F %H:%M')" \
            "$(sed -n 's/^manifest=//p' <<<"$summary")" "$(sed -n 's/^binlogs=//p' <<<"$summary")" \
            "$tables" "$rows" "$(($(date +%s) - started))" "$result" "${USER:-?}" >>"$record"
    fi
    rm -f "$counts"
    exit "$code"
}
trap finish_test EXIT

start_temp_db "$network" "$database"

restore_args=()
if [[ -n "$stop_datetime" ]]; then
    restore_args+=(--stop-datetime "$stop_datetime")
fi
summary=$(run_job "$env_file" "$identity" "" restore-db.sh ${restore_args[@]+"${restore_args[@]}"})
host_log "restauración: $(tr '\n' ' ' <<<"$summary")"

run_job "$env_file" "" "" verify-restore.sh >"$counts"
tables=$(wc -l <"$counts" | tr -d ' ')
rows=$(awk -F'\t' '{ total += $2 } END { print total + 0 }' "$counts")
if [[ -n "$report" ]]; then
    cp "$counts" "$report"
fi
cat "$counts"

result="OK"
host_log "prueba de restauración correcta: ${tables} tablas, ${rows} filas"
```

Run: `chmod +x ops/backup/*.sh ops/backup/bin/*.sh`

Añadir al final de `.gitignore` (raíz):

```
# Secretos de las restauraciones (ops/backup): nunca en el repositorio.
ops/**/*.env
*age-identity*
```

- [ ] **Step 5: Shellcheck y prueba**

Run: `docker run --rm -v "$PWD:/mnt" -w /mnt koalaman/shellcheck:v0.11.0 -x --source-path=SCRIPTDIR ops/backup/*.sh ops/backup/bin/*.sh ops/dokploy/mariadb/*.sh`
Expected: sin salida.

Run: `ops/backup/test.sh`
Expected: `ok 1` a `ok 9` como en la tarea 3 y además
```
ok 10 - volcado + binlogs = mismo recuento de filas en todas las tablas; resultado registrado
ok 11 - restaurar hasta 2026-… incluye el cambio anterior y no el posterior
ok 12 - un binlog que falta detiene la restauración
ok 13 - alerta enviada a OPS_ALERT_EMAIL
OK: 13 comprobaciones de copias y restauración
```
Ningún contenedor `gesfar-restore-*` ni `gesfar-backup-test-*` queda después (`docker ps -a`).

- [ ] **Step 6: Procedimientos de restauración**

Crear `docs/superpowers/runbooks/restauracion-prueba.md`:

````markdown
# Prueba de restauración mensual (Gesfar)

Comprueba, una vez al mes y siempre después de cambiar algo de las copias, que la última copia diaria y sus binlogs se pueden restaurar. Lo hace `ops/backup/restore-test.sh`: descarga la copia, comprueba su SHA-256 con el manifiesto, la descifra con la clave privada de `age`, la carga en un MariaDB temporal, aplica los binlogs, comprueba que existen las tablas básicas y que hay migraciones, cuenta las filas de cada tabla, destruye el MariaDB temporal y apunta el resultado en `registro-restauraciones.md`.

Nunca toca la base de producción ni la de desarrollo: todo ocurre en un contenedor temporal sin volumen ni puerto publicado.

## Qué hace falta

- Un equipo con Docker y una copia del repositorio (vale el portátil de operaciones; también el servidor).
- La imagen de copias: `docker login ghcr.io` (token con `read:packages`) y `docker pull ghcr.io/<org>/gesfar-backup:main`.
- Del gestor de contraseñas:
  - las credenciales del usuario IAM **gesfar-backup-reader** (solo lectura del bucket de copias);
  - la **clave privada de age de las copias** (la pareja de `BACKUP_AGE_RECIPIENT`). Si se ha rotado en los últimos 400 días, también las anteriores (ver `rotar-claves.md`).

## Pasos

1. Preparar los secretos en una carpeta temporal que solo pueda leer tu usuario:

   ```bash
   umask 077
   mkdir -p ~/gesfar-restauracion && cd ~/gesfar-restauracion
   cat > restore.env <<'ENV'
   BACKUP_BUCKET=gesfar-backups
   DB_DATABASE=gesfar
   AWS_ACCESS_KEY_ID=<gesfar-backup-reader>
   AWS_SECRET_ACCESS_KEY=<gesfar-backup-reader>
   AWS_DEFAULT_REGION=eu-south-2
   ENV
   # Pegar la clave privada (AGE-SECRET-KEY-1…) desde el gestor de contraseñas; si hay varias, una por línea.
   cat > age-identity.txt
   ```

2. Ejecutar la prueba desde la raíz del repositorio:

   ```bash
   export GESFAR_BACKUP_IMAGE=ghcr.io/<org>/gesfar-backup:main
   ops/backup/restore-test.sh --env-file ~/gesfar-restauracion/restore.env \
       --identity ~/gesfar-restauracion/age-identity.txt \
       --report ~/gesfar-restauracion/recuento.tsv \
       --record docs/superpowers/runbooks/registro-restauraciones.md
   ```

   Salida esperada (las cifras cambian):

   ```
   … MariaDB temporal gesfar-restore-20261102093000-4242 listo
   … [restore-db] descargando db/daily/2026-11-02_033000.sql.zst.age
   … [restore-db] aplicando 26 binlogs (mysql-bin.000412:1543 → mysql-bin.000437)
   … prueba de restauración correcta: 45 tablas, 18342 filas
   ```

3. Revisar el recuento (`recuento.tsv`): `tenants`, `users`, `pharmacies`, `centers`, `shipments` e `incidents` deben tener filas y parecerse a lo que se ve en el panel de plataforma. Una tabla de cliente a cero que en producción tiene datos es un fallo aunque el script diga «correcta».

4. Comprobar los archivos: la réplica de un archivo subido en los últimos días debe estar completada.

   ```bash
   aws s3api head-object --bucket gesfar-files-production --key <clave de un archivo reciente> \
       --query ReplicationStatus --output text   # COMPLETED
   ```

5. Comprobar que el monitor de heartbeat (Better Stack o UptimeRobot) ha recibido la señal de la última copia diaria.

6. Confirmar el registro en el repositorio y borrar los secretos:

   ```bash
   git add docs/superpowers/runbooks/registro-restauraciones.md
   git commit -m "docs: prueba de restauración $(date +%F)"
   rm -P ~/gesfar-restauracion/age-identity.txt 2>/dev/null || shred -u ~/gesfar-restauracion/age-identity.txt
   rm -rf ~/gesfar-restauracion
   ```

## Si falla

| Mensaje | Qué significa | Qué hacer |
|---|---|---|
| `no hay ninguna copia diaria` | No hay manifiestos en `db/daily/` (o ninguno anterior a `--stop-datetime`) | Revisar los logs del servicio `backup` en Dokploy y las alertas en `OPS_ALERT_EMAIL`; lanzar `backup-daily.sh` a mano (`despliegue.md`, «Copias a mano») |
| `el SHA-256 … no coincide con el manifiesto` | La copia está dañada o incompleta | Restaurar la copia anterior con `--stop-datetime` (la diaria previa) y abrir incidencia |
| `falta el binlog …` / `hueco en los binlogs` | Falta algún binlog entre la copia y ahora: la recuperación a un momento exacto no es fiable en ese tramo | Revisar los logs de `backup-binlogs.sh`; hacer una copia diaria a mano para empezar un tramo nuevo |
| `age: error: no identity matched any of the recipients` | La clave privada no es la de esa copia | Usar la clave correcta (o todas las vigentes en el mismo fichero) |
| `falta la tabla …` / `la tabla migrations está vacía` | La copia no es de Gesfar o está vacía | Incidencia grave: revisar `DB_DATABASE` y `DB_USERNAME` del servicio `backup` |

Un fallo también queda en el registro (resultado `FALLO`): no se borra la línea.

## Restaurar a otro momento

`--stop-datetime 'YYYY-MM-DD HH:MM:SS'` (hora de Madrid) restaura hasta ese instante; para usar el resultado como base nueva, ver `recuperar-momento.md`.
````

Crear `docs/superpowers/runbooks/registro-restauraciones.md`:

```markdown
# Registro de pruebas de restauración (Gesfar)

Una línea por prueba (`restauracion-prueba.md`). La añade `ops/backup/restore-test.sh --record` y se confirma en el repositorio. Mensual como mínimo. Los fallos no se borran.

| Fecha | Copia (manifiesto) | Binlogs | Tablas | Filas | Duración | Resultado | Quién |
|---|---|---|---|---|---|---|---|
```

Crear `docs/superpowers/runbooks/recuperar-momento.md`:

````markdown
# Recuperar la base entera a un momento exacto (Gesfar)

Para deshacer un daño que afecta a toda la base (borrado masivo, migración que destroza datos). Si solo afecta a un cliente, usar `recuperar-cliente.md`, que no toca a los demás.

Se restaura la última copia diaria anterior al momento elegido y, encima, los binlogs hasta ese momento (`mariadb-binlog --stop-datetime`). La pérdida máxima es lo escrito después de ese momento (y, como mucho, los 15 minutos de binlog aún no subidos).

## Antes de empezar

- Decidir el momento `T` en hora de Madrid (`YYYY-MM-DD HH:MM:SS`), justo antes del daño. El registro de auditoría (`audit_logs`) y los logs del servicio `api` ayudan a fecharlo.
- Avisar a los clientes de que habrá una parada.
- En el servidor, con una copia del repositorio y la imagen de copias (`restauracion-prueba.md`, «Qué hace falta»). Variables de ayuda:

  ```bash
  export GESFAR_PROJECT=<App Name del compose de producción en Dokploy>
  export GESFAR_BACKUP_IMAGE=ghcr.io/<org>/gesfar-backup:main
  gesfar_container() { docker ps -aq -f "label=com.docker.compose.project=${GESFAR_PROJECT}" -f "label=com.docker.compose.service=$1" | head -n 1; }
  DB=$(gesfar_container mariadb)
  ```

## Pasos

1. **Parar la escritura.** Modo mantenimiento (afecta a todos los contenedores porque se guarda en la base) y parada de los procesos de fondo:

   ```bash
   docker exec "$(gesfar_container api)" php artisan down --retry=60
   docker stop "$(gesfar_container worker)" "$(gesfar_container scheduler)" "$(gesfar_container backup)"
   ```

2. **Guardar el estado actual** (prueba de lo que había y vía de vuelta), cifrado con la clave pública de las copias:

   ```bash
   docker exec "$DB" sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --triggers --events --hex-blob gesfar' \
       | docker run --rm -i "$GESFAR_BACKUP_IMAGE" sh -c "zstd -q | age -r '<BACKUP_AGE_RECIPIENT>'" \
       > ~/gesfar-antes-$(date +%F_%H%M).sql.zst.age
   ```

3. **Restaurar en un MariaDB temporal** en la red interna del proyecto, conservándolo (`--keep`):

   ```bash
   ops/backup/restore-test.sh --env-file ~/gesfar-restauracion/restore.env \
       --identity ~/gesfar-restauracion/age-identity.txt \
       --network "${GESFAR_PROJECT}_internal" --stop-datetime '<T>' --keep \
       --record docs/superpowers/runbooks/registro-restauraciones.md
   ```

   Anotar el nombre que imprime (`se conserva gesfar-restore-…`): es `TEMP`.

4. **Comprobar el resultado** en el temporal antes de tocar producción (que el dato dañado está bien y que lo de justo antes de `T` existe):

   ```bash
   docker exec -it "$TEMP" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" gesfar'
   ```

5. **Copiar la base restaurada a producción como `gesfar_restaurada`:**

   ```bash
   docker exec "$DB" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "CREATE DATABASE gesfar_restaurada CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"'
   docker exec "$TEMP" sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --triggers --events --hex-blob gesfar' \
       | docker exec -i "$DB" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" gesfar_restaurada'
   ```

6. **Intercambiar las tablas de golpe** (una sola sentencia `RENAME TABLE`, atómica; los permisos de `gesfar_app`, `gesfar_migrate` y `gesfar_backup` son sobre la base `gesfar` y siguen valiendo):

   ```bash
   docker exec -i "$DB" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD"' <<'SQL'
   CREATE DATABASE gesfar_rota CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   SET SESSION group_concat_max_len = 1000000;
   SELECT CONCAT('RENAME TABLE ',
       (SELECT GROUP_CONCAT(CONCAT('`gesfar`.`', table_name, '` TO `gesfar_rota`.`', table_name, '`'))
          FROM information_schema.tables WHERE table_schema = 'gesfar'),
       ', ',
       (SELECT GROUP_CONCAT(CONCAT('`gesfar_restaurada`.`', table_name, '` TO `gesfar`.`', table_name, '`'))
          FROM information_schema.tables WHERE table_schema = 'gesfar_restaurada'))
   INTO @swap;
   PREPARE swap FROM @swap;
   EXECUTE swap;
   DEALLOCATE PREPARE swap;
   SQL
   ```

7. **Volver a arrancar.** Volver a desplegar la misma etiqueta en Dokploy (ejecuta `migrate`, que no debería tener nada pendiente, y recrea `api`, `worker`, `scheduler` y `backup`); después:

   ```bash
   docker exec "$(gesfar_container api)" php artisan up
   docker exec "$(gesfar_container backup)" backup-daily.sh   # copia nueva: empieza un tramo limpio
   curl -fsS https://api.<dominio>/up
   ```

8. **Limpiar.** Borrar el temporal (`docker rm -f -v "$TEMP"`) y los secretos (`restauracion-prueba.md`, paso 6). Conservar `gesfar_rota` y `~/gesfar-antes-….sql.zst.age` 30 días como prueba; después, con la confirmación de la persona responsable, borrar `gesfar_rota` en producción (`DROP DATABASE gesfar_rota`, nunca otra base).

## Qué no se recupera así

- Los archivos de S3: el bucket es versionado; si se borraron archivos, recuperar sus versiones (`recuperar-cliente.md`, «Archivos»).
- Los emails y avisos enviados después de `T` ya salieron; los trabajos en cola posteriores a `T` se pierden (revisar `failed_jobs`).
````

- [ ] **Step 7: Commit**

```bash
git add ops/backup .gitignore docs/superpowers/runbooks/restauracion-prueba.md docs/superpowers/runbooks/registro-restauraciones.md docs/superpowers/runbooks/recuperar-momento.md
git commit -m "$(cat <<'MSG'
feat(ops): restauración completa y a un momento exacto con prueba mensual registrada

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 5: Recuperar los datos de un solo cliente

**Files:**
- Modify: `ops/backup/test.sh` (bloque nuevo antes de la alerta)
- Modify: `ops/backup/bin/lib.sh` (tablas de un cliente, al final)
- Create: `ops/backup/bin/extract-tenant.sh`
- Create: `ops/backup/bin/apply-tenant.sh`
- Create: `ops/backup/restore-tenant.sh`
- Create: `docs/superpowers/runbooks/recuperar-cliente.md`

**Interfaces:**
- Consumes: `restore-db.sh`, `host-lib.sh` (`start_temp_db`, `run_job`, `cleanup_temp`), helpers y variables de `test.sh` (`restore.env`, `AGE_KEY`, `APP_PW`).
- Produces:
  - `lib.sh`: `TENANT_TABLES` (`"tabla|WHERE con {T}"`, en orden de claves ajenas), `TENANT_EXCLUDED_TABLES`, `tenant_where "tabla|where" id`.
  - `extract-tenant.sh --check-schema | --counts --tenant ID | --tenant ID` sobre `SOURCE_DB_*`: el SQL empieza con `SET NAMES`, `SET time_zone = '+00:00'`, `SET FOREIGN_KEY_CHECKS = 0`, `START TRANSACTION` y no lleva `COMMIT`.
  - `apply-tenant.sh --tenant ID --sql fichero --out dir` sobre `SOURCE_DB_*` (copia) y `TARGET_DB_*` (destino): añade la comprobación de huérfanas (`BEGIN NOT ATOMIC … SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Gesfar: filas huérfanas en tabla.columna'`) y `COMMIT`; deja `before-tenant-ID-<fecha>.sql` y `report-tenant-ID-<fecha>.tsv` (`tabla copia antes después`).
  - `restore-tenant.sh --tenant ID --env-file f --identity f --out dir [--stop-datetime …] [--apply --target-env-file f --network red [--yes]] [--keep]`.

- [ ] **Step 1: Añadir las comprobaciones a la prueba**

En `ops/backup/test.sh`, insertar justo antes de la línea `step "Alerta por email cuando falla una copia"` (después del bloque de la tarea 4):

```bash
step "Recuperar un solo cliente (restore-tenant.sh)"
tenant_count() { db_root -e "SELECT COUNT(*) FROM $1 WHERE tenant_id = $2"; }
expected_incidents=$(tenant_count incidents 2)
expected_comments=$(tenant_count incident_comments 2)
expected_shipments=$(tenant_count shipments 2)
expected_items=$(tenant_count shipment_items 2)
tenant1_before=$(db_root -e "SELECT COUNT(*) FROM incidents WHERE tenant_id = 1")
# Accidente en el cliente 2 después de la última subida de binlogs; el cliente 1 sigue trabajando.
db_root -e "DELETE FROM incidents WHERE tenant_id = 2; DELETE FROM shipments WHERE tenant_id = 2"
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Posterior', NOW(), NOW())"
tenant1_pharmacies=$(tenant_count pharmacies 1)
cat >"$WORK/target.env" <<ENV
TARGET_DB_HOST=${DB}
TARGET_DB_PORT=3306
TARGET_DB_USER=gesfar_app
TARGET_DB_PASSWORD=${APP_PW}
ENV
"$ROOT/ops/backup/restore-tenant.sh" --tenant 2 --env-file "$WORK/restore.env" --identity "$AGE_KEY" --out "$WORK/tenant" \
    --apply --target-env-file "$WORK/target.env" --network "$NET" --yes >/dev/null
[[ "$(tenant_count incidents 2)" == "$expected_incidents" ]] || fail "no se recuperaron las incidencias del cliente 2"
[[ "$(tenant_count incident_comments 2)" == "$expected_comments" ]] || fail "no se recuperaron los comentarios del cliente 2"
[[ "$(tenant_count shipments 2)" == "$expected_shipments" ]] || fail "no se recuperaron los albaranes del cliente 2"
[[ "$(tenant_count shipment_items 2)" == "$expected_items" ]] || fail "no se recuperaron las líneas del cliente 2"
[[ "$(tenant_count pharmacies 1)" == "$tenant1_pharmacies" ]] || fail "se tocó el cliente 1"
[[ "$(db_root -e "SELECT COUNT(*) FROM incidents WHERE tenant_id = 1")" == "$tenant1_before" ]] || fail "se tocó el cliente 1"
ls "$WORK/tenant"/before-tenant-2-*.sql "$WORK/tenant"/report-tenant-2-*.tsv >/dev/null || fail "faltan el SQL previo o el informe"
ok "cliente 2 recuperado sin tocar al cliente 1 (que conserva su cambio posterior)"

step "Una fila huérfana deshace toda la inserción"
db_root -e "DELETE FROM incidents WHERE tenant_id = 2"
sql=$(find "$WORK/tenant" -name 'tenant-2-*.sql' -print -quit)
cp "$sql" "$WORK/tenant/orphan.sql"
printf "INSERT INTO incident_comments (tenant_id, incident_id, user_id, type, created_at, updated_at) VALUES (2, 999999, (SELECT id FROM users WHERE tenant_id = 2 LIMIT 1), 'comment', NOW(), NOW());\n" \
    >>"$WORK/tenant/orphan.sql"
if docker run --rm --network "$NET" --user "$(id -u):$(id -g)" -e HOME=/tmp -e TMPDIR=/tmp -e DB_DATABASE=gesfar \
    -e SOURCE_DB_HOST="$DB" -e SOURCE_DB_USER=root -e SOURCE_DB_PASSWORD="$ROOT_PW" \
    -e TARGET_DB_HOST="$DB" -e TARGET_DB_USER=gesfar_app -e TARGET_DB_PASSWORD="$APP_PW" -v "$WORK/tenant:/out" \
    "$BACKUP_IMAGE" apply-tenant.sh --tenant 2 --sql /out/orphan.sql --out /out >/dev/null 2>"$WORK/orphan.err"; then
    fail "apply-tenant.sh debería fallar con una fila huérfana"
fi
grep -q 'huérfanas en incident_comments.incident_id' "$WORK/orphan.err" || fail "el error no nombra la clave huérfana"
[[ "$(tenant_count incidents 2)" == "0" ]] || fail "la transacción no se deshizo"
ok "SIGNAL por fila huérfana y transacción deshecha"

step "--check-schema detecta tablas de cliente nuevas"
check_schema() {
    docker run --rm --network "$NET" -e TMPDIR=/tmp -e DB_DATABASE=gesfar -e SOURCE_DB_HOST="$DB" -e SOURCE_DB_USER=root \
        -e SOURCE_DB_PASSWORD="$ROOT_PW" "$BACKUP_IMAGE" extract-tenant.sh --check-schema
}
check_schema 2>/dev/null || fail "TENANT_TABLES no cubre el esquema actual"
db_root -e "CREATE TABLE zz_tenant_probe (id INT PRIMARY KEY, tenant_id BIGINT UNSIGNED)"
check_schema 2>/dev/null && fail "--check-schema debería fallar con zz_tenant_probe"
db_root -e "DROP TABLE zz_tenant_probe"
ok "TENANT_TABLES cubre todas las tablas con tenant_id o team_id"
```

- [ ] **Step 2: Ejecutarla y ver que falla**

Run: `ops/backup/test.sh`
Expected: `ok 1` a `ok 12` y después FALLO (`ops/backup/restore-tenant.sh: No such file or directory`).

- [ ] **Step 3: Tablas de un cliente**

Añadir al final de `ops/backup/bin/lib.sh`:

```bash
# Tablas de un cliente, en orden de claves ajenas (padres primero), con el WHERE que selecciona sus filas.
# {T} es el id del cliente. extract-tenant.sh --check-schema falla si aparece una tabla con tenant_id o team_id que no
# esté aquí (o en TENANT_EXCLUDED_TABLES).
# shellcheck disable=SC2034 # lo usan extract-tenant.sh y apply-tenant.sh
TENANT_TABLES=(
    "tenants|id = {T}"
    "roles|team_id = {T}"
    "role_has_permissions|role_id IN (SELECT id FROM roles WHERE team_id = {T})"
    "users|tenant_id = {T}"
    "model_has_roles|team_id = {T}"
    "model_has_permissions|team_id = {T}"
    "pharmacies|tenant_id = {T}"
    "pharmacy_user|pharmacy_id IN (SELECT id FROM pharmacies WHERE tenant_id = {T})"
    "tenant_consents|tenant_id = {T}"
    "tenant_notices|tenant_id = {T}"
    "tenant_sequences|tenant_id = {T}"
    "subscriptions|tenant_id = {T}"
    "subscription_items|subscription_id IN (SELECT id FROM subscriptions WHERE tenant_id = {T})"
    "demo_requests|tenant_id = {T}"
    "files|tenant_id = {T}"
    "centers|tenant_id = {T}"
    "center_invitations|tenant_id = {T}"
    "center_pharmacy|center_id IN (SELECT id FROM centers WHERE tenant_id = {T})"
    "center_user|center_id IN (SELECT id FROM centers WHERE tenant_id = {T})"
    "shipments|tenant_id = {T}"
    "shipment_items|tenant_id = {T}"
    "shipment_temperature_logs|tenant_id = {T}"
    "shipment_signatures|tenant_id = {T}"
    "shipment_status_history|tenant_id = {T}"
    "shipment_locations|tenant_id = {T}"
    "incidents|tenant_id = {T}"
    "incident_comments|tenant_id = {T}"
    "incident_mentions|tenant_id = {T}"
    "notifications|tenant_id = {T}"
    "audit_logs|tenant_id = {T}"
)

# Con tenant_id o team_id pero fuera de la recuperación por cliente (credenciales y tokens: nunca se restauran).
# shellcheck disable=SC2034 # lo usa extract-tenant.sh
TENANT_EXCLUDED_TABLES=()

tenant_where() { # "tabla|where" id
    local where=${1#*|}
    printf '%s' "${where//\{T\}/$2}"
}
```

- [ ] **Step 4: Extraer y aplicar**

Crear `ops/backup/bin/extract-tenant.sh`:

```bash
#!/usr/bin/env bash
# Filas de un cliente en la base SOURCE_DB_* (la restaurada), como SQL para apply-tenant.sh. Uso:
#   extract-tenant.sh --check-schema           comprueba que TENANT_TABLES cubre el esquema (sale 1 si no)
#   extract-tenant.sh --counts --tenant ID     imprime «tabla<TAB>filas» del cliente
#   extract-tenant.sh --tenant ID              imprime el SQL (INSERT IGNORE, en orden de claves ajenas)
SCRIPT_NAME=extract-tenant
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

mode=sql
tenant=""
while (($#)); do
    case $1 in
        --check-schema) mode=check; shift ;;
        --counts) mode=counts; shift ;;
        --tenant) tenant=$2; shift 2 ;;
        *) die "opción desconocida: $1" ;;
    esac
done

require_env DB_DATABASE SOURCE_DB_HOST SOURCE_DB_USER SOURCE_DB_PASSWORD
start_work
source_cnf="$WORK_DIR/source.cnf"
write_defaults "$source_cnf" "$SOURCE_DB_HOST" "${SOURCE_DB_PORT:-3306}" "$SOURCE_DB_USER" "$SOURCE_DB_PASSWORD"

query() {
    mariadb --defaults-extra-file="$source_cnf" --batch --skip-column-names "$DB_DATABASE" -e "$1"
}

if [[ "$mode" == "check" ]]; then
    known=$(printf '%s\n' "${TENANT_TABLES[@]%%|*}" "${TENANT_EXCLUDED_TABLES[@]}")
    missing=0
    while read -r table; do
        if ! grep -qxF "$table" <<<"$known"; then
            log "ERROR: la tabla ${table} tiene tenant_id o team_id y no está en TENANT_TABLES (ops/backup/bin/lib.sh)"
            missing=1
        fi
    done < <(query "SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name IN ('tenant_id', 'team_id') ORDER BY table_name")
    for entry in "${TENANT_TABLES[@]}"; do
        table=${entry%%|*}
        if [[ -z "$(query "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '${table}'")" ]]; then
            log "ERROR: TENANT_TABLES nombra la tabla ${table}, que no existe"
            missing=1
        fi
    done
    exit "$missing"
fi

[[ "$tenant" =~ ^[0-9]+$ ]] || die "--tenant debe ser el id numérico del cliente"
[[ -n "$(query "SELECT id FROM tenants WHERE id = ${tenant}")" ]] || die "el cliente ${tenant} no existe en la copia restaurada"

if [[ "$mode" == "counts" ]]; then
    for entry in "${TENANT_TABLES[@]}"; do
        table=${entry%%|*}
        printf '%s\t%s\n' "$table" "$(query "SELECT COUNT(*) FROM \`${table}\` WHERE $(tenant_where "$entry" "$tenant")")"
    done
    exit 0
fi

printf -- '-- Gesfar: filas del cliente %s extraídas de %s/%s el %s\n' "$tenant" "$SOURCE_DB_HOST" "$DB_DATABASE" "$(date '+%F %T %Z')"
printf 'SET NAMES utf8mb4;\nSET time_zone = '"'"'+00:00'"'"';\nSET FOREIGN_KEY_CHECKS = 0;\nSTART TRANSACTION;\n'
for entry in "${TENANT_TABLES[@]}"; do
    table=${entry%%|*}
    printf -- '-- %s\n' "$table"
    mariadb-dump --defaults-extra-file="$source_cnf" --single-transaction --skip-lock-tables --no-create-info \
        --skip-triggers --compact --complete-insert --insert-ignore --hex-blob \
        --where="$(tenant_where "$entry" "$tenant")" "$DB_DATABASE" "$table" \
        | sed '/^\/\*M!999999\\- enable the sandbox mode \*\/ *$/d'
done
# Sin COMMIT: lo añade apply-tenant.sh después de comprobar que no quedan filas huérfanas. La línea de «sandbox mode»
# que añade mariadb-dump se quita porque en ese modo el cliente rechaza DELIMITER, que usa esa comprobación.
```

Crear `ops/backup/bin/apply-tenant.sh`:

```bash
#!/usr/bin/env bash
# Inserta en TARGET_DB_* las filas de un cliente que faltan (INSERT IGNORE: nunca pisa ni borra filas existentes ni
# toca a otros clientes). Todo va en una transacción que se deshace si queda alguna fila huérfana. Uso:
#   apply-tenant.sh --tenant ID --sql /out/tenant-ID.sql --out /out
# Lee las filas de la copia (SOURCE_DB_*) para el informe y guarda antes en --out las filas actuales del cliente.
SCRIPT_NAME=apply-tenant
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

tenant=""
sql=""
out=""
while (($#)); do
    case $1 in
        --tenant) tenant=$2; shift 2 ;;
        --sql) sql=$2; shift 2 ;;
        --out) out=$2; shift 2 ;;
        *) die "opción desconocida: $1" ;;
    esac
done

require_env DB_DATABASE SOURCE_DB_HOST SOURCE_DB_USER SOURCE_DB_PASSWORD TARGET_DB_HOST TARGET_DB_USER TARGET_DB_PASSWORD
[[ "$tenant" =~ ^[0-9]+$ ]] || die "--tenant debe ser el id numérico del cliente"
[[ -r "$sql" ]] || die "no se puede leer ${sql}"
[[ -d "$out" && -w "$out" ]] || die "--out debe ser un directorio con permiso de escritura"
start_work

target="$WORK_DIR/target.cnf"
write_defaults "$target" "$TARGET_DB_HOST" "${TARGET_DB_PORT:-3306}" "$TARGET_DB_USER" "$TARGET_DB_PASSWORD"

target_query() {
    mariadb --defaults-extra-file="$target" --batch --skip-column-names "$DB_DATABASE" -e "$1"
}

target_counts() {
    local entry
    for entry in "${TENANT_TABLES[@]}"; do
        printf '%s\t%s\n' "${entry%%|*}" "$(target_query "SELECT COUNT(*) FROM \`${entry%%|*}\` WHERE $(tenant_where "$entry" "$tenant")")"
    done
}

stamp=$(date +%Y%m%d-%H%M%S)
extract-tenant.sh --counts --tenant "$tenant" >"$WORK_DIR/snapshot.tsv"
target_counts >"$WORK_DIR/before.tsv"

# Copia de lo que hay ahora del cliente en el destino (prueba de qué había antes de restaurar).
SOURCE_DB_HOST=$TARGET_DB_HOST SOURCE_DB_PORT=${TARGET_DB_PORT:-3306} SOURCE_DB_USER=$TARGET_DB_USER \
    SOURCE_DB_PASSWORD=$TARGET_DB_PASSWORD extract-tenant.sh --tenant "$tenant" >"$out/before-tenant-${tenant}-${stamp}.sql" \
    || log "AVISO: el cliente ${tenant} no existe en el destino; no hay filas que guardar antes"

# Comprobación de huérfanas dentro de la transacción: cada clave ajena de las tablas del cliente debe apuntar a una
# fila existente. Si no, SIGNAL aborta, el cliente mariadb sale con error y la transacción se deshace.
tables_in=$(printf "'%s'," "${TENANT_TABLES[@]%%|*}")
checks="$WORK_DIR/checks.sql"
{
    printf 'DELIMITER //\nBEGIN NOT ATOMIC\n'
    while IFS=$'\t' read -r table column ref_table ref_column; do
        entry=""
        for candidate in "${TENANT_TABLES[@]}"; do
            [[ "${candidate%%|*}" == "$table" ]] && entry=$candidate
        done
        printf "  IF (SELECT COUNT(*) FROM (SELECT \`%s\` AS fk FROM \`%s\` WHERE %s) AS c WHERE c.fk IS NOT NULL AND NOT EXISTS (SELECT 1 FROM \`%s\` AS p WHERE p.\`%s\` = c.fk)) > 0 THEN\n" \
            "$column" "$table" "$(tenant_where "$entry" "$tenant")" "$ref_table" "$ref_column"
        printf "    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Gesfar: filas huérfanas en %s.%s';\n  END IF;\n" "$table" "$column"
    done < <(target_query "SELECT table_name, column_name, referenced_table_name, referenced_column_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL AND table_name IN (${tables_in%,}) ORDER BY table_name, column_name")
    printf 'END//\nDELIMITER ;\nCOMMIT;\nSET FOREIGN_KEY_CHECKS = 1;\n'
} >"$checks"

log "insertando en ${TARGET_DB_HOST}/${DB_DATABASE} las filas que faltan del cliente ${tenant}"
cat "$sql" "$checks" | mariadb --defaults-extra-file="$target" "$DB_DATABASE"

target_counts >"$WORK_DIR/after.tsv"
report="$out/report-tenant-${tenant}-${stamp}.tsv"
{
    printf 'tabla\tcopia\tantes\tdespués\n'
    paste "$WORK_DIR/snapshot.tsv" "$WORK_DIR/before.tsv" "$WORK_DIR/after.tsv" | cut -f1,2,4,6
} >"$report"
cat "$report"

skipped=$(awk -F'\t' 'NR > 1 && $4 < $2 { print $1 }' "$report")
if [[ -n "$skipped" ]]; then
    log "AVISO: hay filas de la copia que no se han insertado por conflicto (clave única ya usada): ${skipped//$'\n'/, }"
fi
log "restauración del cliente ${tenant} aplicada; informe en ${report}"
```

Crear `ops/backup/restore-tenant.sh`:

```bash
#!/usr/bin/env bash
# Recuperar los datos de un solo cliente (runbook docs/superpowers/runbooks/recuperar-cliente.md): restaura la copia en
# un MariaDB temporal, extrae solo las filas del cliente (en orden de claves ajenas) y, con --apply, inserta en la base
# de destino las que faltan, sin tocar a los demás clientes.
#
#   ops/backup/restore-tenant.sh --tenant ID --env-file restore.env --identity age-identity.txt --out DIR \
#       [--stop-datetime 'YYYY-MM-DD HH:MM:SS'] \
#       [--apply --target-env-file destino.env --network red-de-la-base [--yes]]
#
# destino.env: TARGET_DB_HOST, TARGET_DB_PORT, TARGET_DB_USER, TARGET_DB_PASSWORD (el usuario gesfar_app basta).
# Sin --apply solo deja en DIR el SQL y el recuento (para revisarlos antes).
HERE=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=host-lib.sh
source "$HERE/host-lib.sh"

tenant=""
env_file=""
identity=""
out=""
stop_datetime=""
apply=false
target_env=""
network=""
assume_yes=false
export KEEP_TEMP=false
while (($#)); do
    case $1 in
        --tenant) tenant=$2; shift 2 ;;
        --env-file) env_file=$2; shift 2 ;;
        --identity) identity=$2; shift 2 ;;
        --out) out=$2; shift 2 ;;
        --stop-datetime) stop_datetime=$2; shift 2 ;;
        --apply) apply=true; shift ;;
        --target-env-file) target_env=$2; shift 2 ;;
        --network) network=$2; shift 2 ;;
        --yes) assume_yes=true; shift ;;
        --keep) export KEEP_TEMP=true; shift ;;
        *) host_die "opción desconocida: $1" ;;
    esac
done
[[ "$tenant" =~ ^[0-9]+$ ]] || host_die "--tenant debe ser el id numérico del cliente"
[[ -r "$env_file" ]] || host_die "falta --env-file"
[[ -r "$identity" ]] || host_die "falta --identity"
[[ -n "$out" ]] || host_die "falta --out (directorio para el SQL y el informe)"
mkdir -p "$out"
out=$(cd "$out" && pwd)
env_file=$(cd "$(dirname "$env_file")" && pwd)/$(basename "$env_file")
identity=$(cd "$(dirname "$identity")" && pwd)/$(basename "$identity")
if [[ "$apply" == "true" ]]; then
    [[ -r "$target_env" ]] || host_die "--apply necesita --target-env-file"
    [[ -n "$network" ]] || host_die "--apply necesita --network (la red donde está la base de destino)"
    target_env=$(cd "$(dirname "$target_env")" && pwd)/$(basename "$target_env")
fi
database=$(grep -E '^DB_DATABASE=' "$env_file" | cut -d= -f2-)
[[ -n "$database" ]] || host_die "el env-file no define DB_DATABASE"

trap cleanup_temp EXIT
start_temp_db "$network" "$database"

restore_args=()
if [[ -n "$stop_datetime" ]]; then
    restore_args+=(--stop-datetime "$stop_datetime")
fi
run_job "$env_file" "$identity" "" restore-db.sh ${restore_args[@]+"${restore_args[@]}"} >&2
run_job "$env_file" "" "" extract-tenant.sh --check-schema

stamp=$(date +%Y%m%d-%H%M%S)
sql="tenant-${tenant}-${stamp}.sql"
run_job "$env_file" "" "" extract-tenant.sh --tenant "$tenant" >"$out/$sql"
run_job "$env_file" "" "" extract-tenant.sh --counts --tenant "$tenant" >"$out/tenant-${tenant}-${stamp}-copia.tsv"
host_log "SQL del cliente ${tenant} en ${out}/${sql}"
cat "$out/tenant-${tenant}-${stamp}-copia.tsv"

if [[ "$apply" != "true" ]]; then
    host_log "sin --apply: revisa el SQL y vuelve a ejecutar con --apply para insertarlo"
    exit 0
fi

target_host=$(grep -E '^TARGET_DB_HOST=' "$target_env" | cut -d= -f2-)
if [[ "$assume_yes" != "true" ]]; then
    printf 'Se insertarán en %s/%s las filas que faltan del cliente %s. Escribe el id del cliente para continuar: ' "$target_host" "$database" "$tenant" >&2
    read -r answer
    [[ "$answer" == "$tenant" ]] || host_die "cancelado"
fi

# El destino se pasa con --env-file después del de copias: sus TARGET_DB_* sustituyen al MariaDB temporal.
docker run --rm --network "$TEMP_NETWORK" --user "$(id -u):$(id -g)" -e HOME=/tmp -e TMPDIR=/tmp -e ALERT_ON_FAILURE=false \
    --env-file "$env_file" \
    -e SOURCE_DB_HOST="$TEMP_DB" -e SOURCE_DB_USER=root -e SOURCE_DB_PASSWORD="$TEMP_DB_PASSWORD" \
    --env-file "$target_env" \
    -v "${out}:/out" \
    "$GESFAR_BACKUP_IMAGE" apply-tenant.sh --tenant "$tenant" --sql "/out/${sql}" --out /out
```

Run: `chmod +x ops/backup/*.sh ops/backup/bin/*.sh`

- [ ] **Step 5: Shellcheck y prueba**

Run: `docker run --rm -v "$PWD:/mnt" -w /mnt koalaman/shellcheck:v0.11.0 -x --source-path=SCRIPTDIR ops/backup/*.sh ops/backup/bin/*.sh ops/dokploy/mariadb/*.sh`
Expected: sin salida.

Run: `ops/backup/test.sh`
Expected: `ok 1` a `ok 12` como en la tarea 4 y además
```
ok 13 - cliente 2 recuperado sin tocar al cliente 1 (que conserva su cambio posterior)
ok 14 - SIGNAL por fila huérfana y transacción deshecha
ok 15 - TENANT_TABLES cubre todas las tablas con tenant_id o team_id
ok 16 - alerta enviada a OPS_ALERT_EMAIL
OK: 16 comprobaciones de copias y restauración
```
Si `ok 15` falla nombrando una tabla (por ejemplo, una que haya añadido 7A-1 con `tenant_id`), añadirla a `TENANT_TABLES` en su sitio según sus claves ajenas, con `tenant_id = {T}` (o el `IN (SELECT …)` de su padre si no tiene `tenant_id`), y repetir.

- [ ] **Step 6: Procedimiento**

Crear `docs/superpowers/runbooks/recuperar-cliente.md`:

````markdown
# Recuperar los datos de un solo cliente (Gesfar)

Para cuando un cliente pierde datos (borrado por error, fallo que afecta solo a sus filas) y el resto de clientes sigue trabajando. `ops/backup/restore-tenant.sh` restaura la copia en un MariaDB temporal, extrae solo las filas de ese cliente (todas las tablas con `tenant_id`, sus roles por `team_id` y las tablas intermedias, en orden de claves ajenas) y, con `--apply`, inserta en producción **las que faltan**, sin tocar a los demás clientes. Todo va en una transacción que se deshace si alguna fila quedara huérfana.

Para exportar todos los datos de un cliente (portabilidad del RGPD o antes de darlo de baja), ver «Exportar un cliente» al final.

## Qué hace y qué no

- **Recupera** filas borradas: las inserta con su id original (`INSERT IGNORE`).
- **No deshace cambios** en filas que siguen existiendo (se conservan los valores actuales). Para revertir un cambio concreto, el SQL generado trae los valores de la copia: copiarlos a mano en un `UPDATE` revisado.
- **No restaura** tokens de acceso, enlaces de contraseña ni retos de verificación en dos pasos (no son datos del cliente). Los usuarios recuperados entran con su contraseña de entonces.
- Si una fila de la copia choca con una clave única ya usada (por ejemplo, un email que ahora tiene otro usuario), no se inserta: el informe lo muestra (columna «después» por debajo de «copia») y se resuelve a mano.

## Pasos

1. **Identificar el cliente y el momento.** El id sale del panel de plataforma (ficha del cliente) y el momento `T` (hora de Madrid), del registro de auditoría del cliente o de lo que cuente. Elegir un `T` anterior al daño.

2. **Preparar los secretos** como en `restauracion-prueba.md` (pasos 1 y la imagen) y, además, el destino con el usuario de la aplicación (no hace falta más):

   ```bash
   cat > ~/gesfar-restauracion/destino.env <<'ENV'
   TARGET_DB_HOST=mariadb
   TARGET_DB_PORT=3306
   TARGET_DB_USER=gesfar_app
   TARGET_DB_PASSWORD=<DB_APP_PASSWORD de Dokploy>
   ENV
   export GESFAR_PROJECT=<App Name del compose de producción en Dokploy>
   export GESFAR_BACKUP_IMAGE=ghcr.io/<org>/gesfar-backup:main
   ```

3. **Ensayo sin tocar nada** (en el servidor, desde la raíz del repositorio):

   ```bash
   ops/backup/restore-tenant.sh --tenant <id> --env-file ~/gesfar-restauracion/restore.env \
       --identity ~/gesfar-restauracion/age-identity.txt --out ~/gesfar-restauracion/cliente-<id> \
       --stop-datetime '<T>'
   ```

   Deja en `cliente-<id>/` el SQL (`tenant-<id>-<fecha>.sql`) y el recuento por tabla de la copia (`…-copia.tsv`). Revisarlos: las tablas que interesan deben tener filas.

4. **Aplicar.** El MariaDB temporal se une a la red interna del proyecto para poder escribir en `mariadb`:

   ```bash
   ops/backup/restore-tenant.sh --tenant <id> --env-file ~/gesfar-restauracion/restore.env \
       --identity ~/gesfar-restauracion/age-identity.txt --out ~/gesfar-restauracion/cliente-<id> \
       --stop-datetime '<T>' --apply --target-env-file ~/gesfar-restauracion/destino.env \
       --network "${GESFAR_PROJECT}_internal"
   ```

   Pide escribir el id del cliente para confirmar. Al terminar imprime el informe (`tabla  copia  antes  después`) y lo guarda junto a `before-tenant-<id>-<fecha>.sql` (las filas que tenía el cliente antes de aplicar, como prueba).

   - Error `Gesfar: filas huérfanas en <tabla>.<columna>`: no se ha insertado nada (la transacción se deshizo). Falta en producción una fila a la que apunta la copia, normalmente de otra tabla del mismo cliente borrada después de `T`. Revisar esa tabla y repetir.

5. **Después de aplicar:**

   ```bash
   gesfar_container() { docker ps -aq -f "label=com.docker.compose.project=${GESFAR_PROJECT}" -f "label=com.docker.compose.service=$1" | head -n 1; }
   docker exec "$(gesfar_container api)" php artisan permission:cache-reset
   ```

   Comprobar en la web, con un usuario del cliente (o pidiéndoselo), que los datos han vuelto. Recuperar sus archivos si hacía falta (siguiente apartado). Borrar los secretos (`restauracion-prueba.md`, paso 6) y guardar el informe y el SQL cifrados con la clave de las copias si hay que conservarlos.

6. **Dejar constancia:** fecha, cliente, `T`, quién lo pidió y el informe, en la incidencia o el ticket del cliente.

## Archivos (S3)

El bucket de archivos es versionado: un archivo borrado tiene un «delete marker» encima de su última versión durante 90 días. Las rutas son `tenants/<id>/…`. Con un usuario de administración (no el de la API):

```bash
# Delete markers del cliente, con su clave y versión
aws s3api list-object-versions --bucket gesfar-files-production --prefix "tenants/<id>/" \
    --query 'DeleteMarkers[?IsLatest].[Key,VersionId]' --output text > marcadores.txt
# Quitar cada marcador devuelve el archivo a su última versión
while read -r key version; do
    aws s3api delete-object --bucket gesfar-files-production --key "$key" --version-id "$version"
done < marcadores.txt
```

Solo tiene sentido para archivos cuyas filas de `files` se han recuperado en el paso 4.

## Exportar un cliente (portabilidad, RGPD)

`gesfar:export-tenant` (hito 7A) genera un ZIP con un JSON por tabla y sus archivos, cifrado con `age` para `EXPORT_AGE_RECIPIENT`, y lo sube a `exports/` del bucket de copias:

```bash
docker exec "$(gesfar_container api)" php artisan gesfar:export-tenant <id>
```

Para entregarlo: descargar el objeto con un usuario de administración, descifrarlo en el equipo de operaciones (`age -d -i <clave privada de exportaciones> -o cliente-<id>.zip <archivo>.age`) y enviarlo al cliente por un canal seguro (enlace con caducidad). Borrar la copia descifrada al terminar. `gesfar:purge-tenants` exporta igual antes de purgar (`EXPORT_BEFORE_PURGE=true`); las exportaciones caducan a los 400 días (ciclo de vida de `exports/`).
````

- [ ] **Step 7: Commit**

```bash
git add ops/backup docs/superpowers/runbooks/recuperar-cliente.md
git commit -m "$(cat <<'MSG'
feat(ops): recuperar los datos de un solo cliente sin tocar a los demás

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 6: Compose de Dokploy para producción y staging

**Files:**
- Create: `ops/dokploy/check-env.sh`
- Create: `ops/dokploy/smoke.sh`
- Create: `ops/dokploy/compose.production.yml`
- Create: `ops/dokploy/compose.staging.yml`
- Create: `ops/dokploy/production.env.example`
- Create: `ops/dokploy/staging.env.example`

**Interfaces:**
- Consumes: imágenes de las tareas 1 y 3, `ops/dokploy/mariadb/10-gesfar-users.sh` (tarea 3), `api/.env.example` (con las variables de 7A-1 y `STAGING_DEMO_PASSWORD` de la tarea 2).
- Produces:
  - Compose con imágenes `ghcr.io/${GHCR_OWNER}/gesfar-api:${API_IMAGE_TAG}` y `ghcr.io/${GHCR_OWNER}/gesfar-backup:${BACKUP_IMAGE_TAG}`, red `internal` (bridge) y `dokploy-network` (externa, solo `api`), volúmenes `mariadb-data` y `backup-state`, ancla `x-api-environment` (todas las variables de la API). Variables de Dokploy: las de `production.env.example`/`staging.env.example` (`DB_ROOT_PASSWORD`, `DB_APP_PASSWORD`, `DB_MIGRATE_PASSWORD`, `DB_BACKUP_PASSWORD`, `BACKUP_*`, `EXPORTS_AWS_*`, `MAIL_*`, `OPS_ALERT_EMAIL`, `TRUSTED_PROXIES`…). La red interna de un despliegue se llama `<App Name>_internal` (la usan los runbooks).
  - `check-env.sh` (sin argumentos) y `smoke.sh` (`API_IMAGE`/`BACKUP_IMAGE` opcionales). Los ejecuta `docker.yml` (tarea 7).

- [ ] **Step 1: Escribir las comprobaciones**

Crear `ops/dokploy/check-env.sh`:

```bash
#!/usr/bin/env bash
# Comprueba los compose de Dokploy (spec del hito 7, §3.1) sin desplegar nada:
#   - `docker compose config` es válido con la plantilla de variables de cada entorno;
#   - la API (api, worker, scheduler y migrate) recibe todas las variables de api/.env.example, salvo las de IGNORED;
#   - solo `api` está en la red de Traefik y ningún servicio publica puertos;
#   - producción tiene el servicio backup y staging solo con el perfil `copias`.
# Uso: ops/dokploy/check-env.sh
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)

# Variables de api/.env.example que no se usan en los contenedores de Dokploy.
IGNORED=(PHP_CLI_SERVER_WORKERS MEMCACHED_HOST REDIS_CLIENT REDIS_HOST REDIS_PASSWORD REDIS_PORT
    SESSION_ENCRYPT SESSION_PATH SESSION_DOMAIN SUPERADMIN_EMAIL SUPERADMIN_NAME SUPERADMIN_PASSWORD)

failures=0
fail() {
    printf 'FALLO: %s\n' "$*" >&2
    failures=$((failures + 1))
}

mapfile_compat() { # lee líneas de stdin en el array global LINES_READ (bash 3.2 no tiene mapfile)
    LINES_READ=()
    local line
    while IFS= read -r line; do
        LINES_READ+=("$line")
    done
}

mapfile_compat < <(grep -E '^[A-Z][A-Z0-9_]*=' "$ROOT/api/.env.example" | cut -d= -f1 | sort -u)
expected=("${LINES_READ[@]}")

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

check() { # salida compose plantilla perfil extra-ignoradas...
    local output=$1 compose=$2 example=$3 profile=$4
    shift 4
    local json
    if ! json=$(COMPOSE_PROFILES=$profile docker compose --env-file "$HERE/$example" -f "$HERE/$compose" config --format json); then
        fail "${compose}: docker compose config no es válido"
        echo '{"services": {}}' >"$output"
        return
    fi

    local service key skip ignored
    for service in api worker scheduler migrate; do
        for key in "${expected[@]}"; do
            skip=false
            for ignored in "${IGNORED[@]}" "$@"; do
                [[ "$key" == "$ignored" ]] && skip=true
            done
            [[ "$skip" == true ]] && continue
            jq -e --arg s "$service" --arg k "$key" '.services[$s].environment | has($k)' <<<"$json" >/dev/null \
                || fail "${compose}: ${service} no recibe ${key} (está en api/.env.example)"
        done
    done

    [[ "$(jq -r '[.services | to_entries[] | select(.value.networks | has("dokploy-network")) | .key] | join(",")' <<<"$json")" == "api" ]] \
        || fail "${compose}: solo api debe estar en dokploy-network"
    [[ "$(jq -r '[.services[] | select(.ports != null)] | length' <<<"$json")" == "0" ]] \
        || fail "${compose}: ningún servicio debe publicar puertos"
    printf '%s\n' "$json" >"$output"
}

has_backup() { jq -r '.services | has("backup")' "$1"; }

check "$WORK/production.json" compose.production.yml production.env.example "" STAGING_DEMO_PASSWORD
[[ "$(has_backup "$WORK/production.json")" == "true" ]] || fail "producción debe tener el servicio backup"

check "$WORK/staging.json" compose.staging.yml staging.env.example ""
[[ "$(has_backup "$WORK/staging.json")" == "false" ]] || fail "staging no debe arrancar backup sin el perfil copias"

check "$WORK/staging-copias.json" compose.staging.yml staging.env.example copias
[[ "$(has_backup "$WORK/staging-copias.json")" == "true" ]] || fail "con COMPOSE_PROFILES=copias, staging debe tener backup"

if ((failures > 0)); then
    printf '%d comprobaciones fallidas\n' "$failures" >&2
    exit 1
fi
echo "OK: compose de producción y staging"
```

Crear `ops/dokploy/smoke.sh`:

```bash
#!/usr/bin/env bash
# Arranca en local el compose de producción con imágenes construidas aquí (sin Dokploy, sin AWS) y comprueba el orden
# de arranque: MariaDB sano → migrate termina bien → api responde en /up; worker, scheduler y backup siguen en marcha.
# Proyecto propio (gesfar-smoke-<pid>) y volúmenes que se borran al salir. Nunca toca la base local `gesfar`.
#   ops/dokploy/smoke.sh                 construye las imágenes
#   API_IMAGE=… BACKUP_IMAGE=… ops/dokploy/smoke.sh
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
PROJECT="gesfar-smoke-$$"
TAG="smoke-$$"
CREATED_NETWORK=false

if [[ -z "${API_IMAGE:-}" || -z "${BACKUP_IMAGE:-}" ]]; then
    API_IMAGE=gesfar-api:smoke
    BACKUP_IMAGE=gesfar-backup:smoke
    docker build -q -t "$API_IMAGE" "$ROOT/api" >/dev/null
    docker build -q -t "$BACKUP_IMAGE" "$ROOT/ops/backup" >/dev/null
fi
docker tag "$API_IMAGE" "ghcr.io/gesfar-smoke/gesfar-api:${TAG}"
docker tag "$BACKUP_IMAGE" "ghcr.io/gesfar-smoke/gesfar-backup:${TAG}"

ENV_FILE=$(mktemp)
sed -e "s/^GHCR_OWNER=.*/GHCR_OWNER=gesfar-smoke/" -e "s/^API_IMAGE_TAG=.*/API_IMAGE_TAG=${TAG}/" \
    -e "s/^BACKUP_IMAGE_TAG=.*/BACKUP_IMAGE_TAG=${TAG}/" \
    -e "s|^APP_KEY=.*|APP_KEY=base64:$(head -c 32 /dev/urandom | base64)|" \
    -e "s|^APP_URL=.*|APP_URL=http://localhost:8080|" -e "s|^FRONT_URL=.*|FRONT_URL=http://localhost:3000|" \
    -e "s|^TRUSTED_PROXIES=.*|TRUSTED_PROXIES=172.16.0.0/12|" \
    -e "s/<openssl rand -hex 24>/$(head -c 256 /dev/urandom | LC_ALL=C tr -dc 'a-f0-9' | cut -c1-32)/" \
    "$HERE/production.env.example" >"$ENV_FILE"

compose() {
    docker compose -p "$PROJECT" --env-file "$ENV_FILE" -f "$HERE/compose.production.yml" "$@"
}

cleanup() {
    compose down -v --remove-orphans >/dev/null 2>&1 || true
    docker rmi "ghcr.io/gesfar-smoke/gesfar-api:${TAG}" "ghcr.io/gesfar-smoke/gesfar-backup:${TAG}" >/dev/null 2>&1 || true
    if [[ "$CREATED_NETWORK" == "true" ]]; then
        docker network rm dokploy-network >/dev/null 2>&1 || true
    fi
    rm -f "$ENV_FILE"
}
trap cleanup EXIT

if ! docker network inspect dokploy-network >/dev/null 2>&1; then
    docker network create dokploy-network >/dev/null
    CREATED_NETWORK=true
fi

compose up -d --wait --wait-timeout 180 api worker scheduler backup
[[ "$(compose ps -a migrate --format '{{.State}} {{.ExitCode}}')" == "exited 0" ]] || {
    compose logs migrate
    echo "FALLO: migrate no terminó bien" >&2
    exit 1
}
status=$(compose exec -T api curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/up)
[[ "$status" == "200" ]] || {
    compose logs api
    echo "FALLO: /up respondió ${status}" >&2
    exit 1
}
for service in worker scheduler backup mariadb; do
    [[ "$(compose ps "$service" --format '{{.State}}')" == "running" ]] || {
        compose logs "$service"
        echo "FALLO: ${service} no está en marcha" >&2
        exit 1
    }
done
echo "OK: compose de producción arranca (migrate → api /up 200, worker, scheduler y backup en marcha)"
```

Run: `chmod +x ops/dokploy/*.sh`

- [ ] **Step 2: Ejecutarlas y ver que fallan**

Run: `ops/dokploy/check-env.sh`
Expected: FALLO `compose.production.yml: docker compose config no es válido` (y lo mismo para staging), código 1.

- [ ] **Step 3: Compose de producción**

Crear `ops/dokploy/compose.production.yml`:

```yaml
# Gesfar, producción (spec del hito 7, §3.1). Se despliega en Dokploy como «Docker Compose» desde el repositorio
# (Compose Path: ./ops/dokploy/compose.production.yml). Las variables las pone Dokploy en el .env de este directorio;
# plantilla en production.env.example. Runbooks: docs/superpowers/runbooks/despliegue.md e instalacion-produccion.md.
name: gesfar-production

x-api-image: &api-image ghcr.io/${GHCR_OWNER:?}/gesfar-api:${API_IMAGE_TAG:?}

# Variables de la API (api/.env.example). ops/dokploy/check-env.sh comprueba que no falta ninguna.
x-api-environment: &api-environment
  APP_NAME: Gesfar
  APP_ENV: production
  APP_DEBUG: "false"
  APP_KEY: ${APP_KEY:?}
  APP_PREVIOUS_KEYS: ${APP_PREVIOUS_KEYS:-}
  APP_URL: ${APP_URL:?}
  APP_LOCALE: es
  APP_FALLBACK_LOCALE: es
  APP_FAKER_LOCALE: es_ES
  # `php artisan down` en un contenedor afecta a todos: el modo mantenimiento se guarda en la base (caché database).
  APP_MAINTENANCE_DRIVER: cache
  APP_MAINTENANCE_STORE: database
  FRONT_URL: ${FRONT_URL:?}
  CORS_ALLOWED_ORIGINS: ${FRONT_URL:?}
  TRUSTED_PROXIES: ${TRUSTED_PROXIES:?}
  LOG_CHANNEL: stderr
  LOG_LEVEL: ${LOG_LEVEL:-info}
  LOG_STACK: single
  LOG_DEPRECATIONS_CHANNEL: "null"
  BCRYPT_ROUNDS: "12"
  DB_CONNECTION: mysql
  DB_HOST: mariadb
  DB_PORT: "3306"
  DB_DATABASE: gesfar
  DB_USERNAME: gesfar_app
  DB_PASSWORD: ${DB_APP_PASSWORD:?}
  SESSION_DRIVER: database
  SESSION_LIFETIME: "120"
  SANCTUM_EXPIRATION: "480"
  CACHE_STORE: database
  QUEUE_CONNECTION: database
  BROADCAST_CONNECTION: log
  FILESYSTEM_DISK: local
  FILES_DISK: s3
  AWS_ACCESS_KEY_ID: ${AWS_ACCESS_KEY_ID:?}
  AWS_SECRET_ACCESS_KEY: ${AWS_SECRET_ACCESS_KEY:?}
  AWS_DEFAULT_REGION: eu-south-2
  AWS_BUCKET: ${AWS_BUCKET:?}
  AWS_USE_PATH_STYLE_ENDPOINT: "false"
  MAIL_MAILER: smtp
  MAIL_SCHEME: smtp
  MAIL_HOST: ${MAIL_HOST:-email-smtp.eu-west-1.amazonaws.com}
  MAIL_PORT: ${MAIL_PORT:-587}
  MAIL_USERNAME: ${MAIL_USERNAME:?}
  MAIL_PASSWORD: ${MAIL_PASSWORD:?}
  MAIL_FROM_ADDRESS: ${MAIL_FROM_ADDRESS:?}
  MAIL_FROM_NAME: Gesfar
  GEOCODER_URL: https://nominatim.openstreetmap.org
  DEMO_NOTIFY_EMAIL: ${DEMO_NOTIFY_EMAIL:-}
  STRIPE_KEY: ${STRIPE_KEY:?}
  STRIPE_SECRET: ${STRIPE_SECRET:?}
  STRIPE_WEBHOOK_SECRET: ${STRIPE_WEBHOOK_SECRET:?}
  STRIPE_PRICE_PHARMACY: ${STRIPE_PRICE_PHARMACY:?}
  STRIPE_PRICE_CENTER: ${STRIPE_PRICE_CENTER:?}
  STRIPE_PRICE_USER: ${STRIPE_PRICE_USER:?}
  STRIPE_TAX_RATE_ID: ${STRIPE_TAX_RATE_ID:?}
  STRIPE_DASHBOARD_URL: https://dashboard.stripe.com
  CASHIER_CURRENCY: eur
  CASHIER_CURRENCY_LOCALE: es_ES
  TURNSTILE_SECRET_KEY: ${TURNSTILE_SECRET_KEY:?}
  EXPORT_AGE_RECIPIENT: ${EXPORT_AGE_RECIPIENT:?}
  EXPORTS_DISK: s3
  EXPORTS_AWS_ACCESS_KEY_ID: ${EXPORTS_AWS_ACCESS_KEY_ID:?}
  EXPORTS_AWS_SECRET_ACCESS_KEY: ${EXPORTS_AWS_SECRET_ACCESS_KEY:?}
  EXPORTS_AWS_DEFAULT_REGION: eu-south-2
  EXPORTS_AWS_BUCKET: ${BACKUP_BUCKET:?}
  EXPORT_BEFORE_PURGE: "true"

x-api-service: &api-service
  image: *api-image
  environment: *api-environment
  networks: [internal]
  restart: unless-stopped
  depends_on:
    mariadb:
      condition: service_healthy
    migrate:
      condition: service_completed_successfully

services:
  api:
    <<: *api-service
    # Dokploy (pestaña Domains) añade las etiquetas de Traefik: host api.<dominio>, puerto 8080, HTTPS Let's Encrypt.
    networks: [internal, dokploy-network]
    healthcheck:
      test: ["CMD", "curl", "-fsS", "http://127.0.0.1:8080/up"]
      interval: 30s
      timeout: 5s
      start_period: 30s
      retries: 3
    deploy:
      resources:
        limits: { cpus: "1.0", memory: 1g }

  migrate:
    image: *api-image
    environment:
      <<: *api-environment
      DB_USERNAME: gesfar_migrate
      DB_PASSWORD: ${DB_MIGRATE_PASSWORD:?}
    command: ["sh", "-c", "php artisan migrate --force && php artisan gesfar:sync-permissions"]
    networks: [internal]
    restart: "no"
    depends_on:
      mariadb:
        condition: service_healthy
    deploy:
      resources:
        limits: { cpus: "1.0", memory: 512m }

  worker:
    <<: *api-service
    command: ["php", "artisan", "queue:work", "--tries=3", "--max-time=3600"]
    stop_grace_period: 60s
    deploy:
      resources:
        limits: { cpus: "0.5", memory: 512m }

  scheduler:
    <<: *api-service
    command: ["php", "artisan", "schedule:work"]
    deploy:
      resources:
        limits: { cpus: "0.25", memory: 256m }

  mariadb:
    image: mariadb:11.4
    command:
      - --log-bin=mysql-bin
      - --binlog-format=ROW
      - --expire-logs-days=8
      - --server-id=1
      - --character-set-server=utf8mb4
      - --collation-server=utf8mb4_unicode_ci
      - --innodb-buffer-pool-size=512M
    environment:
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD:?}
      MARIADB_DATABASE: gesfar
      GESFAR_APP_PASSWORD: ${DB_APP_PASSWORD:?}
      GESFAR_MIGRATE_PASSWORD: ${DB_MIGRATE_PASSWORD:?}
      GESFAR_BACKUP_PASSWORD: ${DB_BACKUP_PASSWORD:?}
    volumes:
      - mariadb-data:/var/lib/mysql
      - ./mariadb/10-gesfar-users.sh:/docker-entrypoint-initdb.d/10-gesfar-users.sh:ro
    networks: [internal]
    restart: unless-stopped
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      start_period: 30s
      retries: 10
    deploy:
      resources:
        limits: { cpus: "1.0", memory: 1g }

  backup:
    image: ghcr.io/${GHCR_OWNER:?}/gesfar-backup:${BACKUP_IMAGE_TAG:?}
    environment:
      DB_HOST: mariadb
      DB_PORT: "3306"
      DB_DATABASE: gesfar
      DB_USERNAME: gesfar_backup
      DB_PASSWORD: ${DB_BACKUP_PASSWORD:?}
      BACKUP_BUCKET: ${BACKUP_BUCKET:?}
      BACKUP_ENV: produccion
      AGE_RECIPIENT: ${BACKUP_AGE_RECIPIENT:?}
      AWS_ACCESS_KEY_ID: ${BACKUP_AWS_ACCESS_KEY_ID:?}
      AWS_SECRET_ACCESS_KEY: ${BACKUP_AWS_SECRET_ACCESS_KEY:?}
      AWS_DEFAULT_REGION: eu-south-2
      SMTP_URL: smtp://${MAIL_HOST:-email-smtp.eu-west-1.amazonaws.com}:${MAIL_PORT:-587}
      SMTP_USERNAME: ${MAIL_USERNAME:?}
      SMTP_PASSWORD: ${MAIL_PASSWORD:?}
      ALERT_FROM: ${MAIL_FROM_ADDRESS:?}
      OPS_ALERT_EMAIL: ${OPS_ALERT_EMAIL:?}
      HEARTBEAT_URL: ${BACKUP_HEARTBEAT_URL:?}
    volumes:
      # Solo lectura: lee los binlogs (mysql-bin.*) del directorio de datos como usuario 999 (mysql).
      - mariadb-data:/var/lib/mysql:ro
      - backup-state:/var/lib/gesfar-backup
    networks: [internal]
    restart: unless-stopped
    depends_on:
      mariadb:
        condition: service_healthy
    deploy:
      resources:
        limits: { cpus: "0.5", memory: 256m }

networks:
  internal:
    driver: bridge
  dokploy-network:
    external: true

volumes:
  mariadb-data:
  backup-state:
```

Crear `ops/dokploy/production.env.example`:

```
# Plantilla de las variables de Dokploy para producción (Environment del servicio compose). Sin valores reales: las
# contraseñas se generan con `openssl rand -hex 24` y viven en el gestor de contraseñas. Detalle de cada una en
# docs/superpowers/runbooks/instalacion-produccion.md.
GHCR_OWNER=<org-en-minusculas>
API_IMAGE_TAG=<sha-del-commit>
BACKUP_IMAGE_TAG=<sha-del-commit>
APP_KEY=base64:<php artisan key:generate --show>
APP_PREVIOUS_KEYS=
APP_URL=https://api.<dominio>
FRONT_URL=https://app.<dominio>
TRUSTED_PROXIES=<subred de dokploy-network, p. ej. 10.0.1.0/24>
LOG_LEVEL=info
DB_ROOT_PASSWORD=<openssl rand -hex 24>
DB_APP_PASSWORD=<openssl rand -hex 24>
DB_MIGRATE_PASSWORD=<openssl rand -hex 24>
DB_BACKUP_PASSWORD=<openssl rand -hex 24>
AWS_ACCESS_KEY_ID=<usuario IAM gesfar-api>
AWS_SECRET_ACCESS_KEY=<usuario IAM gesfar-api>
AWS_BUCKET=gesfar-files-production
MAIL_HOST=email-smtp.eu-west-1.amazonaws.com
MAIL_PORT=587
MAIL_USERNAME=<credencial SMTP de SES>
MAIL_PASSWORD=<credencial SMTP de SES>
MAIL_FROM_ADDRESS=no-responder@<dominio>
DEMO_NOTIFY_EMAIL=<email que recibe las solicitudes de demo>
STRIPE_KEY=pk_live_<...>
STRIPE_SECRET=sk_live_<...>
STRIPE_WEBHOOK_SECRET=whsec_<...>
STRIPE_PRICE_PHARMACY=price_<...>
STRIPE_PRICE_CENTER=price_<...>
STRIPE_PRICE_USER=price_<...>
STRIPE_TAX_RATE_ID=txr_<...>
TURNSTILE_SECRET_KEY=<clave secreta de Turnstile>
EXPORT_AGE_RECIPIENT=age1<...>
EXPORTS_AWS_ACCESS_KEY_ID=<usuario IAM gesfar-exports-writer>
EXPORTS_AWS_SECRET_ACCESS_KEY=<usuario IAM gesfar-exports-writer>
BACKUP_BUCKET=gesfar-backups
BACKUP_AGE_RECIPIENT=age1<...>
BACKUP_AWS_ACCESS_KEY_ID=<usuario IAM gesfar-backup-writer>
BACKUP_AWS_SECRET_ACCESS_KEY=<usuario IAM gesfar-backup-writer>
OPS_ALERT_EMAIL=<email de operaciones>
BACKUP_HEARTBEAT_URL=https://<monitor>/<id>
```

- [ ] **Step 4: Compose de staging**

Crear `ops/dokploy/compose.staging.yml` (como producción salvo entorno, recursos a la mitad, Mailtrap, Stripe de prueba, `STAGING_DEMO_PASSWORD`, exportaciones locales y `backup` bajo el perfil `copias`):

```yaml
# Gesfar, staging (spec del hito 7, §2 y §3.1): como producción con la mitad de recursos, Stripe en modo de pruebas,
# emails a Mailtrap, bucket propio y datos ficticios (StagingDemoSeeder). Sin copias: el servicio backup solo arranca
# con COMPOSE_PROFILES=copias para el ensayo de restauración de 7C (contra un bucket de copias de staging).
# Compose Path en Dokploy: ./ops/dokploy/compose.staging.yml; plantilla de variables en staging.env.example.
name: gesfar-staging

x-api-image: &api-image ghcr.io/${GHCR_OWNER:?}/gesfar-api:${API_IMAGE_TAG:?}

# Variables de la API (api/.env.example). ops/dokploy/check-env.sh comprueba que no falta ninguna.
x-api-environment: &api-environment
  APP_NAME: Gesfar
  APP_ENV: staging
  APP_DEBUG: "false"
  APP_KEY: ${APP_KEY:?}
  APP_PREVIOUS_KEYS: ${APP_PREVIOUS_KEYS:-}
  APP_URL: ${APP_URL:?}
  APP_LOCALE: es
  APP_FALLBACK_LOCALE: es
  APP_FAKER_LOCALE: es_ES
  # `php artisan down` en un contenedor afecta a todos: el modo mantenimiento se guarda en la base (caché database).
  APP_MAINTENANCE_DRIVER: cache
  APP_MAINTENANCE_STORE: database
  FRONT_URL: ${FRONT_URL:?}
  CORS_ALLOWED_ORIGINS: ${FRONT_URL:?}
  TRUSTED_PROXIES: ${TRUSTED_PROXIES:?}
  LOG_CHANNEL: stderr
  LOG_LEVEL: ${LOG_LEVEL:-debug}
  LOG_STACK: single
  LOG_DEPRECATIONS_CHANNEL: "null"
  BCRYPT_ROUNDS: "12"
  DB_CONNECTION: mysql
  DB_HOST: mariadb
  DB_PORT: "3306"
  DB_DATABASE: gesfar
  DB_USERNAME: gesfar_app
  DB_PASSWORD: ${DB_APP_PASSWORD:?}
  SESSION_DRIVER: database
  SESSION_LIFETIME: "120"
  SANCTUM_EXPIRATION: "480"
  CACHE_STORE: database
  QUEUE_CONNECTION: database
  BROADCAST_CONNECTION: log
  FILESYSTEM_DISK: local
  FILES_DISK: s3
  AWS_ACCESS_KEY_ID: ${AWS_ACCESS_KEY_ID:?}
  AWS_SECRET_ACCESS_KEY: ${AWS_SECRET_ACCESS_KEY:?}
  AWS_DEFAULT_REGION: eu-south-2
  AWS_BUCKET: ${AWS_BUCKET:?}
  AWS_USE_PATH_STYLE_ENDPOINT: "false"
  MAIL_MAILER: smtp
  MAIL_SCHEME: smtp
  MAIL_HOST: ${MAIL_HOST:-sandbox.smtp.mailtrap.io}
  MAIL_PORT: ${MAIL_PORT:-2525}
  MAIL_USERNAME: ${MAIL_USERNAME:?}
  MAIL_PASSWORD: ${MAIL_PASSWORD:?}
  MAIL_FROM_ADDRESS: ${MAIL_FROM_ADDRESS:?}
  MAIL_FROM_NAME: Gesfar (staging)
  GEOCODER_URL: https://nominatim.openstreetmap.org
  DEMO_NOTIFY_EMAIL: ${DEMO_NOTIFY_EMAIL:-}
  STRIPE_KEY: ${STRIPE_KEY:?}
  STRIPE_SECRET: ${STRIPE_SECRET:?}
  STRIPE_WEBHOOK_SECRET: ${STRIPE_WEBHOOK_SECRET:?}
  STRIPE_PRICE_PHARMACY: ${STRIPE_PRICE_PHARMACY:?}
  STRIPE_PRICE_CENTER: ${STRIPE_PRICE_CENTER:?}
  STRIPE_PRICE_USER: ${STRIPE_PRICE_USER:?}
  STRIPE_TAX_RATE_ID: ${STRIPE_TAX_RATE_ID:?}
  STRIPE_DASHBOARD_URL: https://dashboard.stripe.com/test
  CASHIER_CURRENCY: eur
  CASHIER_CURRENCY_LOCALE: es_ES
  TURNSTILE_SECRET_KEY: ${TURNSTILE_SECRET_KEY:?}
  EXPORT_AGE_RECIPIENT: ${EXPORT_AGE_RECIPIENT:?}
  EXPORTS_DISK: ${EXPORTS_DISK:-local}
  EXPORTS_AWS_ACCESS_KEY_ID: ${EXPORTS_AWS_ACCESS_KEY_ID:-}
  EXPORTS_AWS_SECRET_ACCESS_KEY: ${EXPORTS_AWS_SECRET_ACCESS_KEY:-}
  EXPORTS_AWS_DEFAULT_REGION: eu-south-2
  EXPORTS_AWS_BUCKET: ${EXPORTS_AWS_BUCKET:-}
  EXPORT_BEFORE_PURGE: "false"
  STAGING_DEMO_PASSWORD: ${STAGING_DEMO_PASSWORD:?}

x-api-service: &api-service
  image: *api-image
  environment: *api-environment
  networks: [internal]
  restart: unless-stopped
  depends_on:
    mariadb:
      condition: service_healthy
    migrate:
      condition: service_completed_successfully

services:
  api:
    <<: *api-service
    # Dokploy (pestaña Domains) añade las etiquetas de Traefik: host staging-api.<dominio>, puerto 8080, HTTPS Let's Encrypt.
    networks: [internal, dokploy-network]
    healthcheck:
      test: ["CMD", "curl", "-fsS", "http://127.0.0.1:8080/up"]
      interval: 30s
      timeout: 5s
      start_period: 30s
      retries: 3
    deploy:
      resources:
        limits: { cpus: "0.5", memory: 512m }

  migrate:
    image: *api-image
    environment:
      <<: *api-environment
      DB_USERNAME: gesfar_migrate
      DB_PASSWORD: ${DB_MIGRATE_PASSWORD:?}
    command: ["sh", "-c", "php artisan migrate --force && php artisan gesfar:sync-permissions"]
    networks: [internal]
    restart: "no"
    depends_on:
      mariadb:
        condition: service_healthy
    deploy:
      resources:
        limits: { cpus: "0.5", memory: 256m }

  worker:
    <<: *api-service
    command: ["php", "artisan", "queue:work", "--tries=3", "--max-time=3600"]
    stop_grace_period: 60s
    deploy:
      resources:
        limits: { cpus: "0.25", memory: 256m }

  scheduler:
    <<: *api-service
    command: ["php", "artisan", "schedule:work"]
    deploy:
      resources:
        limits: { cpus: "0.25", memory: 128m }

  mariadb:
    image: mariadb:11.4
    command:
      - --log-bin=mysql-bin
      - --binlog-format=ROW
      - --expire-logs-days=8
      - --server-id=1
      - --character-set-server=utf8mb4
      - --collation-server=utf8mb4_unicode_ci
      - --innodb-buffer-pool-size=256M
    environment:
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD:?}
      MARIADB_DATABASE: gesfar
      GESFAR_APP_PASSWORD: ${DB_APP_PASSWORD:?}
      GESFAR_MIGRATE_PASSWORD: ${DB_MIGRATE_PASSWORD:?}
      GESFAR_BACKUP_PASSWORD: ${DB_BACKUP_PASSWORD:?}
    volumes:
      - mariadb-data:/var/lib/mysql
      - ./mariadb/10-gesfar-users.sh:/docker-entrypoint-initdb.d/10-gesfar-users.sh:ro
    networks: [internal]
    restart: unless-stopped
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      start_period: 30s
      retries: 10
    deploy:
      resources:
        limits: { cpus: "0.5", memory: 512m }

  backup:
    profiles: [copias]
    image: ghcr.io/${GHCR_OWNER:?}/gesfar-backup:${BACKUP_IMAGE_TAG:-develop}
    environment:
      DB_HOST: mariadb
      DB_PORT: "3306"
      DB_DATABASE: gesfar
      DB_USERNAME: gesfar_backup
      DB_PASSWORD: ${DB_BACKUP_PASSWORD:?}
      BACKUP_BUCKET: ${BACKUP_BUCKET:-}
      BACKUP_ENV: staging
      AGE_RECIPIENT: ${BACKUP_AGE_RECIPIENT:-}
      AWS_ACCESS_KEY_ID: ${BACKUP_AWS_ACCESS_KEY_ID:-}
      AWS_SECRET_ACCESS_KEY: ${BACKUP_AWS_SECRET_ACCESS_KEY:-}
      AWS_DEFAULT_REGION: eu-south-2
      SMTP_URL: smtp://${MAIL_HOST:-email-smtp.eu-west-1.amazonaws.com}:${MAIL_PORT:-587}
      SMTP_USERNAME: ${MAIL_USERNAME:?}
      SMTP_PASSWORD: ${MAIL_PASSWORD:?}
      ALERT_FROM: ${MAIL_FROM_ADDRESS:?}
      OPS_ALERT_EMAIL: ${OPS_ALERT_EMAIL:-}
      HEARTBEAT_URL: ${BACKUP_HEARTBEAT_URL:-}
    volumes:
      # Solo lectura: lee los binlogs (mysql-bin.*) del directorio de datos como usuario 999 (mysql).
      - mariadb-data:/var/lib/mysql:ro
      - backup-state:/var/lib/gesfar-backup
    networks: [internal]
    restart: unless-stopped
    depends_on:
      mariadb:
        condition: service_healthy
    deploy:
      resources:
        limits: { cpus: "0.25", memory: 128m }

networks:
  internal:
    driver: bridge
  dokploy-network:
    external: true

volumes:
  mariadb-data:
  backup-state:
```

Crear `ops/dokploy/staging.env.example`:

```
# Plantilla de las variables de Dokploy para staging. Valores de prueba, nunca los de producción. Detalle en
# docs/superpowers/runbooks/instalacion-produccion.md (§ Staging).
GHCR_OWNER=<org-en-minusculas>
API_IMAGE_TAG=<sha-del-commit>
APP_KEY=base64:<php artisan key:generate --show (distinta de producción)>
APP_PREVIOUS_KEYS=
APP_URL=https://staging-api.<dominio>
FRONT_URL=https://staging-app.<dominio>
TRUSTED_PROXIES=<subred de dokploy-network>
LOG_LEVEL=debug
DB_ROOT_PASSWORD=<openssl rand -hex 24>
DB_APP_PASSWORD=<openssl rand -hex 24>
DB_MIGRATE_PASSWORD=<openssl rand -hex 24>
DB_BACKUP_PASSWORD=<openssl rand -hex 24>
AWS_ACCESS_KEY_ID=<usuario IAM gesfar-api-staging>
AWS_SECRET_ACCESS_KEY=<usuario IAM gesfar-api-staging>
AWS_BUCKET=gesfar-files-staging
MAIL_HOST=sandbox.smtp.mailtrap.io
MAIL_PORT=2525
MAIL_USERNAME=<usuario de Mailtrap>
MAIL_PASSWORD=<contraseña de Mailtrap>
MAIL_FROM_ADDRESS=staging@<dominio>
DEMO_NOTIFY_EMAIL=
STRIPE_KEY=pk_test_<...>
STRIPE_SECRET=sk_test_<...>
STRIPE_WEBHOOK_SECRET=whsec_<...>
STRIPE_PRICE_PHARMACY=price_<...>
STRIPE_PRICE_CENTER=price_<...>
STRIPE_PRICE_USER=price_<...>
STRIPE_TAX_RATE_ID=txr_<...>
TURNSTILE_SECRET_KEY=<clave secreta de Turnstile del widget de staging>
EXPORT_AGE_RECIPIENT=age1<clave pública de staging>
# Las exportaciones de staging se quedan en el contenedor (EXPORTS_DISK=local) salvo que se indique un bucket:
EXPORTS_DISK=local
STAGING_DEMO_PASSWORD=<12 caracteres o más>
# Solo para el ensayo de restauración (COMPOSE_PROFILES=copias):
# COMPOSE_PROFILES=copias
# BACKUP_IMAGE_TAG=<sha-del-commit>
# BACKUP_BUCKET=gesfar-backups-staging
# BACKUP_AGE_RECIPIENT=age1<clave pública de staging>
# BACKUP_AWS_ACCESS_KEY_ID=<usuario IAM gesfar-backup-writer-staging>
# BACKUP_AWS_SECRET_ACCESS_KEY=<...>
# OPS_ALERT_EMAIL=<email de operaciones>
# BACKUP_HEARTBEAT_URL=
```

- [ ] **Step 5: Comprobar variables, redes y perfiles**

Run: `ops/dokploy/check-env.sh`
Expected: `OK: compose de producción y staging`.

Prueba negativa (la deriva que debe detectar): añadir temporalmente `PROBE_VAR=1` al final de `api/.env.example` y ejecutar `ops/dokploy/check-env.sh`.
Expected: `FALLO: compose.production.yml: api no recibe PROBE_VAR (está en api/.env.example)` (y para `worker`, `scheduler`, `migrate` y staging), código 1. Quitar la línea y volver a ejecutarlo: `OK`.

Si `check-env.sh` nombra alguna variable que 7A-1 haya añadido a `api/.env.example` y que no esté en este plan, añadirla al ancla `x-api-environment` de los dos compose (`${NOMBRE:?}` si es obligatoria en producción) y a las dos plantillas.

- [ ] **Step 6: Arranque real en local**

Run: `docker run --rm -v "$PWD:/mnt" -w /mnt koalaman/shellcheck:v0.11.0 -x --source-path=SCRIPTDIR ops/dokploy/*.sh ops/dokploy/mariadb/*.sh`
Expected: sin salida.

Run: `ops/dokploy/smoke.sh`
Expected (1-2 minutos): la última línea es `OK: compose de producción arranca (migrate → api /up 200, worker, scheduler y backup en marcha)` y después no queda ningún contenedor `gesfar-smoke-*` (`docker ps -a --filter name=gesfar-smoke`) ni la red `dokploy-network` si no existía antes.

- [ ] **Step 7: Commit**

```bash
git add ops/dokploy
git commit -m "$(cat <<'MSG'
feat(ops): compose de Dokploy para producción y staging con comprobación de variables y arranque

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 7: Integración continua de imágenes y auditoría de la web

**Files:**
- Create: `.github/workflows/docker.yml`
- Modify: `.github/workflows/web.yml`

**Interfaces:**
- Consumes: `api/Dockerfile`, `api/docker/check-mimes.php` (tarea 1), `ops/backup/test.sh` (tareas 3-5), `ops/dokploy/check-env.sh` y `smoke.sh` (tarea 6), `GET /up` de 7A-1 (503 con un trabajo de `available_at` de hace 20 minutos).
- Produces: en cada push a `develop`/`main`, `ghcr.io/<owner>/gesfar-api:<sha>`, `:<rama>`, `ghcr.io/<owner>/gesfar-backup:<sha>`, `:<rama>` (el owner en minúsculas). En los PR, las mismas comprobaciones sin publicar. `runbooks/despliegue.md` (tarea 8) despliega esas etiquetas.

- [ ] **Step 1: Escribir el flujo de imágenes**

Crear `.github/workflows/docker.yml`:

```yaml
name: Docker

on:
  push:
    branches: [main, develop]
    paths: ['api/**', 'ops/**', '.github/workflows/docker.yml']
  pull_request:
    paths: ['api/**', 'ops/**', '.github/workflows/docker.yml']

permissions:
  contents: read

concurrency:
  group: ${{ github.workflow }}-${{ github.ref }}
  cancel-in-progress: true

jobs:
  images:
    runs-on: ubuntu-latest
    permissions:
      contents: read
      packages: write
    env:
      API_IMAGE: gesfar-api:ci
      BACKUP_IMAGE: gesfar-backup:ci
    services:
      mariadb:
        image: mariadb:11.4
        env:
          MARIADB_ROOT_PASSWORD: root
          MARIADB_DATABASE: gesfar
        ports: ['3306:3306']
        options: >-
          --health-cmd="healthcheck.sh --connect --innodb_initialized"
          --health-interval=10s --health-timeout=5s --health-retries=10
    steps:
      - uses: actions/checkout@v4

      - name: Shellcheck de los scripts de operación
        run: >-
          docker run --rm -v "$PWD:/mnt" -w /mnt koalaman/shellcheck:v0.11.0 -x --source-path=SCRIPTDIR
          ops/backup/*.sh ops/backup/bin/*.sh ops/dokploy/*.sh ops/dokploy/mariadb/*.sh

      - name: Actionlint
        run: docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:1.7.12 -color

      - name: Compose de Dokploy (variables y redes)
        run: ops/dokploy/check-env.sh

      - uses: docker/setup-buildx-action@v3

      - name: Construir gesfar-api
        uses: docker/build-push-action@v6
        with:
          context: api
          load: true
          tags: ${{ env.API_IMAGE }}
          cache-from: type=gha,scope=gesfar-api
          cache-to: type=gha,mode=max,scope=gesfar-api

      - name: Construir gesfar-backup
        uses: docker/build-push-action@v6
        with:
          context: ops/backup
          load: true
          tags: ${{ env.BACKUP_IMAGE }}
          cache-from: type=gha,scope=gesfar-backup
          cache-to: type=gha,mode=max,scope=gesfar-backup

      - name: Tipos de archivo detectados por libmagic (DOCX, XLSX, ODT, ODS) y binario age
        run: |
          docker run --rm --entrypoint php "$API_IMAGE" docker/check-mimes.php
          docker run --rm --entrypoint age "$API_IMAGE" --version

      - name: Clave de aplicación para la prueba de humo
        run: echo "APP_KEY=base64:$(openssl rand -base64 32)" >> "$GITHUB_ENV"

      - name: Migrar contra el MariaDB de servicio
        run: >-
          docker run --rm --network host -e APP_KEY="$APP_KEY"
          -e DB_CONNECTION=mysql -e DB_HOST=127.0.0.1 -e DB_DATABASE=gesfar -e DB_USERNAME=root -e DB_PASSWORD=root
          "$API_IMAGE" sh -c 'php artisan migrate --force && php artisan gesfar:sync-permissions'

      - name: Arrancar la API y comprobar /up
        run: |
          docker run -d --name gesfar-api-smoke --network host -e APP_KEY="$APP_KEY" -e APP_URL=http://127.0.0.1:8080 \
            -e DB_CONNECTION=mysql -e DB_HOST=127.0.0.1 -e DB_DATABASE=gesfar -e DB_USERNAME=root -e DB_PASSWORD=root \
            -e QUEUE_CONNECTION=database -e CACHE_STORE=database "$API_IMAGE"
          curl --retry 15 --retry-connrefused --retry-delay 2 -fsS http://127.0.0.1:8080/up

      - name: /up responde 503 con la cola atascada
        run: |
          db() { docker exec ${{ job.services.mariadb.id }} mariadb -uroot -proot gesfar -e "$1"; }
          db "INSERT INTO jobs (queue, payload, attempts, available_at, created_at) VALUES ('default', '{}', 0, UNIX_TIMESTAMP() - 1200, UNIX_TIMESTAMP() - 1200)"
          status=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/up)
          db "DELETE FROM jobs"
          test "$status" = "503"
          test "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/up)" = "200"

      - name: Registros de la API
        if: failure()
        run: docker logs gesfar-api-smoke || true

      - name: Compose de producción en local (orden de arranque)
        run: ops/dokploy/smoke.sh

      - name: Copias y restauración (MariaDB, MinIO y Mailpit desechables)
        run: ops/backup/test.sh

      - name: Entrar en GHCR
        if: github.event_name == 'push'
        uses: docker/login-action@v3
        with:
          registry: ghcr.io
          username: ${{ github.actor }}
          password: ${{ secrets.GITHUB_TOKEN }}

      - name: Publicar en GHCR (etiquetas del commit y de la rama)
        if: github.event_name == 'push'
        run: |
          owner="${GITHUB_REPOSITORY_OWNER,,}"
          for name in gesfar-api gesfar-backup; do
            for tag in "$GITHUB_SHA" "$GITHUB_REF_NAME"; do
              docker tag "${name}:ci" "ghcr.io/${owner}/${name}:${tag}"
              docker push "ghcr.io/${owner}/${name}:${tag}"
            done
          done
```

- [ ] **Step 2: Auditoría de dependencias de la web**

En `.github/workflows/web.yml`, sustituir

```yaml
      - run: pnpm install --frozen-lockfile
```

por

```yaml
      - run: pnpm install --frozen-lockfile
      - run: pnpm audit --prod
```

- [ ] **Step 3: Validar los flujos**

Run: `docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:1.7.12 -color`
Expected: sin salida (código 0; la imagen incluye shellcheck para los bloques `run`).

Run: `cd web && pnpm audit --prod`
Expected: `No known vulnerabilities found`. Si aparece alguna, actualizar la dependencia afectada a la versión corregida que indique `pnpm audit` (sin añadir dependencias nuevas) y repetir `pnpm test` y `pnpm build`.

- [ ] **Step 4: Ejecutar en local lo mismo que la CI**

Run:

```bash
bash <<'SH'
set -euo pipefail
docker build -t gesfar-api:ci api
docker build -t gesfar-backup:ci ops/backup
docker run --rm --entrypoint php gesfar-api:ci docker/check-mimes.php
ops/dokploy/check-env.sh
API_IMAGE=gesfar-api:ci BACKUP_IMAGE=gesfar-backup:ci ops/dokploy/smoke.sh | tail -n 1
API_IMAGE=gesfar-api:ci BACKUP_IMAGE=gesfar-backup:ci ops/backup/test.sh | tail -n 1
SH
```

Expected: las cinco líneas `OK` de los tipos de archivo, `OK: compose de producción y staging`, `OK: compose de producción arranca (…)` y `OK: 16 comprobaciones de copias y restauración`.

- [ ] **Step 5: Commit**

```bash
git add .github/workflows/docker.yml .github/workflows/web.yml
git commit -m "$(cat <<'MSG'
ci: imágenes de la API y de copias con pruebas de humo, compose y copias; pnpm audit en la web

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 8: Procedimientos de despliegue, instalación (7C), claves e incidentes

**Files:**
- Create: `docs/superpowers/runbooks/despliegue.md`
- Create: `docs/superpowers/runbooks/instalacion-produccion.md`
- Create: `docs/superpowers/runbooks/rotar-claves.md`
- Create: `docs/superpowers/runbooks/incidente-seguridad.md`

**Interfaces:**
- Consumes: todo lo anterior (nombres de servicios, variables, scripts y etiquetas) y `docs/superpowers/runbooks/stripe-modo-test.md`.
- Produces: los procedimientos 1, 2, 6 y 7 de la spec (§6) y la guía de 7C (§8). Las funciones de ayuda `gesfar_container servicio` y `gesfar servicio comando…` (con `GESFAR_PROJECT` = App Name de Dokploy) que usan todos los runbooks.

- [ ] **Step 1: Comprobación de referencias (falla mientras falten los runbooks)**

Run:

```bash
bash <<'SH'
set -euo pipefail
for runbook in despliegue instalacion-produccion restauracion-prueba registro-restauraciones recuperar-cliente recuperar-momento rotar-claves incidente-seguridad; do
    test -f "docs/superpowers/runbooks/${runbook}.md" || { echo "falta ${runbook}.md"; exit 1; }
done
grep -ohE '(ops|api|web)/[A-Za-z0-9_./-]+\.(sh|yml|example|php|ts)' docs/superpowers/runbooks/*.md | sort -u | while read -r path; do
    test -e "$path" || { echo "ruta inexistente: $path"; exit 1; }
done
grep -ohE '[a-z-]+\.md' docs/superpowers/runbooks/*.md | sort -u | while read -r doc; do
    test -e "docs/superpowers/runbooks/$doc" || { echo "runbook inexistente: $doc"; exit 1; }
done
echo "OK: runbooks y referencias"
SH
```

Expected: FAIL con `falta despliegue.md`.

- [ ] **Step 2: Despliegue**

Crear `docs/superpowers/runbooks/despliegue.md`:

````markdown
# Desplegar Gesfar

La API se despliega en Dokploy (un compose por entorno: `ops/dokploy/compose.production.yml` y `compose.staging.yml`) con imágenes de GitHub Container Registry etiquetadas por commit. La web va a Vercel sola al fusionar. Instalación inicial: `instalacion-produccion.md`.

## Variables de ayuda en el servidor

```bash
export GESFAR_PROJECT=<App Name del compose en Dokploy>   # producción o staging
gesfar_container() { docker ps -aq -f "label=com.docker.compose.project=${GESFAR_PROJECT}" -f "label=com.docker.compose.service=$1" | head -n 1; }
gesfar() { local service=$1; shift; docker exec -it "$(gesfar_container "$service")" "$@"; }
# Ejemplo: gesfar api php artisan about
```

## Flujo normal

1. PR a `develop`. Al fusionar, `docker.yml` construye `gesfar-api` y `gesfar-backup`, pasa las pruebas de humo, de compose y de copias y publica `ghcr.io/<org>/gesfar-api:<sha>` (y `:develop`).
2. **Staging:** en Dokploy, compose de staging → Environment → `API_IMAGE_TAG=<sha>` → Deploy. Comprobar (abajo) y probar lo que cambia.
3. PR de `develop` a `main`. Al fusionar, `docker.yml` publica `:<sha>` y `:main`.
4. **Producción:** compose de producción → Environment → `API_IMAGE_TAG=<sha>` (y `BACKUP_IMAGE_TAG=<sha>` si cambió `ops/backup/`) → Deploy. Siempre una etiqueta de commit, nunca `main`: así la vuelta atrás es volver a la etiqueta anterior. Anotar la etiqueta anterior antes de cambiarla.

El autodespliegue de Dokploy queda desactivado: se despliega cambiando la etiqueta.

## Qué pasa al desplegar

`docker compose up -d` con este orden: `mariadb` sano → `migrate` (`php artisan migrate --force && php artisan gesfar:sync-permissions` con el usuario `gesfar_migrate`) → `api`, `worker` y `scheduler` con la imagen nueva. Si `migrate` falla, los tres siguen con la versión anterior: revisar sus logs en Dokploy (o `docker logs "$(gesfar_container migrate)"`), corregir y desplegar otra vez.

Las migraciones tienen que ser compatibles hacia atrás (ampliar primero, retirar en un despliegue posterior): durante unos segundos la versión anterior trabaja con el esquema nuevo, y la vuelta atrás no deshace migraciones.

## Comprobaciones después de desplegar

```bash
curl -fsS https://api.<dominio>/up          # {"status":"up"}
gesfar api php artisan about --only=environment
gesfar api php artisan queue:failed         # sin fallos nuevos
docker logs --since 10m "$(gesfar_container worker)"
```

Y en la web: iniciar sesión, abrir un listado y una ficha.

## Vuelta atrás

1. Si la versión mala trajo migraciones que rompen la anterior, deshacerlas **antes** de cambiar la etiqueta, con la imagen nueva (es la que tiene sus `down()`) y el entorno del contenedor `migrate`:

   ```bash
   M=$(gesfar_container migrate)
   docker run --rm --network "${GESFAR_PROJECT}_internal" \
       --env-file <(docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$M") \
       "$(docker inspect --format '{{.Config.Image}}' "$M")" php artisan migrate:rollback --step=<n> --force
   ```

   Nunca `migrate:fresh`, `migrate:refresh`, `migrate:reset` ni `db:wipe` en ningún entorno con datos.

2. `API_IMAGE_TAG=<etiqueta anterior>` → Deploy. Hacer las comprobaciones.

## Cambios en clases que van en cola

Los trabajos en cola (avisos, emails, jobs) se guardan serializados en `jobs`. Si un despliegue cambia el constructor, el nombre o el espacio de nombres de una clase encolada, los trabajos pendientes de la versión anterior fallarían. Antes de desplegar:

1. Parar el planificador para que no encole más: `docker stop "$(gesfar_container scheduler)"`.
2. Esperar a que la cola lista se vacíe:

   ```bash
   gesfar api php artisan tinker --execute 'echo DB::table("jobs")->where("available_at", "<=", now()->timestamp)->count(), PHP_EOL;'
   ```

3. Revisar los programados para más tarde (`available_at` futuro). Si su clase cambia de forma incompatible, anotarlos, borrarlos y volver a generarlos tras el despliegue.
4. Desplegar (el despliegue vuelve a arrancar el planificador).
5. Reintentar lo que haya fallado por el cambio: `gesfar api php artisan queue:retry all`.

## Modo mantenimiento

Afecta a todos los contenedores (`APP_MAINTENANCE_DRIVER=cache` con la caché en base de datos); `/up` sigue respondiendo.

```bash
gesfar api php artisan down --retry=60
gesfar api php artisan up
```

## Copias a mano

```bash
gesfar backup backup-daily.sh      # copia completa ahora (además de la de las 03:30)
gesfar backup backup-binlogs.sh    # sube ya los binlogs cerrados
docker logs --since 1h "$(gesfar_container backup)"
```

## Staging

- Datos ficticios: `gesfar api php artisan db:seed --class=StagingDemoSeeder` (solo con `APP_ENV=staging`; no hace nada si ya existen). Usuarios `titular|farmaceutico|tecnico|conductor.{norte|sur}@demo.gesfar.test` con la contraseña `STAGING_DEMO_PASSWORD`. Nunca datos de producción en staging.
- Sin copias: el servicio `backup` solo existe con `COMPOSE_PROFILES=copias` (ensayo de restauración, `instalacion-produccion.md`).
````

- [ ] **Step 3: Instalación y puesta en producción (guía de 7C)**

Crear `docs/superpowers/runbooks/instalacion-produccion.md`:

````markdown
# Instalación y puesta en producción de Gesfar (hito 7C)

Guía de los pasos con cuentas reales (spec del hito 7, §8), en orden. Cada paso termina con sus comprobaciones; las marcadas **[sin credenciales]** las puede hacer cualquiera (también Claude) desde fuera. `<dominio>` es el dominio elegido; `<org>`, la organización de GitHub en minúsculas.

Arquitectura: la API en el servidor de Dokploy (el mismo que Activadosis, en su propio proyecto) con un compose por entorno (`ops/dokploy/`): `api` (FrankenPHP, puerto 8080), `migrate`, `worker`, `scheduler`, `mariadb` (11.4, sin puerto publicado) y, solo en producción, `backup`. La web en Vercel. Archivos y copias en AWS S3 (`eu-south-2`, Madrid), réplica de archivos en `eu-west-3` (París), email con Amazon SES (`eu-west-1`).

| Entorno | Web | API | Rama | Datos |
|---|---|---|---|---|
| Producción | `app.<dominio>` | `api.<dominio>` | `main` | reales, con copias |
| Staging | `staging-app.<dominio>` | `staging-api.<dominio>` | `develop` | ficticios (`StagingDemoSeeder`), sin copias, Stripe de prueba, emails a Mailtrap |

## 0. Claves (antes de nada)

Se guardan **fuera del servidor y aparte de las copias**: en el gestor de contraseñas y en una copia offline (papel o USB cifrado guardado en otro sitio). Sin ellas, las copias no sirven.

| Clave | Cómo se genera | Dónde se usa |
|---|---|---|
| `APP_KEY` producción (y staging, distinta) | `docker run --rm --entrypoint php ghcr.io/<org>/gesfar-api:<sha> artisan key:generate --show` | Dokploy |
| Pareja de age de copias | `docker run --rm ghcr.io/<org>/gesfar-backup:<sha> age-keygen` | pública en Dokploy (`BACKUP_AGE_RECIPIENT`); privada solo en el gestor y offline |
| Pareja de age de exportaciones | igual, otra pareja | pública en Dokploy (`EXPORT_AGE_RECIPIENT`) |
| Contraseñas de MariaDB (root, app, migrate, backup) | `openssl rand -hex 24` (cada una) | Dokploy |
| Cuenta raíz de AWS: contraseña, MFA y códigos de recuperación | consola de AWS | solo gestor y offline |
| Credenciales de `gesfar-backup-reader` | IAM (paso 2) | solo gestor (restauraciones) |

Comprobación: alguien que no las ha creado las encuentra en el gestor y en la copia offline.

## 1. Dominio y DNS

Registros (TTL 300 mientras se instala):

| Nombre | Tipo | Valor |
|---|---|---|
| `api` | A | IP del servidor de Dokploy |
| `staging-api` | A | IP del servidor de Dokploy |
| `app` | CNAME | el que indique Vercel (`cname.vercel-dns.com`) |
| `staging-app` | CNAME | el que indique Vercel |
| 3 registros DKIM de SES | CNAME | los que da SES (paso 2) |
| `bounce` | MX | `10 feedback-smtp.eu-west-1.amazonses.com` |
| `bounce` | TXT | `v=spf1 include:amazonses.com -all` |
| `@` | TXT (SPF) | `v=spf1 include:amazonses.com -all` (añadir los `include:` de otros servicios que envíen como `@<dominio>`) |
| `_dmarc` | TXT | `v=DMARC1; p=none; rua=mailto:dmarc@<dominio>; adkim=s; aspf=r` → a las 2-4 semanas sin fallos, `p=quarantine` |

Comprobaciones **[sin credenciales]**:

```bash
dig +short api.<dominio> staging-api.<dominio> app.<dominio> staging-app.<dominio>
dig +short TXT <dominio> TXT _dmarc.<dominio> MX bounce.<dominio>
```

## 2. AWS

Todo con un usuario de administración con MFA (nunca la cuenta raíz, que solo tiene MFA y ninguna clave de acceso). Región por defecto `eu-south-2`.

### 2.1 Claves KMS

```bash
aws kms create-key --region eu-south-2 --description "Gesfar archivos"          # anotar KeyId y Arn
aws kms create-alias --region eu-south-2 --alias-name alias/gesfar-files --target-key-id <KeyId>
aws kms create-key --region eu-west-3 --description "Gesfar archivos (réplica)"
aws kms create-alias --region eu-west-3 --alias-name alias/gesfar-files-replica --target-key-id <KeyId-paris>
```

### 2.2 Bucket de archivos de producción (versionado, SSE-KMS, réplica)

```bash
B=gesfar-files-production
aws s3api create-bucket --bucket $B --region eu-south-2 --create-bucket-configuration LocationConstraint=eu-south-2
aws s3api put-public-access-block --bucket $B --public-access-block-configuration BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true
aws s3api put-bucket-versioning --bucket $B --versioning-configuration Status=Enabled
aws s3api put-bucket-encryption --bucket $B --server-side-encryption-configuration \
    '{"Rules":[{"ApplyServerSideEncryptionByDefault":{"SSEAlgorithm":"aws:kms","KMSMasterKeyID":"alias/gesfar-files"},"BucketKeyEnabled":true}]}'
aws s3api put-bucket-lifecycle-configuration --bucket $B --lifecycle-configuration \
    '{"Rules":[{"ID":"versiones-antiguas","Filter":{"Prefix":""},"Status":"Enabled","NoncurrentVersionExpiration":{"NoncurrentDays":90},"AbortIncompleteMultipartUpload":{"DaysAfterInitiation":2}}]}'

R=gesfar-files-production-replica
aws s3api create-bucket --bucket $R --region eu-west-3 --create-bucket-configuration LocationConstraint=eu-west-3
aws s3api put-public-access-block --bucket $R --public-access-block-configuration BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true
aws s3api put-bucket-versioning --bucket $R --versioning-configuration Status=Enabled
aws s3api put-bucket-encryption --bucket $R --server-side-encryption-configuration \
    '{"Rules":[{"ApplyServerSideEncryptionByDefault":{"SSEAlgorithm":"aws:kms","KMSMasterKeyID":"alias/gesfar-files-replica"},"BucketKeyEnabled":true}]}'
```

Rol de replicación `gesfar-files-replication` (confianza: `s3.amazonaws.com`) con esta política:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {"Effect": "Allow", "Action": ["s3:GetReplicationConfiguration", "s3:ListBucket"], "Resource": "arn:aws:s3:::gesfar-files-production"},
    {"Effect": "Allow", "Action": ["s3:GetObjectVersionForReplication", "s3:GetObjectVersionAcl", "s3:GetObjectVersionTagging"], "Resource": "arn:aws:s3:::gesfar-files-production/*"},
    {"Effect": "Allow", "Action": ["s3:ReplicateObject", "s3:ReplicateTags"], "Resource": "arn:aws:s3:::gesfar-files-production-replica/*"},
    {"Effect": "Allow", "Action": "kms:Decrypt", "Resource": "<Arn clave eu-south-2>", "Condition": {"StringLike": {"kms:ViaService": "s3.eu-south-2.amazonaws.com"}}},
    {"Effect": "Allow", "Action": "kms:Encrypt", "Resource": "<Arn clave eu-west-3>", "Condition": {"StringLike": {"kms:ViaService": "s3.eu-west-3.amazonaws.com"}}}
  ]
}
```

```bash
aws s3api put-bucket-replication --bucket $B --replication-configuration '{
  "Role": "arn:aws:iam::<cuenta>:role/gesfar-files-replication",
  "Rules": [{"ID": "replica-paris", "Priority": 1, "Status": "Enabled", "Filter": {"Prefix": ""},
    "DeleteMarkerReplication": {"Status": "Disabled"},
    "SourceSelectionCriteria": {"SseKmsEncryptedObjects": {"Status": "Enabled"}},
    "Destination": {"Bucket": "arn:aws:s3:::gesfar-files-production-replica",
      "EncryptionConfiguration": {"ReplicaKmsKeyID": "<Arn clave eu-west-3>"}}}]}'
```

Los borrados no se replican (la réplica protege también contra borrados accidentales).

**Staging:** `gesfar-files-staging` en `eu-south-2` con bloqueo de acceso público, versionado y cifrado (puede ser SSE-S3), sin réplica.

### 2.3 Bucket de copias (Object Lock)

Object Lock solo se puede activar al crear el bucket:

```bash
K=gesfar-backups
aws s3api create-bucket --bucket $K --region eu-south-2 --create-bucket-configuration LocationConstraint=eu-south-2 --object-lock-enabled-for-bucket
aws s3api put-public-access-block --bucket $K --public-access-block-configuration BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true
aws s3api put-bucket-lifecycle-configuration --bucket $K --lifecycle-configuration '{"Rules": [
  {"ID": "daily", "Filter": {"Prefix": "db/daily/"}, "Status": "Enabled", "Expiration": {"Days": 7}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "weekly", "Filter": {"Prefix": "db/weekly/"}, "Status": "Enabled", "Expiration": {"Days": 35}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "monthly", "Filter": {"Prefix": "db/monthly/"}, "Status": "Enabled", "Expiration": {"Days": 400}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "binlogs", "Filter": {"Prefix": "binlogs/"}, "Status": "Enabled", "Expiration": {"Days": 8}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "exports", "Filter": {"Prefix": "exports/"}, "Status": "Enabled", "Expiration": {"Days": 400}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "multipart", "Filter": {"Prefix": ""}, "Status": "Enabled", "AbortIncompleteMultipartUpload": {"DaysAfterInitiation": 2}}]}'
```

El contenedor `backup` pone a cada objeto, al subirlo, un bloqueo «compliance» con la misma retención que su prefijo (7, 35, 400 y 8 días): ni la cuenta raíz puede borrarlo antes. El bucket no tiene retención por defecto. Para el ensayo de staging (paso 5), crear igual `gesfar-backups-staging`.

### 2.4 Usuarios IAM (uno por función, sin consola, solo claves de acceso)

`gesfar-api-production` (archivos; `gesfar-api-staging` igual sobre `gesfar-files-staging`, sin KMS si usa SSE-S3):

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {"Effect": "Allow", "Action": "s3:ListBucket", "Resource": "arn:aws:s3:::gesfar-files-production"},
    {"Effect": "Allow", "Action": ["s3:GetObject", "s3:PutObject", "s3:PutObjectAcl", "s3:DeleteObject"], "Resource": "arn:aws:s3:::gesfar-files-production/*"},
    {"Effect": "Allow", "Action": ["kms:Encrypt", "kms:Decrypt", "kms:GenerateDataKey"], "Resource": "<Arn clave eu-south-2>"}
  ]
}
```

`gesfar-exports-writer` (exportaciones de clientes, `EXPORTS_AWS_*`):

```json
{"Version": "2012-10-17", "Statement": [{"Effect": "Allow", "Action": ["s3:PutObject", "s3:PutObjectAcl"], "Resource": "arn:aws:s3:::gesfar-backups/exports/*"}]}
```

`gesfar-backup-writer` (contenedor `backup`, `BACKUP_AWS_*`; puede escribir y bloquear, nunca leer, listar ni borrar):

```json
{"Version": "2012-10-17", "Statement": [{"Effect": "Allow", "Action": ["s3:PutObject", "s3:PutObjectRetention"], "Resource": ["arn:aws:s3:::gesfar-backups/db/*", "arn:aws:s3:::gesfar-backups/binlogs/*"]}]}
```

`gesfar-backup-reader` (solo restauraciones desde el equipo de operaciones; sus claves no van al servidor):

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {"Effect": "Allow", "Action": "s3:ListBucket", "Resource": "arn:aws:s3:::gesfar-backups"},
    {"Effect": "Allow", "Action": "s3:GetObject", "Resource": "arn:aws:s3:::gesfar-backups/*"}
  ]
}
```

Activar CloudTrail (registro de gestión) en la cuenta: es la prueba de quién tocó qué.

### 2.5 Amazon SES (`eu-west-1`)

```bash
aws sesv2 create-email-identity --region eu-west-1 --email-identity <dominio>          # devuelve los 3 tokens DKIM → DNS (paso 1)
aws sesv2 put-email-identity-mail-from-attributes --region eu-west-1 --email-identity <dominio> \
    --mail-from-domain bounce.<dominio> --behavior-on-mx-failure USE_DEFAULT_VALUE
```

- Consola de SES → Account dashboard → **Request production access** (salir del sandbox): uso transaccional (invitaciones, contraseñas, avisos), volumen estimado y gestión de rebotes (lista de supresión de la cuenta activada).
- SES → SMTP settings → **Create SMTP credentials**: usuario y contraseña SMTP → `MAIL_USERNAME`/`MAIL_PASSWORD` (los usan la API y las alertas del contenedor `backup`). La API envía por SMTP (`email-smtp.eu-west-1.amazonaws.com:587`, STARTTLS) porque su región de AWS es la de S3.

Comprobación: `aws sesv2 get-email-identity --region eu-west-1 --email-identity <dominio> --query 'DkimAttributes.Status'` → `SUCCESS`.

## 3. Dokploy

1. **Acceso a GHCR** en el servidor (las imágenes son privadas): token de GitHub (classic) solo con `read:packages`:

   ```bash
   echo '<token>' | docker login ghcr.io -u <usuario-github> --password-stdin
   ```

2. **Proyecto** «Gesfar» con dos servicios *Docker Compose* desde el proveedor de GitHub (este repositorio):

   | Servicio | Rama | Compose Path | Autodeploy |
   |---|---|---|---|
   | gesfar-production | `main` | `./ops/dokploy/compose.production.yml` | desactivado |
   | gesfar-staging | `develop` | `./ops/dokploy/compose.staging.yml` | desactivado |

   «Isolated Deployment» desactivado: los compose ya declaran su red interna y solo `api` entra en `dokploy-network`.

3. **Variables** (pestaña Environment): copiar `ops/dokploy/production.env.example` (o `staging.env.example`) y rellenar cada línea. `TRUSTED_PROXIES` es la subred de la red de Traefik:

   ```bash
   docker network inspect dokploy-network --format '{{(index .IPAM.Config 0).Subnet}}'
   ```

4. **Dominio** (pestaña Domains): host `api.<dominio>` (staging: `staging-api.<dominio>`), servicio `api`, puerto `8080`, ruta `/`, HTTPS con Let's Encrypt.

5. **Deploy.** Primer arranque: MariaDB crea los usuarios `gesfar_app`, `gesfar_migrate` y `gesfar_backup` (`ops/dokploy/mariadb/10-gesfar-users.sh`), `migrate` crea el esquema y sincroniza los permisos, y arrancan `api`, `worker`, `scheduler` y (producción) `backup`.

6. **Super-administrador** (variables de ayuda en `despliegue.md`):

   ```bash
   gesfar api php artisan gesfar:create-superadmin     # pregunta email, nombre y contraseña (12+ caracteres)
   ```

   Iniciar sesión en la web y configurar la verificación en dos pasos (obligatoria) antes de nada.

7. **Cortafuegos del servidor:** entrada solo 22 (restringido), 80 y 443. MariaDB no publica puerto.

Comprobaciones **[sin credenciales]**:

```bash
curl -fsS https://api.<dominio>/up                      # {"status":"up"}
curl -sI https://api.<dominio>/up | head -n 1           # HTTP/2 200
echo | openssl s_client -connect api.<dominio>:443 -servername api.<dominio> 2>/dev/null | openssl x509 -noout -issuer -enddate
```

## 4. Vercel

1. Importar el repositorio: **Root Directory** `web`, framework Next.js, instalación `pnpm install --frozen-lockfile`. Región de funciones `fra1` (Settings → Functions).
2. **Production Branch** `main`; dominio `app.<dominio>`. Dominio `staging-app.<dominio>` asignado a la rama `develop` (Preview).
3. **Variables:** una por cada línea de `web/.env.example`, con valores de Production (API `https://api.<dominio>/api`, `NEXTAUTH_URL=https://app.<dominio>`, `NEXTAUTH_SECRET` con `openssl rand -base64 32`, clave pública de Turnstile del widget de producción) y de Preview para la rama `develop` (los de staging, con otro `NEXTAUTH_SECRET`). El build falla si falta `NEXT_PUBLIC_API_URL`.
4. **Turnstile:** en Cloudflare, dos widgets (hostnames `app.<dominio>` y `staging-app.<dominio>`); la clave pública va a Vercel y la secreta a `TURNSTILE_SECRET_KEY` del compose del mismo entorno.

Comprobaciones **[sin credenciales]**:

```bash
curl -sI https://app.<dominio>/login | grep -iE 'strict-transport-security|content-security-policy|x-content-type-options|referrer-policy|permissions-policy'
```

## 5. Staging completo

Con el compose de staging desplegado (`API_IMAGE_TAG` de `develop`):

1. Datos ficticios: `gesfar api php artisan db:seed --class=StagingDemoSeeder` (variables de ayuda con el proyecto de staging).
2. **Stripe en modo de pruebas:** seguir `stripe-modo-test.md` entero contra `staging-api` (webhook de prueba apuntando a `https://staging-api.<dominio>/api/stripe/webhook`).
3. **Emails:** invitación de usuario, contraseña olvidada y aviso de albarán llegan a Mailtrap.
4. **Archivos en S3:** subir a una farmacia un PDF, un DOCX, un XLSX, un ODT y un ODS (se aceptan) y un ZIP (se rechaza); descargar uno desde la web: se abre con su nombre (URL firmada con `ResponseContentDisposition`). Firma y fotos de un albarán se ven.
5. **Turnstile:** alta, solicitud de demostración e invitación pública de centro piden el CAPTCHA y funcionan.
6. **Verificación en dos pasos:** el Titular de demo tiene que configurarla al entrar; un técnico no; restablecer la de un usuario desde su ficha.
7. **Exportación:** `gesfar api php artisan gesfar:export-tenant 1` termina sin error (en staging se queda en el contenedor salvo que `EXPORTS_DISK=s3`).
8. **Ensayo de copias y restauración real** (staging no tiene copias normalmente): con `gesfar-backups-staging` y un usuario `gesfar-backup-writer-staging`, poner en el compose de staging `COMPOSE_PROFILES=copias` y las variables `BACKUP_*` (plantilla en `staging.env.example`) → Deploy. Después:

   ```bash
   gesfar backup backup-daily.sh
   gesfar api php artisan tinker --execute 'App\Models\Tenant::query()->first()->touch();'
   gesfar backup backup-binlogs.sh
   ```

   y, desde el equipo de operaciones, `restauracion-prueba.md` contra `gesfar-backups-staging` (con la pareja de age de staging), con `--record`. Al terminar, quitar `COMPOSE_PROFILES` → Deploy.
9. `/up` responde 503 si se para el worker más de 15 minutos con trabajos en cola, y vuelve a 200 al arrancarlo.

## 6. Revisión legal y Verifactu

- Revisar con asesoría `web/src/content/legal.ts` (aviso legal, privacidad, condiciones, contrato de encargo del tratamiento) y decidir sobre Verifactu para las facturas de Stripe.
- Bloquea **abrir el alta pública**, no el despliegue: hasta entonces no se enlaza ni se anuncia `/registro` (la ruta existe desde el despliegue; las altas se hacen desde la plataforma).

## 7. Producción

1. **Stripe real:** apartado «Requisitos de producción» de `stripe-modo-test.md` (precios, Tax Rate, portal sin cambio de plan, reintentos que cancelan, webhook live y su `STRIPE_WEBHOOK_SECRET`).
2. **Monitor externo:** en Better Stack o UptimeRobot, un heartbeat con periodo de 24 h y margen de 2 h (avisa si pasan más de 26 h sin señal) → su URL en `BACKUP_HEARTBEAT_URL`; y un monitor HTTP de `https://api.<dominio>/up` cada minuto. Ambos avisan a `OPS_ALERT_EMAIL`.
3. **Primera copia y prueba de restauración:** `gesfar backup backup-daily.sh` y `restauracion-prueba.md` completo (con `--record`). Comprobar en S3 que el objeto tiene retención: `aws s3api get-object-retention --bucket gesfar-backups --key <clave de la copia>`.
4. **Super-administrador con verificación en dos pasos** (paso 3.6) y sus códigos de recuperación en el gestor.
5. **Comprobaciones finales [sin credenciales]:** las de los pasos 1, 3 y 4 contra los dominios de producción.
6. **Abrir el alta:** enlazar `/registro` desde la web comercial cuando el paso 6 esté cerrado.

Después: prueba de restauración mensual (`restauracion-prueba.md`), despliegues por etiqueta (`despliegue.md`) y rotación anual de claves (`rotar-claves.md`).
````

- [ ] **Step 4: Rotar claves**

Crear `docs/superpowers/runbooks/rotar-claves.md`:

````markdown
# Rotar claves y secretos (Gesfar)

Cuándo: al salir alguien con acceso, ante cualquier sospecha (`incidente-seguridad.md`) y, como mínimo, una vez al año. Cada rotación se anota (fecha, qué, quién) en el gestor de contraseñas. Las claves viven fuera del servidor y aparte de las copias: gestor de contraseñas y copia offline (`instalacion-produccion.md`, «Claves»).

Variables de ayuda en el servidor: las de `despliegue.md`.

## APP_KEY (cifrado de la aplicación)

Cifra las incidencias (descripción, notas de resolución, comentarios), el secreto de verificación en dos pasos y los trabajos en cola. Sin la clave, esos datos no se pueden leer ni desde las copias.

1. Generar la nueva: `docker run --rm --entrypoint php ghcr.io/<org>/gesfar-api:<etiqueta> artisan key:generate --show`. Guardarla en el gestor junto a la anterior (con fechas).
2. En Dokploy: `APP_PREVIOUS_KEYS=<clave actual>` (si ya había, separadas por comas, la más reciente primero) y `APP_KEY=<nueva>` → Deploy. Laravel cifra con la nueva y descifra con cualquiera de las dos.
3. Re-cifrar con la nueva lo que está en la base:

   ```bash
   docker exec -i "$(gesfar_container api)" php artisan tinker <<'PHP'
   $columns = ['incidents' => ['description', 'resolution_notes'], 'incident_comments' => ['body'], 'users' => ['two_factor_secret']];
   $total = 0;
   foreach ($columns as $table => $fields) {
       if (! \Illuminate\Support\Facades\Schema::hasColumns($table, $fields)) { echo "Se omite {$table}: faltan columnas".PHP_EOL; continue; }
       \Illuminate\Support\Facades\DB::table($table)->select(array_merge(['id'], $fields))->orderBy('id')->chunkById(500, function ($rows) use ($table, $fields, &$total): void {
           foreach ($rows as $row) {
               $changes = [];
               foreach ($fields as $field) {
                   if ($row->{$field} !== null) { $changes[$field] = \Illuminate\Support\Facades\Crypt::encryptString(\Illuminate\Support\Facades\Crypt::decryptString($row->{$field})); }
               }
               if ($changes !== []) { \Illuminate\Support\Facades\DB::table($table)->where('id', $row->id)->update($changes); $total++; }
           }
       });
   }
   echo "Filas re-cifradas: {$total}".PHP_EOL;
   PHP
   ```

   La lista de columnas son todas las que tienen el cast `encrypted` en `api/app/Models`; comprobarla antes con `grep -rn "'encrypted'" api/app/Models` y añadir las nuevas.
4. Esperar a que la cola se vacíe (los trabajos encolados antes del cambio llevan la clave anterior) y a que pasen 400 días antes de olvidar la anterior: las copias de ese periodo la necesitan para leer los campos cifrados. Pasado ese plazo, quitarla de `APP_PREVIOUS_KEYS` → Deploy.

## Claves de age (copias y exportaciones)

Las copias se cifran con `BACKUP_AGE_RECIPIENT` y las exportaciones con `EXPORT_AGE_RECIPIENT` (parejas distintas). Solo la clave pública está en el servidor.

1. En el equipo de operaciones: `docker run --rm ghcr.io/<org>/gesfar-backup:main age-keygen` → guardar la salida completa en el gestor (la línea `AGE-SECRET-KEY-…` es la privada; `# public key: age1…`, la pública) y en la copia offline.
2. Dokploy: cambiar la variable pública → Deploy.
3. Conservar la privada anterior mientras existan copias cifradas con ella (400 días para las mensuales; las exportaciones, lo que dure su ciclo de vida). Para restaurar copias de antes y después del cambio, poner las dos privadas en el mismo fichero de identidad (una por línea).
4. Hacer una prueba de restauración (`restauracion-prueba.md`) después de la primera copia con la clave nueva.

## Claves de AWS

Usuarios IAM: `gesfar-api-production` y `gesfar-api-staging` (archivos), `gesfar-exports-writer`, `gesfar-backup-writer`, `gesfar-backup-reader` (solo operaciones, nunca en el servidor) y el de SMTP de SES.

1. IAM → usuario → Security credentials → Create access key (cada usuario admite dos a la vez).
2. Cambiar la variable en Dokploy (`AWS_*`, `EXPORTS_AWS_*`, `BACKUP_AWS_*`, `MAIL_USERNAME`/`MAIL_PASSWORD`) o en el gestor (lectura de copias) → Deploy.
3. Comprobar: subir y descargar un documento (archivos), `gesfar backup backup-binlogs.sh` (copias), una prueba de restauración (lectura), un email de prueba (SES).
4. Desactivar la clave anterior; borrarla a las 24 h si nada falla.

Las credenciales SMTP de SES se generan desde la consola de SES (no son la clave del usuario tal cual).

## Contraseñas de MariaDB

1. Cambiar en Dokploy la variable (`DB_APP_PASSWORD`, `DB_MIGRATE_PASSWORD`, `DB_BACKUP_PASSWORD` o `DB_ROOT_PASSWORD`) → Deploy: el contenedor `mariadb` se recrea con el entorno nuevo (los datos siguen en el volumen; el script de usuarios no se vuelve a ejecutar solo).
2. Aplicar las contraseñas de los usuarios de Gesfar (el script es idempotente):

   ```bash
   docker exec "$(gesfar_container mariadb)" bash /docker-entrypoint-initdb.d/10-gesfar-users.sh
   ```

   Para `root`: `ALTER USER 'root'@'%' IDENTIFIED BY '<nueva>'; ALTER USER 'root'@'localhost' IDENTIFIED BY '<nueva>';` con la contraseña anterior, antes del paso 1.
3. Volver a desplegar para que `api`, `worker`, `scheduler`, `migrate` y `backup` se conecten con la nueva.

## Otros secretos

| Secreto | Dónde | Efecto de rotarlo |
|---|---|---|
| `STRIPE_SECRET`, `STRIPE_KEY` | Stripe → Developers → API keys (roll key) | Ninguno si se cambia a la vez en Dokploy |
| `STRIPE_WEBHOOK_SECRET` | Stripe → Webhooks → endpoint → Roll secret | Stripe firma con las dos durante el periodo elegido |
| `TURNSTILE_SECRET_KEY` | Cloudflare → Turnstile → widget → Rotate | Cambiar a la vez en Dokploy |
| `NEXTAUTH_SECRET` | Vercel → Environment Variables | Todos vuelven a iniciar sesión |
| Token de GHCR del servidor | GitHub → Developer settings | `docker login ghcr.io` en el servidor |
| Tokens de sesión de la API | — | Revocar todos: `gesfar api php artisan tinker --execute 'DB::table("personal_access_tokens")->delete();'` |
````

- [ ] **Step 5: Incidente de seguridad**

Crear `docs/superpowers/runbooks/incidente-seguridad.md`:

````markdown
# Incidente de seguridad (Gesfar)

Para cualquier sospecha de acceso no autorizado, fuga o pérdida de datos personales: credenciales filtradas, accesos raros en la auditoría, un cliente que ve datos de otro, un servidor comprometido, un portátil perdido con claves. Ante la duda, se abre el incidente: cerrarlo sin consecuencias cuesta poco.

Gesfar trata datos de salud (centros, albaranes, incidencias): una brecha suele ser de riesgo alto. Respecto a los datos de sus clientes, Gesfar es **encargado del tratamiento** (las farmacias son responsables); respecto a las cuentas de sus clientes (titulares, facturación), es **responsable**.

## 0. Abrir el incidente (minuto 0)

- Anotar en un documento de incidente (fuera del servidor afectado): hora de detección (Madrid), quién lo detecta, qué se ha visto. Todo lo que se haga después se apunta con su hora.
- Avisar a la persona responsable de Gesfar y a quien opere el servidor.
- El reloj de las **72 horas** para la AEPD empieza cuando se tiene constancia razonable de la brecha.

## 1. Contener (primera hora)

Según lo que haya pasado; variables de ayuda en `despliegue.md`.

- **Credenciales de usuarios** (una cuenta comprometida): desactivar el usuario desde la ficha (revoca sus tokens) y, si es Titular, restablecer su verificación en dos pasos (`DELETE /users/{id}/two-factor` desde la ficha o `gesfar api php artisan gesfar:reset-two-factor <email>`).
- **Todos los accesos**: revocar todas las sesiones de la API:

  ```bash
  gesfar api php artisan tinker --execute 'DB::table("personal_access_tokens")->delete(); DB::table("two_factor_challenges")->delete();'
  ```

- **Parar el servicio** si hay fuga activa: `gesfar api php artisan down` (la web muestra error; `/up` sigue) o parar el compose en Dokploy.
- **Claves o secretos expuestos** (repositorio, logs, portátil): rotarlos ya (`rotar-claves.md`), empezando por AWS, `APP_KEY`, contraseñas de MariaDB, Stripe y la clave de age si se expuso la privada.
- **Servidor comprometido**: no apagarlo antes de guardar pruebas (paso 2); cortar su acceso a AWS desactivando las claves IAM; restringir SSH a una IP.
- **Fuga entre clientes** (un cliente ve datos de otro): parar el servicio, identificar la versión (`API_IMAGE_TAG`) y volver a la anterior (`despliegue.md`, «Vuelta atrás») mientras se investiga.

## 2. Conservar pruebas (antes de limpiar nada)

Guardar en un almacenamiento aparte, con su hash SHA-256 y la hora:

```bash
mkdir -p ~/incidente-$(date +%F) && cd ~/incidente-$(date +%F)
for service in api worker scheduler mariadb backup; do
    docker logs --timestamps "$(gesfar_container "$service")" > "${service}.log" 2>&1
done
docker logs --timestamps dokploy-traefik > traefik.log 2>&1   # accesos HTTP (IP, ruta, estado)
docker exec "$(gesfar_container mariadb)" sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction gesfar audit_logs personal_access_tokens' \
    | docker run --rm -i ghcr.io/<org>/gesfar-backup:main sh -c "zstd -q | age -r '<BACKUP_AGE_RECIPIENT>'" > auditoria.sql.zst.age
sha256sum ./* > SHA256SUMS
```

Más fuentes: el registro de auditoría de cada cliente (panel «Auditoría»), CloudTrail (accesos a AWS), los eventos de Stripe y el historial de despliegues de Dokploy y Vercel. Las copias de la base de los días anteriores (Object Lock, no se pueden borrar) también son prueba.

## 3. Evaluar (primeras 24 horas)

- Qué datos, de qué clientes, de cuántas personas, desde cuándo y si siguen expuestos.
- Categorías: datos de salud (centros, albaranes, incidencias), datos de contacto, credenciales (con hash), datos de facturación (los de tarjeta están en Stripe, no en Gesfar).
- Si los datos estaban cifrados y la clave no se expuso (copias con age, campos `encrypted`), el riesgo baja.
- Decidir si hay que notificar (si hay riesgo para las personas, sí) y documentar la decisión aunque sea «no».

## 4. Notificar

- **Clientes afectados (Gesfar como encargado):** sin dilación indebida, al Titular de cada cliente por email y teléfono: qué ha pasado, qué datos, qué se ha hecho y a quién contactar. Ellos, como responsables, deciden su notificación a la AEPD y a los interesados; Gesfar les da la información que necesiten.
- **AEPD (Gesfar como responsable, o si el contrato de encargo lo delega):** en 72 horas desde la constancia, en la sede electrónica de la AEPD (formulario de notificación de brechas de datos personales). Si no se tiene todo, notificar lo que se sepa y completar después.
- **Interesados:** si el riesgo es alto, avisarles directamente con lenguaje claro (lo hacen los responsables; para las cuentas de Gesfar, Gesfar).
- Guardar copia de todo lo enviado en el documento de incidente.

## 5. Recuperar

- Corregir la causa (versión, configuración, credencial) y desplegar la corrección (`despliegue.md`).
- Si hubo destrucción o alteración de datos: `recuperar-cliente.md` o `recuperar-momento.md`.
- Volver a activar el servicio y vigilar (logs, auditoría, `failed_jobs`) durante unos días.

## 6. Cerrar

En las dos semanas siguientes: informe final (cronología, causa, alcance, notificaciones, medidas), tareas para que no se repita en el backlog del proyecto y repaso de este procedimiento si algo no funcionó. Conservar el expediente al menos cinco años.

## Contactos

| Quién | Cómo |
|---|---|
| Responsable de Gesfar | <nombre, teléfono, email> |
| Operación del servidor (Dokploy) | <nombre, teléfono, email> |
| Delegado de protección de datos (si lo hay) | <nombre, email> |
| AEPD | sede electrónica de la Agencia Española de Protección de Datos |
| Soporte de AWS / Stripe / Cloudflare / Vercel | desde la consola de cada servicio |
````

- [ ] **Step 6: Volver a comprobar las referencias**

Run: el bloque del paso 1.
Expected: `OK: runbooks y referencias`.

- [ ] **Step 7: Commit**

```bash
git add docs/superpowers/runbooks
git commit -m "$(cat <<'MSG'
docs: runbooks de despliegue, instalación en producción (7C), rotación de claves e incidentes

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 9: `CLAUDE.md` y comprobaciones finales

**Files:**
- Modify: `CLAUDE.md`

**Interfaces:**
- Consumes: todo lo anterior.
- Produces: reglas de infraestructura para los siguientes hitos.

- [ ] **Step 1: Comandos de operación**

En `CLAUDE.md`, justo antes de la sección `## Reglas de arquitectura (no negociables)`, añadir:

````markdown
## Comandos de infraestructura (raíz)

```bash
docker build -t gesfar-api:local api            # imagen de la API (FrankenPHP)
docker build -t gesfar-backup:local ops/backup  # imagen de copias
ops/backup/test.sh                              # copias y restauraciones con MariaDB, MinIO y Mailpit desechables (KEEP_TEST_ENV=1 para depurar)
ops/dokploy/check-env.sh                        # los compose reciben todas las variables de api/.env.example
ops/dokploy/smoke.sh                            # arranca el compose de producción en local y comprueba /up
docker run --rm -v "$PWD:/mnt" -w /mnt koalaman/shellcheck:v0.11.0 -x --source-path=SCRIPTDIR ops/backup/*.sh ops/backup/bin/*.sh ops/dokploy/*.sh ops/dokploy/mariadb/*.sh
docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:1.7.12 -color
```

Procedimientos de operación en `docs/superpowers/runbooks/` (despliegue, instalación, restauración mensual, recuperar un cliente o un momento, rotar claves, incidentes).
````

- [ ] **Step 2: Reglas de infraestructura**

En `CLAUDE.md`, al final de la sección `## Reglas de arquitectura (no negociables)` (después de la última viñeta, la de los adjuntos de incidencias), añadir:

```markdown
- **Infraestructura (hito 7B):** la API se despliega con `api/Dockerfile` (FrankenPHP 1.13, PHP 8.4, modo clásico, `www-data`, `HEALTHCHECK NONE`); las cachés de Laravel se generan al arrancar (`api/docker/entrypoint.sh`), nunca en el build, y el contenedor no migra: solo el servicio `migrate` del compose (usuario `gesfar_migrate`). La imagen se construye con `composer install --no-dev`: el código que se ejecuta en producción (también seeders y comandos) no puede usar paquetes de `require-dev` (Faker incluido). Una extensión de PHP o un binario nuevo va en el Dockerfile y se comprueba en `docker.yml`; un MIME nuevo en `config/gesfar/files.php`, también en `api/docker/check-mimes.php`.
- Compose de Dokploy en `ops/dokploy/` (uno por entorno; solo `api` en `dokploy-network`; ningún puerto publicado). **Variable nueva de la API:** en `api/.env.example`, en el ancla `x-api-environment` de `compose.production.yml` y `compose.staging.yml`, en `production.env.example`/`staging.env.example` y en `instalacion-produccion.md`; `ops/dokploy/check-env.sh` falla si falta en un compose. Usuarios de MariaDB solo en `ops/dokploy/mariadb/10-gesfar-users.sh` (idempotente): `gesfar_app` sin DDL, `gesfar_migrate` con DDL, `gesfar_backup` de solo lectura con binlogs.
- **Copias (`ops/backup/`):** los scripts de la imagen (`bin/`) y los del anfitrión (`restore-test.sh`, `restore-tenant.sh`, `test.sh`) pasan shellcheck; los del anfitrión, además, funcionan con bash 3.2. **Tabla nueva con `tenant_id` (o hija de una tabla de cliente):** añadirla a `TENANT_TABLES` de `ops/backup/bin/lib.sh` en orden de claves ajenas (la comprobación `--check-schema` de `test.sh` falla si no), además de su purgador y su exportación. **Columna nueva con cast `encrypted`:** añadirla a la lista de re-cifrado de `docs/superpowers/runbooks/rotar-claves.md`. Las pruebas de copias usan siempre contenedores desechables, nunca la base `gesfar` ni AWS.
- `StagingDemoSeeder` solo se ejecuta con `APP_ENV` `staging` o `testing`, exige `STAGING_DEMO_PASSWORD` y no envía emails ni avisos; staging nunca recibe datos de producción.
```

- [ ] **Step 3: Comprobaciones completas**

Run: `cd api && composer test`
Expected: PASS (toda la batería, incluida `StagingDemoSeederTest`; contra `gesfar_test`).

Run: `cd api && composer lint && composer analyse`
Expected: Pint sin infracciones y `[OK] No errors`.

Run: `docker run --rm -v "$PWD:/mnt" -w /mnt koalaman/shellcheck:v0.11.0 -x --source-path=SCRIPTDIR ops/backup/*.sh ops/backup/bin/*.sh ops/dokploy/*.sh ops/dokploy/mariadb/*.sh && docker run --rm -v "$PWD:/repo" -w /repo rhysd/actionlint:1.7.12 -color`
Expected: sin salida.

Run: el bloque del paso 4 de la tarea 7 y el del paso 1 de la tarea 8.
Expected: todas las líneas `OK` (16 comprobaciones de copias).

Run: `git status --short`
Expected: limpio salvo `fotos/` (no es de este plan).

- [ ] **Step 4: Commit**

```bash
git add CLAUDE.md
git commit -m "$(cat <<'MSG'
docs: reglas de infraestructura y operación del hito 7B en CLAUDE.md

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

## Cobertura de la especificación

| Requisito | Tarea |
|---|---|
| §3.1 servicios `api`, `migrate`, `worker`, `scheduler`, `mariadb`, `backup`; `migrate` antes que el resto (`service_completed_successfully`); `api` sin migrar al arrancar, healthcheck `/up` | 6 |
| §3.1 red interna propia, solo `api` en la red de Traefik, límites de recursos, staging a la mitad | 6 |
| §3.1 MariaDB 11.4 con binlogs, `utf8mb4`, sin puerto; usuarios `gesfar_app`/`gesfar_migrate`/`gesfar_backup` con sus permisos | 3, 6 |
| §3.2 Dockerfile multi-etapa, `--no-dev --optimize-autoloader`, extensiones, usuario sin privilegios, cachés al arrancar | 1 |
| §3.2 libmagic (DOCX, XLSX, ODT, ODS) en la CI dentro de la imagen | 1, 7 |
| §4.7 `docker.yml` (imágenes, MariaDB de servicio, migrar, `/up`, tipos de archivo, GHCR con `sha` y rama) | 7 |
| §4.7 `web.yml` con `pnpm audit --prod` | 7 |
| §5.1 imagen de copias, volcado diario cifrado, weekly/monthly, manifiesto con SHA-256 y posición | 3 |
| §5.1 binlogs cada 15 min, credencial que no lee ni borra, alertas por email y heartbeat | 3 |
| §5.2 retención 7/35/400/8 con Object Lock «compliance» por objeto y ciclo de vida | 3, 8 |
| §5.3 bucket de archivos versionado, SSE-KMS, 90 días, Block Public Access, réplica; staging sin réplica; URL firmada en S3 real | 8 |
| §5.4 claves fuera del servidor antes del primer despliegue | 8 |
| §6.1 `despliegue.md` | 8 |
| §6.2 `instalacion-produccion.md` (variables, usuarios, Super-administrador, Stripe, DNS, SES, Turnstile, Vercel) | 8 |
| §6.3 `restauracion-prueba.md`, `restore-test.sh`, `registro-restauraciones.md` | 4 |
| §6.4 `recuperar-cliente.md`, `restore-tenant.sh` (orden por FK, sin tocar a los demás) | 5 |
| §6.5 `recuperar-momento.md` (`--stop-datetime`) | 4 |
| §6.6 `rotar-claves.md` (`APP_KEY` con re-cifrado, AWS, age) | 8 |
| §6.7 `incidente-seguridad.md` (revocar, avisar, AEPD 72 h, pruebas) | 8 |
| §6 `StagingDemoSeeder` (nunca datos de producción) | 2 |
| §7 infraestructura: build y arranque con prueba de humo en CI; copias y restauración con MariaDB y MinIO desechables; restauración real en staging | 1, 3, 4, 5, 6, 7, 8 (guía 7C paso 5) |
| §8 guía de puesta en producción (7C) con comprobaciones sin credenciales | 8 |
| Protocolo de datos global: copia diaria cifrada fuera del servidor, binlogs, 7/4/12, archivos versionados, prueba mensual escrita, recuperar un cliente y exportarlo, usuario de base con permisos mínimos y base no accesible, auditoría de dependencias en CI | 3, 4, 5, 6, 7, 8 |

## Autorrevisión

- **Cobertura:** cada apartado de §3.1, §3.2, §4.7 (`docker.yml`, `web.yml`), §5, §6 y §8 tiene tarea (tabla anterior). `api.yml` (MariaDB y `composer audit`) es de 7A-1; nada de 2FA, CAPTCHA ni web.
- **Prototipos:** todo el código de este plan se ejecutó tal cual en local antes de escribirlo: la imagen de la API (libmagic, `age`, migraciones con `gesfar_migrate`, seeder con `gesfar_app`, `/up`), `ops/backup/test.sh` (16 comprobaciones; también la versión de la tarea 3 con 10), `ops/dokploy/check-env.sh` (con la prueba negativa), `ops/dokploy/smoke.sh`, `StagingDemoSeederTest` (5 pruebas contra `gesfar_test`), el re-cifrado de `rotar-claves.md` (con `APP_PREVIOUS_KEYS`), el intercambio de tablas de `recuperar-momento.md`, shellcheck y actionlint. Lo que depende de 7A-1 (`/up` en JSON con 503, variables nuevas) se tomó de su plan.
- **Marcadores:** ningún «TBD» ni paso sin código o sin comando; los `<…>` de los runbooks y las plantillas son los datos que el usuario rellena en 7C (dominio, cuentas, claves), nunca código pendiente.
- **Consistencia de nombres:** `lib.sh` (`log`, `die`, `require_env`, `write_defaults`, `send_alert`, `start_work`, `finish`, `heartbeat`, `s3_put`, `binlog_epoch`, `TENANT_TABLES`, `tenant_where`), `host-lib.sh` (`start_temp_db`, `cleanup_temp`, `run_job`, `host_log`, `host_die`, `random_secret`, `GESFAR_BACKUP_IMAGE`, `KEEP_TEMP`), variables `TARGET_DB_*`/`SOURCE_DB_*`/`DB_*`/`BACKUP_*`, la línea de inserción de `test.sh` y las funciones `gesfar_container`/`gesfar` de los runbooks se usan igual en todas las tareas.
- **Review Focus:** las cinco líneas tienen su comprobación en la tarea dueña (4; 5; 3; 3; 6 y 5).
