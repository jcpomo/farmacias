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

# Un fallo de aws (credenciales, red, permisos) aborta: nunca se lee como «no hay objetos».
list_keys() { # prefijo
    local out
    out=$(aws s3api list-objects-v2 --bucket "$BACKUP_BUCKET" --prefix "$1" --query 'Contents[].Key' --output text) \
        || die "no se pudo listar s3://${BACKUP_BUCKET}/${1}"
    tr '\t' '\n' <<<"$out" | { grep -v '^None$' || true; } | sort -V
}

# Guardia: nunca se carga nada en una base que ya tiene tablas (p. ej. la de producción por error).
existing=$(mariadb --defaults-extra-file="$target" --batch --skip-column-names \
    -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '${DB_DATABASE//\'/}'") \
    || die "no se puede consultar la base de destino ${TARGET_DB_HOST}"
[[ "$existing" == "0" ]] || die "la base de destino ${TARGET_DB_HOST}/${DB_DATABASE} no está vacía (${existing} tablas): solo se restaura en un MariaDB temporal vacío"

if [[ -z "$manifest_key" ]]; then
    limit=""
    if [[ -n "$stop_datetime" ]]; then
        # db/daily/2026-10-14_033000.manifest.json → 2026-10-14_033000, comparable con la hora de parada.
        limit="${stop_datetime:0:10}_${stop_datetime:11:2}${stop_datetime:14:2}${stop_datetime:17:2}"
    fi
    daily_keys=$(list_keys db/daily/)
    manifest_key=$(grep '\.manifest\.json$' <<<"$daily_keys" \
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

replayed=0
last_binlog="-"
files=()
if [[ "$with_binlogs" == "true" ]]; then
    all_keys=$(list_keys "binlogs/${epoch}/")
    keys=()
    while IFS= read -r key; do
        [[ "$key" == *.zst.age ]] && keys+=("$key")
    done <<<"$all_keys"

    newer=$(list_keys "binlogs/" | cut -d/ -f2 | sort -u | awk -v e="$epoch" '$0 > e' | tr '\n' ' ')
    if [[ -n "${newer// /}" ]]; then
        log "AVISO: hay binlogs de épocas posteriores (${newer}) que NO se aplican: la copia es de la época ${epoch}"
    fi

    expected_index=""
    for key in ${keys[@]+"${keys[@]}"}; do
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

    if [[ -n "$stop_datetime" ]]; then
        ((${#files[@]} > 0)) || die "no hay binlogs subidos desde ${first_binlog}: no se puede llegar a ${stop_datetime}"
        # Hora del último evento del último binlog («#261014 15:42:31 server id …», hora local del contenedor).
        last_event=$(mariadb-binlog "${files[${#files[@]}-1]}" 2>/dev/null \
            | awk '/^#[0-9]{6} +[0-9]+:[0-9]+:[0-9]+ +server id/ { t = $1 " " $2 } END { print t }')
        [[ -n "$last_event" ]] || die "no se pudo leer la hora del último evento de ${last_binlog}"
        read -r ymd hms <<<"${last_event#\#}"
        last_stamp="20${ymd}${hms//:/}"
        wanted_stamp="${stop_datetime:0:4}${stop_datetime:5:2}${stop_datetime:8:2}${stop_datetime:11:2}${stop_datetime:14:2}${stop_datetime:17:2}"
        ((10#$last_stamp >= 10#$wanted_stamp)) \
            || die "los binlogs subidos solo llegan hasta ${last_event#\#} (${last_binlog}), antes de ${stop_datetime}: faltan los últimos (ejecuta backup-binlogs.sh en el servidor)"
    elif ((${#files[@]} == 0)); then
        log "AVISO: no hay binlogs subidos desde ${first_binlog}: solo se restaura el volcado"
    fi
fi

log "cargando el volcado en ${TARGET_DB_HOST}/${DB_DATABASE}"
age -d -i "$AGE_IDENTITY_FILE" "$dump" | zstd --quiet -dc | mariadb --defaults-extra-file="$target" "$DB_DATABASE"
rm -f "$dump"

if ((${#files[@]} > 0)); then
    args=(--database="$DB_DATABASE" --start-position="$start_position")
    if [[ -n "$stop_datetime" ]]; then
        args+=(--stop-datetime="$stop_datetime")
    fi
    log "aplicando ${#files[@]} binlogs (${first_binlog}:${start_position} → ${last_binlog})${stop_datetime:+ hasta ${stop_datetime}}"
    mariadb-binlog "${args[@]}" "${files[@]}" | mariadb --defaults-extra-file="$target" "$DB_DATABASE"
    replayed=${#files[@]}
fi

printf 'manifest=%s\nbinlogs=%s\nlast_binlog=%s\nstop_datetime=%s\n' "$manifest_key" "$replayed" "$last_binlog" "${stop_datetime:--}"
