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
