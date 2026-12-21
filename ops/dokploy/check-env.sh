#!/usr/bin/env bash
# Comprueba los compose de Dokploy (spec del hito 7, §3.1) sin desplegar nada:
#   - `docker compose config` es válido con la plantilla de variables de cada entorno;
#   - la API (api, worker, scheduler y migrate) recibe todas las variables de api/.env.example, salvo las de IGNORED y
#     las que pone la imagen (IMAGE_PROVIDED), que ningún servicio debe recibir del compose;
#   - solo `api` está en la red de Traefik y ningún servicio publica puertos;
#   - api, worker y scheduler no reciben las contraseñas de root ni de migración de MariaDB; migrate no recibe la de root
#     (su contraseña de migración va como DB_PASSWORD, que es legítima), y backup no recibe ninguna identidad (clave privada) de age, solo el destinatario;
#   - producción tiene el servicio backup y staging solo con el perfil `copias`;
#   - todos los servicios llegan a MariaDB por su alias único `gesfar-mariadb` en la red interna (en dokploy-network,
#     compartida con otros proyectos, puede haber otro servicio `mariadb`), y backup recibe BINLOG_HEARTBEAT_URL.
# Uso: ops/dokploy/check-env.sh
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)

# Variables de api/.env.example que no se usan en los contenedores de Dokploy.
IGNORED=(PHP_CLI_SERVER_WORKERS MEMCACHED_HOST REDIS_CLIENT REDIS_HOST REDIS_PASSWORD REDIS_PORT
    SESSION_ENCRYPT SESSION_PATH SESSION_DOMAIN SUPERADMIN_EMAIL SUPERADMIN_NAME SUPERADMIN_PASSWORD)

# Variables de api/.env.example que pone la imagen (api/Dockerfile) y que el compose NO debe declarar: lo pisaría.
#   APP_RELEASE: SHA del commit (ARG GIT_SHA), la versión de los avisos de errores (hito 8, §4.1).
IMAGE_PROVIDED=(APP_RELEASE)

failures=0
fail() {
    printf 'FALLO: %s\n' "$*" >&2
    failures=$((failures + 1))
}

mapfile_compat() { # lee líneas de stdin en el array global LINES_READ (bash 3.2 no tiene mapfile)
    LINES_READ=()
    local line
    while IFS= read -r line; do
        LINES_READ+=("$line")
    done
}

mapfile_compat < <(grep -E '^[A-Z][A-Z0-9_]*=' "$ROOT/api/.env.example" | cut -d= -f1 | sort -u)
expected=("${LINES_READ[@]}")

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

check() { # salida compose plantilla perfil extra-ignoradas...
    local output=$1 compose=$2 example=$3 profile=$4
    shift 4
    local json
    if ! json=$(COMPOSE_PROFILES=$profile docker compose --env-file "$HERE/$example" -f "$HERE/$compose" config --format json); then
        fail "${compose}: docker compose config no es válido"
        echo '{"services": {}}' >"$output"
        return
    fi

    local service key skip ignored
    for service in api worker scheduler migrate; do
        for key in "${expected[@]}"; do
            skip=false
            for ignored in "${IGNORED[@]}" "${IMAGE_PROVIDED[@]}" "$@"; do
                [[ "$key" == "$ignored" ]] && skip=true
            done
            [[ "$skip" == true ]] && continue
            jq -e --arg s "$service" --arg k "$key" '.services[$s].environment | has($k)' <<<"$json" >/dev/null \
                || fail "${compose}: ${service} no recibe ${key} (está en api/.env.example)"
        done
    done

    for key in "${IMAGE_PROVIDED[@]}"; do
        jq -e --arg k "$key" '[.services[] | .environment // {} | has($k)] | any' <<<"$json" >/dev/null \
            && fail "${compose}: ${key} la pone la imagen; el compose no debe declararla"
    done

    [[ "$(jq -r '[.services | to_entries[] | select(.value.networks | has("dokploy-network")) | .key] | join(",")' <<<"$json")" == "api" ]] \
        || fail "${compose}: solo api debe estar en dokploy-network"
    [[ "$(jq -r '[.services[] | select(.ports != null)] | length' <<<"$json")" == "0" ]] \
        || fail "${compose}: ningún servicio debe publicar puertos"
    local leaked
    leaked=$(leaks_app <<<"$json")
    [[ -z "$leaked" ]] || fail "${compose}: reciben contraseñas de MariaDB que no les corresponden: ${leaked}"
    leaked=$(leaks_backup <<<"$json")
    [[ -z "$leaked" ]] || fail "${compose}: backup recibe una identidad de age: ${leaked}"
    local hosts
    hosts=$(db_hosts <<<"$json")
    [[ -z "$hosts" ]] || fail "${compose}: DB_HOST debe ser ${DB_ALIAS}: ${hosts}"
    jq -e --arg a "$DB_ALIAS" '.services.mariadb.networks.internal.aliases // [] | index($a) != null' <<<"$json" >/dev/null \
        || fail "${compose}: mariadb debe tener el alias ${DB_ALIAS} en la red interna"
    if jq -e '.services | has("backup")' <<<"$json" >/dev/null; then
        jq -e '.services.backup.environment | has("BINLOG_HEARTBEAT_URL")' <<<"$json" >/dev/null \
            || fail "${compose}: backup no recibe BINLOG_HEARTBEAT_URL"
    fi
    printf '%s\n' "$json" >"$output"
}

# Alias de MariaDB en la red interna: único aunque `api` también esté en dokploy-network.
DB_ALIAS=gesfar-mariadb
db_hosts() { # servicios con DB_HOST distinto del alias
    jq -r --arg a "$DB_ALIAS" '[.services | to_entries[] | select(.value.environment.DB_HOST? != null and .value.environment.DB_HOST != $a)
        | .key + "=" + .value.environment.DB_HOST] | join(" ")'
}

# Variables que un servicio no debe recibir (claves del entorno resuelto, en JSON por stdin).
leaks_app() { # api, worker, scheduler y migrate: contraseña de root; y la de migración, salvo en migrate
    jq -r '[.services | to_entries[] | select(.key | IN("api", "worker", "scheduler", "migrate")) | .key as $s | .value.environment // {} | keys[]
        | select(. == "DB_ROOT_PASSWORD" or . == "MARIADB_ROOT_PASSWORD"
            or ($s != "migrate" and (. == "DB_MIGRATE_PASSWORD" or . == "GESFAR_MIGRATE_PASSWORD")))
        | $s + ":" + .] | join(" ")'
}
leaks_backup() { # backup: identidad o clave privada de age (AGE_RECIPIENT es la clave pública y sí se permite)
    jq -r '[.services.backup.environment // {} | keys[] | select(test("IDENTITY|PRIVATE|SECRET_KEY|AGE_KEY"; "i"))] | join(" ")'
}

has_backup() { jq -r '.services | has("backup")' "$1"; }

check "$WORK/production.json" compose.production.yml production.env.example "" STAGING_DEMO_PASSWORD
[[ "$(has_backup "$WORK/production.json")" == "true" ]] || fail "producción debe tener el servicio backup"

check "$WORK/staging.json" compose.staging.yml staging.env.example ""
[[ "$(has_backup "$WORK/staging.json")" == "false" ]] || fail "staging no debe arrancar backup sin el perfil copias"

check "$WORK/staging-copias.json" compose.staging.yml staging.env.example copias
[[ "$(has_backup "$WORK/staging-copias.json")" == "true" ]] || fail "con COMPOSE_PROFILES=copias, staging debe tener backup"

# Prueba negativa: las comprobaciones de fugas detectan un compose que las tiene.
bad=$(jq '.services.worker.environment.DB_ROOT_PASSWORD = "x" | .services.backup.environment.AGE_IDENTITY = "x"' "$WORK/production.json")
[[ -n "$(leaks_app <<<"$bad")" ]] || fail "prueba negativa: no se detecta DB_ROOT_PASSWORD en worker"
leaks_migrate=$(jq '.services.migrate.environment.DB_ROOT_PASSWORD = "x"' "$WORK/production.json")
[[ "$(leaks_app <<<"$leaks_migrate")" == "migrate:DB_ROOT_PASSWORD" ]] || fail "prueba negativa: no se detecta DB_ROOT_PASSWORD en migrate"
[[ -n "$(leaks_backup <<<"$bad")" ]] || fail "prueba negativa: no se detecta AGE_IDENTITY en backup"
[[ -z "$(leaks_app <<<"$(cat "$WORK/production.json")")" ]] || fail "prueba negativa: falso positivo en producción"
[[ "$(db_hosts <<<"$(jq '.services.worker.environment.DB_HOST = "mariadb"' "$WORK/production.json")")" == "worker=mariadb" ]] \
    || fail "prueba negativa: no se detecta DB_HOST=mariadb en worker"

if ((failures > 0)); then
    printf '%d comprobaciones fallidas\n' "$failures" >&2
    exit 1
fi
echo "OK: compose de producción y staging"
