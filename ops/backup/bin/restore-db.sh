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
