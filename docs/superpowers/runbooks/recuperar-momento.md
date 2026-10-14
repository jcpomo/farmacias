# Recuperar la base entera a un momento exacto (Gesfar)

Para deshacer un daño que afecta a toda la base (borrado masivo, migración que destroza datos). Si solo afecta a un cliente, usar `recuperar-cliente.md`, que no toca a los demás.

Se restaura la última copia diaria anterior al momento elegido y, encima, los binlogs hasta ese momento (`mariadb-binlog --stop-datetime`). La pérdida máxima es lo escrito después de ese momento (y, como mucho, los 15 minutos de binlog aún no subidos).

## Antes de empezar

- Decidir el momento `T` en hora de Madrid (`YYYY-MM-DD HH:MM:SS`), justo antes del daño. El registro de auditoría (`audit_logs`) y los logs del servicio `api` ayudan a fecharlo. En el cambio de hora de octubre, la franja 02:00-02:59 ocurre dos veces: evitarla como `T`.
- Avisar a los clientes de que habrá una parada.
- **Dos sitios, y la clave privada solo en uno:**
  - **Máquina de restauración** (portátil de operaciones o VM temporal con Docker y este repositorio): ahí van la clave privada de `age` y las credenciales de solo lectura `gesfar-backup-reader`; se prepara como en `restauracion-prueba.md` («Qué hace falta» y paso 1). La base se reconstruye en un MariaDB temporal de esta máquina.
  - **Servidor de producción** (acceso por SSH, con el repositorio y la imagen de copias): nunca recibe la clave privada ni el `restore.env`; solo recibe el volcado ya descifrado de la base restaurada, por SSH.
- Variables de ayuda en el servidor (antes del paso 1; en **bash**). `GESFAR_BACKUP_IMAGE` es la imagen exacta del contenedor `backup` en marcha (la del paso 2 la usa para cifrar):

  ```bash
  set -o pipefail
  export GESFAR_PROJECT=<App Name del compose de producción en Dokploy>
  gesfar_container() { docker ps -aq -f "label=com.docker.compose.project=${GESFAR_PROJECT}" -f "label=com.docker.compose.service=$1" | head -n 1; }
  DB=$(gesfar_container mariadb)
  GESFAR_BACKUP_IMAGE=$(docker inspect --format '{{.Config.Image}}' "$(gesfar_container backup)")
  echo "$DB $GESFAR_BACKUP_IMAGE"   # los dos deben tener valor
  ```

## Pasos

1. **(Servidor) Parar la escritura y subir los últimos binlogs.** Modo mantenimiento (afecta a todos los contenedores porque se guarda en la base), parada de los procesos de fondo y una última subida para que los binlogs hasta ahora estén en S3:

   ```bash
   docker exec "$(gesfar_container api)" php artisan down --retry=60
   docker stop "$(gesfar_container worker)" "$(gesfar_container scheduler)"
   docker exec "$(gesfar_container backup)" backup-binlogs.sh
   docker stop "$(gesfar_container backup)"
   ```

2. **(Servidor) Guardar el estado actual** (prueba de lo que había y vía de vuelta), cifrado con la clave pública de las copias (no hace falta la privada). Con `pipefail` (fijado arriba) un fallo de `mariadb-dump` hace fallar la tubería; `test -s` comprueba que el fichero no ha quedado vacío. **No sigas** si no aparece «estado anterior guardado»:

   ```bash
   set -o pipefail
   ANTES=~/gesfar-antes-$(date +%F_%H%M).sql.zst.age
   docker exec "$DB" sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --triggers --events --hex-blob gesfar' \
       | docker run --rm -i --entrypoint sh "$GESFAR_BACKUP_IMAGE" -c "zstd -q | age -r '<BACKUP_AGE_RECIPIENT>'" \
       > "$ANTES" && test -s "$ANTES" && echo "estado anterior guardado en $ANTES"
   ```

3. **(Máquina de restauración) Restaurar en un MariaDB temporal**, conservándolo (`--keep`):

   ```bash
   export GESFAR_BACKUP_IMAGE=ghcr.io/<org>/gesfar-backup:main
   ops/backup/restore-test.sh --env-file ~/gesfar-restauracion/restore.env \
       --identity ~/gesfar-restauracion/age-identity.txt \
       --stop-datetime '<T>' --keep \
       --record docs/superpowers/runbooks/registro-restauraciones.md
   ```

   Anotar el nombre que imprime (`se conserva gesfar-restore-…`): es `TEMP`. Comprobar en la salida que `binlogs=` es mayor que 0 y que `last_binlog` cubre `T`; el script se detiene con `los binlogs subidos solo llegan hasta …` si no es así (en ese caso, volver al paso 1 y repetir la subida), con `falta el binlog …` o `hueco en los binlogs …` si falta alguno, y nunca carga sobre una base que ya tiene tablas.

4. **(Máquina de restauración) Comprobar el resultado** antes de tocar producción (que el dato dañado está bien y que lo de justo antes de `T` existe):

   ```bash
   docker exec -it "$TEMP" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" gesfar'
   ```

5. **Pasar la base restaurada al servidor como `gesfar_restaurada`** (el volcado viaja descifrado, pero por SSH). Ejecutarlo en **bash** (`bash` si la shell es otra) y con `pipefail`: sin él, un fallo a mitad de `mariadb-dump` o de SSH dejaría una base incompleta sin avisar. `REMOTE_DB` se calcula **en el servidor** (`docker ps --filter "id=$DB" --format '{{.Names}}'`, con `DB` del apartado anterior) y se copia aquí:

   ```bash
   set -o pipefail
   REMOTE_DB=<nombre del contenedor mariadb, calculado en el servidor>
   ssh <servidor> "docker exec $REMOTE_DB sh -c 'mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" -e \"CREATE DATABASE gesfar_restaurada CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci\"'"
   docker exec "$TEMP" sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --triggers --events --hex-blob gesfar' \
       | ssh <servidor> "docker exec -i $REMOTE_DB sh -c 'mariadb -uroot -p\"\$MARIADB_ROOT_PASSWORD\" gesfar_restaurada'"
   ```

6. **Verificar que `gesfar_restaurada` ha llegado completa.** Comparar las filas de cada tabla entre el MariaDB temporal (máquina de restauración) y `gesfar_restaurada` (servidor). **No sigas** al paso 7 si `diff` muestra diferencias, algún comando falla o no aparece «coinciden N tablas»: borrar `gesfar_restaurada` (`DROP DATABASE gesfar_restaurada`, nunca otra) y repetir el paso 5.

   ```bash
   set -o pipefail
   counts() { # comando que lee SQL por la entrada estándar y abre el cliente mariadb en la base
       local t
       for t in $(echo "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name" | "$@"); do
           printf '%s\t%s\n' "$t" "$(echo "SELECT COUNT(*) FROM \`$t\`" | "$@")"
       done
   }
   counts docker exec -i "$TEMP" sh -c 'mariadb -N -uroot -p"$MARIADB_ROOT_PASSWORD" gesfar' >local.tsv
   counts ssh <servidor> "docker exec -i $REMOTE_DB sh -c 'mariadb -N -uroot -p\"\$MARIADB_ROOT_PASSWORD\" gesfar_restaurada'" >remoto.tsv
   test -s local.tsv && diff local.tsv remoto.tsv && echo "coinciden $(wc -l <local.tsv) tablas"
   ```

7. **(Servidor) Intercambiar las tablas de golpe.** `RENAME TABLE` solo mueve tablas: no mueve vistas ni eventos, y falla si una tabla tiene disparadores (triggers) que cambiarían de base. Antes, comprobarlo; si devuelve filas, **parar y decidirlo con la persona responsable** (la restauración ya incluye esos objetos en `gesfar_restaurada`):

   ```bash
   docker exec -i "$DB" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "
     SELECT \"trigger\", trigger_name FROM information_schema.triggers WHERE trigger_schema IN (\"gesfar\",\"gesfar_restaurada\")
     UNION ALL SELECT \"view\", table_name FROM information_schema.views WHERE table_schema IN (\"gesfar\",\"gesfar_restaurada\")
     UNION ALL SELECT \"event\", event_name FROM information_schema.events WHERE event_schema IN (\"gesfar\",\"gesfar_restaurada\")"'
   ```

   Si no devuelve nada (una sola sentencia `RENAME TABLE`, atómica; los permisos de `gesfar_app`, `gesfar_migrate` y `gesfar_backup` son sobre la base `gesfar` y siguen valiendo):

   ```bash
   docker exec -i "$DB" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD"' <<'SQL'
   CREATE DATABASE gesfar_rota CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   SET SESSION group_concat_max_len = 1000000;
   SELECT CONCAT('RENAME TABLE ',
       (SELECT GROUP_CONCAT(CONCAT('`gesfar`.`', table_name, '` TO `gesfar_rota`.`', table_name, '`'))
          FROM information_schema.tables WHERE table_schema = 'gesfar'),
       ', ',
       (SELECT GROUP_CONCAT(CONCAT('`gesfar_restaurada`.`', table_name, '` TO `gesfar`.`', table_name, '`'))
          FROM information_schema.tables WHERE table_schema = 'gesfar_restaurada'))
   INTO @swap;
   PREPARE swap FROM @swap;
   EXECUTE swap;
   DEALLOCATE PREPARE swap;
   SQL
   ```

   **Justo después, volver a poner el modo mantenimiento:** el modo mantenimiento se guarda en la caché de la base (`APP_MAINTENANCE_STORE=database`) y la base restaurada es de antes del paso 1, así que el intercambio lo ha quitado y la API vuelve a aceptar escrituras:

   ```bash
   docker exec "$(gesfar_container api)" php artisan down --retry=60
   ```

8. **(Servidor) Volver a arrancar.** Volver a desplegar la misma etiqueta en Dokploy (ejecuta `migrate`, que no debería tener nada pendiente, y recrea `api`, `worker`, `scheduler` y `backup`; con el modo mantenimiento, el worker y el planificador no ejecutan nada). **Primero la copia nueva y después abrir**, para que nada se escriba en la base restaurada sin una copia base de la que partir:

   ```bash
   docker exec "$(gesfar_container backup)" backup-daily.sh   # debe terminar con «copia diaria terminada»
   docker exec "$(gesfar_container api)" php artisan up
   curl -fsS https://api.<dominio>/up
   ```

   **No hay recuperación a un momento a través del intercambio:** los binlogs de antes del paso 7 son de la base dañada y los de después, de la restaurada. Desde ahora, un momento posterior al intercambio se recupera con la copia de este paso y los binlogs siguientes; uno anterior a `T`, con las copias de siempre; y el tramo entre `T` y el intercambio solo está en `gesfar_rota` y en `~/gesfar-antes-….sql.zst.age`. (La copia de este paso se hace con la API en mantenimiento: si algún día se restaura, terminar con `php artisan up`.)

9. **Limpiar.** En la máquina de restauración: borrar el temporal (`docker rm -f -v "$TEMP" && docker network rm "${TEMP}-net"`) y los secretos (`restauracion-prueba.md`, paso 6; si es una VM, destruirla). En el servidor, conservar `gesfar_rota` y `~/gesfar-antes-….sql.zst.age` 30 días como prueba; después, con la confirmación de la persona responsable, borrar `gesfar_rota` (`DROP DATABASE gesfar_rota`, nunca otra base).

## Qué no se recupera así

- Los archivos de S3: el bucket es versionado; si se borraron archivos, recuperar sus versiones (`recuperar-cliente.md`, «Archivos»).
- Los emails y avisos enviados después de `T` ya salieron; los trabajos en cola posteriores a `T` se pierden (revisar `failed_jobs`).
