#!/usr/bin/env bash
# Arranca en local el compose de producción con imágenes construidas aquí (sin Dokploy, sin AWS) y comprueba el orden
# de arranque: MariaDB sano → migrate termina bien → api responde en /up; worker, scheduler y backup siguen en marcha.
# Con un señuelo `mariadb` en dokploy-network (como el de otro proyecto del servidor), la API sigue llegando a su base
# por el alias único `gesfar-mariadb` de la red interna.
# Proyecto propio (gesfar-smoke-<pid>) y volúmenes que se borran al salir. Nunca toca la base local `gesfar`.
#   ops/dokploy/smoke.sh                 construye las imágenes
#   API_IMAGE=… BACKUP_IMAGE=… ops/dokploy/smoke.sh
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
PROJECT="gesfar-smoke-$$"
TAG="smoke-$$"
DECOY="${PROJECT}-decoy"
CREATED_NETWORK=false

if [[ -z "${API_IMAGE:-}" || -z "${BACKUP_IMAGE:-}" ]]; then
    API_IMAGE=gesfar-api:smoke
    BACKUP_IMAGE=gesfar-backup:smoke
    docker build -q -t "$API_IMAGE" "$ROOT/api" >/dev/null
    docker build -q -t "$BACKUP_IMAGE" "$ROOT/ops/backup" >/dev/null
fi
docker tag "$API_IMAGE" "ghcr.io/gesfar-smoke/gesfar-api:${TAG}"
docker tag "$BACKUP_IMAGE" "ghcr.io/gesfar-smoke/gesfar-backup:${TAG}"

ENV_FILE=$(mktemp)
sed -e "s/^GHCR_OWNER=.*/GHCR_OWNER=gesfar-smoke/" -e "s/^API_IMAGE_TAG=.*/API_IMAGE_TAG=${TAG}/" \
    -e "s/^BACKUP_IMAGE_TAG=.*/BACKUP_IMAGE_TAG=${TAG}/" \
    -e "s|^APP_KEY=.*|APP_KEY=base64:$(head -c 32 /dev/urandom | base64)|" \
    -e "s|^APP_URL=.*|APP_URL=http://localhost:8080|" -e "s|^FRONT_URL=.*|FRONT_URL=http://localhost:3000|" \
    -e "s|^TRUSTED_PROXIES=.*|TRUSTED_PROXIES=172.16.0.0/12|" \
    -e "s/<openssl rand -hex 24>/$(head -c 256 /dev/urandom | LC_ALL=C tr -dc 'a-f0-9' | cut -c1-32)/" \
    "$HERE/production.env.example" >"$ENV_FILE"

compose() {
    docker compose -p "$PROJECT" --env-file "$ENV_FILE" -f "$HERE/compose.production.yml" "$@"
}

cleanup() {
    compose down -v --remove-orphans >/dev/null 2>&1 || true
    docker rm -f "$DECOY" >/dev/null 2>&1 || true
    docker rmi "ghcr.io/gesfar-smoke/gesfar-api:${TAG}" "ghcr.io/gesfar-smoke/gesfar-backup:${TAG}" >/dev/null 2>&1 || true
    if [[ "$CREATED_NETWORK" == "true" ]]; then
        docker network rm dokploy-network >/dev/null 2>&1 || true
    fi
    rm -f "$ENV_FILE"
}
trap cleanup EXIT

if ! docker network inspect dokploy-network >/dev/null 2>&1; then
    docker network create dokploy-network >/dev/null
    CREATED_NETWORK=true
fi

# Señuelo: otro proyecto con un servicio `mariadb` en la red compartida.
docker run -d --name "$DECOY" --network dokploy-network --network-alias mariadb alpine:3.22 sleep 600 >/dev/null

compose up -d --wait --wait-timeout 180 api worker scheduler backup
[[ "$(compose ps -a migrate --format '{{.State}} {{.ExitCode}}')" == "exited 0" ]] || {
    compose logs migrate
    echo "FALLO: migrate no terminó bien" >&2
    exit 1
}
status=$(compose exec -T api curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/up)
[[ "$status" == "200" ]] || {
    compose logs api
    echo "FALLO: /up respondió ${status}" >&2
    exit 1
}
db_ip=$(docker inspect -f "{{(index .NetworkSettings.Networks \"${PROJECT}_internal\").IPAddress}}" "$(compose ps -q mariadb)")
resolved=$(compose exec -T api getent hosts gesfar-mariadb | awk '{print $1}')
[[ -n "$db_ip" && "$resolved" == "$db_ip" ]] || {
    echo "FALLO: desde api, gesfar-mariadb resuelve a '${resolved}' y no a la MariaDB del proyecto (${db_ip})" >&2
    exit 1
}
for service in worker scheduler backup mariadb; do
    [[ "$(compose ps "$service" --format '{{.State}}')" == "running" ]] || {
        compose logs "$service"
        echo "FALLO: ${service} no está en marcha" >&2
        exit 1
    }
done
echo "OK: compose de producción arranca (migrate → api /up 200, worker, scheduler y backup en marcha; base por gesfar-mariadb)"
