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
#     compartida con otros proyectos, puede haber otro servicio `mariadb`), y backup recibe BINLOG_HEARTBEAT_URL;
#   - los compose de la web (gestor/, hito 8, §4.3) tienen solo `web`, en dokploy-network y sin puertos, que recibe
#     exactamente WEB_VARS (y falla sin API_URL ni INTERNAL_PROXY_SECRET), ninguna credencial de la API ni APP_RELEASE
#     (la pone la imagen); INTERNAL_PROXY_SECRET es el único secreto que comparten la API y la web;
#   - las URL de las cuatro plantillas (APP_URL, FRONT_URL, API_URL, NEXTAUTH_URL) salen de GESFAR_DOMAIN;
#   - ningún compose lleva `name:`.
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

requires_var() { # compose plantilla variable: `docker compose config` debe fallar sin ella (`${VAR:?}`)
    local compose=$1 example=$2 var=$3
    grep -v "^${var}=" "$HERE/$example" >"$WORK/sin-variable.env" || true
    # `env -u`: una variable exportada en el shell de quien ejecuta pisaría --env-file.
    if env -u "$var" docker compose --env-file "$WORK/sin-variable.env" -f "$HERE/$compose" config >/dev/null 2>&1; then
        fail "${compose}: docker compose config no falla sin ${var}"
    fi
}

check "$WORK/production.json" compose.production.yml production.env.example "" STAGING_DEMO_PASSWORD
[[ "$(has_backup "$WORK/production.json")" == "true" ]] || fail "producción debe tener el servicio backup"

check "$WORK/staging.json" compose.staging.yml staging.env.example ""
[[ "$(has_backup "$WORK/staging.json")" == "false" ]] || fail "staging no debe arrancar backup sin el perfil copias"

check "$WORK/staging-copias.json" compose.staging.yml staging.env.example copias
[[ "$(has_backup "$WORK/staging-copias.json")" == "true" ]] || fail "con COMPOSE_PROFILES=copias, staging debe tener backup"

# Sin INTERNAL_PROXY_SECRET, los limitadores por IP del login contarían a todos como el contenedor web.
requires_var compose.production.yml production.env.example INTERNAL_PROXY_SECRET
requires_var compose.staging.yml staging.env.example INTERNAL_PROXY_SECRET

# Prueba negativa: las comprobaciones de fugas detectan un compose que las tiene.
bad=$(jq '.services.worker.environment.DB_ROOT_PASSWORD = "x" | .services.backup.environment.AGE_IDENTITY = "x"' "$WORK/production.json")
[[ -n "$(leaks_app <<<"$bad")" ]] || fail "prueba negativa: no se detecta DB_ROOT_PASSWORD en worker"
leaks_migrate=$(jq '.services.migrate.environment.DB_ROOT_PASSWORD = "x"' "$WORK/production.json")
[[ "$(leaks_app <<<"$leaks_migrate")" == "migrate:DB_ROOT_PASSWORD" ]] || fail "prueba negativa: no se detecta DB_ROOT_PASSWORD en migrate"
[[ -n "$(leaks_backup <<<"$bad")" ]] || fail "prueba negativa: no se detecta AGE_IDENTITY en backup"
[[ -z "$(leaks_app <<<"$(cat "$WORK/production.json")")" ]] || fail "prueba negativa: falso positivo en producción"
[[ "$(db_hosts <<<"$(jq '.services.worker.environment.DB_HOST = "mariadb"' "$WORK/production.json")")" == "worker=mariadb" ]] \
    || fail "prueba negativa: no se detecta DB_HOST=mariadb en worker"

# Web («gestor», hito 8, §4.3): un solo servicio `web` que recibe exactamente WEB_VARS (APP_RELEASE la pone la imagen)
# y ninguna credencial de la API.
WEB_VARS=(API_URL NEXTAUTH_URL NEXTAUTH_SECRET TURNSTILE_SITE_KEY INTERNAL_PROXY_SECRET FILES_ORIGIN)

leaks_web() { # variables de la API (o con aspecto de credencial) que recibe algún servicio de gestor
    jq -r '[.services | to_entries[] | .key as $s | .value.environment // {} | keys[]
        | select(test("^(DB_|AWS_|STRIPE_|MAIL_|EXPORTS?_|BACKUP_|MARIADB_|GESFAR_)") or test("PASSWORD|IDENTITY|PRIVATE")
            or . == "APP_KEY" or . == "APP_PREVIOUS_KEYS" or . == "TURNSTILE_SECRET_KEY")
        | $s + ":" + .] | join(" ")'
}

check_gestor() { # salida compose plantilla
    local output=$1 compose=$2 example=$3
    local json
    if ! json=$(docker compose --env-file "$HERE/gestor/$example" -f "$HERE/gestor/$compose" config --format json); then
        fail "gestor/${compose}: docker compose config no es válido"
        echo '{"services": {}}' >"$output"
        return
    fi

    [[ "$(jq -r '.services | keys | join(",")' <<<"$json")" == "web" ]] \
        || fail "gestor/${compose}: debe tener un solo servicio, web"
    local key
    for key in "${WEB_VARS[@]}"; do
        jq -e --arg k "$key" '.services.web.environment // {} | has($k)' <<<"$json" >/dev/null \
            || fail "gestor/${compose}: web no recibe ${key}"
    done
    local extra
    extra=$(jq -r --argjson allowed "$(printf '%s\n' "${WEB_VARS[@]}" | jq -R . | jq -s .)" \
        '[.services.web.environment // {} | keys[] | select(. as $k | $allowed | index($k) | not)] | join(" ")' <<<"$json")
    [[ -z "$extra" ]] || fail "gestor/${compose}: web recibe variables que no le corresponden: ${extra}"
    local leaked
    leaked=$(leaks_web <<<"$json")
    [[ -z "$leaked" ]] || fail "gestor/${compose}: reciben credenciales de la API: ${leaked}"
    for key in "${IMAGE_PROVIDED[@]}"; do
        jq -e --arg k "$key" '[.services[] | .environment // {} | has($k)] | any' <<<"$json" >/dev/null \
            && fail "gestor/${compose}: ${key} la pone la imagen; el compose no debe declararla"
    done
    jq -e '.services.web.networks // {} | has("dokploy-network")' <<<"$json" >/dev/null \
        || fail "gestor/${compose}: web debe estar en dokploy-network"
    [[ "$(jq -r '[.services[] | select(.ports != null)] | length' <<<"$json")" == "0" ]] \
        || fail "gestor/${compose}: ningún servicio debe publicar puertos"
    [[ "$(jq -r '.services.web.image' <<<"$json")" == */gesfar-web:* ]] \
        || fail "gestor/${compose}: web debe usar la imagen gesfar-web"
    # Sin API_URL o sin INTERNAL_PROXY_SECRET (o vacías), `${…:?}` hace fallar la configuración: el contenedor nunca
    # arranca sin ellas. `env -u`: una variable exportada en el shell de quien ejecuta pisaría --env-file.
    requires_var "gestor/$compose" "gestor/$example" API_URL
    requires_var "gestor/$compose" "gestor/$example" INTERNAL_PROXY_SECRET
    printf '%s\n' "$json" >"$output"
}

check_gestor "$WORK/gestor-production.json" compose.production.yml production.env.example
check_gestor "$WORK/gestor-staging.json" compose.staging.yml staging.env.example

# Prueba negativa: se detectan credenciales de la API en la web.
[[ "$(leaks_web <<<"$(jq '.services.web.environment.DB_PASSWORD = "x" | .services.web.environment.STRIPE_SECRET = "x"' \
    "$WORK/gestor-production.json")")" == "web:DB_PASSWORD web:STRIPE_SECRET" ]] \
    || fail "prueba negativa: no se detectan DB_PASSWORD ni STRIPE_SECRET en web"
[[ -n "$(leaks_web <<<"$(jq '.services.web.environment.TURNSTILE_SECRET_KEY = "x"' "$WORK/gestor-production.json")")" ]] \
    || fail "prueba negativa: no se detecta TURNSTILE_SECRET_KEY en web"
[[ -z "$(leaks_web <<<"$(cat "$WORK/gestor-production.json")")" ]] || fail "prueba negativa: falso positivo en gestor"

# Las URL de las cuatro plantillas salen de GESFAR_DOMAIN: cambiar de dominio es cambiar esa línea.
domain_urls() { # compose plantilla servicio variable=valor-esperado...
    local compose=$1 example=$2 service=$3
    shift 3
    sed 's/^GESFAR_DOMAIN=.*/GESFAR_DOMAIN=ejemplo.test/' "$HERE/$example" >"$WORK/dominio.env"
    local json pair
    json=$(env -u GESFAR_DOMAIN docker compose --env-file "$WORK/dominio.env" -f "$HERE/$compose" config --format json) || {
        fail "${compose}: docker compose config no es válido con GESFAR_DOMAIN"
        return
    }
    for pair in "$@"; do
        [[ "$(jq -r --arg s "$service" --arg k "${pair%%=*}" '.services[$s].environment[$k]' <<<"$json")" == "${pair#*=}" ]] \
            || fail "${compose}: ${pair%%=*} no sale de GESFAR_DOMAIN (se esperaba ${pair#*=})"
    done
}
domain_urls compose.production.yml production.env.example api APP_URL=https://api.ejemplo.test \
    FRONT_URL=https://gestor.ejemplo.test CORS_ALLOWED_ORIGINS=https://gestor.ejemplo.test
domain_urls compose.staging.yml staging.env.example api APP_URL=https://staging-api.ejemplo.test \
    FRONT_URL=https://staging-gestor.ejemplo.test
domain_urls gestor/compose.production.yml gestor/production.env.example web API_URL=https://api.ejemplo.test/api \
    NEXTAUTH_URL=https://gestor.ejemplo.test
domain_urls gestor/compose.staging.yml gestor/staging.env.example web API_URL=https://staging-api.ejemplo.test/api \
    NEXTAUTH_URL=https://staging-gestor.ejemplo.test

# Sin `name:` en ningún compose: Dokploy pone el nombre del proyecto con `-p`.
for compose in "$HERE"/compose.*.yml "$HERE"/gestor/compose.*.yml; do
    ! grep -qE '^name:' "$compose" || fail "${compose#"$ROOT"/}: no debe llevar name:"
done

if ((failures > 0)); then
    printf '%d comprobaciones fallidas\n' "$failures" >&2
    exit 1
fi
echo "OK: compose de producción y staging (API y gestor)"
