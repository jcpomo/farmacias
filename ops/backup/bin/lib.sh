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

heartbeat() {
    [[ -n "${HEARTBEAT_URL:-}" ]] || return 0
    curl --silent --show-error --fail --max-time 10 --retry 3 --retry-connrefused --output /dev/null "$HEARTBEAT_URL" \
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
