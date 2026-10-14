#!/usr/bin/env bash
# Filas de un cliente en la base SOURCE_DB_* (la restaurada), como SQL para apply-tenant.sh. Uso:
#   extract-tenant.sh --check-schema [--allow-missing]   comprueba que TENANT_TABLES cubre el esquema (sale 1 si no)
#   extract-tenant.sh --counts --tenant ID               imprime «tabla<TAB>filas» del cliente
#   extract-tenant.sh --tenant ID                        imprime el SQL (INSERT … ON DUPLICATE KEY UPDATE c = c, en
#                                                        orden de claves ajenas)
# --allow-missing admite tablas de TENANT_TABLES que la copia aún no tiene (copia anterior a una migración).
SCRIPT_NAME=extract-tenant
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

mode=sql
tenant=""
allow_missing=false
while (($#)); do
    case $1 in
        --check-schema) mode=check; shift ;;
        --counts) mode=counts; shift ;;
        --allow-missing) allow_missing=true; shift ;;
        --tenant) tenant=${2:-}; shift 2 ;;
        *) die "opción desconocida: $1" ;;
    esac
done

require_env DB_DATABASE SOURCE_DB_HOST SOURCE_DB_USER SOURCE_DB_PASSWORD
start_work
source_cnf="$WORK_DIR/source.cnf"
write_defaults "$source_cnf" "$SOURCE_DB_HOST" "${SOURCE_DB_PORT:-3306}" "$SOURCE_DB_USER" "$SOURCE_DB_PASSWORD"

query() {
    mariadb --defaults-extra-file="$source_cnf" --batch --skip-column-names "$DB_DATABASE" -e "$1" </dev/null
}

table_exists() {
    [[ -n "$(query "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$1' AND table_type = 'BASE TABLE'")" ]]
}

if [[ "$mode" == "check" ]]; then
    known=$(printf '%s\n' "${TENANT_TABLES[@]%%|*}" ${TENANT_EXCLUDED_TABLES[@]+"${TENANT_EXCLUDED_TABLES[@]}"})
    # Primero a variables: un fallo de la consulta aborta en vez de dar el esquema por bueno.
    with_tenant=$(query "SELECT DISTINCT c.table_name FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE' WHERE c.table_schema = DATABASE() AND c.column_name IN ('tenant_id', 'team_id') ORDER BY c.table_name")
    [[ -n "$with_tenant" ]] || die "no se encontró ninguna tabla con tenant_id o team_id en ${DB_DATABASE}"
    # Tablas sin tenant_id que cuelgan por clave ajena de una tabla del cliente (p. ej. pivotes como pharmacy_user).
    in_list=$(printf "'%s'," "${TENANT_TABLES[@]%%|*}")
    children=$(query "SELECT DISTINCT table_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_name IN (${in_list%,}) ORDER BY table_name")
    failed=0
    while IFS= read -r table; do
        [[ -n "$table" ]] || continue
        if ! grep -qxF "$table" <<<"$known"; then
            log "ERROR: la tabla ${table} tiene tenant_id o team_id y no está en TENANT_TABLES (ops/backup/bin/lib.sh)"
            failed=1
        fi
    done <<<"$with_tenant"
    while IFS= read -r table; do
        [[ -n "$table" ]] || continue
        if ! grep -qxF "$table" <<<"$known"; then
            log "ERROR: la tabla ${table} depende por clave ajena de una tabla de cliente y no está en TENANT_TABLES ni en TENANT_EXCLUDED_TABLES (ops/backup/bin/lib.sh)"
            failed=1
        fi
    done <<<"$children"
    if [[ "$allow_missing" != "true" ]]; then
        for entry in "${TENANT_TABLES[@]}"; do
            table=${entry%%|*}
            if ! table_exists "$table"; then
                log "ERROR: TENANT_TABLES nombra la tabla ${table}, que no existe"
                failed=1
            fi
        done
    fi
    exit "$failed"
fi

[[ "$tenant" =~ ^[0-9]+$ ]] || die "--tenant debe ser el id numérico del cliente"
[[ -n "$(query "SELECT id FROM tenants WHERE id = ${tenant}")" ]] || die "el cliente ${tenant} no existe en ${SOURCE_DB_HOST}/${DB_DATABASE}"

if [[ "$mode" == "counts" ]]; then
    for entry in "${TENANT_TABLES[@]}"; do
        table=${entry%%|*}
        if table_exists "$table"; then
            printf '%s\t%s\n' "$table" "$(query "SELECT COUNT(*) FROM \`${table}\` WHERE $(tenant_where "$entry" "$tenant")")"
        else
            printf '%s\t0\n' "$table"
        fi
    done
    exit 0
fi

printf -- '-- Gesfar: filas del cliente %s extraídas de %s/%s el %s\n' "$tenant" "$SOURCE_DB_HOST" "$DB_DATABASE" "$(date '+%F %T %Z')"
printf 'SET NAMES utf8mb4;\nSET time_zone = '"'"'+00:00'"'"';\nSET FOREIGN_KEY_CHECKS = 0;\nSTART TRANSACTION;\n'
for entry in "${TENANT_TABLES[@]}"; do
    table=${entry%%|*}
    if ! table_exists "$table"; then
        log "AVISO: la tabla ${table} no existe en la copia (anterior a una migración); se omite"
        printf -- '-- %s: no existe en la copia\n' "$table"
        continue
    fi
    printf -- '-- %s\n' "$table"
    # Sin --insert-ignore: IGNORE también convierte en silencio otros errores (columna NOT NULL sin valor, tipo);
    # «ON DUPLICATE KEY UPDATE c = c» solo ignora las claves duplicadas. Con --skip-extended-insert cada INSERT del volcado es una sola línea (una fila).
    mariadb-dump --defaults-extra-file="$source_cnf" --single-transaction --skip-lock-tables --no-create-info \
        --skip-triggers --compact --complete-insert --skip-extended-insert --hex-blob \
        --where="$(tenant_where "$entry" "$tenant")" "$DB_DATABASE" "$table" \
        | sed '/^\/\*M!999999\\- enable the sandbox mode \*\/ *$/d' \
        | awk '/^INSERT INTO / { if (!match($0, /^INSERT INTO `[^`]+` \(`[^`]+`/)) { print "dump inesperado" > "/dev/stderr"; exit 1 }
                 col = substr($0, 1, RLENGTH); sub(/^.*\(`/, "", col); sub(/`$/, "", col); sub(/;$/, "", $0)
                 print $0 " ON DUPLICATE KEY UPDATE `" col "` = `" col "`;"; next } { print }'
done
# Marca de «extracción completa»: apply-tenant.sh la exige (también el id del cliente), para que un SQL cortado a
# medias (SSH caído, disco lleno) no se confirme.
printf 'SET @gesfar_extract_complete = %s;\n' "$tenant"
# Sin COMMIT: lo añade apply-tenant.sh después de comprobar que no quedan filas huérfanas. La línea de «sandbox mode»
# que añade mariadb-dump se quita porque en ese modo el cliente rechaza DELIMITER, que usa esa comprobación.
