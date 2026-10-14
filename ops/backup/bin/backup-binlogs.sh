#!/usr/bin/env bash
# Cada 15 minutos (spec del hito 7, §5.1): FLUSH BINARY LOGS y subida cifrada de los binlogs cerrados que aún no se
# han subido a s3://BACKUP_BUCKET/binlogs/<época>/. Lleva la cuenta en STATE_DIR (el usuario de S3 no puede listar).
SCRIPT_NAME=backup-binlogs
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

# start_work primero: si falta una variable, el script también alerta por email.
start_work
require_env DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD BACKUP_BUCKET AGE_RECIPIENT
: "${BINLOG_DIR:=/var/lib/mysql}"

exec 9>"$STATE_DIR/backup-binlogs.lock"
if ! flock -n 9; then
    log "otra subida de binlogs sigue en curso; se salta esta"
    exit 0
fi

defaults="$WORK_DIR/client.cnf"
write_defaults "$defaults" "$DB_HOST" "${DB_PORT:-3306}" "$DB_USERNAME" "$DB_PASSWORD"

mariadb --defaults-extra-file="$defaults" --batch --skip-column-names -e 'FLUSH BINARY LOGS'
# Primero a una variable: un fallo de SHOW BINARY LOGS (permisos, conexión cortada) aborta por `set -e` y alerta,
# en vez de leerse como «no hay binlogs».
logs_output=$(mariadb --defaults-extra-file="$defaults" --batch --skip-column-names -e 'SHOW BINARY LOGS')
[[ -n "$logs_output" ]] || die "SHOW BINARY LOGS no devolvió ningún binlog (¿binlogs desactivados?)"
mapfile -t binlogs < <(cut -f1 <<<"$logs_output")
((${#binlogs[@]} >= 2)) || {
    log "no hay binlogs cerrados"
    exit 0
}

uploaded="$STATE_DIR/binlogs-uploaded"
cursor="$STATE_DIR/binlog-cursor" # «nombre tamaño» del último binlog subido: los cerrados no cambian de tamaño
touch "$uploaded"
last_uploaded=""
last_size=""
if [[ -s "$cursor" ]]; then
    read -r last_uploaded last_size <"$cursor"
fi
current_last=${binlogs[-1]}

# Los nombres llevan el índice con ceros a la izquierda: se comparan como texto. La serie se considera renumerada
# (volumen nuevo, RESET MASTER, restauración) si el último subido es posterior al actual, si sigue en el servidor con
# otro tamaño (es un fichero nuevo con el mismo nombre) o si falta estando dentro del rango que aún existe.
renumbered=false
if [[ -n "$last_uploaded" ]]; then
    if [[ "$last_uploaded" > "$current_last" ]]; then
        renumbered=true
    elif printf '%s\n' "${binlogs[@]}" | grep -qxF "$last_uploaded"; then
        current_size=$(stat -c %s "$BINLOG_DIR/$last_uploaded") || die "no se puede leer el tamaño de ${BINLOG_DIR}/${last_uploaded}"
        if [[ "$current_size" != "$last_size" ]]; then
            renumbered=true
        fi
    elif [[ ! "$last_uploaded" < "${binlogs[0]}" ]]; then
        renumbered=true
    fi
fi
if [[ "$renumbered" == "true" ]]; then
    date -u +%Y%m%dT%H%M%SZ >"$STATE_DIR/binlog-epoch"
    : >"$uploaded"
    rm -f "$cursor"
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
    echo "$name $(stat -c %s "$BINLOG_DIR/$name")" >"$cursor"
    rm -f "$encrypted"
    count=$((count + 1))
done

# Olvida los binlogs que MariaDB ya ha borrado (expire_logs_days) para que la lista no crezca sin fin.
grep -xF -f <(printf '%s\n' "${binlogs[@]}") "$uploaded" >"$WORK_DIR/uploaded" || true
cp "$WORK_DIR/uploaded" "$uploaded"

# Segundo heartbeat (opcional): un contenedor `backup` caído se nota en ~1 h, no a las 26 h de la copia diaria.
heartbeat "${BINLOG_HEARTBEAT_URL:-}"
log "binlogs subidos: ${count} (época ${epoch})"
