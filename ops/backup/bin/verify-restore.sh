#!/usr/bin/env bash
# Comprueba una base restaurada (TARGET_DB_*): que existen las tablas básicas y hay migraciones, e imprime
# «tabla<TAB>filas» de todas las tablas por orden alfabético (recuento exacto, COUNT(*)).
SCRIPT_NAME=verify-restore
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

require_env DB_DATABASE TARGET_DB_HOST TARGET_DB_USER TARGET_DB_PASSWORD
start_work
target="$WORK_DIR/target.cnf"
write_defaults "$target" "$TARGET_DB_HOST" "${TARGET_DB_PORT:-3306}" "$TARGET_DB_USER" "$TARGET_DB_PASSWORD"

query() {
    mariadb --defaults-extra-file="$target" --batch --skip-column-names "$DB_DATABASE" -e "$1"
}

mapfile -t tables < <(query "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")

for required in migrations tenants users roles permissions; do
    grep -qxF "$required" <<<"$(printf '%s\n' "${tables[@]}")" || die "falta la tabla ${required}"
done
(($(query 'SELECT COUNT(*) FROM migrations') > 0)) || die "la tabla migrations está vacía"

for table in "${tables[@]}"; do
    printf '%s\t%s\n' "$table" "$(query "SELECT COUNT(*) FROM \`${table}\`")"
done
