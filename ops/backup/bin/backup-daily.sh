#!/usr/bin/env bash
# Copia diaria (spec del hito 7, §5.1): mariadb-dump → zstd → age → s3://BACKUP_BUCKET/db/daily/ con su manifiesto.
# Los domingos también en weekly/ y el día 1 también en monthly/, cada una con su retención (Object Lock).
SCRIPT_NAME=backup-daily
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

# start_work primero: si falta una variable, el script también alerta por email.
start_work
require_env DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD BACKUP_BUCKET AGE_RECIPIENT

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
