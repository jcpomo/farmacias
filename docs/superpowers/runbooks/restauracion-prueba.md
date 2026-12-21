# Prueba de restauración mensual (Gesfar)

Comprueba, una vez al mes y siempre después de cambiar algo de las copias, que la última copia diaria y sus binlogs se pueden restaurar. Lo hace `ops/backup/restore-test.sh`: descarga la copia, comprueba su SHA-256 con el manifiesto, la descifra con la clave privada de `age`, la carga en un MariaDB temporal, aplica los binlogs, comprueba que existen las tablas básicas y que hay migraciones, cuenta las filas de cada tabla, destruye el MariaDB temporal y apunta el resultado en `registro-restauraciones.md`.

Nunca toca la base de producción ni la de desarrollo: todo ocurre en un contenedor temporal sin volumen ni puerto publicado.

## Qué hace falta

- Un equipo con Docker y una copia del repositorio (el portátil de operaciones o una máquina virtual temporal de restauración; **nunca el servidor de producción**: la clave privada de `age` no puede estar en él).
- La imagen de copias: `docker login ghcr.io` (token con `read:packages`) y `docker pull ghcr.io/<org>/gesfar-backup:main`.
- Del gestor de contraseñas:
  - las credenciales del usuario IAM **gesfar-backup-reader** (solo lectura del bucket de copias);
  - la **clave privada de age de las copias** (la pareja de `BACKUP_AGE_RECIPIENT`). Si se ha rotado en los últimos 400 días, también las anteriores (ver `rotar-claves.md`).

## Pasos

1. Preparar los secretos en una carpeta temporal que solo pueda leer tu usuario:

   ```bash
   umask 077
   mkdir -p ~/gesfar-restauracion && cd ~/gesfar-restauracion
   cat > restore.env <<'ENV'
   BACKUP_BUCKET=gesfar-backups
   DB_DATABASE=gesfar
   AWS_ACCESS_KEY_ID=<gesfar-backup-reader>
   AWS_SECRET_ACCESS_KEY=<gesfar-backup-reader>
   AWS_DEFAULT_REGION=eu-south-2
   ENV
   # Pegar la clave privada (AGE-SECRET-KEY-1…) desde el gestor de contraseñas; si hay varias, una por línea.
   cat > age-identity.txt
   ```

2. Ejecutar la prueba desde la raíz del repositorio:

   ```bash
   export GESFAR_BACKUP_IMAGE=ghcr.io/<org>/gesfar-backup:main
   ops/backup/restore-test.sh --env-file ~/gesfar-restauracion/restore.env \
       --identity ~/gesfar-restauracion/age-identity.txt \
       --report ~/gesfar-restauracion/recuento.tsv \
       --record docs/superpowers/runbooks/registro-restauraciones.md
   ```

   Salida esperada (las cifras cambian):

   ```
   … MariaDB temporal gesfar-restore-20261102093000-4242 listo
   … [restore-db] descargando db/daily/2026-11-02_033000.sql.zst.age
   … [restore-db] aplicando 26 binlogs (mysql-bin.000412:1543 → mysql-bin.000437)
   … prueba de restauración correcta: 45 tablas, 18342 filas
   ```

3. Revisar el resultado: `binlogs=` debe ser mayor que 0 y `last_binlog` ser de los últimos días (una copia diaria con 0 binlogs o con un último binlog antiguo indica que `backup-binlogs.sh` no está subiendo). Después revisar el recuento (`recuento.tsv`): `tenants`, `users`, `pharmacies`, `centers`, `shipments` e `incidents` deben tener filas y parecerse a lo que se ve en el panel de plataforma. Una tabla de cliente a cero que en producción tiene datos es un fallo aunque el script diga «correcta».

4. Comprobar los archivos: la réplica de un archivo subido en los últimos días debe estar completada.

   ```bash
   aws s3api head-object --bucket gesfar-files-production --key <clave de un archivo reciente> \
       --query ReplicationStatus --output text   # COMPLETED
   ```

5. Si ya existe la aplicación de monitorización propia y se configuraron `BACKUP_HEARTBEAT_URL`/`BACKUP_BINLOG_HEARTBEAT_URL`, comprobar que ha recibido la señal de la última copia diaria y la de los binlogs de la última hora; si no (vacías), comprobar que la copia de hoy o de ayer está en `db/daily/` y que no ha llegado ninguna alerta de copias a `OPS_ALERT_EMAIL` desde la última prueba.

6. Confirmar el registro en el repositorio y borrar los secretos. `main` y `develop` solo aceptan PR: el registro va en una rama propia desde `develop` y un PR hacia `develop` (llega a `main` con la siguiente publicación):

   ```bash
   git switch develop && git pull --ff-only
   git switch -c "ops/restauracion-$(date +%F)"
   git add docs/superpowers/runbooks/registro-restauraciones.md
   git commit -m "docs(ops): prueba de restauración $(date +%F)"
   git push -u origin HEAD
   gh pr create --base develop --title "docs(ops): prueba de restauración $(date +%F)" --body "Registro de la prueba de restauración mensual."
   rm -P ~/gesfar-restauracion/age-identity.txt 2>/dev/null || shred -u ~/gesfar-restauracion/age-identity.txt
   rm -rf ~/gesfar-restauracion
   ```

## Si falla

| Mensaje | Qué significa | Qué hacer |
|---|---|---|
| `no hay ninguna copia diaria` | No hay manifiestos en `db/daily/` (o ninguno anterior a `--stop-datetime`) | Revisar los logs del servicio `backup` en Dokploy y las alertas en `OPS_ALERT_EMAIL`; lanzar `backup-daily.sh` a mano (`despliegue.md`, «Copias a mano») |
| `el SHA-256 … no coincide con el manifiesto` | La copia está dañada o incompleta | Restaurar la copia anterior con `--stop-datetime` (la diaria previa) y abrir incidencia |
| `falta el binlog …` / `hueco en los binlogs` | Falta algún binlog entre la copia y ahora: la recuperación a un momento exacto no es fiable en ese tramo | Revisar los logs de `backup-binlogs.sh`; hacer una copia diaria a mano para empezar un tramo nuevo |
| `age: error: no identity matched any of the recipients` | La clave privada no es la de esa copia | Usar la clave correcta (o todas las vigentes en el mismo fichero) |
| `falta la tabla …` / `la tabla migrations está vacía` | La copia no es de Gesfar o está vacía | Incidencia grave: revisar `DB_DATABASE` y `DB_USERNAME` del servicio `backup` |

Un fallo también queda en el registro (resultado `FALLO`): no se borra la línea.

## Restaurar a otro momento

`--stop-datetime 'YYYY-MM-DD HH:MM:SS'` (hora de Madrid) restaura hasta ese instante. En el cambio de hora de octubre (03:00 → 02:00) la hora 02:00-02:59 ocurre dos veces y es ambigua: pedir un instante fuera de esa franja o confirmar el resultado con los datos. El script falla si los binlogs subidos no llegan hasta esa hora; para usar el resultado como base nueva, ver `recuperar-momento.md`.
