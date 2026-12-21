#!/usr/bin/env bash
# Arranca en local el compose de producción con imágenes construidas aquí (sin Dokploy, sin AWS) y comprueba el orden
# de arranque: MariaDB sano → migrate termina bien → api responde en /up; worker, scheduler y backup siguen en marcha.
# Con un señuelo `mariadb` en dokploy-network (como el de otro proyecto del servidor), la API sigue llegando a su base
# por el alias único `gesfar-mariadb` de la red interna.
# Después arranca la web (compose de producción de gestor/) con un API_URL de ejemplo: /login 200, la CSP y
# window.__GESFAR_ENV__ llevan esa URL y sharp funciona; sin API_URL ni el compose ni la imagen arrancan.
# Proyecto propio (gesfar-smoke-<pid>) y volúmenes que se borran al salir. Nunca toca la base local `gesfar`.
#   ops/dokploy/smoke.sh                 construye las imágenes (la web como gesfar-web:local)
#   API_IMAGE=… BACKUP_IMAGE=… WEB_IMAGE=… ops/dokploy/smoke.sh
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
if [[ -z "${WEB_IMAGE:-}" ]]; then
    WEB_IMAGE=gesfar-web:local
    docker build -q -t "$WEB_IMAGE" "$ROOT/web" >/dev/null
fi
docker tag "$API_IMAGE" "ghcr.io/gesfar-smoke/gesfar-api:${TAG}"
docker tag "$BACKUP_IMAGE" "ghcr.io/gesfar-smoke/gesfar-backup:${TAG}"
docker tag "$WEB_IMAGE" "ghcr.io/gesfar-smoke/gesfar-web:${TAG}"
WEB_PROJECT="${PROJECT}-gestor"
WEB_NO_API="${PROJECT}-web-sin-api-url"
WEB_ENV_FILE=$(mktemp)

ENV_FILE=$(mktemp)
# El mismo secreto compartido en la API y en la web, como en Dokploy.
PROXY_SECRET=$(head -c 256 /dev/urandom | LC_ALL=C tr -dc 'a-f0-9' | cut -c1-64)
sed -e "s/^GHCR_OWNER=.*/GHCR_OWNER=gesfar-smoke/" -e "s/^API_IMAGE_TAG=.*/API_IMAGE_TAG=${TAG}/" \
    -e "s/^BACKUP_IMAGE_TAG=.*/BACKUP_IMAGE_TAG=${TAG}/" \
    -e "s|^APP_KEY=.*|APP_KEY=base64:$(head -c 32 /dev/urandom | base64)|" \
    -e "s|^APP_URL=.*|APP_URL=http://localhost:8080|" -e "s|^FRONT_URL=.*|FRONT_URL=http://localhost:3000|" \
    -e "s|^TRUSTED_PROXIES=.*|TRUSTED_PROXIES=172.16.0.0/12|" \
    -e "s/<openssl rand -hex 24>/$(head -c 256 /dev/urandom | LC_ALL=C tr -dc 'a-f0-9' | cut -c1-32)/" \
    -e "s|^INTERNAL_PROXY_SECRET=.*|INTERNAL_PROXY_SECRET=${PROXY_SECRET}|" \
    "$HERE/production.env.example" >"$ENV_FILE"

compose() {
    docker compose -p "$PROJECT" --env-file "$ENV_FILE" -f "$HERE/compose.production.yml" "$@"
}

web_compose() {
    docker compose -p "$WEB_PROJECT" --env-file "$WEB_ENV_FILE" -f "$HERE/gestor/compose.production.yml" "$@"
}

cleanup() {
    compose down -v --remove-orphans >/dev/null 2>&1 || true
    web_compose down -v --remove-orphans >/dev/null 2>&1 || true
    docker rm -f "$DECOY" "$WEB_NO_API" >/dev/null 2>&1 || true
    docker rmi "ghcr.io/gesfar-smoke/gesfar-api:${TAG}" "ghcr.io/gesfar-smoke/gesfar-backup:${TAG}" \
        "ghcr.io/gesfar-smoke/gesfar-web:${TAG}" >/dev/null 2>&1 || true
    if [[ "$CREATED_NETWORK" == "true" ]]; then
        docker network rm dokploy-network >/dev/null 2>&1 || true
    fi
    rm -f "$ENV_FILE" "$WEB_ENV_FILE" "$WEB_ENV_FILE.sin-api-url"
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

# --- Web (aplicación «gestor», hito 8, §4.3) ---
# La configuración llega en ejecución: la página la recibe en window.__GESFAR_ENV__ y la CSP permite el origen de
# API_URL. Sin API_URL ni el compose (`${API_URL:?}`) ni la imagen (`node server.js`) arrancan.
WEB_API_URL=https://api.gesfar-smoke.example/api
WEB_API_ORIGIN=https://api.gesfar-smoke.example
WEB_TURNSTILE=0x4AAAAAAAsmoke

sed -e "s/^GHCR_OWNER=.*/GHCR_OWNER=gesfar-smoke/" -e "s/^WEB_IMAGE_TAG=.*/WEB_IMAGE_TAG=${TAG}/" \
    -e "s|^API_URL=.*|API_URL=${WEB_API_URL}|" -e "s|^NEXTAUTH_URL=.*|NEXTAUTH_URL=http://localhost:3000|" \
    -e "s|^NEXTAUTH_SECRET=.*|NEXTAUTH_SECRET=$(head -c 32 /dev/urandom | base64)|" \
    -e "s|^TURNSTILE_SITE_KEY=.*|TURNSTILE_SITE_KEY=${WEB_TURNSTILE}|" \
    -e "s|^INTERNAL_PROXY_SECRET=.*|INTERNAL_PROXY_SECRET=${PROXY_SECRET}|" \
    "$HERE/gestor/production.env.example" >"$WEB_ENV_FILE"

grep -v '^API_URL=' "$WEB_ENV_FILE" >"$WEB_ENV_FILE.sin-api-url"
# `env -u`: una API_URL exportada en el shell de quien ejecuta pisaría --env-file.
if env -u API_URL docker compose --env-file "$WEB_ENV_FILE.sin-api-url" -f "$HERE/gestor/compose.production.yml" config >/dev/null 2>&1; then
    echo "FALLO: el compose de gestor se acepta sin API_URL" >&2
    exit 1
fi

# La imagen sola, sin API_URL: el arranque debe terminar con error (instrumentation.ts) y decir por qué.
docker run -d --name "$WEB_NO_API" -e NEXTAUTH_URL=http://localhost:3000 -e NEXTAUTH_SECRET=x \
    -e TURNSTILE_SITE_KEY="$WEB_TURNSTILE" "ghcr.io/gesfar-smoke/gesfar-web:${TAG}" >/dev/null
for _ in $(seq 1 30); do
    [[ "$(docker inspect -f '{{.State.Running}}' "$WEB_NO_API")" == "false" ]] && break
    sleep 1
done
no_api_state=$(docker inspect -f '{{.State.Running}} {{.State.ExitCode}}' "$WEB_NO_API")
# Los logs a una variable antes de buscar: con pipefail, `docker logs | grep -q` puede dar 141 (SIGPIPE) aunque coincida.
no_api_logs=$(docker logs "$WEB_NO_API" 2>&1 || true)
if [[ "$no_api_state" == "true "* || "$no_api_state" == "false 0" ]] || ! grep -q 'Falta API_URL' <<<"$no_api_logs"; then
    printf '%s\n' "$no_api_logs"
    echo "FALLO: la web arranca sin API_URL (estado: ${no_api_state})" >&2
    exit 1
fi

web_compose up -d web
# Sin puertos publicados: se pide /login desde dentro del contenedor (la imagen no trae curl, sí Node con fetch).
probe='
const url = "http://127.0.0.1:3000/login";
(async () => {
  for (let i = 0; i < 60; i++) {
    try {
      const r = await fetch(url, { redirect: "manual" });
      const body = await r.text();
      console.log(JSON.stringify({ status: r.status, csp: r.headers.get("content-security-policy") || "", body }));
      return;
    } catch { await new Promise((ok) => setTimeout(ok, 1000)); }
  }
  console.log(JSON.stringify({ status: 0, csp: "", body: "" }));
})();
'
web_fail() {
    web_compose logs web
    echo "FALLO: $*" >&2
    exit 1
}
# Si el contenedor terminó al arrancar (p. ej. instrumentation.ts rechazó la configuración), exec falla: sus logs.
login=$(web_compose exec -T web node -e "$probe") || web_fail "no se pudo pedir /login (¿el contenedor web terminó al arrancar?)"

[[ "$(jq -r .status <<<"$login")" == "200" ]] || web_fail "/login respondió $(jq -r .status <<<"$login")"
jq -e --arg o "$WEB_API_ORIGIN" '.csp | split(";") | map(select(test("^\\s*connect-src "))) | .[0] // "" | split(" ") | index($o) != null' \
    <<<"$login" >/dev/null || web_fail "la CSP no permite ${WEB_API_ORIGIN} en connect-src: $(jq -r .csp <<<"$login")"
jq -e --arg u "$WEB_API_URL" '.body | contains("window.__GESFAR_ENV__={\"apiUrl\":\"" + $u + "\"")' <<<"$login" >/dev/null \
    || web_fail "el HTML de /login no lleva window.__GESFAR_ENV__ con ${WEB_API_URL}"
# sharp (optimización de imágenes de Next) carga sus binarios en la imagen final.
web_compose exec -T web node -e 'require("sharp")({create:{width:1,height:1,channels:3,background:"#fff"}}).png().toBuffer().then(() => console.log("sharp"))' \
    | grep -qx sharp || web_fail "sharp no funciona en la imagen"
echo "OK: web de gestor arranca (/login 200, CSP y __GESFAR_ENV__ con API_URL, sharp; sin API_URL no arranca)"
