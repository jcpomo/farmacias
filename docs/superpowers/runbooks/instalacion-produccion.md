# Instalación y puesta en producción de Gesfar (hito 7C)

Guía de los pasos con cuentas reales (spec del hito 7, §8), en orden. Cada paso termina con sus comprobaciones; las marcadas **[sin credenciales]** las puede hacer cualquiera (también Claude) desde fuera. `<dominio>` es el dominio elegido; `<org>`, la organización de GitHub en minúsculas.

Arquitectura: la API en el servidor de Dokploy (el mismo que Activadosis, en su propio proyecto) con un compose por entorno (`ops/dokploy/`): `api` (FrankenPHP, puerto 8080), `migrate`, `worker`, `scheduler`, `mariadb` (11.4, sin puerto publicado) y, en producción, `backup` (en staging, solo con el perfil `copias`). La web en Vercel. Archivos y copias en AWS S3 (`eu-south-2`, Madrid), réplica de archivos en `eu-west-3` (París), email con Amazon SES (`eu-west-1`).

| Entorno | Web | API | Rama | Datos |
|---|---|---|---|---|
| Producción | `app.<dominio>` | `api.<dominio>` | `main` | reales, con copias |
| Staging | `staging-app.<dominio>` | `staging-api.<dominio>` | `develop` | ficticios (`StagingDemoSeeder`), sin copias salvo el ensayo, Stripe de prueba, emails a Mailtrap |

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

**Antes de generar las claves** (necesitas imágenes ya publicadas): fusionar a `develop` y `main` al menos una vez para que `docker.yml` publique `gesfar-api:<sha>` y `gesfar-backup:<sha>` en GHCR (pestaña Packages del repositorio; el `<sha>` es el del commit fusionado), y en el portátil de operaciones iniciar sesión en GHCR con un token con `read:packages` (sin dejarlo en el historial):

```bash
read -rs T && printf %s "$T" | docker login ghcr.io -u <usuario-github> --password-stdin; unset T
```

Comprobación: alguien que no las ha creado las encuentra en el gestor y en la copia offline.

## 1. Dominio y DNS

Registros (TTL 300 mientras se instala):

| Nombre | Tipo | Valor |
|---|---|---|
| `api` | A | IP del servidor de Dokploy |
| `staging-api` | A | IP del servidor de Dokploy |
| `app` | CNAME | el que indique Vercel (`cname.vercel-dns.com`) |
| `staging-app` | CNAME | el que indique Vercel |
| 3 registros DKIM de SES | CNAME | los que da SES (paso 2.5) |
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
    {"Effect": "Allow", "Action": ["kms:Decrypt", "kms:GenerateDataKey"], "Resource": "<Arn clave eu-south-2>"}
  ]
}
```

`s3:PutObjectAcl` se mantiene en este usuario y en `gesfar-exports-writer` porque los discos `files` y `exports` declaran `visibility => private` y el SDK envía la cabecera ACL al subir; el bucket sigue sin acceso público.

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

Comprobación: `aws sesv2 get-email-identity --region eu-west-1 --email-identity <dominio> --query 'DkimAttributes.Status'` → `SUCCESS`.

## 3. Dokploy (staging primero; producción se configura aquí y se despliega en el paso 7)

El compose exige (`:?`) variables que solo existen cuando se han hecho otros pasos, y un `Deploy` con una vacía falla. Orden obligado:

| Variable(s) obligatorias | Se crean en | ¿Antes del primer Deploy de…? |
|---|---|---|
| `GHCR_OWNER`, `API_IMAGE_TAG` (y `BACKUP_IMAGE_TAG` en producción) | paso 0 (imágenes publicadas) | ambos |
| `APP_KEY`, `DB_*_PASSWORD`, `EXPORT_AGE_RECIPIENT`, `BACKUP_AGE_RECIPIENT` | paso 0 | ambos (staging: sin `BACKUP_AGE_RECIPIENT`) |
| `AWS_*`, `AWS_BUCKET`, `EXPORTS_AWS_*`, `BACKUP_BUCKET`, `BACKUP_AWS_*` | paso 2 | producción: todas; staging: solo `AWS_*` y `AWS_BUCKET` |
| `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | producción: paso 2.5 (SES); staging: Mailtrap | ambos |
| `TURNSTILE_SECRET_KEY` | paso 4.4 (crear el widget en Cloudflare: no necesita Vercel) | ambos |
| `TRUSTED_PROXIES`, `APP_URL`, `FRONT_URL` | punto 3 de este paso y paso 1 | ambos |
| `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_PRICE_*`, `STRIPE_TAX_RATE_ID`, `STRIPE_WEBHOOK_SECRET` | staging: «Configuración inicial» de `stripe-modo-test.md` en modo test y un endpoint de webhook de prueba hacia `https://staging-api.<dominio>/api/stripe/webhook` (Stripe lo crea sin que la API exista aún; copiar su `whsec_…`). Producción: paso 7.1 (modo live) | staging: antes de su Deploy; **producción: no antes del paso 7** |
| `STAGING_DEMO_PASSWORD` | solo staging, 12+ caracteres | staging |
| `OPS_ALERT_EMAIL`, `BACKUP_HEARTBEAT_URL` | solo producción: paso 7.2 (el monitor genera la URL del heartbeat) | **producción: no antes del paso 7** |

Por eso: se despliega **staging** en este paso (con Stripe de prueba) y de **producción** solo se crea el servicio y se rellenan las variables; su primer Deploy es el del paso 7, cuando existan Stripe live y el heartbeat.

1. **Acceso a GHCR** en el servidor (las imágenes son privadas): token de GitHub (classic) solo con `read:packages`, sin dejarlo en el historial:

   ```bash
   read -rs T && printf %s "$T" | docker login ghcr.io -u <usuario-github> --password-stdin; unset T
   ```

2. **Proyecto** «Gesfar» con dos servicios *Docker Compose* desde el proveedor de GitHub (este repositorio):

   | Servicio | Rama | Compose Path | Autodeploy |
   |---|---|---|---|
   | gesfar-production | `main` | `./ops/dokploy/compose.production.yml` | desactivado |
   | gesfar-staging | `develop` | `./ops/dokploy/compose.staging.yml` | desactivado |

   Los compose no llevan `name:`: Dokploy ejecuta `docker compose -p <App Name>`. Anotar el **App Name** de cada servicio (en Dokploy, abrir el servicio → pestaña General → «App Name», o en el servidor `docker ps --format '{{.Label "com.docker.compose.project"}}' | sort -u`; lo genera Dokploy, p. ej. `gesfar-production-ab12cd`): es el `GESFAR_PROJECT` de los runbooks y todo `docker compose`/`docker run --network` manual debe usarlo (la red interna es `<App Name>_internal`). «Isolated Deployment» desactivado: los compose ya declaran su red interna y solo `api` entra en `dokploy-network`.

3. **Variables** (pestaña Environment): copiar `ops/dokploy/production.env.example` (o `staging.env.example`) y rellenar cada línea. `TRUSTED_PROXIES` es la subred de la red de Traefik (sin ella, la API no ve la IP real ni el HTTPS):

   ```bash
   docker network inspect dokploy-network --format '{{(index .IPAM.Config 0).Subnet}}'
   ```

   Variables imprescindibles de la API (el compose falla al desplegar si falta una; origen de cada una en la tabla de arriba): `GHCR_OWNER`, `API_IMAGE_TAG` (etiqueta de commit), `APP_KEY`, `APP_URL`, `FRONT_URL`, `TRUSTED_PROXIES`, `DB_ROOT_PASSWORD`, `DB_APP_PASSWORD`, `DB_MIGRATE_PASSWORD`, `DB_BACKUP_PASSWORD`, `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`/`AWS_BUCKET`, `MAIL_USERNAME`/`MAIL_PASSWORD`/`MAIL_FROM_ADDRESS`, las de Stripe (`STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`, `STRIPE_PRICE_PHARMACY`, `STRIPE_PRICE_CENTER`, `STRIPE_PRICE_USER`, `STRIPE_TAX_RATE_ID`), `TURNSTILE_SECRET_KEY` (fuera de local y pruebas, sin ella la API rechaza los formularios públicos: falla cerrada), `EXPORT_AGE_RECIPIENT` y, en producción, `EXPORTS_AWS_ACCESS_KEY_ID`/`EXPORTS_AWS_SECRET_ACCESS_KEY` y las del servicio `backup` (`BACKUP_BUCKET`, `BACKUP_AGE_RECIPIENT`, `BACKUP_AWS_*`, `BACKUP_IMAGE_TAG`, `OPS_ALERT_EMAIL`, `BACKUP_HEARTBEAT_URL`). Producción fija `EXPORT_BEFORE_PURGE=true` (gesfar:purge-tenants exporta cada cliente a `exports/` cifrado antes de borrarlo) y `EXPORTS_DISK=s3` sobre el bucket de copias; staging usa `EXPORTS_DISK=local`.

4. **Dominio** (pestaña Domains de Dokploy; el compose no lleva etiquetas de Traefik): host `api.<dominio>` (staging: `staging-api.<dominio>`), servicio `api`, puerto `8080`, ruta `/`, HTTPS con Let's Encrypt.

5. **Deploy de staging** (el de producción, en el paso 7). Primer arranque: MariaDB crea los usuarios `gesfar_app`, `gesfar_migrate` y `gesfar_backup` (`ops/dokploy/mariadb/10-gesfar-users.sh`), `migrate` crea el esquema y sincroniza los permisos, y arrancan `api`, `worker`, `scheduler` y (producción) `backup`.

6. **Super-administrador** (en staging ahora; en producción, en el paso 7.3; variables de ayuda en `despliegue.md`):

   ```bash
   gesfar api php artisan gesfar:create-superadmin     # pregunta email, nombre y contraseña (12+ caracteres)
   ```

   En el primer inicio de sesión en la web, el Super-administrador **debe configurar la verificación en dos pasos** (`/platform/seguridad`) y guardar sus códigos de recuperación en el gestor antes de hacer nada más. Si la pierde: `gesfar api php artisan gesfar:reset-two-factor <email>` (`despliegue.md`).

7. **Cortafuegos del servidor:** entrada solo 22 (restringido), 80 y 443. MariaDB no publica puerto.

Comprobaciones **[sin credenciales]**:

```bash
curl -fsS https://staging-api.<dominio>/up              # {"status":"up"}
curl -sI https://staging-api.<dominio>/up | head -n 1   # HTTP/2 200
echo | openssl s_client -connect staging-api.<dominio>:443 -servername staging-api.<dominio> 2>/dev/null | openssl x509 -noout -issuer -enddate
```

(con `api.<dominio>` en el paso 7).

## 4. Vercel

1. Importar el repositorio: **Root Directory** `web`, framework Next.js, instalación `pnpm install --frozen-lockfile`. Región de funciones `fra1` (Settings → Functions).
2. **Production Branch** `main`; dominio `app.<dominio>`. Dominio `staging-app.<dominio>` asignado a la rama `develop` (Preview).
3. **Variables** (`web/.env.example`), con valores de Production y, aparte, de Preview para la rama `develop` (los de staging, con otro `NEXTAUTH_SECRET`):

   | Variable | Valor |
   |---|---|
   | `NEXT_PUBLIC_API_URL` | `https://api.<dominio>/api` (staging: `https://staging-api.<dominio>/api`). **Obligatoria en el build**: sin ella falla |
   | `NEXTAUTH_URL` | `https://app.<dominio>` (staging: `https://staging-app.<dominio>`) |
   | `NEXTAUTH_SECRET` | `openssl rand -base64 32` (distinto por entorno) |
   | `NEXT_PUBLIC_TURNSTILE_SITE_KEY` | clave pública del widget de Turnstile del entorno (obligatoria en staging y producción) |
   | `FILES_ORIGIN` | origen del bucket de archivos para la CSP `img-src`, solo `http(s)`, p. ej. `https://gesfar-files-production.s3.eu-south-2.amazonaws.com` (sin él, no se ven las fotos y la firma de los albaranes) |

4. **Turnstile** (crear los widgets **antes** del Deploy del paso 3, para tener `TURNSTILE_SECRET_KEY`): en Cloudflare, dos widgets (hostnames `app.<dominio>` y `staging-app.<dominio>`); la clave pública va a Vercel y la secreta a `TURNSTILE_SECRET_KEY` del compose del mismo entorno.
5. **Web comercial:** el formulario de solicitud de demostración (`POST /api/public/demo-requests`) debe enviar `captcha_token` (el token de Turnstile del widget del sitio comercial, que debe incluir su hostname); sin él, la API responde 422.

Comprobaciones **[sin credenciales]**:

```bash
curl -sI https://app.<dominio>/login | grep -iE 'strict-transport-security|content-security-policy|x-content-type-options|referrer-policy|permissions-policy'
```

## 5. Staging completo

Con el compose de staging desplegado (`API_IMAGE_TAG` = SHA de `develop`):

1. Datos ficticios: `gesfar api php artisan db:seed --class=StagingDemoSeeder` (con `GESFAR_PROJECT` del proyecto de staging).
2. **Stripe en modo de pruebas:** la configuración inicial y el endpoint de webhook ya existen (paso 3); aquí se hace la «Verificación manual» de `stripe-modo-test.md` entera contra `staging-api`.
3. **Emails:** invitación de usuario, contraseña olvidada y aviso de albarán llegan a Mailtrap.
4. **Archivos en S3:** subir a una farmacia un PDF, un DOCX, un XLSX, un ODT y un ODS (se aceptan) y un ZIP (se rechaza); descargar uno desde la web: se abre con su nombre (URL firmada con `ResponseContentDisposition`). Firma y fotos de un albarán se ven (`FILES_ORIGIN` bien puesto).
5. **Turnstile:** alta, solicitud de demostración e invitación pública de centro piden el CAPTCHA y funcionan.
6. **Verificación en dos pasos:** el Titular de demo tiene que configurarla al entrar; un técnico no; restablecer la de un usuario desde su ficha.
7. **Exportación:** `gesfar api php artisan gesfar:export-tenant 1` termina sin error (en staging se queda en el contenedor salvo que `EXPORTS_DISK=s3`).
8. **Ensayo de copias y restauración real.** Staging no tiene copias normalmente. Crear `gesfar-backups-staging`, `gesfar-backup-writer-staging` y `gesfar-backup-reader-staging` (paso 2.3 y 2.4) y una pareja de age de staging. En el compose de staging, poner `COMPOSE_PROFILES=copias` **y, obligatoriamente, `BACKUP_BUCKET`, `BACKUP_AGE_RECIPIENT`, `BACKUP_AWS_ACCESS_KEY_ID` y `BACKUP_AWS_SECRET_ACCESS_KEY`** (también `BACKUP_IMAGE_TAG`, que si falta usa `develop`, y `OPS_ALERT_EMAIL`; plantilla comentada al final de `staging.env.example`) → Deploy. Sin esas variables, el servicio `backup` arranca sin poder subir nada. Después:

   ```bash
   gesfar backup backup-daily.sh
   gesfar api php artisan tinker --execute 'App\Models\Tenant::query()->first()->touch();'
   gesfar backup backup-binlogs.sh
   ```

   y, **desde la máquina de restauración** (no desde el servidor), `restauracion-prueba.md` contra `gesfar-backups-staging`, con la pareja de age de staging y el usuario `gesfar-backup-reader-staging`, con `--record`. Al terminar, quitar `COMPOSE_PROFILES` → Deploy.
9. `/up` responde 503 si se para el worker más de 15 minutos con trabajos en cola, y vuelve a 200 al arrancarlo.

## 6. Revisión legal y Verifactu

- Revisar con asesoría `web/src/content/legal.ts` (aviso legal, privacidad, condiciones, contrato de encargo del tratamiento) y decidir sobre Verifactu para las facturas de Stripe.
- Bloquea **abrir el alta pública**, no el despliegue: hasta entonces no se enlaza ni se anuncia `/registro` (la ruta existe desde el despliegue; las altas se hacen desde la plataforma). No hay interruptor: abrir el alta es solo enlazarla.

## 7. Producción

Aquí se hace el **primer Deploy de producción** (el servicio y sus variables se prepararon en el paso 3). Antes del Deploy hacen falta los puntos 1 y 2: sin las variables de Stripe live y `BACKUP_HEARTBEAT_URL` el compose no arranca.

1. **Stripe real:** apartado «Requisitos de producción» de `stripe-modo-test.md` (precios, Tax Rate, portal sin cambio de plan, reintentos que cancelan, webhook live y su `STRIPE_WEBHOOK_SECRET`).
2. **Monitor externo:** en Better Stack o UptimeRobot, un heartbeat con periodo de 24 h y margen de 2 h (avisa si pasan más de 26 h sin señal) → su URL en `BACKUP_HEARTBEAT_URL`; y un monitor HTTP de `https://api.<dominio>/up` cada minuto. Ambos avisan a `OPS_ALERT_EMAIL`.
3. **Deploy de producción** (Dokploy → servicio de producción → Environment completo → Deploy), crear el Super-administrador (paso 3.6, con su verificación en dos pasos) y las comprobaciones **[sin credenciales]** del paso 3 contra `api.<dominio>`.
4. **Primera copia y prueba de restauración:** `gesfar backup backup-daily.sh` y `restauracion-prueba.md` completo desde la máquina de restauración, con `--record`. Comprobar en S3 que el objeto tiene retención: `aws s3api get-object-retention --bucket gesfar-backups --key <clave de la copia>` (con el usuario de administración: ni el escritor ni el lector tienen `s3:GetObjectRetention`).
5. **Super-administrador con verificación en dos pasos** y sus códigos de recuperación en el gestor (si no se hizo en el punto 3).
6. **Comprobaciones finales [sin credenciales]:** las de los pasos 1, 3 y 4 contra los dominios de producción.
7. **Abrir el alta:** enlazar `/registro` desde la web comercial cuando el paso 6 esté cerrado.

Después: prueba de restauración mensual (`restauracion-prueba.md`), despliegues por etiqueta (`despliegue.md`) y rotación anual de claves (`rotar-claves.md`).
