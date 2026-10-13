# Gesfar — Hito 6C: panel de inicio y auditoría

> Amplía la especificación de fase 1 (`2026-10-06-gesfar-fase1-design.md`, §5.9 y §5.10). Donde este documento concreta o cambia algo, manda este documento. Es la última parte del hito 6 (6A notificaciones y 6B incidencias ya están fusionados).

## 1. Objetivo

- **Panel de inicio:** al entrar, cada usuario ve de un vistazo lo que le afecta (albaranes de hoy y de la semana, incidencias pendientes, tamaño de su cliente) y llega en un clic a lo que pide atención.
- **Auditoría:** el Titular (o quien tenga `audit.view`) puede saber quién creó, cambió o borró qué y cuándo, y quién entró en la aplicación, sin que el registro guarde datos sensibles.

**Fuera de 6C:**
- Pestaña «Historial» en cada ficha (basta el filtro por ficha de la página de auditoría).
- Auditoría de lecturas (quién abrió una ficha) y de acciones del Super-administrador.
- Gráficos en el panel.

## 2. Decisiones

| Tema | Decisión |
|---|---|
| Mecanismo de auditoría | Registro explícito propio: tabla `audit_logs` y `Audit::record()` llamado desde cada servicio. **Cambia la spec de fase 1:** no se usa `spatie/laravel-activitylog` (registra diferencias en bruto y se colarían campos cifrados o personales; las transiciones saldrían como «updated»). |
| Qué se guarda de los cambios | Solo los campos de una lista blanca por módulo, con valor anterior y nuevo. Los sensibles se marcan como cambiados sin valor. |
| Inmutabilidad | Nadie edita ni borra registros desde la aplicación (tampoco el Titular). Solo la limpieza por antigüedad y la purga del cliente. |
| Retención | 2 años (`config/gesfar/audit.php`, `retention_days = 730`), limpieza diaria. |
| Quién consulta | `audit.view` ve toda la auditoría del cliente, sin filtro de visibilidad (permiso de administración, como `roles.manage`). Por defecto solo el Titular. |
| Panel | Contadores y dos listas cortas (albaranes de hoy, incidencias pendientes). Cada bloque, según permisos y visibilidad. Sin gráficos ni caché. |
| Fechas del panel | «Hoy» y «esta semana» (lunes a domingo) en `display_timezone`, sobre `scheduled_at`, como los filtros del listado de albaranes. |

## 3. Auditoría en la API

### 3.1 Modelo

Migración `audit_logs` (solo añade la tabla):

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `tenant_id` | FK `tenants` restrict | `BelongsToTenant` |
| `actor_id` | FK `users`, nullable, `nullOnDelete` | `null` = sin usuario (invitación pública) |
| `actor_name` | string | Nombre en el momento de la acción; «Invitación pública» si no hay usuario |
| `event` | string(64) | `shipment.delivered`, `user.role_changed`… (catálogo §3.3) |
| `subject_type` | string(32) | `pharmacy`, `user`, `role`, `center`, `shipment`, `incident`, `auth` |
| `subject_id` | unsignedBigInteger, nullable | |
| `subject_label` | string | Nombre o código en el momento de la acción («ALB-2026-0007», «Residencia Los Olivos») |
| `changes` | JSON, nullable | §3.2 |
| `ip` | string(45), nullable | IP de la petición |
| `created_at` | timestamp | Sin `updated_at` |

Índices: (`tenant_id`, `created_at`), (`tenant_id`, `subject_type`, `subject_id`), (`tenant_id`, `actor_id`, `created_at`).

- Modelo `App\Models\AuditLog` con `BelongsToTenant`. Lanza `LogicException` al actualizar o borrar una instancia (`updating`/`deleting`). La limpieza y la purga borran con consultas (`AuditLog::query()->where(...)->delete()`), no por instancia.
- El nombre del autor y el de la ficha se copian porque los usuarios se borran de forma lógica (email cambiado) y las fichas pueden desaparecer.

### 3.2 Registro

- `App\Services\Audit\Audit::record(string $event, Model|null $subject, array $changes = [], ?User $actor = null, ?string $subjectLabel = null)`:
  - autor: `$actor` o `auth()->user()`; si no hay ninguno, `actor_name = 'Invitación pública'`;
  - IP: la de la petición actual si la hay;
  - se llama **dentro de la transacción** de la acción, de modo que si se deshace no queda registro;
  - crea la fila con `AuditLog::create` (nunca `insert` masivo).
- `App\Support\Audit\AuditDiff::between(array $before, array $after, array $fields, array $redacted = [])` construye `changes`:
  - formato guardado: `{"campo": {"old": x, "new": y}}` para los de la lista blanca y `{"campo": {"redacted": true}}` para los sensibles que cambian;
  - solo incluye campos que cambian; si no cambia nada auditable, la edición no se registra.
- Cada módulo declara su lista blanca y sus campos sensibles en una constante (`AUDITED_FIELDS`, `REDACTED_FIELDS`) junto a su servicio, y sus etiquetas en español en `config/gesfar/audit.php` (`fields`).
- **Sensibles (siempre sin valor):** `description`, `resolution_notes` y `body` de incidencias; IBAN, email y teléfono de farmacias; email y teléfono de usuarios y los datos de contacto y notas de centros (según `CenterFields`, se marcan en la lista del paso). **Nunca aparecen, ni como cambiados:** contraseñas, tokens, firmas, contenido de archivos.
- Listas de ids (farmacias de un usuario, técnicos de un centro, permisos de un rol) se guardan como `{"added": [...], "removed": [...]}` con nombres, no solo ids.

### 3.3 Catálogo de eventos

| Ficha | Eventos |
|---|---|
| Farmacia | `pharmacy.created`, `pharmacy.updated`, `pharmacy.deleted` |
| Usuario | `user.created`, `user.updated`, `user.role_changed`, `user.pharmacies_changed`, `user.centers_changed`, `user.activated`, `user.deactivated`, `user.deleted`, `user.invitation_resent`, `user.password_changed` (sin valores; también al restablecerla) |
| Rol | `role.created`, `role.updated` (nombre), `role.permissions_changed` (añadidos y quitados), `role.deleted` |
| Centro | `center.created` (también por invitación pública, sin autor), `center.updated` (con el paso), `center.status_changed`, `center.technicians_changed`, `center.trashed`, `center.restored`, `center.force_deleted` |
| Albarán | `shipment.created`, `shipment.updated`, `shipment.published`, `shipment.departed`, `shipment.delivered`, `shipment.failed`, `shipment.returned`, `shipment.cancelled`, `shipment.driver_changed`, `shipment.trashed`, `shipment.restored`, `shipment.force_deleted` |
| Incidencia | `incident.created`, `incident.updated`, `incident.started`, `incident.resolved`, `incident.reopened`, `incident.deleted` |
| Acceso | `auth.login`, `auth.login_failed` |

- Las etiquetas en español de cada evento («Albarán entregado») viven en `config/gesfar/audit.php` (`events`). Una prueba exige que todo evento registrado tenga etiqueta.
- **Logins:** `auth.login` al iniciar sesión correctamente. `auth.login_failed` cuando el email corresponde a un usuario de un cliente y la contraseña es incorrecta (o la cuenta está desactivada, o el cliente suspendido): se registra en ese cliente, con ese usuario como ficha y sin autor (`actor_name` = «Desconocido»), y con la IP. Un email que no existe o de un Super-administrador no se registra. El registro del login fallido no cambia la respuesta ni sus tiempos (se hace tras la comprobación del hash y antes de lanzar el 401).
- Los comentarios, adjuntos, fotos, firmas y lecturas de temperatura no se auditan: ya quedan en la línea de tiempo o en la ficha.

### 3.4 Consulta

`GET /audit-logs` con `->can('audit.view')`, grupo `tenant`:
- `ApiResponse::paginated`, orden `-created_at` (única ordenación).
- Filtros (`ListQuery::filter`): `actor_id`, `subject_type` (valores del catálogo; otro → 422), `subject_id` (junto con `subject_type`), `event`, `from` y `to` (`YYYY-MM-DD` en `display_timezone`). Búsqueda (`search`) por `subject_label` y `actor_name` con `ListQuery::like`.
- Cada elemento: `{id, event, event_label, actor: {id, name} | null, subject: {type, id, label}, changes: [{field, label, old, new} | {field, label, redacted: true} | {field, label, added, removed}], ip, created_at}`.
- `GET /audit-logs/actors` (`audit.view`): usuarios del cliente que aparecen como autor (también borrados, con `deleted: true`), para el filtro de la web, ordenados por nombre.
- Sin endpoints de escritura. Rutas en `RouteAuditTest`; prueba de aislamiento entre clientes.

### 3.5 Limpieza y purga

- `gesfar:prune-audit`, programado a diario: recorre los clientes con `TenantContext::runAs` y borra los registros con `created_at` anterior a `retention_days`.
- `AuditPurger` en `gesfar.purgers` antes de `CoreTenantPurger`; pasa `PurgeTenantsTest`. La purga de otros módulos no registra auditoría.

## 4. Panel en la API

`GET /dashboard` con `->can('dashboard.view')`, grupo `tenant`. Parámetro opcional `filter[pharmacy_id]`: solo farmacias visibles y vivas (`Pharmacy::visibleTo`); otra → 422 en `pharmacy_id`.

Respuesta `{data: {shipments, incidents, counts}}`; cada bloque `null` sin su permiso:

- **`shipments`** (con `shipments.view`, sobre `Shipment::query()->visibleTo($user)`, sin papelera):
  - `today` y `week`: `{draft, pending, in_transit, delivered, failed, returned, cancelled}` por `scheduled_at` en el día o la semana (lunes a domingo) actuales de `display_timezone`. Los borradores solo cuentan si la visibilidad los incluye (el conductor nunca los ve).
  - `in_transit_now`: albaranes en ruta, sin límite de fecha.
  - `upcoming`: hasta 5 pendientes o en ruta con `scheduled_at` hoy, por hora ascendente: `{id, code, status, center: {id, name}, scheduled_at, driver: {id, name} | null}`. Con `shipments.view_assigned_only` son los suyos (lo da la visibilidad).
  - Con el filtro, solo los de esa farmacia.
- **`incidents`** (con `incidents.view`, sobre `Incident::query()->visibleTo($user)`):
  - `open`, `in_progress`: recuentos.
  - `pending`: hasta 5 sin resolver, de la más antigua a la más nueva: `{id, code, title, status, center: {id, name}, created_at}`.
  - Con el filtro, las de los centros que atiende esa farmacia.
- **`counts`** (`{centers, pharmacies, users}`; cada uno `null` sin su permiso de ver):
  - `centers`: activos de `Center::visibleTo` (`centers.view`); con el filtro, los que atiende esa farmacia.
  - `pharmacies`: `Pharmacy::visibleTo` (`pharmacies.view`); no cambia con el filtro.
  - `users`: activos de `User::visibleTo` (`users.view`); con el filtro, los asignados a esa farmacia.
- Consultas agregadas con `GROUP BY status`; sin caché.
- Lógica en `App\Services\Dashboard\DashboardSummary`; el controlador solo valida y responde.

## 5. Web

### 5.1 Panel (`/`)

- Página de `(app)/(main)`. Sin `dashboard.view`, muestra el saludo y «No tienes acceso al panel» (no es 404: es la portada).
- Cabecera: saludo y, con más de una farmacia en la sesión, selector «Todas las farmacias / Farmacia X»; el valor va en la URL (`?farmacia=`) y forma parte de la clave de la query.
- **Albaranes:** tarjeta destacada «En ruta ahora»; recuentos por estado con interruptor «Hoy / Esta semana»; cada tarjeta enlaza al listado de albaranes con `status`, farmacia y `date_from`/`date_to`. Lista «Albaranes de hoy» (código, centro, hora, estado con su chip) con enlace a la ficha y «Ver todos».
- **Incidencias:** tarjetas «Abiertas» y «En curso» que enlazan al listado filtrado por estado (y farmacia); lista «Incidencias pendientes» con «Ver todas».
- **Resumen:** centros activos, farmacias y usuarios activos, con enlace a cada listado.
- Cada bloque sale solo si la API no lo envía `null`; vacíos con texto («No hay albaranes para hoy»); carga con `Skeleton`; error con `LoadError`.
- `useDashboard(pharmacyId)`: `refetchInterval: 60_000` y `refetchOnWindowFocus: 'always'`.
- Los enlaces solo usan filtros que los listados ya leen de la URL; si un listado no lee hoy sus filtros de la URL, este hito lo añade.
- Organización: `src/features/dashboard/`.

### 5.2 Auditoría (`/auditoria`)

- `requireTenantPermission('audit.view')`; entrada «Auditoría» en `tenantNav` con `audit.view`.
- `useServerList` + `DataTable`: Fecha (`formatDateTime`), Usuario, Acción (`event_label`), Ficha (enlace a la ficha si el tipo tiene página y no es `auth`; si la ficha ya no existe, la página dará 404 como hoy), Detalle (botón que despliega en la fila los cambios —«Estado: Pendiente → En ruta», «Permisos: +X, −Y», «Email: cambiado»— y la IP).
- Filtros: usuario (`GET /audit-logs/actors`; los borrados con «(eliminado)»), tipo de ficha, fechas desde/hasta y buscador. Solo ordenación por fecha.
- Organización: `src/features/audit/`; textos en `es.ts`.

## 6. Pruebas

- **API, auditoría:** cada evento del catálogo queda con autor, ficha, etiqueta y cambios; campos sensibles con `redacted` y sin valor; una edición sin cambios auditables no registra; transacción deshecha → sin registro; login correcto y fallido (y que el 401 no cambia); invitación pública sin autor; `AuditLog` no se puede actualizar ni borrar por instancia; listado con cada filtro, 422 en `subject_type` inválido, `actors`; permiso 403 y aislamiento entre clientes; limpieza a los 730 días; purga; todos los eventos con etiqueta.
- **API, panel:** bloques `null` sin permiso; conductor (solo los suyos, sin borradores), técnica con centros asignados, farmacéutico de una farmacia, Titular; filtro de farmacia y 422 con una no visible; bordes de hoy y semana en `display_timezone`; límites de 5 y su orden; aislamiento.
- **Web:** panel según lo que envía la API (bloques ausentes, vacíos, error), selector y URL, enlaces con sus filtros; auditoría con filtros, detalle de cambios y enlaces.
- **Navegador:** al final, comparar los paneles de conductor, técnica y Titular; hacer acciones en varios módulos y verlas en la auditoría (con un login fallido).

## 7. Planes

- **6C-1, API de auditoría:** modelo, `Audit`/`AuditDiff`, llamadas en todos los servicios, logins, consulta, limpieza y purga.
- **6C-2, API del panel.**
- **6C-3, web:** panel y página de auditoría.

Van en la rama `feature/hito6c-panel-auditoria` y se fusionan juntos. Ninguna tarea ejecuta comandos destructivos contra la base de desarrollo (`gesfar`): las pruebas van contra `gesfar_test` y la migración nueva solo añade una tabla.
