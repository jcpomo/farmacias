# Incidente de seguridad (Gesfar)

Para cualquier sospecha de acceso no autorizado, fuga o pérdida de datos personales: credenciales filtradas, accesos raros en la auditoría, un cliente que ve datos de otro, un servidor comprometido, un portátil perdido con claves. Ante la duda, se abre el incidente: cerrarlo sin consecuencias cuesta poco.

Gesfar trata datos de salud (centros, albaranes, incidencias): una brecha suele ser de riesgo alto. Respecto a los datos de sus clientes, Gesfar es **encargado del tratamiento** (las farmacias son responsables); respecto a las cuentas de sus clientes (titulares, facturación), es **responsable**.

## 0. Abrir el incidente (minuto 0)

- Anotar en un documento de incidente (fuera del servidor afectado): hora de detección (Madrid), quién lo detecta, qué se ha visto. Todo lo que se haga después se apunta con su hora.
- Avisar a la persona responsable de Gesfar y a quien opere el servidor.
- El reloj de las **72 horas** para la AEPD empieza cuando se tiene constancia razonable de la brecha.

## 1. Conservar pruebas (antes de revocar o limpiar nada)

Revocar sesiones, desactivar usuarios o parar servicios **borra o modifica** justo lo que hace falta investigar (`personal_access_tokens`, `two_factor_challenges`, el estado de los contenedores). Primero se guardan las pruebas, en minutos, y después se contiene; si hay una fuga activa, parar el servicio (`down`, abajo) es lo único que puede ir antes. Guardar en un almacenamiento aparte, con su hash SHA-256 y la hora (variables de ayuda en `despliegue.md`; `GESFAR_PROJECT` = App Name del compose; todo `docker compose` manual lleva el mismo `-p`):

```bash
mkdir -p ~/incidente-$(date +%F) && cd ~/incidente-$(date +%F)
for service in api worker scheduler mariadb backup; do
    docker logs --timestamps "$(gesfar_container "$service")" > "${service}.log" 2>&1
done
# La web (aplicación gestor) tiene su propio App Name
docker logs --timestamps "$(GESFAR_PROJECT=<App Name de gestor> gesfar_container web)" > web.log 2>&1
docker exec "$(gesfar_container mariadb)" sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb-dump -uroot --single-transaction gesfar audit_logs error_reports personal_access_tokens two_factor_challenges sessions' \
    | docker run --rm -i ghcr.io/<org>/gesfar-backup:main sh -c "zstd -q | age -r '<BACKUP_AGE_RECIPIENT>'" > auditoria.sql.zst.age
sha256sum ./* > SHA256SUMS
```

(El volcado va cifrado con la clave **pública** de las copias; se descifra en la máquina de restauración. La contraseña de `root` se pasa con `MYSQL_PWD` dentro del contenedor, no en la línea de órdenes.)

Los accesos HTTP (IP, ruta, estado) están en los registros del proxy de Dokploy (Traefik) **solo si están activados**, que por defecto no lo están: **comprueba en tu servidor** qué contenedor es (`docker ps --filter name=traefik`) y si guarda accesos (`docker logs --tail 5 <contenedor>`; si no hay líneas de petición, no hay registro de accesos). Si no los hay, no los prometas en el informe; para el futuro, activa `accessLog` en la configuración de Traefik desde Dokploy (Settings → Traefik). Si existen: `docker logs --timestamps <contenedor> > traefik.log 2>&1`.

Más fuentes: el panel «Errores» de la plataforma (`/platform/errores`: errores de la API y de la web agrupados, con su primera y última vez, la ruta, el `tenant_id`/`user_id` y la versión; se borran a los 90 días sin repetirse, así que exportar o anotar lo que interese) y los emails de aviso de errores de `ERROR_ALERT_EMAIL` (con su hora; el panel puede no tener un error que sí llegó por email: el que se produce dentro de una transacción de la aplicación que se deshace, o el aviso enviado con la base caída, sin agrupar), el registro de auditoría de cada cliente (panel «Auditoría»), CloudTrail (accesos a AWS), los eventos de Stripe y el historial de despliegues de Dokploy (API y aplicación gestor). Las copias de la base de los días anteriores (Object Lock, no se pueden borrar) también son prueba; se leen desde la máquina de restauración (`restauracion-prueba.md`).

## 2. Contener (primera hora)

Según lo que haya pasado.

- **Parar el servicio** si hay fuga activa (puede ir antes del paso 1): `gesfar api php artisan down` (la web muestra error; `/up` sigue) o parar el compose en Dokploy.
- **Credenciales de usuarios** (una cuenta comprometida): desactivar el usuario desde la ficha (revoca sus tokens) y, si es Titular, restablecer su verificación en dos pasos (`DELETE /users/{id}/two-factor` desde la ficha o `gesfar api php artisan gesfar:reset-two-factor <email>`, que también cierra sus sesiones).
- **Super-administrador comprometido:** (1) `gesfar api php artisan gesfar:reset-two-factor <email>` (borra el segundo factor y cierra sus sesiones); (2) cambiar su contraseña con el flujo «He olvidado mi contraseña» de la pantalla de acceso (el enlace llega a su email: comprobar antes que el buzón no está comprometido); (3) revocar todos los tokens (punto siguiente); (4) al volver a entrar, configurar de nuevo la verificación en dos pasos en `/platform/seguridad` y guardar los códigos nuevos en el gestor.
- **Todos los accesos**: revocar todas las sesiones de la API (ya guardadas las pruebas del paso 1):

  ```bash
  gesfar api php artisan tinker --execute 'DB::table("personal_access_tokens")->delete(); DB::table("two_factor_challenges")->delete();'
  ```

- **Claves o secretos expuestos** (repositorio, logs, portátil): rotarlos ya (`rotar-claves.md`), empezando por AWS, `APP_KEY`, contraseñas de MariaDB, Stripe y la clave de age si se expuso la privada.
- **Servidor comprometido**: no apagarlo antes de guardar pruebas (paso 1); cortar su acceso a AWS desactivando las claves IAM; restringir SSH a una IP. La clave privada de age no está en el servidor, pero sí las claves públicas, las de escritura de S3 y la `APP_KEY`: rotarlas.
- **Fuga entre clientes** (un cliente ve datos de otro): parar el servicio, identificar la versión (`API_IMAGE_TAG`) y volver a la etiqueta de commit anterior (`despliegue.md`, «Vuelta atrás») mientras se investiga.

## 3. Evaluar (primeras 24 horas)

- Qué datos, de qué clientes, de cuántas personas, desde cuándo y si siguen expuestos.
- Categorías: datos de salud (centros, albaranes, incidencias), datos de contacto, credenciales (con hash), datos de facturación (los de tarjeta están en Stripe, no en Gesfar).
- Si los datos estaban cifrados y la clave no se expuso (copias con age, campos `encrypted`), el riesgo baja.
- Decidir si hay que notificar (si hay riesgo para las personas, sí) y documentar la decisión aunque sea «no».

## 4. Notificar

- **Clientes afectados (Gesfar como encargado):** sin dilación indebida, al Titular de cada cliente por email y teléfono: qué ha pasado, qué datos, qué se ha hecho y a quién contactar. Ellos, como responsables, deciden su notificación a la AEPD y a los interesados; Gesfar les da la información que necesiten.
- **AEPD (Gesfar como responsable, o si el contrato de encargo lo delega):** en 72 horas desde la constancia, en la sede electrónica de la AEPD (formulario de notificación de brechas de datos personales). Si no se tiene todo, notificar lo que se sepa y completar después.
- **Interesados:** si el riesgo es alto, avisarles directamente con lenguaje claro (lo hacen los responsables; para las cuentas de Gesfar, Gesfar).
- Guardar copia de todo lo enviado en el documento de incidente.

## 5. Recuperar

- Corregir la causa (versión, configuración, credencial) y desplegar la corrección (`despliegue.md`).
- Si hubo destrucción o alteración de datos: `recuperar-cliente.md` (suspendiendo al cliente mientras se aplica) o `recuperar-momento.md`, siempre desde la máquina de restauración.
- Volver a activar el servicio y vigilar (logs, auditoría, `failed_jobs`) durante unos días.

## 6. Cerrar

En las dos semanas siguientes: informe final (cronología, causa, alcance, notificaciones, medidas), tareas para que no se repita en el backlog del proyecto y repaso de este procedimiento si algo no funcionó. Conservar el expediente al menos cinco años.

## Contactos

| Quién | Cómo |
|---|---|
| Responsable de Gesfar | <nombre, teléfono, email> |
| Operación del servidor (Dokploy) | <nombre, teléfono, email> |
| Delegado de protección de datos (si lo hay) | <nombre, email> |
| AEPD | sede electrónica de la Agencia Española de Protección de Datos |
| Soporte de AWS / Stripe / Cloudflare | desde la consola de cada servicio |
