# Desplegar Gesfar

La API y la web se despliegan en Dokploy, en el mismo proyecto, con imágenes de GitHub Container Registry: la API con un compose por entorno (`ops/dokploy/compose.production.yml` y `ops/dokploy/compose.staging.yml`) y la web en la aplicación aparte «gestor» (`ops/dokploy/gestor/compose.production.yml` y `compose.staging.yml`, un servicio `web`). Instalación inicial: `instalacion-produccion.md`.

## Variables de ayuda en el servidor

Dokploy ejecuta cada compose con `-p <App Name>` (los compose no llevan `name:`). Todo comando manual tiene que usar ese mismo nombre de proyecto, o actuaría sobre otros contenedores, redes y volúmenes.

```bash
export GESFAR_PROJECT=<App Name del compose en Dokploy>   # producción o staging, no mezclar (la aplicación gestor tiene el suyo)
gesfar_container() { docker ps -aq -f "label=com.docker.compose.project=${GESFAR_PROJECT}" -f "label=com.docker.compose.service=$1" | head -n 1; }
gesfar() { local service=$1; shift; local tty=(); [ -t 0 ] && tty=(-t); docker exec -i ${tty[@]+"${tty[@]}"} "$(gesfar_container "$service")" "$@"; }
# Ejemplo: gesfar api php artisan about
```

El **App Name** está en Dokploy (servicio → pestaña General) o, en el servidor, con `docker ps --format '{{.Label "com.docker.compose.project"}}' | sort -u`.

`gesfar_container` y `gesfar` filtran por la etiqueta del proyecto, que es el `-p` de Dokploy. Si hace falta `docker compose` a mano (poco habitual), se ejecuta con el mismo `-p` y el fichero del compose: `docker compose -p "$GESFAR_PROJECT" -f <ruta>/ops/dokploy/compose.production.yml <orden>`. **Comprueba en tu servidor** dónde deja Dokploy el repositorio (suele ser `/etc/dokploy/compose/<App Name>/code/`): `docker inspect "$(gesfar_container api)" --format '{{ index .Config.Labels "com.docker.compose.project.working_dir" }}'`.

## Imágenes y etiquetas

`docker.yml` publica en GHCR, por cada fusión a `develop` o `main`, la imagen **probada** con la etiqueta del commit (`gesfar-api:<sha>`, `gesfar-backup:<sha>`, `gesfar-web:<sha>`) y, a partir de ella, una etiqueta de rama (`:develop`, `:main`). Se despliega y se vuelve atrás **siempre por la etiqueta del commit**; la de rama se mueve y solo sirve para herramientas (p. ej. `age-keygen` de `rotar-claves.md`).

## Flujo normal

1. PR a `develop`. Al fusionar, `docker.yml` construye `gesfar-api`, `gesfar-backup` y `gesfar-web`, pasa las pruebas de humo (API y web), de compose y de copias y publica las tres con `:<sha>` (y `:develop`). Las tres llevan el SHA en `APP_RELEASE` (la versión de los avisos de errores).
2. **Staging:** en Dokploy, compose de staging → Environment → `API_IMAGE_TAG=<sha>` → Deploy; cuando `/up` responda, aplicación gestor-staging → Environment → `WEB_IMAGE_TAG=<sha>` (el mismo) → Deploy. Comprobar (abajo) y probar lo que cambia.
3. PR de `develop` a `main`. Al fusionar, `docker.yml` publica `:<sha>` y `:main`.
4. **Producción:** compose de producción → Environment → `API_IMAGE_TAG=<sha>` (y `BACKUP_IMAGE_TAG=<sha>` si cambió `ops/backup/`) → Deploy; después, aplicación gestor-production → `WEB_IMAGE_TAG=<sha>` → Deploy. Anotar las etiquetas anteriores antes de cambiarlas: la vuelta atrás es volver a ellas.

**Orden: primero la API, después la web.** La API nueva tiene que aceptar lo que envía la web anterior durante el despliegue (y la web nueva no debe llegar antes que los endpoints que usa). Si un cambio solo toca `web/`, basta desplegar gestor.

**Variable nueva compartida:** `INTERNAL_PROXY_SECRET` debe estar en el Environment de la API **y** en el de su aplicación gestor, con el mismo valor (`instalacion-produccion.md`, pasos 3 y 4), antes de desplegar: los dos compose fallan sin ella y la imagen de la web no arranca. Si no coinciden, todo funciona pero la API cuenta todos los logins como una sola IP; se comprueba con el paso 4.7 de `instalacion-produccion.md`.

**Qué `<sha>` usar (pasos 2 y 4):** el del **último commit con imagen publicada** en esa rama, que no siempre es el último commit. `docker.yml` solo se ejecuta si el push toca `api/**`, `web/**`, `ops/**` o el propio workflow (y entonces publica las tres imágenes con ese SHA): una fusión que solo cambia, p. ej., `docs/` no publica imagen, y su SHA no existe en GHCR (el Deploy fallaría al descargarla). Se obtiene del último `docker.yml` correcto de la rama y se comprueba que existe antes de desplegar:

```bash
gh run list --workflow docker.yml --branch main --event push --status success --limit 1 --json headSha --jq '.[0].headSha'   # develop para staging
docker buildx imagetools inspect ghcr.io/<org>/gesfar-api:<sha> >/dev/null && echo "existe"            # y gesfar-web:<sha> (y gesfar-backup:<sha> si cambia BACKUP_IMAGE_TAG)
```

(Con `gh` sin acceso, en GitHub → Actions → «Docker» → última ejecución verde de la rama → su commit; o en Packages, la etiqueta de commit que comparte digest con `:main`/`:develop`.)

El autodespliegue de Dokploy queda desactivado: se despliega cambiando la etiqueta.

## Qué pasa al desplegar

`docker compose up -d` con este orden: `mariadb` sano → `migrate` (`php artisan migrate --force && php artisan gesfar:sync-permissions` con el usuario `gesfar_migrate`) → `api`, `worker` y `scheduler` con la imagen nueva. Si `migrate` falla, los tres siguen con la versión anterior: revisar sus logs en Dokploy (o `docker logs "$(gesfar_container migrate)"`), corregir y desplegar otra vez.

Las migraciones tienen que ser compatibles hacia atrás (ampliar primero, retirar en un despliegue posterior): durante unos segundos la versión anterior trabaja con el esquema nuevo. Por eso la vuelta atrás normal es **solo cambiar la etiqueta** (no se deshacen migraciones); deshacer una es una excepción (ver «Vuelta atrás»).

## Comprobaciones después de desplegar

```bash
curl -fsS https://api.<dominio>/up          # {"status":"up","scheduler":"ok"}
gesfar api php artisan about --only=environment
gesfar api php artisan queue:failed         # sin fallos nuevos
docker logs --since 10m "$(gesfar_container worker)"
```

Y en la web (`https://gestor.<dominio>`): iniciar sesión, abrir un listado y una ficha. Como Super-administrador, revisar `/platform/errores` (filtro «Abierto»): errores nuevos desde el despliegue, con la versión (`release`) del SHA nuevo en su contexto. Si el contenedor `web` se para al arrancar, sus logs (Dokploy o `docker logs`) dicen qué variable falta o no vale (`API_URL`, `TURNSTILE_SITE_KEY`).

## Vuelta atrás

Por defecto, **solo hacia delante en la base**: cambiar la etiqueta (paso 2) basta, porque las migraciones son compatibles con la versión anterior.

1. Solo si la versión mala trajo una migración que rompe la anterior (excepción): **primero una copia completa**, y esperar a que termine sin error:

   ```bash
   gesfar backup backup-daily.sh
   docker logs --since 10m "$(gesfar_container backup)"
   ```

   (en staging sin perfil `copias`, no hay copia: es un entorno con datos ficticios.) Un `down()` puede borrar columnas o tablas con datos, y las copias solo se restauran desde la máquina de restauración. Después, deshacer **antes** de cambiar la etiqueta, con la imagen nueva (es la que tiene sus `down()`) y el entorno del contenedor `migrate`:

   ```bash
   M=$(gesfar_container migrate)
   docker run --rm --network "${GESFAR_PROJECT}_internal" \
       --env-file <(docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$M") \
       "$(docker inspect --format '{{.Config.Image}}' "$M")" php artisan migrate:rollback --step=<n> --force
   ```

   Nunca `migrate:fresh`, `migrate:refresh`, `migrate:reset` ni `db:wipe` en ningún entorno con datos.

2. Si la web también cambió, primero `WEB_IMAGE_TAG=<etiqueta de commit anterior>` en la aplicación gestor → Deploy (al revés que al desplegar: la web anterior funciona con la API nueva; la web no tiene migraciones, volver atrás es solo cambiar la etiqueta). Después, `API_IMAGE_TAG=<etiqueta de commit anterior>` → Deploy. Hacer las comprobaciones.

## Cambios en clases que van en cola

Los trabajos en cola (avisos, emails, jobs) se guardan serializados en `jobs`. Si un despliegue cambia el constructor, el nombre o el espacio de nombres de una clase encolada, los trabajos pendientes de la versión anterior fallarían. Antes de desplegar:

1. Parar el planificador para que no encole más: `docker stop "$(gesfar_container scheduler)"`.
2. Esperar a que la cola lista se vacíe:

   ```bash
   gesfar api php artisan tinker --execute 'echo DB::table("jobs")->where("available_at", "<=", now()->timestamp)->count(), PHP_EOL;'
   ```

3. Revisar los programados para más tarde (`available_at` futuro). Si su clase cambia de forma incompatible, anotarlos, borrarlos y volver a generarlos tras el despliegue.
4. Desplegar (el despliegue vuelve a arrancar el planificador).
5. Reintentar lo que haya fallado por el cambio: `gesfar api php artisan queue:retry all`.

## Modo mantenimiento

Afecta a todos los contenedores (`APP_MAINTENANCE_DRIVER=cache` con `APP_MAINTENANCE_STORE=database`); `/up` sigue respondiendo.

```bash
gesfar api php artisan down --retry=60
gesfar api php artisan up
```

## Copias a mano

```bash
gesfar backup backup-daily.sh      # copia completa ahora (además de la de las 03:30)
gesfar backup backup-binlogs.sh    # sube ya los binlogs cerrados
docker logs --since 1h "$(gesfar_container backup)"
```

Las restauraciones **no** se hacen en el servidor: la clave privada de age no está en él. Ver `restauracion-prueba.md`, `recuperar-momento.md` y `recuperar-cliente.md`.

## Verificación en dos pasos del Super-administrador

Si el Super-administrador pierde el segundo factor y sus códigos de recuperación:

```bash
gesfar api php artisan gesfar:reset-two-factor <email>
```

(equivale a `docker compose -p "$GESFAR_PROJECT" -f <compose> exec api php artisan gesfar:reset-two-factor <email>`). En el siguiente inicio de sesión tendrá que configurarla de nuevo en `/platform/seguridad`.

## Staging

- Datos ficticios: `gesfar api php artisan db:seed --class=StagingDemoSeeder` (solo con `APP_ENV=staging`; no hace nada si ya existen). Usuarios `titular|farmaceutico|tecnico|conductor.{norte|sur}@demo.gesfar.test` con la contraseña `STAGING_DEMO_PASSWORD`. Nunca datos de producción en staging.
- Sin copias: el servicio `backup` solo existe con `COMPOSE_PROFILES=copias`. Activarlo exige también `BACKUP_BUCKET`, `BACKUP_AGE_RECIPIENT`, `BACKUP_AWS_ACCESS_KEY_ID` y `BACKUP_AWS_SECRET_ACCESS_KEY` (y conviene `OPS_ALERT_EMAIL`); sin ellas, el contenedor arranca y falla (ensayo de restauración en `instalacion-produccion.md`, paso 5).
