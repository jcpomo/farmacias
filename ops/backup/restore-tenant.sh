#!/usr/bin/env bash
# Recuperar los datos de un solo cliente (runbook docs/superpowers/runbooks/recuperar-cliente.md): restaura la copia en
# un MariaDB temporal, extrae solo las filas del cliente (en orden de claves ajenas) y, con --apply, inserta en la base
# de destino las que faltan, sin tocar a los demás clientes.
#
#   ops/backup/restore-tenant.sh --tenant ID --env-file restore.env --identity age-identity.txt --out DIR \
#       [--stop-datetime 'YYYY-MM-DD HH:MM:SS'] \
#       [--apply --target-env-file destino.env --network red-de-la-base [--yes] [--restore-all-grants]] [--keep]
#
# Se ejecuta en la máquina de restauración (donde está la clave privada de age), nunca en el servidor de producción.
# Sin --apply deja en DIR el SQL (datos de clientes en claro: borrarlo al terminar) y el recuento de la copia; para
# aplicarlo en el servidor sin dejar el SQL en su disco, ver «Aplicar en producción» del runbook.
# destino.env: TARGET_DB_HOST, TARGET_DB_PORT, TARGET_DB_USER, TARGET_DB_PASSWORD (el usuario gesfar_app basta).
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
all_grants=false
export KEEP_TEMP=false
while (($#)); do
    case $1 in
        --tenant) tenant=${2:-}; shift 2 ;;
        --env-file) env_file=${2:-}; shift 2 ;;
        --identity) identity=${2:-}; shift 2 ;;
        --out) out=${2:-}; shift 2 ;;
        --stop-datetime) stop_datetime=${2:-}; shift 2 ;;
        --apply) apply=true; shift ;;
        --target-env-file) target_env=${2:-}; shift 2 ;;
        --network) network=${2:-}; shift 2 ;;
        --yes) assume_yes=true; shift ;;
        --restore-all-grants) all_grants=true; shift ;;
        --keep) export KEEP_TEMP=true; shift ;;
        *) host_die "opción desconocida: $1" ;;
    esac
done
[[ "$tenant" =~ ^[0-9]+$ ]] || host_die "--tenant debe ser el id numérico del cliente"
[[ -r "$env_file" ]] || host_die "falta --env-file"
[[ -r "$identity" ]] || host_die "falta --identity"
[[ -n "$out" ]] || host_die "falta --out (directorio para el SQL y el informe)"
umask 077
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
# Con --allow-missing: una copia anterior a una migración puede no tener alguna tabla; lo que sí falla es una tabla
# de cliente que TENANT_TABLES no conozca.
run_job "$env_file" "" "" extract-tenant.sh --check-schema --allow-missing

stamp=$(date +%Y%m%d-%H%M%S)
sql="tenant-${tenant}-${stamp}.sql"
counts="tenant-${tenant}-${stamp}-copia.tsv"
if ! run_job "$env_file" "" "" extract-tenant.sh --tenant "$tenant" >"$out/$sql"; then
    rm -f "$out/$sql"
    host_die "no se pudo extraer el cliente ${tenant}"
fi
run_job "$env_file" "" "" extract-tenant.sh --counts --tenant "$tenant" >"$out/$counts"
host_log "SQL del cliente ${tenant} en ${out}/${sql} (datos en claro: borrarlo al terminar)"
cat "$out/$counts"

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

apply_args=()
if [[ "$all_grants" == "true" ]]; then
    host_log "AVISO: --restore-all-grants vuelve a insertar TODOS los permisos de acceso de la copia, también los que se quitaron a propósito después"
    apply_args+=(--restore-all-grants)
fi

# El destino sale de --target-env-file; el recuento de la copia, del MariaDB temporal (sigue vivo hasta salir).
docker run --rm --network "$TEMP_NETWORK" --user "$(id -u):$(id -g)" -e HOME=/tmp -e TMPDIR=/tmp -e ALERT_ON_FAILURE=false \
    -e DB_DATABASE="$database" \
    -e SOURCE_DB_HOST="$TEMP_DB" -e SOURCE_DB_USER=root -e SOURCE_DB_PASSWORD="$TEMP_DB_PASSWORD" \
    --env-file "$target_env" \
    -v "${out}:/out" \
    "$GESFAR_BACKUP_IMAGE" apply-tenant.sh --tenant "$tenant" --sql "/out/${sql}" --out /out ${apply_args[@]+"${apply_args[@]}"}
