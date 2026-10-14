#!/usr/bin/env bash
# Inserta en TARGET_DB_* las filas de un cliente que faltan (nunca pisa ni borra filas existentes ni toca a otros
# clientes). Todo va en una transacción que se deshace si queda alguna fila huérfana o el SQL está incompleto. Uso:
#   apply-tenant.sh --tenant ID --sql FICHERO|- --out DIR [--copy-counts tsv] [--encrypt-to age1…] [--restore-all-grants]
# --sql - lee el SQL de la entrada estándar (no se escribe en disco) y exige --encrypt-to (la copia previa del cliente
# nunca queda en claro en el servidor). El recuento de la copia sale de SOURCE_DB_* o, con --copy-counts, de ese
# fichero (en producción no hay copia restaurada). Guarda antes en --out las filas actuales del cliente (cifradas con
# age si se da --encrypt-to) y deja el informe `tabla copia antes después omitidas`.
#
# Permisos de acceso: por defecto NO se vuelven a añadir a entidades que siguen existiendo (usuarios, roles, centros,
# farmacias): una fila de model_has_roles, model_has_permissions, role_has_permissions, pharmacy_user, center_user o
# center_pharmacy solo se inserta si alguna de sus entidades se recrea en esta recuperación (no existía antes), y las
# invitaciones de centros pendientes y aún utilizables (center_invitations) solo si ya existían; las usadas, revocadas o
# caducadas y las que enlaza un centro recuperado se restauran siempre (sin ellas el centro quedaría huérfano). Así un permiso quitado después de la copia no
# reaparece. --restore-all-grants las inserta todas (puede devolver accesos revocados a propósito).
SCRIPT_NAME=apply-tenant
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

tenant=""
sql=""
out=""
copy_counts=""
recipient=""
all_grants=false
while (($#)); do
    case $1 in
        --tenant) tenant=${2:-}; shift 2 ;;
        --sql) sql=${2:-}; shift 2 ;;
        --out) out=${2:-}; shift 2 ;;
        --copy-counts) copy_counts=${2:-}; shift 2 ;;
        --encrypt-to) recipient=${2:-}; shift 2 ;;
        --restore-all-grants) all_grants=true; shift ;;
        *) die "opción desconocida: $1" ;;
    esac
done

require_env DB_DATABASE TARGET_DB_HOST TARGET_DB_USER TARGET_DB_PASSWORD
[[ "$tenant" =~ ^[0-9]+$ ]] || die "--tenant debe ser el id numérico del cliente"
[[ -n "$sql" ]] || die "falta --sql (fichero o - para la entrada estándar)"
[[ "$sql" == "-" || -r "$sql" ]] || die "no se puede leer ${sql}"
[[ -d "$out" && -w "$out" ]] || die "--out debe ser un directorio con permiso de escritura"
if [[ -n "$recipient" ]]; then
    [[ "$recipient" =~ ^age1[0-9a-z]{50,}$ ]] || die "--encrypt-to debe ser una clave pública de age (age1…)"
fi
[[ "$sql" != "-" || -n "$recipient" ]] || die "--sql - exige --encrypt-to <clave pública de age>: la copia previa del cliente no puede quedar en claro en el servidor"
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
# Una línea «tabla<TAB>número» por cada tabla de cliente, en cualquier orden y sin repetidas ni desconocidas.
expected_tables=$(printf '%s\n' "${TENANT_TABLES[@]%%|*}" | sort)
actual_tables=$(awk -F'\t' 'NF != 2 || $2 !~ /^[0-9]+$/ { print "?"; next } { print $1 }' "$WORK_DIR/snapshot.tsv" | sort)
[[ "$expected_tables" == "$actual_tables" ]] || die "el recuento de la copia no tiene exactamente una línea «tabla<TAB>filas» por cada tabla de cliente"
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

# Permisos de acceso (ver arriba): fotografía de lo que existe, dentro de la transacción y antes de insertar, en
# variables de sesión (gesfar_app no tiene CREATE TEMPORARY TABLES); después se quitan las filas nuevas que
# volverían a dar acceso a entidades que ya existían.
pre="$WORK_DIR/pre.sql"
post="$WORK_DIR/post.sql"
{
    printf "SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';\n"
    if [[ "$all_grants" != "true" ]]; then
        # 16 MB = el max_allowed_packet por defecto: GROUP_CONCAT devuelve NULL por encima. Cada lista se verifica
        # contra COUNT(*): si una lista se truncara (cliente con cientos de miles de filas de permisos), el SQL aborta
        # en vez de seguir con una fotografía incompleta (entonces, subir max_allowed_packet o usar --restore-all-grants).
        printf 'SET SESSION group_concat_max_len = 16777216;\n'
        printf 'DELIMITER //\nBEGIN NOT ATOMIC\n'
        snapshot() { # variable expresión-de-clave tabla where
            printf "  SET @pre_%s = (SELECT IFNULL(GROUP_CONCAT(%s), '') FROM %s WHERE %s);\n" "$1" "$2" "$3" "$4"
            printf "  IF (SELECT COUNT(*) FROM %s WHERE %s) <> IF(@pre_%s = '', 0, 1 + LENGTH(@pre_%s) - LENGTH(REPLACE(@pre_%s, ',', ''))) THEN\n" "$3" "$4" "$1" "$1" "$1"
            printf "    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Gesfar: la lista previa de %s está incompleta (demasiadas filas)';\n  END IF;\n" "$3"
        }
        snapshot users id users "tenant_id = $tenant"
        snapshot roles id roles "team_id = $tenant"
        snapshot centers id centers "tenant_id = $tenant"
        snapshot pharmacies id pharmacies "tenant_id = $tenant"
        snapshot invitations id center_invitations "tenant_id = $tenant"
        snapshot mhr "CONCAT_WS('|', role_id, model_id, model_type)" model_has_roles "team_id = $tenant"
        snapshot mhp "CONCAT_WS('|', permission_id, model_id, model_type)" model_has_permissions "team_id = $tenant"
        snapshot rhp "CONCAT_WS('|', permission_id, role_id)" role_has_permissions "role_id IN (SELECT id FROM roles WHERE team_id = $tenant)"
        snapshot pu "CONCAT_WS('|', pharmacy_id, user_id)" pharmacy_user "pharmacy_id IN (SELECT id FROM pharmacies WHERE tenant_id = $tenant)"
        snapshot cu "CONCAT_WS('|', center_id, user_id)" center_user "center_id IN (SELECT id FROM centers WHERE tenant_id = $tenant)"
        snapshot cp "CONCAT_WS('|', center_id, pharmacy_id)" center_pharmacy "center_id IN (SELECT id FROM centers WHERE tenant_id = $tenant)"
        printf 'END//\nDELIMITER ;\n'
    fi
} >"$pre"
{
    if [[ "$all_grants" != "true" ]]; then
        # Cada DELETE guarda cuántas filas quita (@skipped_*), que se imprime tras el COMMIT.
        printf "DELETE FROM model_has_roles WHERE team_id = %s AND FIND_IN_SET(model_id, @pre_users) AND FIND_IN_SET(role_id, @pre_roles) AND NOT FIND_IN_SET(CONCAT_WS('|', role_id, model_id, model_type), @pre_mhr);\nSET @skipped_model_has_roles = ROW_COUNT();\n" "$tenant"
        printf "DELETE FROM model_has_permissions WHERE team_id = %s AND FIND_IN_SET(model_id, @pre_users) AND NOT FIND_IN_SET(CONCAT_WS('|', permission_id, model_id, model_type), @pre_mhp);\nSET @skipped_model_has_permissions = ROW_COUNT();\n" "$tenant"
        printf "DELETE FROM role_has_permissions WHERE role_id IN (SELECT id FROM roles WHERE team_id = %s) AND FIND_IN_SET(role_id, @pre_roles) AND NOT FIND_IN_SET(CONCAT_WS('|', permission_id, role_id), @pre_rhp);\nSET @skipped_role_has_permissions = ROW_COUNT();\n" "$tenant"
        printf "DELETE FROM pharmacy_user WHERE pharmacy_id IN (SELECT id FROM pharmacies WHERE tenant_id = %s) AND FIND_IN_SET(pharmacy_id, @pre_pharmacies) AND FIND_IN_SET(user_id, @pre_users) AND NOT FIND_IN_SET(CONCAT_WS('|', pharmacy_id, user_id), @pre_pu);\nSET @skipped_pharmacy_user = ROW_COUNT();\n" "$tenant"
        printf "DELETE FROM center_user WHERE center_id IN (SELECT id FROM centers WHERE tenant_id = %s) AND FIND_IN_SET(center_id, @pre_centers) AND FIND_IN_SET(user_id, @pre_users) AND NOT FIND_IN_SET(CONCAT_WS('|', center_id, user_id), @pre_cu);\nSET @skipped_center_user = ROW_COUNT();\n" "$tenant"
        printf "DELETE FROM center_pharmacy WHERE center_id IN (SELECT id FROM centers WHERE tenant_id = %s) AND FIND_IN_SET(center_id, @pre_centers) AND FIND_IN_SET(pharmacy_id, @pre_pharmacies) AND NOT FIND_IN_SET(CONCAT_WS('|', center_id, pharmacy_id), @pre_cp);\nSET @skipped_center_pharmacy = ROW_COUNT();\n" "$tenant"
        # Solo las invitaciones pendientes y aún utilizables que no existían (son el riesgo de acceso): las usadas, revocadas
        # o caducadas, y las que enlaza un centro recuperado (centers.center_invitation_id), se conservan.
        printf "DELETE FROM center_invitations WHERE tenant_id = %s AND NOT FIND_IN_SET(id, @pre_invitations) AND used_at IS NULL AND revoked_at IS NULL AND center_id IS NULL AND expires_at > UTC_TIMESTAMP() AND id NOT IN (SELECT center_invitation_id FROM centers WHERE center_invitation_id IS NOT NULL);\nSET @skipped_center_invitations = ROW_COUNT();\n" "$tenant"
    fi
} >"$post"

log "insertando en ${TARGET_DB_HOST}/${DB_DATABASE} las filas que faltan del cliente ${tenant}"
# pipefail: si falla la lectura del SQL, el cliente no recibe el COMMIT; si falla el cliente, se deshace todo.
# Las variables del paso previo se declaran justo después de START TRANSACTION; los DELETE, tras los INSERT.
skipped_sql="$WORK_DIR/skipped.sql"
{
    printf 'SELECT '"'"'omitidas'"'"', '"'"'%s'"'"', IFNULL(@skipped_%s, 0);\n' model_has_roles model_has_roles \
        model_has_permissions model_has_permissions role_has_permissions role_has_permissions pharmacy_user pharmacy_user \
        center_user center_user center_pharmacy center_pharmacy center_invitations center_invitations
} >"$skipped_sql"
{
    if [[ "$sql" == "-" ]]; then cat; else cat "$sql"; fi
    cat "$post" "$checks"
} | awk -v pre="$pre" '{ print } /^START TRANSACTION;$/ && !done { while ((getline line < pre) > 0) print line; done = 1 }
    END { if (!done) { print "ERROR: el SQL no tiene START TRANSACTION" > "/dev/stderr"; exit 1 } }' \
    | { cat; cat "$skipped_sql"; } \
    | mariadb --defaults-extra-file="$target" --default-character-set=utf8mb4 --skip-column-names "$DB_DATABASE" >"$WORK_DIR/applied.out"

target_counts >"$WORK_DIR/after.tsv"
# Omitidas: filas de permisos de acceso que no se han vuelto a añadir a propósito (ver arriba).
awk -F'\t' '$1 == "omitidas" { print $2 "\t" $3 }' "$WORK_DIR/applied.out" >"$WORK_DIR/skipped.tsv"
report="$out/report-tenant-${tenant}-${stamp}.tsv"
{
    printf 'tabla\tcopia\tantes\tdespués\tomitidas\n'
    # Unión por nombre de tabla (nunca por posición de línea), en el orden de TENANT_TABLES.
    awk -F'\t' -v order="$(printf '%s\n' "${TENANT_TABLES[@]%%|*}")" '
        FILENAME == ARGV[1] { copy[$1] = $2; next }
        FILENAME == ARGV[2] { before[$1] = $2; next }
        FILENAME == ARGV[3] { after[$1] = $2; next }
        { skipped[$1] = $2 }
        END { n = split(order, tables, "\n"); for (i = 1; i <= n; i++) { t = tables[i]
            printf "%s\t%s\t%s\t%s\t%s\n", t, copy[t], before[t], after[t], (t in skipped ? skipped[t] : 0) } }
    ' "$WORK_DIR/snapshot.tsv" "$WORK_DIR/before.tsv" "$WORK_DIR/after.tsv" "$WORK_DIR/skipped.tsv"
} >"$report"
cat "$report"

# Verificación: nunca puede haber menos filas que antes, y debería haber las de la copia (salvo las omitidas).
lost=$(awk -F'\t' 'NR > 1 && $4 < $3 { print $1 }' "$report")
[[ -z "$lost" ]] || die "hay menos filas que antes en: ${lost//$'\n'/, } (¿se han borrado filas del cliente mientras se aplicaba? suspéndelo antes de aplicar)"
omitted=$(awk -F'\t' 'NR > 1 && $5 > 0 { printf "%s%s (%s)", sep, $1, $5; sep = ", " }' "$report")
if [[ -n "$omitted" ]]; then
    log "AVISO: no se han vuelto a añadir permisos de acceso a entidades que ya existían: ${omitted}. Con --restore-all-grants se insertarían"
fi
short=$(awk -F'\t' 'NR > 1 && $4 + $5 < $2 { print $1 }' "$report")
if [[ -n "$short" ]]; then
    log "AVISO: faltan filas de la copia (conflicto de clave única con otra fila actual) en: ${short//$'\n'/, }"
    log "Los datos insertados ya están confirmados; revisar ${report} y resolver a mano"
    exit 3
fi
log "restauración del cliente ${tenant} aplicada y verificada; informe en ${report}"
