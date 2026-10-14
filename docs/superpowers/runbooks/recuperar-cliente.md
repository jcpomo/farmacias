# Recuperar los datos de un solo cliente (Gesfar)

Para cuando un cliente pierde datos (borrado por error, fallo que afecta solo a sus filas) y el resto de clientes sigue trabajando. `ops/backup/restore-tenant.sh` restaura la copia en un MariaDB temporal, extrae solo las filas de ese cliente (todas las tablas con `tenant_id`, sus roles por `team_id` y las tablas intermedias, en orden de claves ajenas) y las inserta en producción **si faltan**, sin tocar a los demás clientes. Todo va en una transacción que se deshace si el SQL llega incompleto o alguna fila quedaría huérfana.

Para exportar todos los datos de un cliente (portabilidad del RGPD o antes de darlo de baja), ver «Exportar un cliente» al final.

## Qué hace y qué no

- **Recupera** filas borradas: las inserta con su id original (`INSERT … ON DUPLICATE KEY UPDATE c = c`, en modo SQL estricto: solo se ignoran las claves duplicadas; una columna sin valor o un tipo incorrecto detienen todo y se deshace).
- **No devuelve permisos a quien sigue existiendo.** Por defecto, una fila de `model_has_roles`, `model_has_permissions`, `role_has_permissions`, `pharmacy_user`, `center_user` o `center_pharmacy` solo se inserta si alguna de sus entidades (usuario, rol, farmacia, centro) se recrea en esta recuperación; las de usuarios, roles, farmacias y centros que ya existen no se tocan, para no devolver un acceso que alguien quitó a propósito después de `T`. De las invitaciones de centros (`center_invitations`) no vuelven las pendientes y aún utilizables que se borraron después de `T` (son un acceso); las usadas, revocadas o caducadas, y las que enlaza un centro recuperado, sí. El informe cuenta lo omitido en la columna «omitidas». Un usuario borrado vuelve con el rol y las farmacias que tenía. Las listas previas se limitan a 16 MB (unas 400.000 filas de permisos por cliente): si no caben, el script aborta con «la lista previa … está incompleta» sin insertar nada (entonces, `--restore-all-grants`). `--restore-all-grants` lo inserta todo (puede devolver accesos revocados; usarlo solo si se ha revisado el diff de abajo).
- **No deshace cambios** en filas que siguen existiendo (se conservan los valores actuales). Para revertir un cambio concreto, el SQL generado trae los valores de la copia: copiar los de esa fila a un `UPDATE` revisado y aplicarlo a mano.
- **No restaura** tokens de acceso, enlaces de contraseña ni retos de verificación en dos pasos (no son datos del cliente; `TENANT_EXCLUDED_TABLES`). Los usuarios recuperados entran con su contraseña de entonces.
- Si una fila de la copia choca con una clave única ya usada (por ejemplo, un email que ahora tiene otro usuario), no se inserta: el script termina con código 3 y el informe lo muestra (columna «después» por debajo de «copia»). Lo demás ya está confirmado; la fila se resuelve a mano.
- Si el esquema cambió desde la copia (una migración que quita o renombra columnas de las tablas de cliente), el `INSERT` falla y no se inserta nada. Una tabla que la copia aún no tiene se omite con un aviso.
- Si alguien añade una tabla con `tenant_id`/`team_id` (o que cuelga por clave ajena de una tabla de cliente) y no se actualiza `TENANT_TABLES` (`ops/backup/bin/lib.sh`), `extract-tenant.sh --check-schema` falla y la recuperación no empieza (la CI y `ops/backup/test.sh` también lo comprueban).

## Dos sitios, y la clave privada solo en uno

- **Máquina de restauración** (portátil de operaciones o VM temporal con Docker y este repositorio): ahí van la clave privada de `age` y las credenciales de solo lectura `gesfar-backup-reader`; se prepara como en `restauracion-prueba.md` («Qué hace falta» y paso 1). La base de la copia se reconstruye en un MariaDB temporal de esta máquina y de ahí sale el SQL del cliente.
- **Servidor de producción** (acceso por SSH, con el repositorio y la imagen de copias): **nunca** recibe la clave privada ni el `restore.env`. Solo recibe el SQL de ese cliente, por SSH y por la entrada estándar de `apply-tenant.sh`; no queda en su disco. La copia de lo que había antes se guarda cifrada con la clave pública de las copias.

## Pasos

1. **Identificar el cliente y el momento.** El id sale del panel de plataforma (ficha del cliente) y el momento `T` (hora de Madrid), del registro de auditoría del cliente o de lo que cuente. Elegir un `T` anterior al daño. En el cambio de hora de octubre, evitar la franja 02:00-02:59 (ocurre dos veces).

2. **(Máquina de restauración) Preparar los secretos** como en `restauracion-prueba.md` (paso 1) y la imagen:

   ```bash
   export GESFAR_BACKUP_IMAGE=ghcr.io/<org>/gesfar-backup:main
   ```

3. **(Máquina de restauración) Extraer el cliente** (no toca producción):

   ```bash
   ops/backup/restore-tenant.sh --tenant <id> --env-file ~/gesfar-restauracion/restore.env \
       --identity ~/gesfar-restauracion/age-identity.txt --out ~/gesfar-restauracion/cliente-<id> \
       --stop-datetime '<T>'
   ```

   Deja en `cliente-<id>/` el SQL (`tenant-<id>-<fecha>.sql`, **datos en claro**: borrarlo al terminar) y el recuento por tabla de la copia (`…-copia.tsv`). Revisarlos: las tablas que interesan deben tener filas. Si falla con `los binlogs subidos solo llegan hasta …` o `falta el binlog …`, ver `restauracion-prueba.md` («Si falla»).

   Antes de aplicar, si el daño incluyó cambios de permisos, ver qué diferencia hay en esas tablas entre la copia y producción (en la máquina de restauración, con `restore-tenant.sh --keep`, y en el servidor): por ejemplo `SELECT model_id, role_id FROM model_has_roles WHERE team_id = <id>` en ambos y `diff`. Lo que esté en la copia y no en producción solo volverá si su usuario/rol/farmacia/centro también falta en producción, o con `--restore-all-grants`.

4. **(Servidor) Preparar el destino.** Un pequeño script que lee el SQL de la entrada estándar y lo pasa a `apply-tenant.sh` en un contenedor de la imagen de copias, unido a la red interna de la base. No contiene secretos (la contraseña de `gesfar_app` se lee de la `api` al ejecutarlo). `<BACKUP_AGE_RECIPIENT>` es la clave **pública** de las copias:

   ```bash
   mkdir -p -m 700 ~/cliente-<id>
   cat > ~/cliente-<id>/aplicar.sh <<'SH'
   #!/usr/bin/env bash
   set -Eeuo pipefail
   PROJECT=<App Name del compose de producción en Dokploy>
   IMAGE=ghcr.io/<org>/gesfar-backup:main
   API=$(docker ps -q -f "label=com.docker.compose.project=${PROJECT}" -f "label=com.docker.compose.service=api" | head -n 1)
   TARGET_DB_PASSWORD=$(docker exec "$API" printenv DB_PASSWORD)
   export TARGET_DB_PASSWORD
   exec docker run --rm -i --user "$(id -u):$(id -g)" --network "${PROJECT}_internal" -e HOME=/tmp -e TMPDIR=/tmp -e ALERT_ON_FAILURE=false \
       -e DB_DATABASE=gesfar -e TARGET_DB_HOST=gesfar-mariadb -e TARGET_DB_USER=gesfar_app -e TARGET_DB_PASSWORD \
       -v "$HOME/cliente-<id>:/out" "$IMAGE" \
       apply-tenant.sh --tenant <id> --sql - --copy-counts /out/copia.tsv --out /out --encrypt-to <BACKUP_AGE_RECIPIENT> "$@"
   SH
   ```

5. **Suspender al cliente y aplicar en producción.** Antes, suspender al cliente desde el panel de plataforma (Super-administrador): es obligatorio, porque la fotografía previa y los `DELETE` de permisos leen las filas actuales y una escritura concurrente las falsearía; además, así nadie escribe ni borra sus filas mientras se aplica (si alguien lo hace, el script lo detecta y falla con «hay menos filas que antes»; vuelve a ejecutarlo con el cliente suspendido). Después se reactiva. El recuento de la copia viaja aparte (no son datos personales) y el SQL por la entrada estándar de SSH, directo a `apply-tenant.sh`; no se escribe en el disco del servidor. El código de salida de `ssh` es el de `apply-tenant.sh`; si el SQL se cortara por el camino, la marca de extracción completa falta y no se confirma nada. Con `--restore-all-grants` al final del comando de `ssh` (se pasa a `aplicar.sh`) se insertan todos los permisos:

   ```bash
   scp ~/gesfar-restauracion/cliente-<id>/tenant-<id>-*-copia.tsv <servidor>:cliente-<id>/copia.tsv
   ssh <servidor> 'bash ~/cliente-<id>/aplicar.sh' < ~/gesfar-restauracion/cliente-<id>/tenant-<id>-<fecha>.sql
   ```

   Resultado:

   - Imprime el informe `tabla  copia  antes  después`, lo guarda como `~/cliente-<id>/report-tenant-<id>-<fecha>.tsv` en el servidor y deja `before-tenant-<id>-<fecha>.sql.age`: las filas que tenía el cliente antes de aplicar, cifradas (se descifran con la clave privada, en la máquina de restauración: `age -d -i age-identity.txt <archivo>`).
   - Termina con «aplicada y verificada» si, en todas las tablas del cliente, «después» no es menor que «antes» y «después» más «omitidas» no es menor que «copia». La alarma «hay menos filas que antes» no debería saltar nunca con el cliente suspendido: solo ocurre si otra escritura borró filas mientras se aplicaba (el script nunca borra filas existentes; solo quita, dentro de la transacción, las filas de permisos que él mismo acaba de insertar y que no corresponden). Un código de salida 3 es el aviso de conflicto de clave única descrito arriba.
   - Error `Gesfar: filas huérfanas en <tabla>.<columna>`: no se ha insertado nada (la transacción se deshizo). Falta en producción una fila a la que apunta la copia, normalmente de otra tabla del mismo cliente borrada después de `T`. Revisar esa tabla (o elegir un `T` más cercano al daño) y repetir.
   - Error `el SQL del cliente está incompleto o es de otro cliente`: la tubería se cortó o el SQL no es del cliente indicado; no se ha insertado nada. Repetir el paso 5.

   Si la máquina de restauración llega directamente a la base de destino (staging, o una VM en la misma red de Docker), `restore-tenant.sh … --apply --target-env-file destino.env --network <red> [--yes]` hace los pasos 3 y 5 de una vez (`destino.env` con `TARGET_DB_HOST`, `TARGET_DB_PORT`, `TARGET_DB_USER=gesfar_app` y `TARGET_DB_PASSWORD`); pide escribir el id del cliente para confirmar. No usarlo contra producción desde fuera del servidor sin un túnel.

6. **(Servidor) Después de aplicar:** reactivar al cliente en el panel de plataforma y vaciar la caché de permisos:

   ```bash
   export GESFAR_PROJECT=<App Name del compose de producción en Dokploy>
   docker exec "$(docker ps -q -f "label=com.docker.compose.project=${GESFAR_PROJECT}" -f "label=com.docker.compose.service=api" | head -n 1)" php artisan permission:cache-reset
   ```

   Comprobar en la web, con un usuario del cliente (o pidiéndoselo), que los datos han vuelto. Recuperar sus archivos si hacía falta (siguiente apartado).

7. **Limpiar.** En la máquina de restauración: borrar el SQL en claro y los secretos (`restauracion-prueba.md`, paso 6). En el servidor, `aplicar.sh`, el informe y `before-tenant-….sql.age` (cifrado) se conservan 30 días como prueba y se borran después.

8. **Dejar constancia:** fecha, cliente, `T`, quién lo pidió y el informe, en la incidencia o el ticket del cliente.

## Archivos (S3)

El bucket de archivos es versionado: un archivo borrado tiene un «delete marker» encima de su última versión durante 90 días. Las rutas son `tenants/<id>/…`. **Solo se quitan los marcadores de los archivos cuyas filas de `files` se han recuperado en el paso 5:** los demás archivos borrados del cliente (los que borró a propósito y no se han recuperado) deben seguir borrados.

1. **(Servidor) Rutas de los archivos que el cliente tiene ahora en `files`** (tras el paso 5 incluyen las recuperadas; las de los archivos borrados a propósito no están):

   ```bash
   docker exec "$(docker ps -q -f "label=com.docker.compose.project=${GESFAR_PROJECT}" -f "label=com.docker.compose.service=mariadb" | head -n 1)" \
       sh -c 'mariadb -N -uroot -p"$MARIADB_ROOT_PASSWORD" gesfar -e "SELECT path FROM files WHERE tenant_id = <id> AND disk = \"files\" ORDER BY path"' > rutas.txt
   wc -l rutas.txt
   ```

2. **(Con un usuario de administración, no el de la API)** marcadores vigentes del cliente y, de ellos, solo los de esas rutas:

   ```bash
   aws s3api list-object-versions --bucket gesfar-files-production --prefix "tenants/<id>/" \
       --query 'DeleteMarkers[?IsLatest].[Key,VersionId]' --output text > marcadores.txt
   awk -F '\t' 'NR == FNR { keep[$0] = 1; next } ($1 in keep)' rutas.txt marcadores.txt > quitar.txt
   wc -l marcadores.txt quitar.txt   # revisar: quitar.txt solo trae archivos recuperados
   # Quitar cada marcador devuelve el archivo a su última versión
   while IFS=$'\t' read -r key version; do
       aws s3api delete-object --bucket gesfar-files-production --key "$key" --version-id "$version"
   done < quitar.txt
   ```

Un marcador de `marcadores.txt` que no está en `quitar.txt` es un archivo que el cliente no ha recuperado: se deja. Si una ruta de `rutas.txt` no tiene marcador ni versión, el archivo se perdió antes de los 90 días de versiones (anotarlo en el informe).

## Exportar un cliente (portabilidad, RGPD)

`gesfar:export-tenant` (hito 7A) genera un ZIP con un JSON por tabla (sin contraseñas, tokens ni claves de 2FA; los campos cifrados de las incidencias salen descifrados) y sus archivos, cifrado con `age` para `EXPORT_AGE_RECIPIENT`, y lo sube a `exports/` del bucket de copias:

```bash
docker exec "$(docker ps -q -f "label=com.docker.compose.project=${GESFAR_PROJECT}" -f "label=com.docker.compose.service=api" | head -n 1)" php artisan gesfar:export-tenant <id>
# imprime «Exportación cifrada del cliente <id> guardada en …exports/tenant-<id>-<fecha>-<código>.zip.age»
```

Para entregarlo, en la máquina de restauración (la clave privada de exportaciones, la pareja de `EXPORT_AGE_RECIPIENT`, nunca está en el servidor):

```bash
aws s3 cp s3://gesfar-backups/exports/tenant-<id>-<fecha>-<código>.zip.age .   # credenciales gesfar-backup-reader
age -d -i <clave privada de exportaciones> -o cliente-<id>.zip tenant-<id>-<fecha>-<código>.zip.age
```

Enviar el ZIP al cliente por un canal seguro (enlace con caducidad) y borrar la copia descifrada al terminar. Anotar la entrega (fecha, quién la pidió y cómo se verificó su identidad). `gesfar:purge-tenants` exporta igual antes de purgar (`EXPORT_BEFORE_PURGE=true`); las exportaciones caducan a los 400 días (ciclo de vida de `exports/`).
