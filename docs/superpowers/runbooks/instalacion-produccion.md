# Instalación y puesta en producción de Gesfar (hito 7C)

Guía de los pasos con cuentas reales (spec del hito 7, §8; web en Dokploy y aviso de errores del hito 8), en orden. Cada paso termina con sus comprobaciones; las marcadas **[sin credenciales]** las puede hacer cualquiera (también Claude) desde fuera. `<dominio>` es el dominio elegido, que en Dokploy es la variable `GESFAR_DOMAIN` de las cuatro plantillas (API y gestor, producción y staging): todas las URL salen de ella, así que se puede empezar con un dominio de prueba y pasar al definitivo más tarde (paso 8); `<org>`, la organización de GitHub en minúsculas.

Arquitectura: la API en el servidor de Dokploy (el mismo que Activadosis, en su propio proyecto) con un compose por entorno (`ops/dokploy/`): `api` (FrankenPHP, puerto 8080), `migrate`, `worker`, `scheduler`, `mariadb` (11.4, sin puerto publicado) y, en producción, `backup` (en staging, solo con el perfil `copias`). La web en el mismo servidor y proyecto de Dokploy, como aplicación aparte «gestor» (`ops/dokploy/gestor/`: un servicio `web`, Next.js en el puerto 3000, sin base ni volúmenes). Sin servicios externos de errores: la API guarda los suyos y los de la web (panel «Errores» de la plataforma) y avisa por email con su propio SMTP. Archivos y copias en AWS S3 (`eu-south-2`, Madrid), réplica de archivos en `eu-west-3` (París), email con Amazon SES (`eu-west-1`).

| Entorno | Web | API | Rama | Datos |
|---|---|---|---|---|
| Producción | `gestor.<dominio>` | `api.<dominio>` | `main` | reales, con copias |
| Staging | `staging-gestor.<dominio>` | `staging-api.<dominio>` | `develop` | ficticios (`StagingDemoSeeder`), sin copias salvo el ensayo, Stripe de prueba, emails a Mailtrap |

Los comandos `gesfar …` y `gesfar_container` son las funciones de `despliegue.md` («Variables de ayuda»), con `GESFAR_PROJECT` igual al **App Name** del compose en Dokploy.

## 0. Claves (antes de nada)

Se guardan **fuera del servidor y aparte de las copias**: en el gestor de contraseñas y en una copia offline (papel o USB cifrado guardado en otro sitio). Sin ellas, las copias no sirven.

**La clave privada de age de las copias vive solo en el gestor y en la máquina de restauración (el portátil de operaciones o una VM temporal), nunca en el servidor de producción** ni en un `restore.env` allí. Las restauraciones se hacen desde esa máquina con la clave de solo lectura `gesfar-backup-reader`.

| Clave | Cómo se genera | Dónde se usa |
|---|---|---|
| `APP_KEY` producción (y staging, distinta) | `docker run --rm --entrypoint php ghcr.io/<org>/gesfar-api:<sha> artisan key:generate --show` | Dokploy |
| Pareja de age de copias (y otra de staging) | `docker run --rm ghcr.io/<org>/gesfar-backup:<sha> age-keygen` | pública en Dokploy (`BACKUP_AGE_RECIPIENT`); privada solo en el gestor, offline y en la máquina de restauración durante la restauración |
| Pareja de age de exportaciones (y otra de staging) | igual, otra pareja | pública en Dokploy (`EXPORT_AGE_RECIPIENT`) |
| Contraseñas de MariaDB (root, app, migrate, backup) | `openssl rand -hex 24` (cada una) | Dokploy |
| Cuenta raíz de AWS: contraseña, MFA y códigos de recuperación | consola de AWS | solo gestor y offline |
| Credenciales de `gesfar-backup-reader` | IAM (paso 2.4) | solo gestor y máquina de restauración |

**Antes de generar las claves** (necesitas imágenes ya publicadas): fusionar a `develop` y `main` al menos una vez para que `docker.yml` publique `gesfar-api:<sha>`, `gesfar-backup:<sha>` y `gesfar-web:<sha>` en GHCR (pestaña Packages del repositorio; el `<sha>` es el del commit fusionado), y en el portátil de operaciones iniciar sesión en GHCR con un token con `read:packages` (sin dejarlo en el historial):

```bash
read -rs T && printf %s "$T" | docker login ghcr.io -u <usuario-github> --password-stdin; unset T
```

Comprobación: alguien que no las ha creado las encuentra en el gestor y en la copia offline.

## 1. Dominio y DNS

**Dominio de prueba:** mientras no se compre el definitivo, sirve un subdominio de un dominio propio que ya tenga DNS (p. ej. `gesfar.<dominio-propio>`, con registros `api.gesfar`, `gestor.gesfar`… en su zona). Los registros de SES (DKIM, `bounce`, SPF, DMARC) solo hacen falta si los emails salen como `@<dominio>`; con un dominio de prueba, `MAIL_FROM_ADDRESS` puede ser una dirección de un dominio ya verificado en SES y esos registros se dejan para el definitivo.

Registros (TTL 300 mientras se instala):

| Nombre | Tipo | Valor |
|---|---|---|
| `api` | A | IP del servidor de Dokploy |
| `staging-api` | A | IP del servidor de Dokploy |
| `gestor` | A | IP del servidor de Dokploy |
| `staging-gestor` | A | IP del servidor de Dokploy |
| 3 registros DKIM de SES | CNAME | los que da SES (paso 2.5) |
| `bounce` | MX | `10 feedback-smtp.eu-west-1.amazonses.com` |
| `bounce` | TXT | `v=spf1 include:amazonses.com -all` |
| `@` | TXT (SPF) | `v=spf1 include:amazonses.com -all` (añadir los `include:` de otros servicios que envíen como `@<dominio>`) |
| `_dmarc` | TXT | `v=DMARC1; p=none; rua=mailto:dmarc@<dominio>; adkim=s; aspf=r` → a las 2-4 semanas sin fallos, `p=quarantine` |

Comprobaciones **[sin credenciales]**:

```bash
dig +short api.<dominio> staging-api.<dominio> gestor.<dominio> staging-gestor.<dominio>   # las cuatro, la IP del servidor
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
aws s3api put-bucket-ownership-controls --bucket $B --ownership-controls 'Rules=[{ObjectOwnership=BucketOwnerEnforced}]'
aws s3api put-bucket-versioning --bucket $B --versioning-configuration Status=Enabled
aws s3api put-bucket-encryption --bucket $B --server-side-encryption-configuration \
    '{"Rules":[{"ApplyServerSideEncryptionByDefault":{"SSEAlgorithm":"aws:kms","KMSMasterKeyID":"alias/gesfar-files"},"BucketKeyEnabled":true}]}'
aws s3api put-bucket-lifecycle-configuration --bucket $B --lifecycle-configuration \
    '{"Rules":[{"ID":"versiones-antiguas","Filter":{"Prefix":""},"Status":"Enabled","NoncurrentVersionExpiration":{"NoncurrentDays":90},"AbortIncompleteMultipartUpload":{"DaysAfterInitiation":2}}]}'

R=gesfar-files-production-replica
aws s3api create-bucket --bucket $R --region eu-west-3 --create-bucket-configuration LocationConstraint=eu-west-3
aws s3api put-public-access-block --bucket $R --public-access-block-configuration BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true
aws s3api put-bucket-ownership-controls --bucket $R --ownership-controls 'Rules=[{ObjectOwnership=BucketOwnerEnforced}]'
aws s3api put-bucket-versioning --bucket $R --versioning-configuration Status=Enabled
aws s3api put-bucket-encryption --bucket $R --server-side-encryption-configuration \
    '{"Rules":[{"ApplyServerSideEncryptionByDefault":{"SSEAlgorithm":"aws:kms","KMSMasterKeyID":"alias/gesfar-files-replica"},"BucketKeyEnabled":true}]}'
# Las versiones antiguas caducan como en el bucket principal (90 días)
aws s3api put-bucket-lifecycle-configuration --bucket $R --lifecycle-configuration \
    '{"Rules":[{"ID":"versiones-antiguas","Filter":{"Prefix":""},"Status":"Enabled","NoncurrentVersionExpiration":{"NoncurrentDays":90},"AbortIncompleteMultipartUpload":{"DaysAfterInitiation":2}}]}'
```

`ObjectOwnership=BucketOwnerEnforced` (el valor por defecto de los buckets nuevos, aquí explícito) desactiva las ACL: todos los objetos son del dueño del bucket y solo se aceptan subidas sin ACL o con `bucket-owner-full-control`, que es la que envían los discos `files` y `exports` de la API (`options.ACL` en `config/filesystems.php`).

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

Los borrados no se replican (la réplica protege también contra borrados accidentales). Por eso, **al purgar un cliente** (`gesfar:purge-tenants` o «Borrar ahora» en la plataforma), sus archivos siguen en París hasta que se borren a mano: ver el paso 2.6.

**Staging:** `gesfar-files-staging` en `eu-south-2` con bloqueo de acceso público, `BucketOwnerEnforced`, versionado y cifrado (puede ser SSE-S3), sin réplica.

### 2.3 Bucket de copias (Object Lock)

Object Lock solo se puede activar al crear el bucket:

```bash
K=gesfar-backups
aws s3api create-bucket --bucket $K --region eu-south-2 --create-bucket-configuration LocationConstraint=eu-south-2 --object-lock-enabled-for-bucket
aws s3api put-public-access-block --bucket $K --public-access-block-configuration BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true
aws s3api put-bucket-ownership-controls --bucket $K --ownership-controls 'Rules=[{ObjectOwnership=BucketOwnerEnforced}]'   # también para exports/
aws s3api put-bucket-lifecycle-configuration --bucket $K --lifecycle-configuration '{"Rules": [
  {"ID": "daily", "Filter": {"Prefix": "db/daily/"}, "Status": "Enabled", "Expiration": {"Days": 7}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "weekly", "Filter": {"Prefix": "db/weekly/"}, "Status": "Enabled", "Expiration": {"Days": 35}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "monthly", "Filter": {"Prefix": "db/monthly/"}, "Status": "Enabled", "Expiration": {"Days": 400}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "binlogs", "Filter": {"Prefix": "binlogs/"}, "Status": "Enabled", "Expiration": {"Days": 8}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "exports", "Filter": {"Prefix": "exports/"}, "Status": "Enabled", "Expiration": {"Days": 400}, "NoncurrentVersionExpiration": {"NoncurrentDays": 1}},
  {"ID": "multipart", "Filter": {"Prefix": ""}, "Status": "Enabled", "AbortIncompleteMultipartUpload": {"DaysAfterInitiation": 2}}]}'
```

El contenedor `backup` pone a cada objeto, al subirlo, un bloqueo «compliance» con la misma retención que su prefijo (7, 35, 400 y 8 días): ni la cuenta raíz puede borrarlo antes. El bucket no tiene retención por defecto. Para el ensayo de staging (paso 5), crear igual `gesfar-backups-staging` (también con `BucketOwnerEnforced`).

**Las exportaciones (`exports/`) no llevan bloqueo:** la API las sube con `gesfar-exports-writer`, que tiene `s3:PutObject` sobre `exports/*` y por tanto podría sobrescribir una exportación con el mismo nombre (los nombres llevan fecha y un código aleatorio, así que no ocurre en el uso normal). Una exportación no es una copia de seguridad: lo que protege los datos son las copias de `db/` y los archivos versionados.

### 2.4 Usuarios IAM (uno por función, sin consola, solo claves de acceso)

`gesfar-api-production` (archivos; `gesfar-api-staging` igual sobre `gesfar-files-staging`, sin KMS si usa SSE-S3):

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {"Effect": "Allow", "Action": "s3:ListBucket", "Resource": "arn:aws:s3:::gesfar-files-production"},
    {"Effect": "Allow", "Action": ["s3:GetObject", "s3:PutObject", "s3:PutObjectAcl", "s3:DeleteObject"], "Resource": "arn:aws:s3:::gesfar-files-production/*"},
    {"Effect": "Allow", "Action": ["kms:Decrypt", "kms:GenerateDataKey"], "Resource": "<Arn clave eu-south-2>"}
  ]
}
```

`s3:PutObjectAcl` se mantiene en este usuario y en `gesfar-exports-writer` porque Flysystem **siempre** envía una ACL al subir (la de `options.ACL` o, si no hay, la de `visibility`). Los discos `files` y `exports` envían `bucket-owner-full-control`, la única (junto a ninguna) que aceptan los buckets con `BucketOwnerEnforced`; con `private` u otra ACL la subida fallaría con `AccessControlListNotSupported`. Las ACL no dan acceso a nadie más: el bucket sigue sin acceso público.

`gesfar-exports-writer` (exportaciones de clientes, `EXPORTS_AWS_*`):

```json
{"Version": "2012-10-17", "Statement": [{"Effect": "Allow", "Action": ["s3:PutObject", "s3:PutObjectAcl"], "Resource": "arn:aws:s3:::gesfar-backups/exports/*"}]}
```

`gesfar-backup-writer` (contenedor `backup`, `BACKUP_AWS_*`; puede escribir y bloquear, nunca leer, listar ni borrar; `gesfar-backup-writer-staging` igual sobre `gesfar-backups-staging`):

```json
{"Version": "2012-10-17", "Statement": [{"Effect": "Allow", "Action": ["s3:PutObject", "s3:PutObjectRetention"], "Resource": ["arn:aws:s3:::gesfar-backups/db/*", "arn:aws:s3:::gesfar-backups/binlogs/*"]}]}
```

`gesfar-backup-reader` (**solo restauraciones, desde la máquina de restauración**; sus claves nunca van al servidor ni a Dokploy; solo gestor). Es el usuario que rellena `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY` del `restore.env` de `restauracion-prueba.md`, `recuperar-momento.md` y `recuperar-cliente.md`:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {"Effect": "Allow", "Action": "s3:ListBucket", "Resource": "arn:aws:s3:::gesfar-backups"},
    {"Effect": "Allow", "Action": "s3:GetObject", "Resource": "arn:aws:s3:::gesfar-backups/*"}
  ]
}
```

Para el ensayo de staging (paso 5), `gesfar-backup-reader-staging` igual sobre `gesfar-backups-staging`. Ninguno de los dos puede escribir ni borrar. (La comprobación de réplica de `restauracion-prueba.md`, paso 4, se hace con el usuario de administración, no con este.)

Activar CloudTrail (registro de gestión) en la cuenta: es la prueba de quién tocó qué.

### 2.5 Amazon SES (`eu-west-1`)

```bash
aws sesv2 create-email-identity --region eu-west-1 --email-identity <dominio>          # devuelve los 3 tokens DKIM → DNS (paso 1)
aws sesv2 put-email-identity-mail-from-attributes --region eu-west-1 --email-identity <dominio> \
    --mail-from-domain bounce.<dominio> --behavior-on-mx-failure USE_DEFAULT_VALUE
```

- Consola de SES → Account dashboard → **Request production access** (salir del sandbox): uso transaccional (invitaciones, contraseñas, avisos), volumen estimado y gestión de rebotes (lista de supresión de la cuenta activada).
- SES → SMTP settings → **Create SMTP credentials**: usuario y contraseña SMTP → `MAIL_USERNAME`/`MAIL_PASSWORD` (los usan la API y las alertas del contenedor `backup`). La API envía por SMTP (`MAIL_HOST=email-smtp.eu-west-1.amazonaws.com`, puerto 587, STARTTLS) porque su región de AWS por defecto es la de S3 y el mailer `ses` de Laravel usaría esa.

- **Mientras la cuenta siga en el sandbox**, SES solo entrega a direcciones verificadas: verificar como destinatario el buzón de los avisos de errores (`ERROR_ALERT_EMAIL`, `support@automatixsolutions.com`) con `aws sesv2 create-email-identity --region eu-west-1 --email-identity support@automatixsolutions.com` y el enlace que llega a ese buzón (y `OPS_ALERT_EMAIL` si es otro). Sin eso, los avisos de errores de producción no llegan y solo quedan en el panel «Errores».

Comprobación: `aws sesv2 get-email-identity --region eu-west-1 --email-identity <dominio> --query 'DkimAttributes.Status'` → `SUCCESS` (y, en el sandbox, `--email-identity support@automatixsolutions.com --query VerifiedForSendingStatus` → `true`).

### 2.6 Purga de un cliente: réplica de París

La API borra los archivos de un cliente purgado del bucket principal (y su ciclo de vida elimina las versiones antiguas a los 90 días), pero la réplica no recibe borrados: sin este paso, los archivos de un cliente purgado se quedarían en París para siempre. **Después de cada purga** (el evento `tenant_purged` de la plataforma o la salida de `gesfar:purge-tenants` da el `<id>`), con el usuario de administración, borrar todas las versiones y marcadores de `tenants/<id>/` en la réplica:

```bash
R=gesfar-files-production-replica
ID=<id del cliente purgado>
aws s3api list-object-versions --bucket $R --prefix "tenants/${ID}/" --output json \
    --query '{Objects: [Versions, DeleteMarkers][][].{Key: Key, VersionId: VersionId}}' > borrar.json
jq '.Objects | length' borrar.json            # revisar el número; si es 0 no hay nada que borrar
# delete-objects admite 1000 por llamada: repetir el listado y el borrado hasta que devuelva 0
jq -c '{Objects: .Objects[:1000], Quiet: true}' borrar.json > lote.json
aws s3api delete-objects --bucket $R --delete file://lote.json
```

Comprobación: `aws s3api list-object-versions --bucket $R --prefix "tenants/${ID}/" --query 'length([Versions, DeleteMarkers][][])'` → `0`. Anotar la fecha y el `<id>` junto al registro de la purga. Con `--prefix "tenants/${ID}/"` (con la barra final) nunca se toca otro cliente (`tenants/12/` no incluye `tenants/123/`).

La plataforma («Borrar ahora») ejecuta la exportación previa (`EXPORT_BEFORE_PURGE`) **dentro de la petición**: con un cliente grande puede superar el tiempo de la petición y no purgar. En ese caso, o si el cliente tiene muchos archivos, hacerlo desde el servidor (sin límite de tiempo): `gesfar api php artisan gesfar:export-tenant <id>` para comprobar que la exportación termina y, después, `gesfar api php artisan gesfar:purge-tenants` si su fecha de borrado ya venció (purga los vencidos y exporta de nuevo antes de borrar). Si aún no ha vencido y hay que borrarlo ya (lo que hace «Borrar ahora»): `gesfar api php artisan tinker --execute 'echo app(App\Services\Purge\TenantPurger::class)->purge(App\Models\Tenant::findOrFail(<id>), force: true)->name;'` → `Purged`. Después, la réplica de París como arriba.

## 3. Dokploy (staging primero; producción se configura aquí y se despliega en el paso 7)

El compose exige (`:?`) variables que solo existen cuando se han hecho otros pasos, y un `Deploy` con una vacía falla. Orden obligado:

| Variable(s) obligatorias | Se crean en | ¿Antes del primer Deploy de…? |
|---|---|---|
| `GHCR_OWNER`, `API_IMAGE_TAG` (y `BACKUP_IMAGE_TAG` en producción) | paso 0 (imágenes publicadas) | ambos |
| `APP_KEY`, `DB_*_PASSWORD`, `EXPORT_AGE_RECIPIENT`, `BACKUP_AGE_RECIPIENT` | paso 0 | ambos (staging: sin `BACKUP_AGE_RECIPIENT`) |
| `AWS_*`, `AWS_BUCKET`, `EXPORTS_AWS_*`, `BACKUP_BUCKET`, `BACKUP_AWS_*` | paso 2 | producción: todas; staging: solo `AWS_*` y `AWS_BUCKET` |
| `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | producción: paso 2.5 (SES); staging: Mailtrap | ambos |
| `TURNSTILE_SECRET_KEY` | paso 4.4 (crear el widget en Cloudflare: no necesita que la web exista) | ambos |
| `INTERNAL_PROXY_SECRET` | `openssl rand -hex 32`, uno por entorno, en el gestor de contraseñas. El **mismo valor** va en el compose de la API y en el de su aplicación gestor (paso 4): con él, la web reenvía la IP del navegador en el login y el segundo paso; sin él, la API contaría todos los logins como una sola IP (la del contenedor `web`) y cualquiera podría bloquear el login de toda la plataforma. Los dos compose y la imagen de la web no arrancan sin él | ambos |
| `GESFAR_DOMAIN` | paso 1: el dominio base, sin `https://` ni barra final. `APP_URL`, `FRONT_URL` y `MAIL_FROM_ADDRESS` salen de ella en la plantilla (no se tocan) | ambos |
| `TRUSTED_PROXIES`, `APP_URL`, `FRONT_URL` | punto 3 de este paso; las dos URL ya vienen hechas con `GESFAR_DOMAIN` (`FRONT_URL` = `https://gestor.<dominio>`, staging `https://staging-gestor.<dominio>`; también es el origen de CORS y el del enlace al panel en los avisos de errores) | ambos |
| `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_PRICE_*`, `STRIPE_TAX_RATE_ID`, `STRIPE_WEBHOOK_SECRET` | staging: «Configuración inicial» de `stripe-modo-test.md` en modo test y un endpoint de webhook de prueba hacia `https://staging-api.<dominio>/api/stripe/webhook` (Stripe lo crea sin que la API exista aún; copiar su `whsec_…`). Producción: paso 7.1 (modo live) | staging: antes de su Deploy; **producción: no antes del paso 7** |
| `STAGING_DEMO_PASSWORD` | solo staging, 12+ caracteres | staging |
| `ERROR_ALERT_EMAIL` | `support@automatixsolutions.com` en las plantillas: el buzón que recibe los avisos de errores (salen por el SMTP de la aplicación, sin servicios externos; con SES en el sandbox, verificarlo antes: paso 2.5; staging: opcional, vacío = solo se registran en el panel «Errores»). `APP_RELEASE` no se define: la pone la imagen (SHA del commit) | producción |
| `SCHEDULER_HEARTBEAT_CHECK` | opcional, `true` por defecto en los dos compose (`/up` vigila la marca del `scheduler`; `false` solo para depurar) | — |
| `OPS_ALERT_EMAIL` | solo producción: el buzón de operaciones que recibe las alertas por email de las copias | producción |
| `BACKUP_HEARTBEAT_URL`, `BACKUP_BINLOG_HEARTBEAT_URL` | opcionales y **vacías** hasta que exista la aplicación de monitorización propia (paso 7.2); no se usa ningún servicio externo | — |

Por eso: se despliega **staging** en este paso (con Stripe de prueba) y de **producción** solo se crea el servicio y se rellenan las variables; su primer Deploy es el del paso 7, cuando exista Stripe live.

1. **Acceso a GHCR** en el servidor (las imágenes son privadas): token de GitHub (classic) solo con `read:packages`, sin dejarlo en el historial:

   ```bash
   read -rs T && printf %s "$T" | docker login ghcr.io -u <usuario-github> --password-stdin; unset T
   ```

2. **Proyecto** «Gesfar» con dos servicios *Docker Compose* de la API desde el proveedor de GitHub (este repositorio; las dos aplicaciones «gestor» de la web van en el mismo proyecto, paso 4):

   | Servicio | Rama | Compose Path | Autodeploy |
   |---|---|---|---|
   | gesfar-production | `main` | `./ops/dokploy/compose.production.yml` | desactivado |
   | gesfar-staging | `develop` | `./ops/dokploy/compose.staging.yml` | desactivado |

   Los compose no llevan `name:`: Dokploy ejecuta `docker compose -p <App Name>`. Anotar el **App Name** de cada servicio (en Dokploy, abrir el servicio → pestaña General → «App Name», o en el servidor `docker ps --format '{{.Label "com.docker.compose.project"}}' | sort -u`; lo genera Dokploy, p. ej. `gesfar-production-ab12cd`): es el `GESFAR_PROJECT` de los runbooks y todo `docker compose`/`docker run --network` manual debe usarlo (la red interna es `<App Name>_internal`). «Isolated Deployment» desactivado: los compose ya declaran su red interna y solo `api` entra en `dokploy-network`.

3. **Variables** (pestaña Environment): copiar `ops/dokploy/production.env.example` (o `staging.env.example`) y rellenar cada línea. `TRUSTED_PROXIES` es la subred de la red de Traefik (sin ella, la API no ve la IP real ni el HTTPS):

   ```bash
   docker network inspect dokploy-network --format '{{(index .IPAM.Config 0).Subnet}}'
   ```

   Variables imprescindibles de la API (el compose falla al desplegar si falta una; origen de cada una en la tabla de arriba): `GHCR_OWNER`, `API_IMAGE_TAG` (etiqueta de commit), `APP_KEY`, `APP_URL`, `FRONT_URL`, `TRUSTED_PROXIES`, `INTERNAL_PROXY_SECRET`, `DB_ROOT_PASSWORD`, `DB_APP_PASSWORD`, `DB_MIGRATE_PASSWORD`, `DB_BACKUP_PASSWORD`, `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`/`AWS_BUCKET`, `MAIL_USERNAME`/`MAIL_PASSWORD`/`MAIL_FROM_ADDRESS`, `ERROR_ALERT_EMAIL` (solo producción), las de Stripe (`STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`, `STRIPE_PRICE_PHARMACY`, `STRIPE_PRICE_CENTER`, `STRIPE_PRICE_USER`, `STRIPE_TAX_RATE_ID`), `TURNSTILE_SECRET_KEY` (fuera de local y pruebas, sin ella la API rechaza los formularios públicos: falla cerrada), `EXPORT_AGE_RECIPIENT` y, en producción, `EXPORTS_AWS_ACCESS_KEY_ID`/`EXPORTS_AWS_SECRET_ACCESS_KEY` y las del servicio `backup` (`BACKUP_BUCKET`, `BACKUP_AGE_RECIPIENT`, `BACKUP_AWS_*`, `BACKUP_IMAGE_TAG` y `OPS_ALERT_EMAIL`; `BACKUP_HEARTBEAT_URL` y `BACKUP_BINLOG_HEARTBEAT_URL` son opcionales y se dejan vacías). `MAIL_TIMEOUT` la fija el compose (10 s). Producción fija `EXPORT_BEFORE_PURGE=true` (gesfar:purge-tenants exporta cada cliente a `exports/` cifrado antes de borrarlo) y `EXPORTS_DISK=s3` sobre el bucket de copias; staging usa `EXPORTS_DISK=local`. `SCHEDULER_HEARTBEAT_CHECK` es opcional (por defecto `true` en los dos compose): `GET /up` vigila la marca que deja el servicio `scheduler` cada minuto y, si tiene más de 10 minutos, avisa a `ERROR_ALERT_EMAIL` (como un error más, visible en el panel «Errores») y añade `"scheduler": "stale"` a su respuesta, sin cambiar el estado HTTP; `false` solo para depurar.

4. **Dominio** (pestaña Domains de Dokploy; el compose no lleva etiquetas de Traefik): host `api.<dominio>` (staging: `staging-api.<dominio>`), servicio `api`, puerto `8080`, ruta `/`, HTTPS con Let's Encrypt.

5. **Deploy de staging** (el de producción, en el paso 7). Primer arranque: MariaDB crea los usuarios `gesfar_app`, `gesfar_migrate` y `gesfar_backup` (`ops/dokploy/mariadb/10-gesfar-users.sh`), `migrate` crea el esquema y sincroniza los permisos, y arrancan `api`, `worker`, `scheduler` y (producción) `backup`.

6. **Super-administrador** (en staging ahora; en producción, en el paso 7.3; variables de ayuda en `despliegue.md`):

   ```bash
   gesfar api php artisan gesfar:create-superadmin     # pregunta email, nombre y contraseña (12+ caracteres)
   ```

   En el primer inicio de sesión en la web, el Super-administrador configura la verificación en dos pasos (`/platform/seguridad`; es opcional, pero muy recomendable porque esta cuenta ve todos los clientes) y guarda sus códigos de recuperación en el gestor. Si la pierde: `gesfar api php artisan gesfar:reset-two-factor <email>` (`despliegue.md`).

7. **Cortafuegos del servidor:** entrada solo 22 (restringido), 80 y 443. MariaDB no publica puerto.

Comprobaciones **[sin credenciales]**:

```bash
curl -fsS https://staging-api.<dominio>/up              # {"status":"up","scheduler":"ok"}
curl -sI https://staging-api.<dominio>/up | head -n 1   # HTTP/2 200
echo | openssl s_client -connect staging-api.<dominio>:443 -servername staging-api.<dominio> 2>/dev/null | openssl x509 -noout -issuer -enddate
```

(con `api.<dominio>` en el paso 7).

## 4. Dokploy: aplicación gestor

La web es una imagen (`ghcr.io/<org>/gesfar-web:<sha>`, Next.js `standalone`) que lee su configuración **al arrancar**: la misma imagen sirve para staging y producción. Sin base de datos ni volúmenes.

1. **Aplicaciones**, en el mismo proyecto «Gesfar» del paso 3, dos servicios *Docker Compose* desde el proveedor de GitHub:

   | Servicio | Rama | Compose Path | Autodeploy |
   |---|---|---|---|
   | gestor-production | `main` | `./ops/dokploy/gestor/compose.production.yml` | desactivado |
   | gestor-staging | `develop` | `./ops/dokploy/gestor/compose.staging.yml` | desactivado |

   Como los de la API: sin `name:`, «Isolated Deployment» desactivado (el servicio `web` solo entra en `dokploy-network`, sin puertos publicados) y todo `docker compose` manual con `-p <App Name>` de la aplicación.

2. **Variables** (pestaña Environment): copiar `ops/dokploy/gestor/production.env.example` (o `staging.env.example`) y rellenar cada línea. El compose falla al desplegar si falta una obligatoria. Ninguna credencial de la API (base, AWS, Stripe, correo, `APP_KEY`) va aquí: `ops/dokploy/check-env.sh` lo comprueba.

   | Variable | Valor |
   |---|---|
   | `GHCR_OWNER` | `<org>` |
   | `WEB_IMAGE_TAG` | SHA del commit, como `API_IMAGE_TAG` (`despliegue.md`, «Qué `<sha>` usar») |
   | `GESFAR_DOMAIN` | el mismo dominio base que en la API del entorno; `API_URL` y `NEXTAUTH_URL` salen de ella en la plantilla (no se tocan) |
   | `API_URL` | `https://api.<dominio>/api` (staging: `https://staging-api.<dominio>/api`). Obligatoria y `https`: sin ella, o con `http://` (salvo `localhost`), el contenedor no arranca |
   | `NEXTAUTH_URL` | `https://gestor.<dominio>` (staging: `https://staging-gestor.<dominio>`) |
   | `NEXTAUTH_SECRET` | `openssl rand -base64 32` (distinto por entorno; se guarda en el gestor) |
   | `INTERNAL_PROXY_SECRET` | el **mismo** valor que `INTERNAL_PROXY_SECRET` del compose de la API del entorno (paso 3). Obligatoria: sin ella el contenedor no arranca. Si no coincide con el de la API, la web arranca pero la API ignora la IP que reenvía y todos los logins cuentan como una sola IP: comprobarlo con el punto 7 de este paso |
   | `TURNSTILE_SITE_KEY` | clave del sitio (pública) del widget de Turnstile del entorno (punto 4). Obligatoria: vacía o de pruebas de Cloudflare (empieza por `1x`, `2x` o `3x`), el contenedor no arranca |
   | `FILES_ORIGIN` | origen del bucket de archivos para la CSP `img-src`, solo `http(s)`, p. ej. `https://gesfar-files-production.s3.eu-south-2.amazonaws.com` (sin él, no se ven las fotos y la firma de los albaranes) |

   `APP_RELEASE` no se define: la pone la imagen (SHA del commit) y viaja en los avisos de errores de la web.

3. **Dominio** (pestaña Domains): host `gestor.<dominio>` (staging: `staging-gestor.<dominio>`), servicio `web`, puerto `3000`, ruta `/`, HTTPS con Let's Encrypt.
4. **Turnstile** (crear los widgets **antes** del Deploy del paso 3, para tener `TURNSTILE_SECRET_KEY`): en Cloudflare, dos widgets (hostnames `gestor.<dominio>` y `staging-gestor.<dominio>`); la clave del sitio va a `TURNSTILE_SITE_KEY` de la aplicación gestor y la secreta a `TURNSTILE_SECRET_KEY` del compose de la API del mismo entorno.
5. **Web comercial** (proyecto aparte, en `<dominio>`): el formulario de solicitud de demostración (`POST /api/public/demo-requests`) debe enviar `captcha_token` (el token de Turnstile del widget del sitio comercial, que debe incluir su hostname); sin él, la API responde 422. Sus «Registrarse» y «Entrar» llevan a `gestor.<dominio>`.
6. **Deploy de staging**, después del de la API (paso 3); el de producción, en el paso 7. Si el contenedor se para nada más arrancar, sus logs dicen por qué: «Falta API_URL…», «API_URL debe empezar por https://…», «Falta TURNSTILE_SITE_KEY…», «TURNSTILE_SITE_KEY es una clave de pruebas de Cloudflare…» o «Falta INTERNAL_PROXY_SECRET…».
7. **IP del navegador en el login:** iniciar sesión en `staging-gestor` con una contraseña incorrecta y, como Titular de demo, abrir «Auditoría»: el «Inicio de sesión fallido» lleva la IP pública del equipo desde el que se probó, no una IP interna de Docker (`10.x`, `172.x`). Si sale la interna, `INTERNAL_PROXY_SECRET` no coincide entre la API y la aplicación gestor.
   Después, que la IP **no se puede falsificar**: la web toma la IP de `X-Real-Ip`, que Traefik sobrescribe con la del cliente en su configuración por defecto de Dokploy (sin `forwardedHeaders.insecure`, sin `trustedIPs` y sin CDN delante; si algún día se pone un CDN o proxy delante, hay que revisar esto). Desde el portátil:

   ```bash
   G=https://staging-gestor.<dominio>; J=$(mktemp)
   CSRF=$(curl -s -c "$J" "$G/api/auth/csrf" | sed 's/.*"csrfToken":"\([^"]*\)".*/\1/')
   curl -s -b "$J" -o /dev/null -w '%{http_code}\n' -H 'X-Real-Ip: 203.0.113.9' -H 'X-Forwarded-For: 203.0.113.9' \
     --data-urlencode "csrfToken=$CSRF" --data-urlencode 'email=nadie@ejemplo.invalid' --data-urlencode 'password=incorrecta' \
     "$G/api/auth/callback/credentials"; rm -f "$J"
   ```

   En «Auditoría» (como Titular de demo), si el email no existe no queda registro; repetirlo con el email del Titular de demo y una contraseña incorrecta: el «Inicio de sesión fallido» debe llevar la IP pública del portátil, **nunca** `203.0.113.9`. Si sale `203.0.113.9`, Traefik está aceptando cabeceras del cliente: no abrir producción hasta corregirlo.

Comprobaciones **[sin credenciales]** (con `gestor.<dominio>` en el paso 7):

```bash
curl -sI https://staging-gestor.<dominio>/login | grep -iE 'strict-transport-security|content-security-policy|x-content-type-options|referrer-policy|permissions-policy'
curl -s https://staging-gestor.<dominio>/login | grep -o 'window.__GESFAR_ENV__={"apiUrl":"[^"]*"'   # la API_URL del entorno
```

## 5. Staging completo

Con el compose de staging y su aplicación gestor desplegados (`API_IMAGE_TAG` y `WEB_IMAGE_TAG` = SHA de `develop`):

1. Datos ficticios: `gesfar api php artisan db:seed --class=StagingDemoSeeder` (con `GESFAR_PROJECT` del proyecto de staging).
2. **Stripe en modo de pruebas:** la configuración inicial y el endpoint de webhook ya existen (paso 3); aquí se hace la «Verificación manual» de `stripe-modo-test.md` entera contra `staging-api`.
3. **Emails:** invitación de usuario, contraseña olvidada y aviso de albarán llegan a Mailtrap.
4. **Archivos en S3:** subir a una farmacia un PDF, un DOCX, un XLSX, un ODT y un ODS (se aceptan) y un ZIP (se rechaza); descargar uno desde la web: se abre con su nombre (URL firmada con `ResponseContentDisposition`). Firma y fotos de un albarán se ven (`FILES_ORIGIN` bien puesto). Si la subida falla con `AccessControlListNotSupported` o `AccessDenied`, revisar `BucketOwnerEnforced` y `s3:PutObjectAcl` (paso 2.2 y 2.4): es la misma subida que hará producción.
5. **Turnstile:** alta, solicitud de demostración e invitación pública de centro piden el CAPTCHA y funcionan.
6. **Verificación en dos pasos:** es opcional para todos: el Titular de demo entra sin ella, la activa desde su perfil, el login le pide el código y puede desactivarla; restablecer la de un usuario desde su ficha.
7. **Exportación:** `gesfar api php artisan gesfar:export-tenant 1` termina sin error (con `EXPORTS_DISK=local` se queda en el contenedor). La exportación a S3 se prueba en el punto 8, cuando existe `gesfar-backups-staging`.
8. **Ensayo de copias y restauración real.** Staging no tiene copias normalmente. Crear `gesfar-backups-staging`, `gesfar-backup-writer-staging` y `gesfar-backup-reader-staging` (paso 2.3 y 2.4) y una pareja de age de staging. En el compose de staging, poner `COMPOSE_PROFILES=copias` **y, obligatoriamente, `BACKUP_BUCKET`, `BACKUP_AGE_RECIPIENT`, `BACKUP_AWS_ACCESS_KEY_ID` y `BACKUP_AWS_SECRET_ACCESS_KEY`** (también `BACKUP_IMAGE_TAG`, que si falta usa `develop`, y `OPS_ALERT_EMAIL`; plantilla comentada al final de `staging.env.example`) → Deploy. Sin esas variables, el servicio `backup` arranca sin poder subir nada. Después:

   ```bash
   gesfar backup backup-daily.sh
   gesfar api php artisan tinker --execute 'App\Models\Tenant::query()->first()->touch();'
   gesfar backup backup-binlogs.sh
   ```

   y, **desde la máquina de restauración** (no desde el servidor), `restauracion-prueba.md` contra `gesfar-backups-staging`, con la pareja de age de staging y el usuario `gesfar-backup-reader-staging`, con `--record`.

   **Exportación a S3 (la misma subida que producción):** crear `gesfar-exports-writer-staging` (igual que `gesfar-exports-writer`, sobre `gesfar-backups-staging/exports/*`, con `s3:PutObjectAcl`) y, en el compose de staging, `EXPORTS_DISK=s3`, `EXPORTS_AWS_BUCKET=gesfar-backups-staging` y sus `EXPORTS_AWS_ACCESS_KEY_ID`/`EXPORTS_AWS_SECRET_ACCESS_KEY` → Deploy. Entonces `gesfar api php artisan gesfar:export-tenant 1` imprime la clave `exports/tenant-1-…zip.age`; desde la máquina de restauración, `aws s3 cp` con `gesfar-backup-reader-staging` la descarga y `age -d` con la clave privada de exportaciones de staging la abre (un ZIP con los JSON del cliente). Un fallo aquí (`AccessControlListNotSupported`, `AccessDenied`) también rompería la exportación previa a cada purga en producción.

   Al terminar, quitar `COMPOSE_PROFILES` y volver a `EXPORTS_DISK=local` → Deploy.
9. **Cola atascada:** `docker stop "$(gesfar_container worker)"` y encolar algo (p. ej. «Olvidé mi contraseña» desde la web); a los 15 minutos, `/up` responde 503 con `"queue":"stuck"` y llega a `ERROR_ALERT_EMAIL` el aviso «La cola tiene trabajos sin empezar…» (como mucho uno cada 15 minutos; visible en el panel «Errores»). Al arrancarlo (Deploy o `docker start`), `/up` vuelve a 200; marcar el error como resuelto. Mientras tanto, el contenedor `api` puede pasar a `unhealthy`: comprobar si Traefik deja de enrutar a la API (`curl -sI https://staging-api.<dominio>/api/health`) y anotarlo en el registro de staging.
10. **Aviso de errores:** provocar uno en la API:

    ```bash
    gesfar api php artisan tinker --execute 'report(new RuntimeException("prueba de aviso"));'
    ```

    En seguida (el email es síncrono, no pasa por la cola) llega a `ERROR_ALERT_EMAIL` (en staging, a Mailtrap) un aviso con el entorno, la versión (SHA de `develop`), el mensaje, `archivo:línea` y el enlace `https://staging-gestor.<dominio>/platform/errores/<id>`. Como Super-administrador, el error sale en `/platform/errores` (origen «API»). Repetir el comando: suma una vez en el panel, pero no llega otro email antes de 15 minutos. Abrirlo, «Marcar como resuelto» y repetir: se reabre y avisa al momento. Un error de la web (p. ej. en la consola del navegador con la sesión abierta, `setTimeout(() => { throw new Error("prueba web") })`) aparece con origen «Web (navegador)», con el usuario y el cliente, y avisa con las mismas reglas. Al terminar, dejar los dos resueltos.
11. **Tareas programadas:** `docker stop "$(gesfar_container scheduler)"`; a los 10 minutos, `curl -fsS https://staging-api.<dominio>/up` da `"scheduler":"stale"` (sigue 200) y llega el aviso «Las tareas programadas no se ejecutan…». Volver a arrancarlo (Deploy o `docker start`) → `"scheduler":"ok"` al minuto; marcar el error como resuelto en el panel. Mientras el scheduler está parado, cada llamada a `/up` (la comprobación de salud de Docker y cualquier monitor) suma una vez a ese error: es normal que el contador crezca deprisa.

## 6. Revisión legal y Verifactu

- Revisar con asesoría `web/src/content/legal.ts` (aviso legal, privacidad, condiciones, contrato de encargo del tratamiento) y decidir sobre Verifactu para las facturas de Stripe.
- Bloquea **abrir el alta pública**, no el despliegue: hasta entonces no se enlaza ni se anuncia `/registro` (la ruta existe desde el despliegue; las altas se hacen desde la plataforma). No hay interruptor: abrir el alta es solo enlazarla.

## 7. Producción

Aquí se hace el **primer Deploy de producción** (el servicio y sus variables se prepararon en el paso 3). Antes del Deploy hace falta el punto 1: sin las variables de Stripe live el compose no arranca.

1. **Stripe real:** apartado «Requisitos de producción» de `stripe-modo-test.md` (precios, Tax Rate, portal sin cambio de plan, reintentos que cancelan, webhook live y su `STRIPE_WEBHOOK_SECRET`).
2. **Vigilancia (sin servicios externos):** no se contrata ningún monitor externo. `BACKUP_HEARTBEAT_URL` y `BACKUP_BINLOG_HEARTBEAT_URL` se dejan **vacías** (no envían nada) hasta que exista la aplicación de monitorización propia, que consultará `https://api.<dominio>/up` y recibirá esos heartbeats. Mientras tanto avisan por email, desde la propia aplicación:
   - los errores de la API, del worker, del scheduler y de la web → `ERROR_ALERT_EMAIL` (panel «Errores»);
   - las tareas programadas paradas (`"scheduler":"stale"`) y la cola atascada más de 15 minutos (`"queue":"stuck"`, 503) → `ERROR_ALERT_EMAIL`, en cuanto `/up` lo detecta (el healthcheck de Docker lo llama cada 30 s);
   - los fallos de las copias diarias y de los binlogs (incluidas las variables que faltan y los fallos de S3) → `OPS_ALERT_EMAIL`.

   **Hueco que queda hasta que exista esa aplicación:** nadie avisa si el contenedor `backup` está parado (sus scripts solo avisan si se ejecutan), si el contenedor `api` está caído (nadie llama a `/up`) o si el servidor entero cae. Paliativo: comprobación semanal a mano, en el checklist de operaciones:

   ```bash
   # Desde la máquina de restauración (usuario gesfar-backup-reader): la copia de hoy o de ayer.
   aws s3 ls s3://gesfar-backups/db/daily/ | tail -2
   # En el servidor (funciones de despliegue.md): backup «running» y /up al día.
   docker inspect -f '{{.State.Status}}' "$(gesfar_container backup)"
   curl -fsS https://api.<dominio>/up        # {"status":"up","scheduler":"ok"}
   ```
3. **Deploy de producción** (Dokploy → servicio de producción → Environment completo → Deploy) y, cuando `/up` responda, el de la aplicación gestor-production (paso 4, `WEB_IMAGE_TAG` = el mismo SHA); crear el Super-administrador (paso 3.6, con su verificación en dos pasos) y las comprobaciones **[sin credenciales]** de los pasos 3 y 4 contra `api.<dominio>` y `gestor.<dominio>`. Antes de abrir el servicio, provocar un error como en el paso 5.10 y comprobar que el email llega a `ERROR_ALERT_EMAIL` (con SES en el sandbox, solo si se verificó en el paso 2.5); después, marcarlo como resuelto.
4. **Primera copia y prueba de restauración:** `gesfar backup backup-daily.sh` y `restauracion-prueba.md` completo desde la máquina de restauración, con `--record`. Comprobar en S3 que el objeto tiene retención: `aws s3api get-object-retention --bucket gesfar-backups --key <clave de la copia>` (con el usuario de administración: ni el escritor ni el lector tienen `s3:GetObjectRetention`).
5. **Super-administrador con verificación en dos pasos** (opcional pero recomendada) y sus códigos de recuperación en el gestor (si no se hizo en el punto 3).
6. **Comprobaciones finales [sin credenciales]:** las de los pasos 1, 3 y 4 contra los dominios de producción.
7. **Abrir el alta:** enlazar `/registro` desde la web comercial cuando el paso 6 esté cerrado.

8. **Recordatorio mensual de la prueba de restauración:** crear un evento recurrente el primer lunes de cada mes en el calendario compartido de operaciones (con aviso por email a `OPS_ALERT_EMAIL` y a la persona responsable) que enlace `restauracion-prueba.md`. Comprobación: el evento existe y lo ve alguien más que quien lo creó.

Después: prueba de restauración mensual (`restauracion-prueba.md`), despliegues por etiqueta (`despliegue.md`), purga de la réplica tras cada purga de cliente (paso 2.6) y rotación anual de claves (`rotar-claves.md`).

## 8. Cambiar de dominio (del de prueba al definitivo)

Las URL de la aplicación salen todas de `GESFAR_DOMAIN`, pero el dominio también vive fuera de las variables. Por entorno (staging primero), en este orden:

1. **DNS** del dominio nuevo (paso 1): los cuatro registros A y, si los emails van a salir como `@<dominio>`, los de SES (paso 2.5: nueva identidad y sus DKIM). Esperar a que `dig` devuelva la IP del servidor.
2. **Turnstile:** añadir el hostname nuevo (`gestor.<dominio>`, `staging-gestor.<dominio>`) a su widget en Cloudflare. Las claves no cambian.
3. **Stripe:** añadir el endpoint de webhook `https://api.<dominio>/api/stripe/webhook` (staging: `staging-api.`), con los mismos eventos que el actual, y poner su `whsec_…` nuevo en `STRIPE_WEBHOOK_SECRET`. Borrar el endpoint viejo después del paso 6.
4. **Dokploy, API:** `GESFAR_DOMAIN` nuevo (y `MAIL_FROM_ADDRESS` si cambia el remitente) en Environment; en Domains, cambiar el host por `api.<dominio>`; Deploy y `curl -fsS https://api.<dominio>/up`.
5. **Dokploy, gestor:** el mismo `GESFAR_DOMAIN` en Environment; en Domains, `gestor.<dominio>`; Deploy. Todos vuelven a iniciar sesión una vez (la cookie es del dominio anterior).
6. **Comprobaciones [sin credenciales]** de los pasos 1, 3 y 4 con el dominio nuevo, más un alta con Turnstile y un pago de prueba (staging) para ver que llega el webhook.
7. Enlaces de la web comercial a `gestor.<dominio>`, y los registros DNS del dominio de prueba se borran cuando nada apunte a él.
