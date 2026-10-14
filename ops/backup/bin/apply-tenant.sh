#!/usr/bin/env bash
# Inserta en TARGET_DB_* las filas de un cliente que faltan (INSERT IGNORE: nunca pisa ni borra filas existentes ni
# toca a otros clientes). Todo va en una transacción que se deshace si queda alguna fila huérfana o el SQL está
# incompleto. Uso:
#   apply-tenant.sh --tenant ID --sql FICHERO|- --out DIR [--copy-counts tsv] [--encrypt-to age1…]
# --sql - lee el SQL de la entrada estándar (no se escribe en disco). El recuento de la copia sale de SOURCE_DB_*
# o, si se da --copy-counts, de ese fichero (en el servidor de producción no hay copia restaurada). Guarda antes en
# --out las filas actuales del cliente (cifradas con age si se da --encrypt-to) y deja el informe
# `tabla copia antes después`.
SCRIPT_NAME=apply-tenant
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

tenant=""
sql=""
out=""
copy_counts=""
recipient=""
while (($#)); do
    case $1 in
        --tenant) tenant=${2:-}; shift 2 ;;
        --sql) sql=${2:-}; shift 2 ;;
        --out) out=${2:-}; shift 2 ;;
        --copy-counts) copy_counts=${2:-}; shift 2 ;;
        --encrypt-to) recipient=${2:-}; shift 2 ;;
        *) die "opción desconocida: $1" ;;
    esac
done

require_env DB_DATABASE TARGET_DB_HOST TARGET_DB_USER TARGET_DB_PASSWORD
[[ "$tenant" =~ ^[0-9]+$ ]] || die "--tenant debe ser el id numérico del cliente"
[[ -n "$sql" ]] || die "falta --sql (fichero o - para la entrada estándar)"
[[ "$sql" == "-" || -r "$sql" ]] || die "no se puede leer ${sql}"
[[ -d "$out" && -w "$out" ]] || die "--out debe ser un directorio con permiso de escritura"
if [[ -n "$copy_counts" ]]; then
    [[ -r "$copy_counts" ]] || die "no se puede leer ${copy_counts}"
else
    require_env SOURCE_DB_HOST SOURCE_DB_USER SOURCE_DB_PASSWORD
fi
start_work

target="$WORK_DIR/target.cnf"
write_defaults "$target" "$TARGET_DB_HOST" "${TARGET_DB_PORT:-3306}" "$TARGET_DB_USER" "$TARGET_DB_PASSWORD"

target_query() {
    mariadb --defaults-extra-file="$target" --batch --skip-column-names "$DB_DATABASE" -e "$1" </dev/null
}

target_counts() {
    local entry count
    for entry in "${TENANT_TABLES[@]}"; do
        count=$(target_query "SELECT COUNT(*) FROM \`${entry%%|*}\` WHERE $(tenant_where "$entry" "$tenant")")
        printf '%s\t%s\n' "${entry%%|*}" "$count"
    done
}

stamp=$(date +%Y%m%d-%H%M%S)
if [[ -n "$copy_counts" ]]; then
    cp "$copy_counts" "$WORK_DIR/snapshot.tsv"
else
    extract-tenant.sh --counts --tenant "$tenant" >"$WORK_DIR/snapshot.tsv"
fi
[[ "$(wc -l <"$WORK_DIR/snapshot.tsv")" == "${#TENANT_TABLES[@]}" ]] || die "el recuento de la copia no tiene una línea por tabla de cliente"
target_counts >"$WORK_DIR/before.tsv"

# Copia de lo que hay ahora del cliente en el destino (prueba de qué había antes de restaurar).
if [[ "$(awk -F'\t' '$1 == "tenants" { print $2 }' "$WORK_DIR/before.tsv")" == "1" ]]; then
    extract_before=(env SOURCE_DB_HOST="$TARGET_DB_HOST" SOURCE_DB_PORT="${TARGET_DB_PORT:-3306}" SOURCE_DB_USER="$TARGET_DB_USER"
        SOURCE_DB_PASSWORD="$TARGET_DB_PASSWORD" extract-tenant.sh --tenant "$tenant")
    if [[ -n "$recipient" ]]; then
        before="$out/before-tenant-${tenant}-${stamp}.sql.age"
        "${extract_before[@]}" | age -r "$recipient" >"$before"
    else
        before="$out/before-tenant-${tenant}-${stamp}.sql"
        "${extract_before[@]}" >"$before"
    fi
    chmod 600 "$before"
else
    log "AVISO: el cliente ${tenant} no existe en el destino; no hay filas que guardar antes"
fi

# Comprobaciones dentro de la transacción: el SQL llegó entero y cada clave ajena de las tablas del cliente apunta a
# una fila existente. Si no, SIGNAL aborta, el cliente mariadb sale con error y la transacción se deshace.
tables_in=$(printf "'%s'," "${TENANT_TABLES[@]%%|*}")
fks=$(target_query "SELECT table_name, column_name, referenced_table_name, referenced_column_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL AND table_name IN (${tables_in%,}) ORDER BY table_name, column_name")
checks="$WORK_DIR/checks.sql"
{
    printf 'DELIMITER //\nBEGIN NOT ATOMIC\n'
    printf "  IF @gesfar_extract_complete IS NULL OR @gesfar_extract_complete <> %s THEN\n" "$tenant"
    printf "    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Gesfar: el SQL del cliente está incompleto o es de otro cliente';\n  END IF;\n"
    while IFS=$'\t' read -r table column ref_table ref_column; do
        [[ -n "$table" ]] || continue
        entry=""
        for candidate in "${TENANT_TABLES[@]}"; do
            [[ "${candidate%%|*}" == "$table" ]] && entry=$candidate
        done
        printf "  IF (SELECT COUNT(*) FROM \`%s\` WHERE %s AND \`%s\` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM \`%s\` AS p WHERE p.\`%s\` = \`%s\`.\`%s\`)) > 0 THEN\n" \
            "$table" "$(tenant_where "$entry" "$tenant")" "$column" "$ref_table" "$ref_column" "$table" "$column"
        printf "    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Gesfar: filas huérfanas en %s.%s';\n  END IF;\n" "$table" "$column"
    done <<<"$fks"
    printf 'END//\nDELIMITER ;\nCOMMIT;\nSET FOREIGN_KEY_CHECKS = 1;\n'
} >"$checks"

log "insertando en ${TARGET_DB_HOST}/${DB_DATABASE} las filas que faltan del cliente ${tenant}"
# pipefail: si falla la lectura del SQL, el cliente no recibe el COMMIT; si falla el cliente, se deshace todo.
{
    if [[ "$sql" == "-" ]]; then cat; else cat "$sql"; fi
    cat "$checks"
} | mariadb --defaults-extra-file="$target" --default-character-set=utf8mb4 "$DB_DATABASE"

target_counts >"$WORK_DIR/after.tsv"
report="$out/report-tenant-${tenant}-${stamp}.tsv"
{
    printf 'tabla\tcopia\tantes\tdespués\n'
    paste "$WORK_DIR/snapshot.tsv" "$WORK_DIR/before.tsv" "$WORK_DIR/after.tsv" | cut -f1,2,4,6
} >"$report"
cat "$report"

# Verificación: nunca puede haber menos filas que antes, y debería haber al menos las de la copia.
lost=$(awk -F'\t' 'NR > 1 && $4 < $3 { print $1 }' "$report")
[[ -z "$lost" ]] || die "hay menos filas que antes en: ${lost//$'\n'/, }"
short=$(awk -F'\t' 'NR > 1 && $4 < $2 { print $1 }' "$report")
if [[ -n "$short" ]]; then
    log "AVISO: faltan filas de la copia (conflicto de clave única con otra fila actual) en: ${short//$'\n'/, }"
    log "Los datos insertados ya están confirmados; revisar ${report} y resolver a mano"
    exit 3
fi
log "restauración del cliente ${tenant} aplicada y verificada; informe en ${report}"
