# Gesfar — Hito 6A: notificaciones

> Amplía la especificación de fase 1 (`2026-10-06-gesfar-fase1-design.md`, §5.8) y la del hito 5 (`2026-10-09-gesfar-hito5-albaranes-design.md`, §3.5). Donde este documento concreta o cambia algo, manda este documento.

## 1. Objetivo

Cada usuario recibe dentro de la aplicación los avisos que le afectan (campana con contador y página de avisos) y, para lo que exige actuar, también un email que puede desactivar por grupos.

El hito 6 se divide en tres partes, cada una con su spec, sus planes y su fusión: **6A notificaciones** (este documento), **6B incidencias** (enviará sus avisos con lo de aquí) y **6C panel de inicio y auditoría**.

**Fuera de 6A:**
- Avisos de incidencias (6B).
- Push al móvil (fase 2).
- Tiempo real con websockets: la web consulta cada 30 segundos.

## 2. Decisiones

| Tema | Decisión |
|---|---|
| Base técnica | Sistema de notificaciones de Laravel con el canal `database` (y `mail` donde toque). Cada aviso es una clase en `app/Notifications`. |
| Aislamiento | La tabla `notifications` lleva `tenant_id`. Un modelo propio (`App\Models\Notification`, que extiende `DatabaseNotification`) usa `BelongsToTenant`, y `User::notifications()` lo devuelve. |
| Quién no recibe | Nunca quien hizo la acción. Tampoco usuarios inactivos o borrados, ni quien ya no ve el albarán (`Shipment::isVisibleTo`). |
| Envío | Todo en cola, con `afterCommit` y el middleware `SetTenantContext`. Si la transacción se deshace, no sale nada. |
| Preferencias | Solo afectan al email, por grupos (`shipments`, `billing`). La campana siempre recibe. Los emails de seguridad (crear o restablecer contraseña, invitaciones) se envían siempre y no tienen preferencia. Por defecto, todo activado. |
| Actualización en la web | Consulta del contador cada 30 segundos y al volver a la pestaña (TanStack Query). |
| Retención | Un comando diario borra los avisos leídos de más de 90 días y todos los de más de 180. |

## 3. Catálogo de avisos

| `type` | Evento | Destinatarios | Campana | Email (grupo) |
|---|---|---|---|---|
| `shipment.assigned` | Se publica un albarán con conductor o se reasigna uno pendiente | El conductor | Sí | Sí (`shipments`) |
| `shipment.departed` | Salida registrada | Quien creó el albarán | Sí | No |
| `shipment.delivered` | Entrega registrada | Quien lo creó | Sí | No |
| `shipment.failed` | Entrega fallida | Quien lo creó | Sí | Sí (`shipments`) |
| `shipment.returned` | Devolución registrada | Quien lo creó | Sí | Sí (`shipments`) |
| `shipment.temperature_out_of_range` | Lectura fuera de rango (salida, entrega o lectura suelta), un aviso por lectura | Quien lo creó | Sí | Sí (`shipments`) |
| `billing.trial_ending` | Quedan pocos días de prueba | Los Titulares (como hoy) | Sí | Sí (`billing`) |
| `billing.payment_failed` | Pago fallido | Los Titulares | Sí | Sí (`billing`) |
| `billing.account_blocked` | Cuenta bloqueada | Los Titulares | Sí | Sí (`billing`) |

- `ShipmentAssignedMail` (hito 5) pasa a ser `ShipmentAssignedNotification`, con campana y email. Mantiene su asunto, su contenido y sus reglas de envío (§3.5 del hito 5).
- Los avisos de facturación mantienen su deduplicación actual (`BillingNotifier`, tabla `tenant_notices`) y su contenido. Solo se les añade la campana y la preferencia.
- La campana de un albarán muestra el código y el centro («ALB-2026-0007 · Residencia Los Olivos»). Los de temperatura muestran además la nevera, la lectura y el rango.

## 4. API

### 4.1 Modelo

- **Migración `notifications`:** la estándar de Laravel (`id` uuid, `type`, `notifiable` morph, `data` JSON, `read_at`, timestamps) más `tenant_id` (FK restrict). Índices (`notifiable_type`, `notifiable_id`, `read_at`) y (`tenant_id`, `created_at`).
- **Campo `data`:** `{"kind": "shipment.failed", "title": "...", "body": "...", "url": "/albaranes/12", "actor": {"id": 3, "name": "..."} | null, "subject": {"type": "shipment", "id": 12}}`.
  - `url` siempre es una ruta interna de la web.
  - Los textos se generan en español al crear el aviso; no se traducen después.
  - No se guardan datos de salud ni contraseñas o tokens.
- `notifications.type` guarda la clase PHP, como es habitual en Laravel. El tipo funcional va en `data.kind`.
- **`users.notification_preferences`:** JSON, nullable, `{"shipments": true, "billing": true}`. Si es `null`, todo vale `true`.
- **`NotificationPreferences::wantsMail(User, string $group): bool`.** Es el único sitio que decide si un aviso sale por email; lo usan los `via()` de las clases.

### 4.2 Endpoints

Todos van en el grupo `tenant.billing`, de modo que funcionan aunque la suscripción esté caducada: el Titular debe poder leer el aviso de cuenta bloqueada. Cada usuario solo accede a los suyos: un aviso de otro usuario o de otro cliente da 404. Se listan en `SELF_SCOPED_TENANT_ROUTES` de `RouteAuditTest`.

- `GET /notifications?filter[unread]=true&page=` → `{data, meta}`, de más reciente a más antiguo. Cada elemento lleva `{id, kind, title, body, url, actor, read_at, created_at}`.
- `GET /notifications/unread-count` → `{data: {count}}`.
- `POST /notifications/{id}/read` → `{data: notificación}`. Es idempotente.
- `POST /notifications/read-all` → `{data: {updated}}`.
- `DELETE /notifications/{id}` → 204.
- `GET /me/notification-preferences` → `{data: {shipments: bool, billing: bool | null}}`. `billing` vale `null` (no aplica) si el usuario no es Titular.
- `PUT /me/notification-preferences` → mismas claves, booleanas. Un Titular puede cambiar `billing`; si quien no lo es lo envía, se ignora.

### 4.3 Envío

- **`ShipmentNotifier`**, en `app/Services/Shipments`, es el único punto que decide los destinatarios de los avisos de albaranes:
  - recibe el albarán, el tipo y quién hizo la acción;
  - aplica las reglas de §2 (no avisar al autor, a inactivos o borrados, ni a quien ya no ve el albarán);
  - envía con `Notification::send` dentro de la transacción, de modo que con `afterCommit` sale solo si se confirma.
- **Puntos de llamada:**
  - `ShipmentWorkflow`: salida, entrega, fallida y devolución;
  - `ShipmentEvidence::logTemperature`, cuando la lectura queda fuera de rango;
  - los avisos de asignación, donde los dispara hoy `DriverNotifier`, que pasa a usar la nueva clase.
- Las clases de aviso implementan `ShouldQueue`, `ShouldBeEncrypted` y `afterCommit`, y usan el middleware `SetTenantContext` y Markdown con codificación segura.
- **`toDatabase` y `tenant_id`:** `toDatabase()` devuelve el `data` de §4.1. Un canal `database` propio (`TenantDatabaseChannel`) rellena `tenant_id` desde el contexto de cliente al guardar; el envío nunca hace un `insert` masivo.

### 4.4 Limpieza y purga

- **Comando `gesfar:prune-notifications`:** se programa a diario. Recorre los clientes con `TenantContext::runAs` y borra los avisos según §2.
- **`NotificationsPurger`:** va antes de `CoreTenantPurger` y borra las filas del cliente. Pasa `PurgeTenantsTest`.

## 5. Web

- **`NotificationBell`, en la barra superior junto al avatar:**
  - `Badge` con el contador; a partir de 100 muestra «99+».
  - `useUnreadCount()` con `refetchInterval: 30_000` y `refetchOnWindowFocus`.
  - Nombre accesible: «Notificaciones, N sin leer».
- **Panel (`Popover`):**
  - muestra los 10 últimos avisos (`GET /notifications?per_page=10`), con los no leídos resaltados, título, texto y hora relativa («hace 5 min»);
  - al pulsar uno, `POST read` y navegación a su `url`;
  - botones «Marcar todos como leídos» y «Ver todos» (lleva a `/notificaciones`);
  - si no hay avisos: «No tienes avisos».
- **Página `/notificaciones`** (en `(app)/(main)`, sin permiso específico):
  - listado con `useServerList` + `DataTable`, orden por fecha;
  - filtro «Solo no leídos»;
  - acciones por fila: «Marcar como leído» y «Borrar».
- **Perfil, sección «Avisos por email»:**
  - interruptores «Albaranes» y «Facturación» (este último solo para Titulares), que se guardan al cambiar;
  - el texto aclara que la campana recibe siempre los avisos y que los emails de seguridad se envían siempre.
- **Invalidación:** marcar como leídos o borrar invalida el contador y los listados de avisos. Nada más se recarga al llegar avisos nuevos.
- **Organización:** `src/features/notifications/`. Los textos van en `es.ts`. La hora relativa se calcula con `Intl.RelativeTimeFormat('es')`, sin librerías nuevas.

## 6. Pruebas

- **API:**
  - aislamiento: un usuario no ve, marca ni borra avisos de otro usuario ni de otro cliente (404);
  - cada aviso del catálogo llega a sus destinatarios, y no al autor, a inactivos o borrados, ni a quien ya no ve el albarán;
  - preferencias: con el grupo desactivado sale solo la campana, y los emails de seguridad salen siempre;
  - si la transacción se deshace, no se crea ningún aviso;
  - temperatura: un aviso por cada lectura fuera de rango, y ninguno por las que están en rango;
  - facturación: la campana se suma a la deduplicación existente;
  - contador, marcar uno, marcar todos y borrar;
  - funcionan con la suscripción caducada;
  - limpieza (90 y 180 días), purga y auditoría de rutas.
- **Web:** campana (contador, «99+», panel, marcar como leídos, navegación), página con filtro y acciones, y preferencias según el rol.
- **Navegador:** al final, publicar un albarán y ver la campana del conductor y el email en Mailtrap; registrar una entrega fallida; desactivar «Albaranes» y comprobar que solo llega la campana.

## 7. Planes

- **6A-1, API:** modelo, canal y preferencias; endpoints; `ShipmentNotifier` y avisos de albaranes; facturación a la campana; limpieza y purga.
- **6A-2, web:** campana y panel; página `/notificaciones`; preferencias en el perfil.

Ambos van en la rama `feature/hito6a-notificaciones` y se fusionan juntos. Ninguna tarea ejecuta comandos destructivos contra la base de desarrollo (`gesfar`): las comprobaciones de migraciones van contra `gesfar_test`.
