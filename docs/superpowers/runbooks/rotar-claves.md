# Rotar claves y secretos (Gesfar)

Cuándo: al salir alguien con acceso, ante cualquier sospecha (`incidente-seguridad.md`) y, como mínimo, una vez al año. Cada rotación se anota (fecha, qué, quién) en el gestor de contraseñas. Las claves viven fuera del servidor y aparte de las copias: gestor de contraseñas y copia offline (`instalacion-produccion.md`, «Claves»). La clave privada de age no llega nunca al servidor.

Variables de ayuda en el servidor: las de `despliegue.md` (`GESFAR_PROJECT` = App Name del compose en Dokploy; todo `docker compose` manual lleva el mismo `-p`).

## APP_KEY (cifrado de la aplicación)

Cifra las incidencias (descripción, notas de resolución, comentarios), el secreto de verificación en dos pasos y los trabajos en cola. Sin la clave, esos datos no se pueden leer ni desde las copias.

1. Generar la nueva: `docker run --rm --entrypoint php ghcr.io/<org>/gesfar-api:<sha> artisan key:generate --show`. Guardarla en el gestor junto a la anterior (con fechas).
2. En Dokploy: `APP_PREVIOUS_KEYS=<clave actual>` (si ya había, separadas por comas, la más reciente primero) y `APP_KEY=<nueva>` → Deploy. Laravel cifra con la nueva y descifra con cualquiera de las dos.
3. Re-cifrar con la nueva lo que está en la base. **En modo mantenimiento**: el script lee y reescribe cada fila, y una edición de un usuario entre la lectura y la escritura se perdería. `gesfar api php artisan down --retry=60` antes (la API responde 503; `/up` sigue respondiendo) y `gesfar api php artisan up` al terminar; no lo ejecutes con la aplicación en marcha. El usuario `gesfar_app` puede actualizar:

   ```bash
   docker exec -i "$(gesfar_container api)" php artisan tinker <<'PHP'
   $columns = ['incidents' => ['description', 'resolution_notes'], 'incident_comments' => ['body'], 'users' => ['two_factor_secret']];
   $total = 0;
   foreach ($columns as $table => $fields) {
       if (! \Illuminate\Support\Facades\Schema::hasColumns($table, $fields)) { echo "Se omite {$table}: faltan columnas".PHP_EOL; continue; }
       \Illuminate\Support\Facades\DB::table($table)->select(array_merge(['id'], $fields))->orderBy('id')->chunkById(500, function ($rows) use ($table, $fields, &$total): void {
           foreach ($rows as $row) {
               $changes = [];
               foreach ($fields as $field) {
                   if ($row->{$field} !== null) { $changes[$field] = \Illuminate\Support\Facades\Crypt::encryptString(\Illuminate\Support\Facades\Crypt::decryptString($row->{$field})); }
               }
               if ($changes !== []) { \Illuminate\Support\Facades\DB::table($table)->where('id', $row->id)->update($changes); $total++; }
           }
       });
   }
   echo "Filas re-cifradas: {$total}".PHP_EOL;
   PHP
   ```

   (Fuera del `down`, parar también el worker y el planificador evita trabajos que escriban estas tablas: `docker stop "$(gesfar_container worker)" "$(gesfar_container scheduler)"`; arrancarlos de nuevo con `docker start` o con un Deploy.)

   La lista de columnas son todas las que tienen el cast `encrypted` en `api/app/Models`; comprobarla antes con `grep -rn "'encrypted'" api/app/Models` y añadir las nuevas.
4. Esperar a que la cola se vacíe (los trabajos encolados antes del cambio llevan la clave anterior) y a que pasen 400 días antes de olvidar la anterior: las copias de ese periodo la necesitan para leer los campos cifrados. Pasado ese plazo, quitarla de `APP_PREVIOUS_KEYS` → Deploy.

## Claves de age (copias y exportaciones)

Las copias se cifran con `BACKUP_AGE_RECIPIENT` y las exportaciones con `EXPORT_AGE_RECIPIENT` (parejas distintas; staging, las suyas). Solo la clave **pública** está en el servidor; la privada, solo en el gestor, la copia offline y la máquina de restauración mientras se restaura.

1. En el equipo de operaciones (no en el servidor): `docker run --rm ghcr.io/<org>/gesfar-backup:main age-keygen` → guardar la salida completa en el gestor (la línea `AGE-SECRET-KEY-…` es la privada; `# public key: age1…`, la pública) y en la copia offline.
2. Dokploy: cambiar la variable pública → Deploy.
3. Conservar la privada anterior mientras existan copias cifradas con ella (400 días para las mensuales; las exportaciones, lo que dure su ciclo de vida). Para restaurar copias de antes y después del cambio, poner las dos privadas en el mismo fichero de identidad de la máquina de restauración (una por línea).
4. Hacer una prueba de restauración (`restauracion-prueba.md`) después de la primera copia con la clave nueva.

## Claves de AWS

Usuarios IAM: `gesfar-api-production` y `gesfar-api-staging` (archivos), `gesfar-exports-writer`, `gesfar-backup-writer` (y su variante de staging), `gesfar-backup-reader` (y su variante de staging; solo operaciones, nunca en el servidor) y el de SMTP de SES.

1. IAM → usuario → Security credentials → Create access key (cada usuario admite dos a la vez).
2. Cambiar la variable en Dokploy (`AWS_*`, `EXPORTS_AWS_*`, `BACKUP_AWS_*`, `MAIL_USERNAME`/`MAIL_PASSWORD`) o en el gestor y en el `restore.env` de la máquina de restauración (lectura de copias) → Deploy.
3. Comprobar: subir y descargar un documento (archivos), `gesfar backup backup-binlogs.sh` (copias), una prueba de restauración (lectura), un email de prueba (Resend).
4. Desactivar la clave anterior; borrarla a las 24 h si nada falla.

La clave SMTP (`MAIL_PASSWORD`) es una clave de API de Resend: se crea una nueva en Resend → API Keys, se cambia en Dokploy y se borra la anterior en Resend.

## Contraseñas de MariaDB

MariaDB solo lee las contraseñas de su entorno la primera vez que crea el volumen, y `10-gesfar-users.sh` no se ejecuta solo al redesplegar. El orden es, por tanto, **primero cambiarla en la base, después en Dokploy, después redesplegar**: si se cambia antes la variable, los contenedores nuevos usan una contraseña que la base aún no tiene.

Hay un corte breve (segundos a unos minutos) entre el `ALTER USER` y el Deploy: durante él la API devuelve errores de base de datos y las copias fallan; hacerlo en horario de poco uso y avisar. No toca los datos.

1. Generar la nueva (`openssl rand -hex 24`) y guardarla en el gestor, sin escribirla en la línea de comandos. Cambiarla en la base con la actual de `root` (la lee del entorno del contenedor y no sale en `ps` del servidor):

   ```bash
   read -rs NEW   # pegar la contraseña nueva
   docker exec -i "$(gesfar_container mariadb)" sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot' <<SQL
   ALTER USER 'gesfar_app'@'%' IDENTIFIED BY '${NEW}';
   SQL
   unset NEW
   ```

   Cambiar `gesfar_app` por `gesfar_migrate` o `gesfar_backup` según la variable (`DB_APP_PASSWORD`, `DB_MIGRATE_PASSWORD`, `DB_BACKUP_PASSWORD`). Las contraseñas son hexadecimales: sin comillas ni barras que escapar.
2. En Dokploy, cambiar la variable correspondiente al mismo valor → **Deploy**: `api`, `worker`, `scheduler`, `migrate` y `backup` se recrean con la nueva y se conectan. El `Deploy` también recrea `mariadb` con el entorno actualizado, sin perder datos (el volumen se conserva).
3. Comprobar: `curl -fsS https://api.<dominio>/up`, `gesfar backup backup-binlogs.sh`.

**`root`** (`DB_ROOT_PASSWORD`): mismo orden, con las dos cuentas:

```bash
read -rs NEW
docker exec -i "$(gesfar_container mariadb)" sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot' <<SQL
ALTER USER 'root'@'localhost' IDENTIFIED BY '${NEW}';
ALTER USER 'root'@'%' IDENTIFIED BY '${NEW}';
SQL
unset NEW
```

y después `DB_ROOT_PASSWORD` en Dokploy → Deploy. (Si `root@%` no existe en tu instalación, MariaDB lo dirá: omite esa línea.)

## Otros secretos

| Secreto | Dónde | Efecto de rotarlo |
|---|---|---|
| `STRIPE_SECRET`, `STRIPE_KEY` | Stripe → Developers → API keys (roll key) | Ninguno si se cambia a la vez en Dokploy |
| `STRIPE_WEBHOOK_SECRET` | Stripe → Webhooks → endpoint → Roll secret | Stripe firma con las dos durante el periodo elegido |
| `TURNSTILE_SECRET_KEY` | Cloudflare → Turnstile → widget → Rotate | Cambiar a la vez en Dokploy (compose de la API); si cambia el widget, su clave del sitio va a `TURNSTILE_SITE_KEY` de la aplicación gestor → Deploy |
| `NEXTAUTH_SECRET` | `openssl rand -base64 32` → Dokploy, aplicación gestor → Environment → Deploy | Todos vuelven a iniciar sesión |
| Token de GHCR del servidor | GitHub → Developer settings | `docker login ghcr.io` en el servidor |
| Tokens de sesión de la API | — | Revocar todos: `gesfar api php artisan tinker --execute 'DB::table("personal_access_tokens")->delete();'` |
