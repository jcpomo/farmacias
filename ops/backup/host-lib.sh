#!/usr/bin/env bash
# Funciones de los scripts que se ejecutan en el anfitrión (con Docker): MariaDB temporal y ejecución de la imagen de
# copias. Se carga con `source`.
set -Eeuo pipefail

: "${GESFAR_BACKUP_IMAGE:=gesfar-backup:local}"
: "${MARIADB_IMAGE:=mariadb:11.4}"

host_log() {
    printf '%s %s\n' "$(date '+%F %T')" "$*" >&2
}

host_die() {
    host_log "ERROR: $*"
    exit 1
}

random_secret() {
    head -c 1024 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9' | cut -c1-32
}

# Crea (si no se indica) la red y arranca un MariaDB 11.4 vacío sin volumen con nombre ni puerto publicado.
# Deja en TEMP_DB, TEMP_DB_PASSWORD y TEMP_NETWORK lo necesario para conectarse y para cleanup_temp.
start_temp_db() { # red|"" base
    TEMP_DB="gesfar-restore-$(date +%Y%m%d%H%M%S)-$$"
    TEMP_DB_PASSWORD=$(random_secret)
    if [[ -n "$1" ]]; then
        TEMP_NETWORK=$1
        TEMP_NETWORK_CREATED=false
    else
        TEMP_NETWORK="${TEMP_DB}-net"
        docker network create "$TEMP_NETWORK" >/dev/null
        TEMP_NETWORK_CREATED=true
    fi

    docker run -d --name "$TEMP_DB" --network "$TEMP_NETWORK" \
        -e MARIADB_ROOT_PASSWORD="$TEMP_DB_PASSWORD" -e MARIADB_DATABASE="$2" \
        "$MARIADB_IMAGE" --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci >/dev/null

    local attempt
    for attempt in $(seq 1 60); do
        if docker exec "$TEMP_DB" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then
            host_log "MariaDB temporal ${TEMP_DB} listo"
            return 0
        fi
        sleep 2
    done
    host_die "el MariaDB temporal ${TEMP_DB} no arranca (intento ${attempt})"
}

cleanup_temp() {
    if [[ "${KEEP_TEMP:-false}" == "true" && -n "${TEMP_DB:-}" ]]; then
        host_log "se conserva ${TEMP_DB} (red ${TEMP_NETWORK}). Para entrar: docker exec -it ${TEMP_DB} mariadb -uroot -p\"\$(docker exec ${TEMP_DB} printenv MARIADB_ROOT_PASSWORD)\""
        host_log "para borrarlo: docker rm -f -v ${TEMP_DB}$([[ "${TEMP_NETWORK_CREATED:-false}" == "true" ]] && printf ' && docker network rm %s' "$TEMP_NETWORK")"
        return 0
    fi
    [[ -n "${TEMP_DB:-}" ]] && docker rm -f -v "$TEMP_DB" >/dev/null 2>&1 || true
    if [[ "${TEMP_NETWORK_CREATED:-false}" == "true" ]]; then
        docker network rm "$TEMP_NETWORK" >/dev/null 2>&1 || true
    fi
}

# Ejecuta un script de la imagen de copias con el usuario del anfitrión (lee la identidad y escribe en --out sin
# problemas de permisos), en la red del MariaDB temporal y con el MariaDB temporal como TARGET y SOURCE.
run_job() { # env-file identidad|"" directorio|"" script args...
    local env_file=$1 identity=$2 out=$3
    shift 3
    local args=(--rm --network "$TEMP_NETWORK" --user "$(id -u):$(id -g)" -e HOME=/tmp -e TMPDIR=/tmp -e ALERT_ON_FAILURE=false
        --env-file "$env_file"
        -e TARGET_DB_HOST="$TEMP_DB" -e TARGET_DB_USER=root -e TARGET_DB_PASSWORD="$TEMP_DB_PASSWORD"
        -e SOURCE_DB_HOST="$TEMP_DB" -e SOURCE_DB_USER=root -e SOURCE_DB_PASSWORD="$TEMP_DB_PASSWORD")
    if [[ -n "$identity" ]]; then
        args+=(-v "${identity}:/run/secrets/age-identity:ro" -e AGE_IDENTITY_FILE=/run/secrets/age-identity)
    fi
    if [[ -n "$out" ]]; then
        args+=(-v "${out}:/out")
    fi
    docker run "${args[@]}" "$GESFAR_BACKUP_IMAGE" "$@"
}
