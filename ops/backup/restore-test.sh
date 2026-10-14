#!/usr/bin/env bash
# Prueba de restauración (runbook docs/superpowers/runbooks/restauracion-prueba.md): descarga la última copia diaria y
# sus binlogs, los carga en un MariaDB temporal, comprueba tablas y recuentos, lo destruye y registra el resultado.
#
#   ops/backup/restore-test.sh --env-file restore.env --identity age-identity.txt \
#       [--stop-datetime 'YYYY-MM-DD HH:MM:SS'] [--manifest clave] [--network red] [--report informe.tsv] [--record registro.md] [--keep]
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
manifest=""
network=""
report=""
record=""
export KEEP_TEMP=false
while (($#)); do
    case $1 in
        --env-file) env_file=$2; shift 2 ;;
        --identity) identity=$2; shift 2 ;;
        --stop-datetime) stop_datetime=$2; shift 2 ;;
        --manifest) manifest=$2; shift 2 ;;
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
if [[ -n "$manifest" ]]; then
    restore_args+=(--manifest "$manifest")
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
