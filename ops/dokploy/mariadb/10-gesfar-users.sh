#!/bin/bash
set -euo pipefail
: "${MARIADB_DATABASE:?}" "${MARIADB_ROOT_PASSWORD:?}" "${GESFAR_APP_PASSWORD:?}" "${GESFAR_MIGRATE_PASSWORD:?}" "${GESFAR_BACKUP_PASSWORD:?}"
sql_quote() {
    local value=${1//\\/\\\\}
    printf "'%s'" "${value//\'/\'\'}"
}
db="\`${MARIADB_DATABASE}\`"
MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb --protocol=socket -uroot <<SQL
CREATE USER IF NOT EXISTS 'gesfar_app'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_APP_PASSWORD");
ALTER USER 'gesfar_app'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_APP_PASSWORD");
GRANT SELECT, INSERT, UPDATE, DELETE, LOCK TABLES ON ${db}.* TO 'gesfar_app'@'%';
CREATE USER IF NOT EXISTS 'gesfar_migrate'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_MIGRATE_PASSWORD");
ALTER USER 'gesfar_migrate'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_MIGRATE_PASSWORD");
GRANT SELECT, INSERT, UPDATE, DELETE, LOCK TABLES, ALTER, CREATE, DROP, INDEX, REFERENCES ON ${db}.* TO 'gesfar_migrate'@'%';
CREATE USER IF NOT EXISTS 'gesfar_backup'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_BACKUP_PASSWORD");
ALTER USER 'gesfar_backup'@'%' IDENTIFIED BY $(sql_quote "$GESFAR_BACKUP_PASSWORD");
GRANT SELECT, LOCK TABLES, SHOW VIEW, EVENT, TRIGGER ON ${db}.* TO 'gesfar_backup'@'%';
GRANT RELOAD, REPLICATION CLIENT, BINLOG MONITOR ON *.* TO 'gesfar_backup'@'%';
FLUSH PRIVILEGES;
SQL
