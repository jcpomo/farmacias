#!/usr/bin/env bash
# Prueba de extremo a extremo de las copias (spec del hito 7, §7) con contenedores desechables: MariaDB 11.4 con la
# configuración y los usuarios de producción, MinIO con Object Lock, Mailpit y un receptor de heartbeat. Nunca usa la
# base local `gesfar` ni AWS. Todo lo que crea lleva el prefijo gesfar-7b-<pid> y se borra al salir.
#
#   ops/backup/test.sh                      construye las imágenes y ejecuta todas las comprobaciones
#   API_IMAGE=… BACKUP_IMAGE=… ops/backup/test.sh   usa imágenes ya construidas (CI)
set -Eeuo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
P="gesfar-7b-$$"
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
cat >"$WORK/getonly.json" <<'JSON'
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["s3:GetObject"],"Resource":["arn:aws:s3:::gesfar-backups/*"]}]}
JSON
docker run --rm --network "$NET" -v "$WORK:/w:ro" --entrypoint sh "$MINIO_IMAGE" -c "
    for i in \$(seq 1 30); do mc alias set t http://${S3}:9000 gesfar-root '${S3_ROOT_PW}' >/dev/null 2>&1 && break; sleep 1; done
    mc mb --with-lock t/gesfar-backups >/dev/null && mc mb t/gesfar-backups-nolock >/dev/null &&
    mc admin user add t backup-writer '${WRITER_PW}' >/dev/null && mc admin user add t backup-reader '${READER_PW}' >/dev/null && mc admin user add t backup-getonly '${READER_PW}' >/dev/null &&
    mc admin policy create t backup-writer /w/writer.json >/dev/null && mc admin policy create t backup-reader /w/reader.json >/dev/null && mc admin policy create t backup-getonly /w/getonly.json >/dev/null &&
    mc admin policy attach t backup-writer --user backup-writer >/dev/null && mc admin policy attach t backup-reader --user backup-reader >/dev/null && mc admin policy attach t backup-getonly --user backup-getonly >/dev/null" \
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
# Un centro creado por una invitación ya usada y otra invitación pendiente (cliente 2), antes de la primera copia.
db_root -e "INSERT INTO center_invitations (tenant_id, token_hash, pharmacy_ids, expires_at, used_at, created_at, updated_at) VALUES
    (2, SHA2('usada', 256), '[]', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY), UTC_TIMESTAMP(), NOW(), NOW()),
    (2, SHA2('pendiente', 256), '[]', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY), NULL, NOW(), NOW());
    UPDATE centers SET center_invitation_id = (SELECT id FROM center_invitations WHERE token_hash = SHA2('usada', 256)) WHERE tenant_id = 2 ORDER BY id LIMIT 1;
    UPDATE center_invitations SET center_id = (SELECT id FROM centers WHERE center_invitation_id IS NOT NULL AND tenant_id = 2 LIMIT 1) WHERE token_hash = SHA2('usada', 256)"
[[ "$(db_root -e "SELECT COUNT(*) FROM centers WHERE tenant_id = 2 AND center_invitation_id IS NOT NULL")" == "1" ]] || fail "el cliente 2 debería tener un centro creado por invitación"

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
        -e HEARTBEAT_URL="http://${HB}:8080/ping" -e BINLOG_HEARTBEAT_URL="http://${HB}:8080/binlogs" \
        ${extra[@]+"${extra[@]}"} "$BACKUP_IMAGE" "$@"
}

s3_admin() {
    docker run --rm --network "$NET" -e AWS_ACCESS_KEY_ID=gesfar-root -e AWS_SECRET_ACCESS_KEY="$S3_ROOT_PW" \
        -e AWS_DEFAULT_REGION=eu-south-2 -e AWS_ENDPOINT_URL="http://${S3}:9000" -e HOME=/tmp "$BACKUP_IMAGE" "$@"
}

plus_days() { date -u -d "+$1 days" +%F 2>/dev/null || date -u -v+"$1"d +%F; }
heartbeats() { docker logs "$HB" 2>&1 | grep -c 'GET /ping' || true; }
binlog_heartbeats() { docker logs "$HB" 2>&1 | grep -c 'GET /binlogs' || true; }
step "Copia diaria de un domingo día 1 (BACKUP_TODAY=2026-11-01)"
d7_before=$(plus_days 7)
d400_before=$(plus_days 400)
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
[[ "$until_daily" == "$d7_before" || "$until_daily" == "$(plus_days 7)" ]] || fail "retención diaria inesperada: ${until_daily}"
until_monthly=$(s3_admin aws s3api get-object-retention --bucket gesfar-backups --key "$monthly_key" --query 'Retention.RetainUntilDate' --output text | cut -c1-10)
[[ "$until_monthly" == "$d400_before" || "$until_monthly" == "$(plus_days 400)" ]] || fail "retención mensual inesperada: ${until_monthly}"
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
[[ "$(binlog_heartbeats)" == "0" ]] || fail "la copia diaria no debe usar el heartbeat de los binlogs"
ok "heartbeat enviado tras la copia"

step "Cambios después de la copia y subida de binlogs"
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Tras Copia', NOW(), NOW())"
hb_daily_before=$(heartbeats)
backup_run "${P}-state" gesfar-backups backup-binlogs.sh
[[ "$(binlog_heartbeats)" == "1" ]] || fail "backup-binlogs.sh no envió su heartbeat (BINLOG_HEARTBEAT_URL)"
[[ "$(heartbeats)" == "$hb_daily_before" ]] || fail "los binlogs no deben usar el heartbeat de la copia diaria"
binlog_keys=$(s3_admin aws s3api list-objects-v2 --bucket gesfar-backups --prefix binlogs/ --query 'Contents[].Key' --output text | tr '\t' '\n')
grep -q '^binlogs/[0-9TZ]*/mysql-bin\.[0-9]*\.zst\.age$' <<<"$binlog_keys" || fail "no se subieron binlogs"
backup_run "${P}-state" gesfar-backups backup-binlogs.sh
[[ "$(s3_admin aws s3api list-objects-v2 --bucket gesfar-backups --prefix binlogs/ --query 'length(Contents)' --output text)" \
    == "$(($(wc -l <<<"$binlog_keys") + 1))" ]] || fail "la segunda pasada debería subir solo el binlog nuevo"
binlog_key=$(grep '^binlogs/' <<<"$binlog_keys" | head -n 1)
s3_admin aws s3 cp --only-show-errors "s3://gesfar-backups/${binlog_key}" - >"$WORK/binlog.age"
grep -q 'age-encryption.org/v1' <<<"$(head -c 64 "$WORK/binlog.age")" || fail "el binlog no está cifrado con age"
ok "binlogs cerrados subidos y cifrados; una segunda pasada solo sube el nuevo"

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

step "Un fallo de aws al listar aborta la restauración"
sed 's/^AWS_ACCESS_KEY_ID=.*/AWS_ACCESS_KEY_ID=backup-getonly/' "$WORK/restore.env" >"$WORK/restore-getonly.env"
daily_manifest=$(s3_admin aws s3api list-objects-v2 --bucket gesfar-backups --prefix db/daily/ --query 'Contents[].Key' --output text | tr '\t' '\n' | grep 'manifest' | head -n 1)
if "$ROOT/ops/backup/restore-test.sh" --env-file "$WORK/restore-getonly.env" --identity "$AGE_KEY" --network "$NET" \
    --manifest "$daily_manifest" >/dev/null 2>"$WORK/list.err"; then
    fail "restore-test.sh debería fallar si no puede listar los binlogs"
fi
grep -q 'no se pudo listar' "$WORK/list.err" || fail "el error no dice que falló el listado ($(tail -n 3 "$WORK/list.err"))"
ok "si aws no puede listar, la restauración falla en vez de dar por buena la copia sola"

step "--stop-datetime posterior al último binlog subido"
FUTURE=$(TZ=Europe/Madrid date -d '+1 day' '+%F %T' 2>/dev/null || TZ=Europe/Madrid date -v+1d '+%F %T')
if "$ROOT/ops/backup/restore-test.sh" --env-file "$WORK/restore.env" --identity "$AGE_KEY" --network "$NET" \
    --stop-datetime "$FUTURE" >/dev/null 2>"$WORK/future.err"; then
    fail "restore-test.sh debería fallar si los binlogs no llegan a la hora pedida"
fi
grep -q 'solo llegan hasta' "$WORK/future.err" || fail "el error no explica que faltan binlogs ($(tail -n 3 "$WORK/future.err"))"
ok "una hora de parada que los binlogs no alcanzan se rechaza"

step "Nunca se restaura sobre una base con tablas"
before_rows=$(db_root -e 'SELECT COUNT(*) FROM tenants')
if docker run --rm --network "$NET" --user "$(id -u):$(id -g)" --env-file "$WORK/restore.env" -e HOME=/tmp -e TMPDIR=/tmp \
    -e ALERT_ON_FAILURE=false -v "${AGE_KEY}:/run/secrets/age-identity:ro" -e AGE_IDENTITY_FILE=/run/secrets/age-identity \
    -e TARGET_DB_HOST="$DB" -e TARGET_DB_USER=root -e TARGET_DB_PASSWORD="$ROOT_PW" "$BACKUP_IMAGE" restore-db.sh >/dev/null 2>"$WORK/nonempty.err"; then
    fail "restore-db.sh no debería cargar sobre una base con tablas"
fi
grep -q 'no está vacía' "$WORK/nonempty.err" || fail "el error no explica que la base no está vacía ($(tail -n 3 "$WORK/nonempty.err"))"
[[ "$(db_root -e 'SELECT COUNT(*) FROM tenants')" == "$before_rows" ]] || fail "la base de destino cambió"
ok "restore-db.sh rechaza una base de destino que ya tiene tablas"

step "Hueco en los binlogs (bucket sin Object Lock)"
backup_run "${P}-state2" gesfar-backups-nolock OBJECT_LOCK=false backup-daily.sh
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Hueco 1', NOW(), NOW())"
backup_run "${P}-state2" gesfar-backups-nolock OBJECT_LOCK=false backup-binlogs.sh
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Hueco 2', NOW(), NOW())"
backup_run "${P}-state2" gesfar-backups-nolock OBJECT_LOCK=false backup-binlogs.sh
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Hueco 3', NOW(), NOW())"
backup_run "${P}-state2" gesfar-backups-nolock OBJECT_LOCK=false backup-binlogs.sh
manifest_key=$(s3_admin aws s3api list-objects-v2 --bucket gesfar-backups-nolock --prefix db/daily/ --query 'Contents[].Key' --output text | tr '\t' '\n' | grep 'manifest' | head -n 1)
dump_binlog=$(s3_admin aws s3 cp --only-show-errors "s3://gesfar-backups-nolock/${manifest_key}" - | docker run --rm -i "$BACKUP_IMAGE" jq -r '.binlog.epoch + "/" + .binlog.file')
middle_binlog="${dump_binlog%/*}/mysql-bin.$(printf '%06d' $((10#${dump_binlog##*.} + 1)))"
sed 's/^BACKUP_BUCKET=.*/BACKUP_BUCKET=gesfar-backups-nolock/' "$WORK/restore.env" >"$WORK/restore-nolock.env"
nolock_restore() { # fichero-de-error
    "$ROOT/ops/backup/restore-test.sh" --env-file "$WORK/restore-nolock.env" --identity "$AGE_KEY" --network "$NET" >/dev/null 2>"$1"
}

# Hueco en medio: falta el binlog siguiente al de la copia.
s3_admin aws s3 cp --only-show-errors "s3://gesfar-backups-nolock/binlogs/${middle_binlog}.zst.age" "s3://gesfar-backups-nolock/saved-middle.age" >/dev/null
s3_admin aws s3api delete-object --bucket gesfar-backups-nolock --key "binlogs/${middle_binlog}.zst.age" >/dev/null
if nolock_restore "$WORK/gap-middle.err"; then
    fail "restore-test.sh debería fallar si falta un binlog intermedio"
fi
grep -q 'hueco en los binlogs' "$WORK/gap-middle.err" || fail "el error no explica el hueco ($(tail -n 3 "$WORK/gap-middle.err"))"
s3_admin aws s3 cp --only-show-errors "s3://gesfar-backups-nolock/saved-middle.age" "s3://gesfar-backups-nolock/binlogs/${middle_binlog}.zst.age" >/dev/null

# Falta el primero: el que contiene la posición de la copia.
s3_admin aws s3api delete-object --bucket gesfar-backups-nolock --key "binlogs/${dump_binlog}.zst.age" >/dev/null
if nolock_restore "$WORK/gap.err"; then
    fail "restore-test.sh debería fallar si falta un binlog"
fi
grep -q 'falta el binlog' "$WORK/gap.err" || fail "el error no explica el binlog que falta"
ok "un binlog que falta detiene la restauración"

step "Recuperar un solo cliente (restore-tenant.sh)"
tenant_count() { db_root -e "SELECT COUNT(*) FROM $1 WHERE tenant_id = $2"; }
expected_incidents=$(tenant_count incidents 2)
expected_comments=$(tenant_count incident_comments 2)
expected_shipments=$(tenant_count shipments 2)
expected_items=$(tenant_count shipment_items 2)
[[ "$expected_incidents" -gt 0 && "$expected_shipments" -gt 0 && "$expected_items" -gt 0 ]] || fail "el cliente 2 del seeder debería tener incidencias, albaranes y líneas"
tenant1_before=$(db_root -e "SELECT COUNT(*) FROM incidents WHERE tenant_id = 1")
# Accidente en el cliente 2 después de la última subida de binlogs; el cliente 1 sigue trabajando.
db_root -e "DELETE FROM incidents WHERE tenant_id = 2; DELETE FROM shipments WHERE tenant_id = 2"
db_root -e "INSERT INTO pharmacies (tenant_id, name, created_at, updated_at) VALUES (1, 'Farmacia Posterior', NOW(), NOW())"
[[ "$(tenant_count incidents 2)" == "0" && "$(tenant_count shipment_items 2)" == "0" ]] || fail "el borrado del cliente 2 no se aplicó"
tenant1_pharmacies=$(tenant_count pharmacies 1)
# Permisos cambiados después de la copia: A conserva su usuario pero cambia de rol; B se borra (con sus permisos);
# a P se le quita una farmacia. Solo B debe volver con su rol de entonces.
user_a=$(db_root -e "SELECT model_id FROM model_has_roles WHERE team_id = 2 ORDER BY model_id LIMIT 1")
role_a1=$(db_root -e "SELECT role_id FROM model_has_roles WHERE team_id = 2 AND model_id = $user_a")
role_a2=$(db_root -e "SELECT id FROM roles WHERE team_id = 2 AND id <> $role_a1 ORDER BY id LIMIT 1")
user_b=$(db_root -e "SELECT model_id FROM model_has_roles WHERE team_id = 2 AND model_id <> $user_a ORDER BY model_id LIMIT 1")
role_b=$(db_root -e "SELECT role_id FROM model_has_roles WHERE team_id = 2 AND model_id = $user_b")
pharm_pair=$(db_root -e "SELECT CONCAT(pharmacy_id, ' ', user_id) FROM pharmacy_user WHERE user_id <> $user_b AND pharmacy_id IN (SELECT id FROM pharmacies WHERE tenant_id = 2) ORDER BY user_id LIMIT 1")
[[ -n "$user_a" && -n "$role_a2" && -n "$user_b" && -n "$pharm_pair" ]] || fail "el cliente 2 del seeder no tiene usuarios, roles y farmacias para la prueba de permisos"
pharm_id=${pharm_pair% *}
pharm_user=${pharm_pair#* }
db_root -e "SET FOREIGN_KEY_CHECKS = 0; UPDATE model_has_roles SET role_id = $role_a2 WHERE team_id = 2 AND model_id = $user_a;
    DELETE FROM pharmacy_user WHERE pharmacy_id = $pharm_id AND user_id = $pharm_user;
    DELETE FROM pharmacy_user WHERE user_id = $user_b; DELETE FROM center_user WHERE user_id = $user_b;
    DELETE FROM model_has_roles WHERE team_id = 2 AND model_id = $user_b; DELETE FROM users WHERE id = $user_b"
db_root -e "DELETE FROM center_invitations WHERE token_hash = SHA2('pendiente', 256)"
roles_of() { db_root -e "SELECT IFNULL(GROUP_CONCAT(role_id ORDER BY role_id), '') FROM model_has_roles WHERE team_id = 2 AND model_id = $1"; }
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
[[ "$(db_root -e "SELECT COUNT(*) FROM center_invitations WHERE token_hash = SHA2('pendiente', 256)")" == "0" ]] \
    || fail "se restauró una invitación pendiente borrada después de la copia"
# Permisos: no se devuelven a quien sigue existiendo, sí a quien se recrea.
[[ "$(roles_of "$user_a")" == "$role_a2" ]] || fail "el usuario A debería conservar solo su rol actual ${role_a2} y tiene «$(roles_of "$user_a")»"
[[ "$(db_root -e "SELECT COUNT(*) FROM users WHERE id = $user_b")" == "1" ]] || fail "el usuario borrado B no volvió"
[[ "$(roles_of "$user_b")" == "$role_b" ]] || fail "el usuario B debería volver con su rol de entonces ${role_b} y tiene «$(roles_of "$user_b")»"
[[ "$(db_root -e "SELECT COUNT(*) FROM pharmacy_user WHERE pharmacy_id = $pharm_id AND user_id = $pharm_user")" == "0" ]] \
    || fail "se volvió a dar una farmacia quitada a un usuario que sigue existiendo"
awk -F'\t' '$1 == "model_has_roles" && $5 >= 1 { found = 1 } END { exit !found }' "$WORK/tenant"/report-tenant-2-*.tsv || fail "el informe no cuenta las filas de permisos omitidas"
head -n 7 "$WORK/tenant"/tenant-2-*[0-9].sql | grep -q "^SET FOREIGN_KEY_CHECKS = 0;" || fail "el SQL no empieza con las sentencias esperadas"
grep -q '^COMMIT' "$WORK/tenant"/tenant-2-*[0-9].sql && fail "el SQL extraído no debe llevar COMMIT"
ok "cliente 2 recuperado sin tocar al cliente 1 (que conserva su cambio posterior)"

step "Una fila huérfana deshace toda la inserción"
db_root -e "DELETE FROM incidents WHERE tenant_id = 2"
sql=$(find "$WORK/tenant" -name 'tenant-2-*[0-9].sql' -print -quit)
cp "$sql" "$WORK/tenant/orphan.sql"
printf "INSERT INTO incident_comments (tenant_id, incident_id, user_id, type, created_at, updated_at) VALUES (2, 999999, (SELECT id FROM users WHERE tenant_id = 2 LIMIT 1), 'comment', NOW(), NOW());\n" \
    >>"$WORK/tenant/orphan.sql"
# El SQL termina con la marca de extracción completa: la fila huérfana va antes de ella.
if docker run --rm --network "$NET" --user "$(id -u):$(id -g)" -e HOME=/tmp -e TMPDIR=/tmp -e DB_DATABASE=gesfar \
    -e SOURCE_DB_HOST="$DB" -e SOURCE_DB_USER=root -e SOURCE_DB_PASSWORD="$ROOT_PW" \
    -e TARGET_DB_HOST="$DB" -e TARGET_DB_USER=gesfar_app -e TARGET_DB_PASSWORD="$APP_PW" -v "$WORK/tenant:/out" \
    "$BACKUP_IMAGE" apply-tenant.sh --tenant 2 --sql /out/orphan.sql --out /out >/dev/null 2>"$WORK/orphan.err"; then
    fail "apply-tenant.sh debería fallar con una fila huérfana"
fi
grep -q 'huérfanas en incident_comments.incident_id' "$WORK/orphan.err" || fail "el error no nombra la clave huérfana ($(tail -n 3 "$WORK/orphan.err"))"
[[ "$(tenant_count incidents 2)" == "0" ]] || fail "la transacción no se deshizo"
[[ "$(tenant_count incident_comments 2)" == "0" ]] || fail "la transacción no se deshizo (comentarios)"
ok "SIGNAL por fila huérfana y transacción deshecha"

step "Aplicar por entrada estándar: SQL incompleto rechazado y copia previa cifrada"
# Es lo que ocurre en producción: el SQL llega por SSH a docker run -i, sin copia restaurada ni disco con datos en claro.
apply_stdin() { # fichero-sql fichero-error fichero-recuento [opciones de apply-tenant.sh]
    local file=$1 errors=$2 counts=$3
    shift 3
    docker run --rm -i --network "$NET" --user "$(id -u):$(id -g)" -e HOME=/tmp -e TMPDIR=/tmp -e DB_DATABASE=gesfar \
        -e TARGET_DB_HOST="$DB" -e TARGET_DB_USER=gesfar_app -e TARGET_DB_PASSWORD="$APP_PW" -v "$WORK/tenant:/out" \
        "$BACKUP_IMAGE" apply-tenant.sh --tenant 2 --sql - --copy-counts "/out/$counts" --out /out "$@" <"$file" 2>"$errors"
}
copy_counts=$(find "$WORK/tenant" -name 'tenant-2-*-copia.tsv' -print -quit)
sed '$d' "$sql" >"$WORK/tenant/truncated.sql"
if apply_stdin "$WORK/tenant/truncated.sql" "$WORK/trunc.err" "$(basename "$copy_counts")" --encrypt-to "$RECIPIENT" >/dev/null; then
    fail "un SQL cortado no debería aplicarse"
fi
grep -q 'incompleto' "$WORK/trunc.err" || fail "el error no dice que el SQL está incompleto ($(tail -n 3 "$WORK/trunc.err"))"
[[ "$(tenant_count incidents 2)" == "0" ]] || fail "el SQL incompleto insertó filas"
rm -f "$WORK/tenant"/before-tenant-2-*
apply_stdin "$sql" "$WORK/stdin.err" "$(basename "$copy_counts")" --encrypt-to "$RECIPIENT" >"$WORK/stdin.out" || fail "apply-tenant.sh por entrada estándar falló ($(tail -n 5 "$WORK/stdin.err"))"
[[ "$(tenant_count incidents 2)" == "$expected_incidents" ]] || fail "no se recuperaron las incidencias por entrada estándar"
before_enc=$(find "$WORK/tenant" -name 'before-tenant-2-*.sql.age' -print -quit)
[[ -n "$before_enc" ]] || fail "falta la copia previa cifrada"
grep -q 'age-encryption.org/v1' <<<"$(head -c 64 "$before_enc")" || fail "la copia previa no está cifrada con age"
if grep -aq 'INSERT' "$before_enc"; then fail "la copia previa se puede leer sin la clave"; fi
# Con el usuario del anfitrión, como el resto: la clave es 0600 y en Linux el usuario 999 de la imagen no la lee.
docker run --rm -i --user "$(id -u):$(id -g)" -v "${AGE_KEY}:/k:ro" "$BACKUP_IMAGE" sh -c 'age -d -i /k' <"$before_enc" | grep -q 'extraídas de' \
    || fail "la copia previa no se descifra con la clave privada"
awk -F'\t' 'NR > 1 && $4 + $5 < $2 { bad = 1 } END { exit bad }' "$WORK/stdin.out" || fail "el informe muestra menos filas que la copia"
[[ "$(roles_of "$user_a")" == "$role_a2" ]] || fail "aplicar otra vez devolvió un rol quitado"
# Sin --encrypt-to no se acepta --sql -: la copia previa no puede quedar en claro en el servidor.
if apply_stdin "$sql" "$WORK/noenc.err" "$(basename "$copy_counts")" >/dev/null; then
    fail "--sql - sin --encrypt-to debería rechazarse"
fi
grep -q 'exige --encrypt-to' "$WORK/noenc.err" || fail "el error no pide --encrypt-to ($(tail -n 2 "$WORK/noenc.err"))"
# El recuento se une por nombre de tabla: en otro orden da el mismo informe; con una tabla de menos o de más, se rechaza.
sort -r "$copy_counts" >"$WORK/tenant/counts-reversed.tsv"
apply_stdin "$sql" "$WORK/rev.err" counts-reversed.tsv --encrypt-to "$RECIPIENT" >"$WORK/rev.out" || fail "un recuento en otro orden debería valer ($(tail -n 3 "$WORK/rev.err"))"
[[ "$(awk -F'\t' '$1 == "incidents" { print $2 }' "$WORK/rev.out")" == "$expected_incidents" ]] || fail "el informe une el recuento por posición y no por tabla"
grep -v '^incidents' "$copy_counts" >"$WORK/tenant/counts-missing.tsv"
if apply_stdin "$sql" "$WORK/miss.err" counts-missing.tsv --encrypt-to "$RECIPIENT" >/dev/null; then fail "un recuento sin una tabla debería rechazarse"; fi
grep -q 'una línea' "$WORK/miss.err" || fail "el error no explica el recuento incompleto"
{ cat "$copy_counts"; printf 'zz_otra\t1\n'; } >"$WORK/tenant/counts-extra.tsv"
if apply_stdin "$sql" "$WORK/extra.err" counts-extra.tsv --encrypt-to "$RECIPIENT" >/dev/null; then fail "un recuento con una tabla desconocida debería rechazarse"; fi
ok "el SQL por stdin se aplica entero o nada; la copia previa va cifrada para la clave pública"

step "--restore-all-grants devuelve todos los permisos de la copia"
apply_stdin "$sql" "$WORK/grants.err" "$(basename "$copy_counts")" --encrypt-to "$RECIPIENT" --restore-all-grants >"$WORK/grants.out" \
    || fail "--restore-all-grants falló ($(tail -n 3 "$WORK/grants.err"))"
[[ "$(roles_of "$user_a")" == "$role_a1,$role_a2" || "$(roles_of "$user_a")" == "$role_a2,$role_a1" ]] || fail "con --restore-all-grants el usuario A debería recuperar su rol antiguo («$(roles_of "$user_a")»)"
[[ "$(db_root -e "SELECT COUNT(*) FROM pharmacy_user WHERE pharmacy_id = $pharm_id AND user_id = $pharm_user")" == "1" ]] || fail "con --restore-all-grants debería volver la farmacia quitada"
ok "por defecto no se devuelven permisos a quien existe; con --restore-all-grants sí"

step "Pérdida total del cliente 2: se recupera entero, con su centro de invitación"
db_root -e "DELETE FROM center_invitations WHERE token_hash = SHA2('pendiente', 256)"
counts_of() { # recuento por tabla del cliente 2 en la base de producción de la prueba
    docker run --rm --network "$NET" -e TMPDIR=/tmp -e DB_DATABASE=gesfar -e SOURCE_DB_HOST="$DB" -e SOURCE_DB_USER=root \
        -e SOURCE_DB_PASSWORD="$ROOT_PW" "$BACKUP_IMAGE" extract-tenant.sh --counts --tenant 2
}
# Que el estado previo sea el de la copia: A solo con su rol de entonces.
db_root -e "DELETE FROM model_has_roles WHERE team_id = 2 AND model_id = $user_a AND role_id = $role_a2"
counts_of >"$WORK/all-before.tsv"
(
    # shellcheck source=bin/lib.sh
    source "$ROOT/ops/backup/bin/lib.sh"
    printf 'SET FOREIGN_KEY_CHECKS = 0;\n'
    for ((i = ${#TENANT_TABLES[@]} - 1; i >= 0; i--)); do
        # shellcheck disable=SC2016 # las comillas invertidas son del SQL
        printf 'DELETE FROM `%s` WHERE %s;\n' "${TENANT_TABLES[i]%%|*}" "$(tenant_where "${TENANT_TABLES[i]}" 2)"
    done
) >"$WORK/wipe.sql"
db_root <"$WORK/wipe.sql"
[[ "$(db_root -e "SELECT COUNT(*) FROM tenants WHERE id = 2")" == "0" ]] || fail "no se borró el cliente 2"
"$ROOT/ops/backup/restore-tenant.sh" --tenant 2 --env-file "$WORK/restore.env" --identity "$AGE_KEY" --out "$WORK/tenant-full" \
    --apply --target-env-file "$WORK/target.env" --network "$NET" --yes >/dev/null 2>"$WORK/full.err" \
    || fail "la recuperación completa del cliente 2 falló ($(tail -n 4 "$WORK/full.err"))"
counts_of >"$WORK/all-after.tsv"
diff -u "$WORK/all-before.tsv" "$WORK/all-after.tsv" || fail "el cliente 2 no volvió con las mismas filas"
[[ "$(db_root -e "SELECT COUNT(*) FROM centers c JOIN center_invitations i ON i.id = c.center_invitation_id WHERE c.tenant_id = 2")" == "1" ]] \
    || fail "el centro creado por invitación perdió su invitación"
[[ "$(db_root -e "SELECT COUNT(*) FROM center_invitations WHERE token_hash = SHA2('pendiente', 256)")" == "0" ]] \
    || fail "volvió una invitación pendiente borrada"
[[ "$(db_root -e "SELECT COUNT(*) FROM center_invitations WHERE tenant_id = 2 AND used_at IS NOT NULL")" == "1" ]] || fail "no volvió la invitación usada"
ok "pérdida total recuperada (centro con invitación incluido) y la invitación pendiente borrada no vuelve"

step "--check-schema detecta tablas de cliente nuevas"
check_schema() {
    docker run --rm --network "$NET" -e TMPDIR=/tmp -e DB_DATABASE=gesfar -e SOURCE_DB_HOST="$DB" -e SOURCE_DB_USER=root \
        -e SOURCE_DB_PASSWORD="$ROOT_PW" "$BACKUP_IMAGE" extract-tenant.sh --check-schema
}
check_schema 2>/dev/null || fail "TENANT_TABLES no cubre el esquema actual"
db_root -e "CREATE TABLE zz_tenant_probe (id INT PRIMARY KEY, tenant_id BIGINT UNSIGNED)"
check_schema 2>"$WORK/schema.err" && fail "--check-schema debería fallar con zz_tenant_probe"
grep -q 'zz_tenant_probe' "$WORK/schema.err" || fail "el error no nombra la tabla nueva"
db_root -e "DROP TABLE zz_tenant_probe"
db_root -e "CREATE TABLE zz_child_probe (id INT PRIMARY KEY, pharmacy_id BIGINT UNSIGNED, FOREIGN KEY (pharmacy_id) REFERENCES pharmacies (id))"
check_schema 2>"$WORK/schema.err" && fail "--check-schema debería fallar con un pivote sin tenant_id"
grep -q 'zz_child_probe' "$WORK/schema.err" || fail "el error no nombra el pivote nuevo"
db_root -e "DROP TABLE zz_child_probe"
check_schema 2>/dev/null || fail "TENANT_TABLES debería cubrir el esquema otra vez"
ok "TENANT_TABLES cubre todas las tablas con tenant_id o team_id (y sus pivotes)"

step "Alerta por email cuando falla una copia"
hb_before=$(heartbeats)
if backup_run "${P}-state" gesfar-backups DB_PASSWORD=incorrecta backup-daily.sh >/dev/null 2>&1; then
    fail "la copia debería fallar con una contraseña incorrecta"
fi
subjects=$(docker run --rm --network "$NET" "$BACKUP_IMAGE" curl -fsS "http://${MAIL}:8025/api/v1/messages" | \
    docker run --rm -i "$BACKUP_IMAGE" jq -r '.messages[].Subject')
grep -q '^\[Gesfar prueba\] Fallo en backup-daily$' <<<"$subjects" || fail "no llegó la alerta (asuntos: ${subjects})"
ok "alerta enviada a OPS_ALERT_EMAIL"
[[ "$(heartbeats)" == "$hb_before" ]] || fail "una copia fallida no debe enviar heartbeat"
ok "una copia fallida no envía heartbeat"

mail_subjects() {
    docker run --rm --network "$NET" "$BACKUP_IMAGE" curl -fsS "http://${MAIL}:8025/api/v1/messages?limit=500" | \
        docker run --rm -i "$BACKUP_IMAGE" jq -r '.messages[].Subject'
}
count_subject() { grep -cFx "$1" <<<"$(mail_subjects)" || true; }

step "Falta una variable: también alerta y no hay heartbeat"
n_before=$(count_subject '[Gesfar prueba] Fallo en backup-daily')
hb_before=$(heartbeats)
hb_binlog_before=$(binlog_heartbeats)
if backup_run "${P}-state" "" backup-daily.sh >/dev/null 2>&1; then
    fail "la copia debería fallar sin BACKUP_BUCKET"
fi
n_before_b=$(count_subject '[Gesfar prueba] Fallo en backup-binlogs')
if backup_run "${P}-state" "" backup-binlogs.sh >/dev/null 2>&1; then
    fail "los binlogs deberían fallar sin BACKUP_BUCKET"
fi
[[ "$(count_subject '[Gesfar prueba] Fallo en backup-daily')" == "$((n_before + 1))" ]] || fail "sin alerta de backup-daily por variable ausente"
[[ "$(count_subject '[Gesfar prueba] Fallo en backup-binlogs')" == "$((n_before_b + 1))" ]] || fail "sin alerta de backup-binlogs por variable ausente"
[[ "$(heartbeats)" == "$hb_before" ]] || fail "no debe haber heartbeat con una variable ausente"
[[ "$(binlog_heartbeats)" == "$hb_binlog_before" ]] || fail "no debe haber heartbeat de binlogs con una variable ausente"
ok "una variable ausente alerta (daily y binlogs) y no envía heartbeat"

step "SHOW BINARY LOGS falla: el trabajo de binlogs falla y alerta"
db_root -e "REVOKE BINLOG MONITOR ON *.* FROM 'gesfar_backup'@'%'" || true
db_root -e "REVOKE REPLICATION CLIENT ON *.* FROM 'gesfar_backup'@'%'" 2>/dev/null || true
n_before_b=$(count_subject '[Gesfar prueba] Fallo en backup-binlogs')
if backup_run "${P}-state2" gesfar-backups backup-binlogs.sh >/dev/null 2>&1; then
    fail "backup-binlogs.sh debería fallar si SHOW BINARY LOGS falla"
fi
[[ "$(count_subject '[Gesfar prueba] Fallo en backup-binlogs')" == "$((n_before_b + 1))" ]] || fail "sin alerta cuando falla SHOW BINARY LOGS"
db_root -e "GRANT BINLOG MONITOR ON *.* TO 'gesfar_backup'@'%'"
ok "un fallo de SHOW BINARY LOGS no se confunde con «no hay binlogs»"

step "El servidor renumera los binlogs después del cursor"
backup_run "${P}-state2" gesfar-backups backup-binlogs.sh >/dev/null 2>&1
epoch_a=$(docker run --rm -v "${P}-state2:/s" "$BACKUP_IMAGE" cat /s/binlog-epoch)
db_root -e "RESET MASTER"
for _ in 1 2 3 4 5 6 7 8; do db_root -e "FLUSH BINARY LOGS"; done
n_renum=$(count_subject '[Gesfar prueba] Binlogs renumerados')
sleep 1
backup_run "${P}-state2" gesfar-backups backup-binlogs.sh >/dev/null 2>&1
epoch_b=$(docker run --rm -v "${P}-state2:/s" "$BACKUP_IMAGE" cat /s/binlog-epoch)
[[ "$epoch_a" != "$epoch_b" ]] || fail "la época no cambió tras renumerar"
[[ "$(count_subject '[Gesfar prueba] Binlogs renumerados')" == "$((n_renum + 1))" ]] || fail "sin alerta de binlogs renumerados"
new_series=$(s3_admin aws s3api list-objects-v2 --bucket gesfar-backups --prefix "binlogs/${epoch_b}/" --query 'length(Contents)' --output text)
[[ "$new_series" =~ ^[0-9]+$ && "$new_series" -ge 1 ]] || fail "la serie nueva de binlogs no se subió (${new_series})"
ok "una serie de binlogs renumerada se detecta, alerta y se sube en una época nueva"

printf '\nOK: %d comprobaciones de copias y restauración\n' "$PASSED"
