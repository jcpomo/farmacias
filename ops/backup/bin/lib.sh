#!/usr/bin/env bash
# Funciones comunes de los scripts de copias de Gesfar. Se carga con `source`; no se ejecuta sola.
set -Eeuo pipefail

: "${STATE_DIR:=/var/lib/gesfar-backup}"
: "${BACKUP_ENV:=produccion}"
: "${RETENTION_DAILY_DAYS:=7}"
: "${RETENTION_WEEKLY_DAYS:=35}"
: "${RETENTION_MONTHLY_DAYS:=400}"
: "${RETENTION_BINLOG_DAYS:=8}"
: "${OBJECT_LOCK:=true}"

log() {
    printf '%s [%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "${SCRIPT_NAME:-gesfar-backup}" "$*" >&2
}

die() {
    log "ERROR: $*"
    exit 1
}

require_env() {
    local name
    for name in "$@"; do
        [[ -n "${!name:-}" ]] || die "falta la variable ${name}"
    done
}

# Fichero de opciones del cliente (0600) para no pasar la contraseña por la línea de órdenes.
write_defaults() { # fichero host puerto usuario contraseña
    local file=$1
    (umask 077 && printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' "$2" "$3" "$4" "$5" >"$file")
}

send_alert() { # asunto cuerpo
    if [[ -z "${OPS_ALERT_EMAIL:-}" || -z "${SMTP_URL:-}" || -z "${ALERT_FROM:-}" ]]; then
        log "AVISO: sin SMTP_URL, ALERT_FROM u OPS_ALERT_EMAIL; no se envía la alerta «$1»"
        return 0
    fi

    local message
    message=$(mktemp)
    printf 'From: %s\r\nTo: %s\r\nSubject: [Gesfar %s] %s\r\nDate: %s\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n%s\r\n' \
        "$ALERT_FROM" "$OPS_ALERT_EMAIL" "$BACKUP_ENV" "$1" "$(date -R)" "$2" >"$message"

    local args=(--silent --show-error --max-time 30 --url "$SMTP_URL" --mail-from "$ALERT_FROM" --mail-rcpt "$OPS_ALERT_EMAIL" --upload-file "$message")
    local credentials=""
    if [[ -n "${SMTP_USERNAME:-}" ]]; then
        # Por fichero de configuración (0600) para que la contraseña no salga en la línea de órdenes.
        local user_pass="${SMTP_USERNAME}:${SMTP_PASSWORD:-}"
        user_pass=${user_pass//\\/\\\\}
        user_pass=${user_pass//\"/\\\"}
        credentials=$(mktemp)
        (umask 077 && printf 'user = "%s"\n' "$user_pass" >"$credentials")
        args+=(--config "$credentials")
    fi
    if [[ "${SMTP_REQUIRE_TLS:-true}" == "true" ]]; then
        args+=(--ssl-reqd)
    fi

    curl "${args[@]}" || log "AVISO: no se pudo enviar la alerta por email"
    rm -f "$message" ${credentials:+"$credentials"}
}

# Directorio de trabajo que se borra al salir y, en los scripts programados (ALERT_ON_FAILURE=true), alerta por
# email si terminan con error (incluidos los de `set -e` y `die`).
start_work() {
    WORK_DIR=$(mktemp -d "${TMPDIR:-/tmp}/gesfar-${SCRIPT_NAME:-backup}.XXXXXX")
    trap 'finish $?' EXIT
}

finish() {
    local code=$1
    [[ -n "${WORK_DIR:-}" ]] && rm -rf "$WORK_DIR"
    if ((code != 0)) && [[ "${ALERT_ON_FAILURE:-false}" == "true" ]]; then
        send_alert "Fallo en ${SCRIPT_NAME:-gesfar-backup}" \
            "El script ${SCRIPT_NAME:-gesfar-backup} ha terminado con el código ${code} a las $(date '+%F %T %Z'). Revisa los logs del servicio backup en Dokploy."
    fi
    exit "$code"
}

# Avisa a la aplicación de monitorización de que el trabajo terminó bien: sin argumento, HEARTBEAT_URL (copia diaria);
# con uno, esa URL (backup-binlogs.sh usa BINLOG_HEARTBEAT_URL). Las dos son opcionales: vacías (hasta que exista la
# aplicación de monitorización propia) no hacen nada.
heartbeat() { # [url]
    local url=${1-${HEARTBEAT_URL:-}}
    [[ -n "$url" ]] || return 0
    curl --silent --show-error --fail --max-time 10 --retry 3 --retry-connrefused --output /dev/null "$url" \
        || log "AVISO: no se pudo enviar el heartbeat"
}

# Sube un fichero al bucket de copias. Con OBJECT_LOCK=true lo bloquea en modo compliance hasta dentro de N días.
# Solo necesita s3:PutObject y s3:PutObjectRetention: nunca lee, lista ni borra.
s3_put() { # fichero clave días
    local args=(s3api put-object --bucket "$BACKUP_BUCKET" --key "$2" --body "$1" --checksum-algorithm SHA256 --output text --query VersionId)
    if [[ "$OBJECT_LOCK" == "true" ]]; then
        args+=(--object-lock-mode COMPLIANCE --object-lock-retain-until-date "$(date -u -d "+$3 days" +%Y-%m-%dT%H:%M:%SZ)")
    fi
    aws "${args[@]}" >/dev/null
}

# Época de los binlogs: cambia si el servidor vuelve a numerarlos desde 000001 (volumen nuevo, restauración).
binlog_epoch() {
    local file="$STATE_DIR/binlog-epoch"
    if [[ ! -s "$file" ]]; then
        date -u +%Y%m%dT%H%M%SZ >"$file"
    fi
    cat "$file"
}

# Tablas de un cliente, en orden de claves ajenas (padres primero), con el WHERE que selecciona sus filas.
# {T} es el id del cliente. extract-tenant.sh --check-schema falla si aparece una tabla con tenant_id o team_id que no
# esté aquí (o en TENANT_EXCLUDED_TABLES). Las 21 tablas con tenant_id son las de TenantExporter::TENANT_TABLES (API).
# shellcheck disable=SC2034 # lo usan extract-tenant.sh y apply-tenant.sh
TENANT_TABLES=(
    "tenants|id = {T}"
    "roles|team_id = {T}"
    "role_has_permissions|role_id IN (SELECT id FROM roles WHERE team_id = {T})"
    "users|tenant_id = {T}"
    "model_has_roles|team_id = {T}"
    "model_has_permissions|team_id = {T}"
    "pharmacies|tenant_id = {T}"
    "pharmacy_user|pharmacy_id IN (SELECT id FROM pharmacies WHERE tenant_id = {T})"
    "tenant_consents|tenant_id = {T}"
    "tenant_notices|tenant_id = {T}"
    "tenant_sequences|tenant_id = {T}"
    "subscriptions|tenant_id = {T}"
    "subscription_items|subscription_id IN (SELECT id FROM subscriptions WHERE tenant_id = {T})"
    "demo_requests|tenant_id = {T}"
    "files|tenant_id = {T}"
    "centers|tenant_id = {T}"
    "center_invitations|tenant_id = {T}"
    "center_pharmacy|center_id IN (SELECT id FROM centers WHERE tenant_id = {T})"
    "center_user|center_id IN (SELECT id FROM centers WHERE tenant_id = {T})"
    "shipments|tenant_id = {T}"
    "shipment_items|tenant_id = {T}"
    "shipment_temperature_logs|tenant_id = {T}"
    "shipment_signatures|tenant_id = {T}"
    "shipment_status_history|tenant_id = {T}"
    "shipment_locations|tenant_id = {T}"
    "incidents|tenant_id = {T}"
    "incident_comments|tenant_id = {T}"
    "incident_mentions|tenant_id = {T}"
    "notifications|tenant_id = {T}"
    "audit_logs|tenant_id = {T}"
)

# Tablas de un usuario o cliente que quedan fuera de la recuperación por cliente a propósito (credenciales, tokens y
# retos de verificación: nunca se restauran; los usuarios recuperados entran con su contraseña y piden un token nuevo).
# --check-schema las da por conocidas.
# shellcheck disable=SC2034 # lo usa extract-tenant.sh
TENANT_EXCLUDED_TABLES=(
    personal_access_tokens
    password_set_tokens
    two_factor_challenges
    sessions
)

tenant_where() { # "tabla|where" id
    local where=${1#*|}
    printf '%s' "${where//\{T\}/$2}"
}
