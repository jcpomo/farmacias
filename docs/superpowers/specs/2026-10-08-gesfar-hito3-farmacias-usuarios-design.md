# Gesfar — Hito 3: farmacias, usuarios, roles, perfil y archivos

> Amplía la especificación de fase 1 (`2026-10-06-gesfar-fase1-design.md`, §4, §5.1, §5.2, §5.3, §5.7 y §5.11) y la del hito 2 (`2026-10-07-gesfar-hito2-suscripciones-design.md`, límites del plan). Donde este documento concreta o cambia algo, manda este documento.

## 1. Objetivo

El cliente gestiona su organización:
- sus farmacias, con sus documentos;
- su personal (titular, farmacéuticos, técnicos y conductores), con rol, farmacias asignadas y documentos privados;
- los roles y sus permisos;
- su propio perfil.

Todo respeta el aislamiento entre clientes, la visibilidad por farmacias y los límites del plan.

**Fuera de este hito:**
- **Hito 4:** asignar centros a técnicos (la tabla `center_user` se crea con los centros) y la pestaña «Centros» de la farmacia.
- **Hito 5:** la pestaña «Albaranes» y la regla «no se borra una farmacia con albaranes activos».

## 2. Decisiones de este hito

| Tema | Decisión |
|---|---|
| Plazas de «trabajadores» del plan | Cuentan **solo los usuarios activos**, incluido el Titular. Desactivar libera la plaza; reactivar exige una plaza libre. Los borrados no cuentan. |
| Visibilidad de usuarios | Con `pharmacies.access_all` se ven todos los de la cuenta. Sin él, se ve uno mismo y los usuarios que comparten al menos una farmacia con uno. Solo se edita, desactiva o borra a quien se puede ver. |
| Altas por quien no tiene `pharmacies.access_all` | Solo puede asignar farmacias suyas, y al menos una (si no, crearía usuarios que luego no vería). |
| Email ya existente en la misma cuenta, usuario desactivado | 409 `USER_EXISTS_INACTIVE` con `{user_id, name}`. La web ofrece reactivarlo. |
| Email de otra cuenta, o de un usuario activo de la misma | 422 en `email`: «Este email no está disponible. Si pertenece a una persona que trabajaba con otra farmacia, pide a su titular que la desactive o la elimine.» No se dice a qué cuenta pertenece. |
| Borrar usuario | Borrado lógico. El email pasa a `deleted+{id}@gesfar.invalid`, de modo que el original queda libre para cualquier cuenta. Se revocan sus tokens y se quitan sus asignaciones y su rol. |
| Desactivar usuario | `active = false`, se revocan sus tokens y el email sigue reservado en la cuenta. |
| Archivos | Tabla `files` propia sobre `Storage`, en el disco privado `files` (local en desarrollo, S3 compatible en producción). Descarga por URL firmada de 5 minutos. No se usa medialibrary. |

## 3. API

Todas las rutas usan el grupo de middleware `tenant` (exige suscripción), con su Policy. Las respuestas siguen el contrato habitual: `{data}`, listados con `{data, meta}` y errores con `{message, code, errors?}`.

### 3.1 Farmacias (`/pharmacies`)

- **Rutas:** `GET /pharmacies` (búsqueda `search`, orden `name|city|created_at`, paginación), `POST`, `GET /{id}`, `PUT /{id}` y `DELETE /{id}`.
- **Permisos:** `pharmacies.view|create|update|delete`.
- **Visibilidad:** scope `Pharmacy::visibleTo($user)`. Con `pharmacies.access_all` se ven todas; sin él, solo las de `pharmacy_user`. Una farmacia no visible responde 404.
- **Alta:**
  - `PlanLimits::assertCanAdd($tenant, 'pharmacies')`;
  - si quien la crea no tiene `pharmacies.access_all`, queda asignado a ella.
- **Campos:** los de la tabla actual (§5.1 de fase 1); `pharmacy_systems` es un array de strings.
- **El listado incluye `users_count`.**
- **Borrado:**
  - es lógico;
  - 422 `LAST_PHARMACY` si es la última farmacia no borrada de la cuenta;
  - quita las filas de `pharmacy_user`.
- **Documentos:** véase §3.4 (categoría `document`, permisos de la farmacia).

### 3.2 Usuarios (`/users`)

- **Rutas:**
  - `GET /users` (búsqueda en nombre, apellidos y email; filtros `filter[role]`, `filter[pharmacy]` y `filter[active]`; orden `name|email|created_at|last_login_at`);
  - `POST`, `GET /{id}`, `PUT /{id}` y `DELETE /{id}`;
  - `POST /{id}/activate`, `POST /{id}/deactivate` y `POST /{id}/resend-invite`.
- **Permisos:** `users.view|create|update|delete`; activar y desactivar exigen `users.update`.
- **Visibilidad:** scope `User::visibleTo($user)` (§2). Un usuario no visible responde 404. El listado excluye a los borrados.
- **Datos:** `name`, `last_name`, `email`, `dni`, `phone`, `address`, `city`, `province`, `zip_code`, `role` (nombre de un rol del cliente) y `pharmacy_ids[]`.
- **Respuesta:** incluye `role`, `pharmacies[{id,name}]`, `active`, `last_login_at`, `avatar_url` y `has_password` (si ya creó su contraseña).
- **Alta (en una transacción):**
  1. Normalizar el email (minúsculas y sin espacios).
  2. Si existe un usuario con ese email en la misma cuenta y desactivado, 409 `USER_EXISTS_INACTIVE`. Si existe en otra cuenta o activo, 422 (§2).
  3. `PlanLimits::assertCanAdd($tenant, 'users')`.
  4. Reglas de asignación (más abajo).
  5. Crear el usuario y asignar el rol y las farmacias.
  6. Enviar el email de crear contraseña tras el commit (broker `new_users`).
- **Reglas de asignación** (en alta y edición). Todas responden 403 `FORBIDDEN` con un mensaje claro:
  - el rol debe existir en el cliente (422 si no);
  - el rol `Titular` solo lo asigna quien tiene el rol `Titular`;
  - quien no tiene el rol `Titular` solo asigna un rol si tiene todos sus permisos («No puedes asignar un rol con permisos que tú no tienes.»), y solo gestiona (edita, cambia el email, activa, desactiva, borra, reenvía la invitación o ve y gestiona los documentos de) a un usuario cuyo rol actual no tenga permisos que él no tiene («No puedes gestionar a un usuario con permisos que tú no tienes.»);
  - nadie cambia su propio rol;
  - las `pharmacy_ids` deben ser del cliente (regla `TenantExists`; 422 si no);
  - sin `pharmacies.access_all`, solo se asignan farmacias propias y al menos una.
- **Último Titular:**
  - quitar el rol Titular, desactivar o borrar al último Titular activo responde 422 `LAST_OWNER`;
  - se comprueba con bloqueo de fila para evitar carreras.
- **Reactivar:**
  - `PlanLimits::assertCanAdd($tenant, 'users')`, que solo cuenta activos;
  - si no ha creado contraseña, reenvía la invitación.
- **Desactivar:** se revocan sus tokens. No se puede desactivar uno a sí mismo (422).
- **Borrar:**
  - no se puede borrar uno a sí mismo (422);
  - se anonimiza el email (§2), se revocan los tokens, se quitan el rol y las farmacias, y se aplica el borrado lógico;
  - sus archivos se conservan hasta la purga del cliente.
- **Reenviar invitación:**
  - 422 si ya tiene contraseña;
  - límite de 3 por hora y usuario.
- **Contador del plan:** hoy `PlanUsage` cuenta todos los usuarios no borrados del cliente (`AppServiceProvider`). Pasa a contar solo los activos (`where('active', true)`). Esto afecta también a `PLAN_BELOW_USAGE` al bajar de plan.

### 3.3 Roles (`/roles`)

- **Rutas:** `GET /roles`, `POST`, `GET /{id}`, `PUT /{id}`, `DELETE /{id}` y `GET /permissions` (catálogo agrupado por módulo con sus etiquetas, sacado de `config/gesfar/permissions.php`).
- **Permiso:** `roles.manage`. Además, `GET /roles` se permite con `users.create` o `users.update`, porque el formulario de usuario necesita la lista; con esos permisos se devuelve sin la matriz de permisos.
- **Respuesta:** `{id, name, protected, users_count, permissions[]}`.
- **Rol Titular:**
  - tiene todos los permisos;
  - editarlo o borrarlo responde 403 `ROLE_PROTECTED`;
  - no se pueden crear roles con su nombre.
- **Nombres únicos** dentro del cliente.
- **Permisos:** solo los del catálogo (422 si no).
- **Borrado:** 409 `RESOURCE_IN_USE` si el rol tiene usuarios (incluidos los desactivados).
- **Caché:** al cambiar permisos se limpia la caché de permisos de Spatie. Los usuarios afectados los reciben en su siguiente refresco de sesión.

### 3.4 Archivos

- **Tabla `files`:** `id`, `tenant_id`, `fileable_type`, `fileable_id`, `category` (`document|avatar`; los hitos siguientes añaden más), `disk`, `path`, `original_name`, `mime`, `size`, `uploaded_by` (nullable) y `timestamps`. Usa `BelongsToTenant`.
- **Almacenamiento:**
  - disco `files` en `config/filesystems.php`, privado (local `storage/app/private/files` o S3 según `FILES_DISK`);
  - rutas `tenants/{tenant_id}/{fileable}/{id}/{uuid}.{ext}`.
- **Validación:**
  - MIME permitidos: PDF, JPG, PNG, WEBP, DOC/DOCX, XLS/XLSX y ODT/ODS;
  - tamaño máximo `config('gesfar.files.max_kb')`, 10240 por defecto;
  - se comprueba el contenido real, no la extensión.
- **Rutas:**
  - `GET /pharmacies/{id}/files` y `POST /pharmacies/{id}/files`, para los documentos de la farmacia;
  - `GET /users/{id}/files` y `POST /users/{id}/files`, para los documentos privados del usuario;
  - `GET /files/{id}/url`, que devuelve `{url, expires_at}` con una URL firmada de 5 minutos (`temporaryUrl` en S3, ruta firmada de Laravel en local);
  - `DELETE /files/{id}`.
- **Autorización:** `FilePolicy` delega en la Policy de la ficha dueña.
  - Farmacia: verla para listar y descargar; `pharmacies.update` para subir y borrar.
  - Documentos privados de un usuario: el propio usuario puede verlos; para el resto, `users.update` sobre ese usuario. Solo quien tiene `users.update` sube y borra.
- **Avatar:** se maneja por el perfil (§3.5), con categoría `avatar` y un único avatar por usuario (sustituye al anterior y borra el fichero viejo). `users.avatar_path` deja de usarse y se elimina en la migración.
- **Purga:** `FilesPurger` se registra en `gesfar.purgers` antes de `CoreTenantPurger`. Borra los ficheros del disco (`tenants/{id}/`) y las filas.

### 3.5 Perfil (`/me`)

- `GET /me`.
- `PUT /me`: `name`, `last_name`, `dni`, `phone`, `address`, `city`, `province` y `zip_code`. No toca `email`, `active` ni el rol.
- `POST /me/avatar`: imagen de 2 MB como máximo. `DELETE /me/avatar`.
- `PUT /me/password`:
  - recibe `current_password`, `password` y `password_confirmation`, con la misma política de contraseña que al crearla;
  - revoca todos los tokens salvo el actual.
- **Grupo de rutas:** `tenant` para clientes. El Super-administrador no tiene perfil en este hito: su página de perfil y su avatar quedan para el hito 7, y sigue cambiando su contraseña con «He olvidado mi contraseña».

### 3.6 Pendientes técnicos que entran en este hito

- **Regla `TenantExists`:** asignaciones del mismo cliente, en todos los FormRequest que reciben ids.
- **Middleware de jobs `SetTenantContext`:** restaura `TenantContext` y el team de Spatie a partir del `tenant_id` del job, y olvida las relaciones de permisos cacheadas. Lo usan los jobs de este hito, como la invitación encolada.
- **Helper de Pest `assertTenantIsolation`:** dado un recurso y sus rutas, comprueba que el cliente B no puede listar, ver, editar, borrar ni enlazar los del cliente A (404 o 422). Lo usan farmacias, usuarios, roles y archivos.
- **`RouteAuditTest`:** exige que toda ruta del grupo `tenant` tenga autorización (Policy o `can:`).

### 3.7 Códigos de error nuevos

| Código | Estado | Uso |
|---|---|---|
| `USER_EXISTS_INACTIVE` | 409 | Alta con el email de un usuario desactivado de la misma cuenta. `errors` lleva `{user_id, name}`. |
| `LAST_PHARMACY` | 422 | Borrar la última farmacia. |
| `ROLE_PROTECTED` | 403 | Editar o borrar el rol Titular. |

Se reutilizan `LAST_OWNER`, `RESOURCE_IN_USE`, `FORBIDDEN`, `PLAN_LIMIT_REACHED` y `VALIDATION_FAILED`.

## 4. Web

- **Tabla de listado compartida:** hook `useServerList` y componente `DataTable` en `src/components/data/`:
  - paginación y ordenación en servidor;
  - búsqueda con debounce;
  - filtros que vuelven a la página 0;
  - `Alert` con «Reintentar»;
  - filas alcanzables con el teclado;
  - `sortingOrder={['asc','desc']}`.

  Los listados de plataforma (clientes y demos) migran a ellos.
- **`FileList` reutilizable:** subir con arrastrar o elegir archivo, listar (nombre, tamaño, fecha y quién lo subió), descargar (pide la URL firmada y la abre) y borrar con confirmación. Cada acción se muestra según los permisos.
- **Farmacias:**
  - `/farmacias`: listado y botón «Nueva farmacia». Al llegar al límite, el botón se desactiva con un aviso que enlaza a «Mi suscripción».
  - `/farmacias/nueva` y `/farmacias/[id]/editar`: formulario por secciones (generales, titular, responsables, robot, experiencia).
  - `/farmacias/[id]`: ficha con las pestañas Resumen, Usuarios y Documentos.
- **Usuarios:**
  - `/usuarios`: listado con filtros de rol, farmacia y estado.
  - `/usuarios/nuevo` y `/usuarios/[id]/editar`. Ante `USER_EXISTS_INACTIVE` aparece el diálogo «Este email es de {nombre}, que está desactivado. ¿Reactivarlo?», que ejecuta la reactivación y lleva a su ficha.
  - `/usuarios/[id]`:
    - datos, rol, farmacias y documentos privados;
    - acciones de activar o desactivar, reenviar invitación (solo si no tiene contraseña) y borrar;
    - borrar pide confirmación y explica que el email queda libre;
    - el límite de trabajadores enlaza a «Mi suscripción».
- **Roles:**
  - `/roles`: listado con usuarios y candado si está protegido.
  - `/roles/nuevo` y `/roles/[id]`: nombre y matriz de permisos con una tarjeta por módulo, casillas y «marcar todo»; las restricciones aparecen como «Solo asignados».
  - El rol Titular se muestra en solo lectura.
- **Perfil:** `/perfil`, desde el menú del avatar, con los datos, el avatar con vista previa y el cambio de contraseña. Tras guardar, `update()` de la sesión.
- **Sesión:** tras editar los permisos de un rol que tiene el propio usuario, o el propio perfil, se llama a `update()`.
- **Menú:** entradas Farmacias (`pharmacies.view`), Usuarios (`users.view`) y Roles (`roles.manage`).
- **Grupo de rutas:** todas las páginas van en `(app)/(main)`.
- **Pendientes de la web que entran:**
  - `z.email()`;
  - `aria-label` del avatar «Cuenta de {nombre}»;
  - `ERR_CANCELED` aparte de `NETWORK_ERROR`;
  - pruebas de `createApiClient`.

## 5. Pruebas

- **API:**
  - aislamiento con `assertTenantIsolation` en farmacias, usuarios, roles y archivos;
  - visibilidad: el farmacéutico de la farmacia A no ve al personal ni la farmacia B; el titular lo ve todo;
  - reglas de usuarios: último Titular, rol Titular, el propio rol, farmacias ajenas y límites al crear y reactivar;
  - email: desactivado da 409, de otra cuenta da 422 sin revelar la cuenta, y borrado queda anonimizado y libre para otra cuenta;
  - roles: rol protegido, rol en uso y permisos fuera del catálogo;
  - archivos: con `Storage::fake('files')` se prueban tipos y tamaño, permisos por ficha dueña, URL firmada, y que el purgador no deja filas ni ficheros;
  - perfil: no cambia `active` ni el rol, y el cambio de contraseña revoca los otros tokens;
  - auditoría de rutas con Policy.
- **Web:**
  - pruebas de `useServerList`, `DataTable`, `FileList`, la matriz de permisos y el diálogo de reactivación;
  - pruebas de los esquemas;
  - al final, prueba en el navegador del flujo completo (con credenciales de prueba y la API en :8001).

## 6. Planes

- **3A, API:**
  1. Pendientes técnicos y helper de aislamiento.
  2. Archivos y purgador.
  3. Farmacias.
  4. Usuarios.
  5. Roles.
  6. Perfil.
  7. Documentación.
- **3B, web:**
  1. `DataTable` y `useServerList`, con la migración de plataforma.
  2. `FileList`.
  3. Farmacias.
  4. Usuarios.
  5. Roles.
  6. Perfil y pendientes de la web.
  7. Documentación y prueba en el navegador.
