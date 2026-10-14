# Recuperar la base entera a un momento exacto (Gesfar)

Para deshacer un daño que afecta a toda la base (borrado masivo, migración que destroza datos). Si solo afecta a un cliente, usar `recuperar-cliente.md`, que no toca a los demás.

Se restaura la última copia diaria anterior al momento elegido y, encima, los binlogs hasta ese momento (`mariadb-binlog --stop-datetime`). La pérdida máxima es lo escrito después de ese momento (y, como mucho, los 15 minutos de binlog aún no subidos).

## Antes de empezar

- Decidir el momento `T` en hora de Madrid (`YYYY-MM-DD HH:MM:SS`), justo antes del daño. El registro de auditoría (`audit_logs`) y los logs del servicio `api` ayudan a fecharlo.
- Avisar a los clientes de que habrá una parada.
- En el servidor, con una copia del repositorio y la imagen de copias (`restauracion-prueba.md`, «Qué hace falta»). Variables de ayuda:

  ```bash
  export GESFAR_PROJECT=<App Name del compose de producción en Dokploy>
  export GESFAR_BACKUP_IMAGE=ghcr.io/<org>/gesfar-backup:main
  gesfar_container() { docker ps -aq -f "label=com.docker.compose.project=${GESFAR_PROJECT}" -f "label=com.docker.compose.service=$1" | head -n 1; }
  DB=$(gesfar_container mariadb)
  ```

## Pasos

1. **Parar la escritura.** Modo mantenimiento (afecta a todos los contenedores porque se guarda en la base) y parada de los procesos de fondo:

   ```bash
   docker exec "$(gesfar_container api)" php artisan down --retry=60
   docker stop "$(gesfar_container worker)" "$(gesfar_container scheduler)" "$(gesfar_container backup)"
   ```

2. **Guardar el estado actual** (prueba de lo que había y vía de vuelta), cifrado con la clave pública de las copias:

   ```bash
   docker exec "$DB" sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --triggers --events --hex-blob gesfar' \
       | docker run --rm -i "$GESFAR_BACKUP_IMAGE" sh -c "zstd -q | age -r '<BACKUP_AGE_RECIPIENT>'" \
       > ~/gesfar-antes-$(date +%F_%H%M).sql.zst.age
   ```

3. **Restaurar en un MariaDB temporal** en la red interna del proyecto, conservándolo (`--keep`):

   ```bash
   ops/backup/restore-test.sh --env-file ~/gesfar-restauracion/restore.env \
       --identity ~/gesfar-restauracion/age-identity.txt \
       --network "${GESFAR_PROJECT}_internal" --stop-datetime '<T>' --keep \
       --record docs/superpowers/runbooks/registro-restauraciones.md
   ```

   Anotar el nombre que imprime (`se conserva gesfar-restore-…`): es `TEMP`.

4. **Comprobar el resultado** en el temporal antes de tocar producción (que el dato dañado está bien y que lo de justo antes de `T` existe):

   ```bash
   docker exec -it "$TEMP" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" gesfar'
   ```

5. **Copiar la base restaurada a producción como `gesfar_restaurada`:**

   ```bash
   docker exec "$DB" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "CREATE DATABASE gesfar_restaurada CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"'
   docker exec "$TEMP" sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --triggers --events --hex-blob gesfar' \
       | docker exec -i "$DB" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" gesfar_restaurada'
   ```

6. **Intercambiar las tablas de golpe** (una sola sentencia `RENAME TABLE`, atómica; los permisos de `gesfar_app`, `gesfar_migrate` y `gesfar_backup` son sobre la base `gesfar` y siguen valiendo):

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

7. **Volver a arrancar.** Volver a desplegar la misma etiqueta en Dokploy (ejecuta `migrate`, que no debería tener nada pendiente, y recrea `api`, `worker`, `scheduler` y `backup`); después:

   ```bash
   docker exec "$(gesfar_container api)" php artisan up
   docker exec "$(gesfar_container backup)" backup-daily.sh   # copia nueva: empieza un tramo limpio
   curl -fsS https://api.<dominio>/up
   ```

8. **Limpiar.** Borrar el temporal (`docker rm -f -v "$TEMP"`) y los secretos (`restauracion-prueba.md`, paso 6). Conservar `gesfar_rota` y `~/gesfar-antes-….sql.zst.age` 30 días como prueba; después, con la confirmación de la persona responsable, borrar `gesfar_rota` en producción (`DROP DATABASE gesfar_rota`, nunca otra base).

## Qué no se recupera así

- Los archivos de S3: el bucket es versionado; si se borraron archivos, recuperar sus versiones (`recuperar-cliente.md`, «Archivos»).
- Los emails y avisos enviados después de `T` ya salieron; los trabajos en cola posteriores a `T` se pierden (revisar `failed_jobs`).
