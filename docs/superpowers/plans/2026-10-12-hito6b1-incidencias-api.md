# Hito 6B-1: Plan de implementación de las incidencias en la API

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo (Goal):** que cada cliente registre y siga las incidencias de sus centros (alta con adjuntos, ficha con línea de tiempo, comentarios, menciones, estados abierta → en curso → resuelta y reabrir) con el texto cifrado y saneado, la visibilidad de los centros, avisos por campana y email a quien tiene que actuar y purga con el cliente.

**Arquitectura (Architecture):**
- Tres tablas con `tenant_id` (`incidents`, `incident_comments`, `incident_mentions`) y adjuntos en `files` (categoría `attachment`, dueño `Incident` o `IncidentComment`). La línea de tiempo es `incident_comments` con un `type` (`comment`, `status_changed`, `resolved`, `reopened`). `description`, `resolution_notes` y `body` llevan el cast `encrypted` y se guardan ya saneados por `IncidentHtml::sanitize()` (`symfony/html-sanitizer`, lista blanca de §4.3).
- Reglas en un solo sitio cada una: `Incident::visibleTo` (centros de `Center::visibleTo` y `incidents.view`), `IncidentStateMachine` (transiciones y «no resuelta»), `IncidentAbilities` (quién puede qué: la usan `IncidentPolicy`, la ficha y `FilePolicy`), `IncidentAudience` (quién puede ser mencionado, candidatos y quién resuelve) e `IncidentMentions` (extraer, validar y sincronizar menciones).
- Controller fino → FormRequest → Policy → Service (`IncidentService`, `IncidentWorkflow`, `IncidentComments`, `IncidentAttachments`) → Model → Resource. Toda acción relee la incidencia con `lockForUpdate` dentro de `DB::transaction` y revalida estado y reglas; los ficheros nuevos se suben al disco antes de la transacción (`FileStorage::put`), sus filas se crean dentro (`FileStorage::attach`) y se borran si la transacción falla; los borrados se quitan del disco con `DB::afterCommit`.
- `IncidentNotifier` es el único punto que decide destinatarios; se llama dentro de la transacción de cada acción y las seis clases de aviso siguen el patrón del 6A (`ShouldQueue`, `ShouldBeEncrypted`, `afterCommit`, `SetTenantContext`, `BellData`). Grupo de email nuevo `incidents` en `NotificationPreferences`.

**Stack técnico (Tech Stack):** Laravel 12, PHP 8.4, Sanctum, Spatie Permission (teams), `symfony/html-sanitizer` 7.4 (nueva), Pest, Pint, Larastan nivel 6, MariaDB (`gesfar_test` para las pruebas).

**Especificación (Spec):** `docs/superpowers/specs/2026-10-12-gesfar-hito6b-incidencias-design.md` (§2, §3, §4, §5, la parte «API» de §7 y «6B-1» de §8). Usa el sistema de avisos de `docs/superpowers/specs/2026-10-10-gesfar-hito6a-notificaciones-design.md`. El plan web 6B-2 consume tal cual las formas JSON de la sección «Contrato para la web».

## Desviaciones del contrato

Ninguna en rutas, métodos, cuerpos ni nombres de campos de §4.1. Concreciones que la web debe conocer (están en «Contrato para la web»):
- **Forma uniforme de la línea de tiempo:** todas las entradas llevan las mismas claves (`id`, `type`, `author`, `body`, `status_from`, `status_to`, `edited_at`, `created_at`, `attachments`, `can_edit`, `can_delete`). En las que no son `comment`, `attachments` es `[]` y `can_edit`/`can_delete` son `false`; `body` solo lo llevan `comment` y `resolved` (las notas de esa resolución).
- **`center.visible`** es `true` si quien consulta puede abrir la ficha del centro (`CenterPolicy::view`: `centers.view` y el centro visible), no solo si ve el centro. Sirve para pintar el enlace.
- **Columnas cifradas como `mediumText`** (la especificación dice «text»): el HTML admite hasta 20 000 caracteres y cifrado ocupa más de lo que cabe en un `TEXT` de 64 KB.
- **Errores 422 de adjuntos:** el número va en `attachments` («Puedes adjuntar como máximo 10 archivos.» en el alta y en un comentario; «Esta incidencia ya tiene el máximo de 10 adjuntos.» al añadir) y el tipo o el tamaño de cada uno en `attachments.N`.
- **Fuera de la ventana de 15 minutos** el 403 lleva `code: FORBIDDEN` y el mensaje «Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.»; quien no es el autor (sin `incidents.update`) recibe 403 `FORBIDDEN` con «Solo quien escribió el comentario puede editarlo o borrarlo.».
- **Estado no válido** (editar, comentar, editar o borrar un comentario, añadir o borrar un adjunto con la incidencia resuelta, y las transiciones no permitidas) → 422 `INVALID_TRANSITION`, como en albaranes: la Policy solo mira permisos (403) y el servicio, el estado con la fila bloqueada.

## Global Constraints (restricciones globales)

- Todas las reglas de `CLAUDE.md` siguen vigentes; en particular:
  - `declare(strict_types=1)` en todo archivo PHP nuevo; código en inglés, textos al usuario en español;
  - `tenant_id` nunca en `$fillable` (lo rellena `BelongsToTenant`); nada de `insert()`/`upsert()` masivos en modelos de cliente;
  - los FormRequest con ids de cliente usan `new TenantExists(Modelo::class)` (y `VisibleTo` para el centro), nunca `exists:`;
  - errores con `ApiException` (`ApiException::invalidTransition()`), `ValidationException` o `ModelNotFoundException`; respuestas `{data}`, listados `ApiResponse::paginated()` (`{data, meta}`), `DELETE` correcto → 204 sin cuerpo;
  - listados con `ListQuery` (`stringParam`, `filter`, `like`, `applySort`, `perPage`), nunca castear `$request->string()` sobre parámetros de consulta; filtros comprobados con `!== null`;
  - toda ruta nueva en el grupo `tenant` con `->can(...)`; Policies: 404 (`Response::denyAsNotFound()`) si no se ve, 403 si se ve y falta el permiso; un motivo se muestra con `Response::deny('mensaje', ErrorCode::Forbidden->value)`;
  - el tipo de un archivo se valida por su contenido (`FileStorage::detectMime`), nunca por la extensión;
  - jobs y notificaciones en cola de un cliente con el middleware `SetTenantContext`;
  - commits convencionales en español (`feat(api): …`, `test(api): …`, `docs: …`) con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Valores literales de la especificación:
  - estados `open`, `in_progress`, `resolved` (por defecto `open`); tipos de la línea de tiempo `comment`, `status_changed`, `resolved`, `reopened`;
  - código `INC-{año}-{0000}` con `TenantSequence` y clave `incidents.{año}` (año en `display_timezone`);
  - `title` string de 160 en claro; `description`, `resolution_notes` y `incident_comments.body` con el cast `encrypted`;
  - adjuntos en `files` con `category = attachment`, hasta 10 por incidencia o comentario, tipos y tamaño de `config/gesfar/files.php`;
  - HTML permitido: `p`, `br`, `strong`, `em`, `ul`, `ol`, `li`; `a` con `href` `http(s)` o `mailto`, con `target="_blank"` y `rel="noopener noreferrer"` forzados; `span` con `data-type="mention"`, `data-id` y `data-label`. Todo lo demás se elimina. Vacío tras sanear = vacío para «requerido»;
  - mensaje de mención no válida: «No puedes mencionar a este usuario»;
  - ventana de edición de comentarios: 15 minutos;
  - candidatos a mención: hasta 20 `{id, name}`;
  - `kind` de los avisos: `incident.created`, `incident.mentioned`, `incident.commented`, `incident.started`, `incident.resolved`, `incident.reopened`; email (grupo `incidents`) solo en `created`, `mentioned`, `resolved` y `reopened`; `url` = `/incidencias/{id}`; los textos llevan solo código, centro y autor (nunca título, descripción, comentarios ni notas);
  - `GET /me/notification-preferences` → `{data: {shipments: bool, billing: bool|null, incidents: bool|null}}` (`incidents` null sin `incidents.view`).
- **Sin permisos nuevos ni códigos de error nuevos** (los permisos `incidents.*` ya están en `config/gesfar/permissions.php` y en los roles base).
- **Única dependencia nueva:** `symfony/html-sanitizer` (`^7.4`, la misma rama que el resto de Symfony del proyecto).
- **Ningún comando destructivo contra la base de desarrollo `gesfar`:** prohibidos siempre `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe` y `DROP`. El `migrate` normal (hacia delante) sobre `gesfar` solo lo ejecuta el controlador para la prueba en navegador; **ninguna tarea de este plan lo ejecuta**. Las migraciones se prueban solo a través de `RefreshDatabase` en `gesfar_test` (`composer test` / `./vendor/bin/pest`). Las comprobaciones finales son solo `composer test`, `composer lint`, `composer analyse` y `composer format`.
- `Notification::fake()` registra el envío en el momento (ignora `afterCommit`): las pruebas de «transacción deshecha» y de filas de `notifications` usan los canales reales (cola `sync`, `MAIL_MAILER=array`) con `recordSentNotifications()`.
- Pest no admite dos funciones globales con el mismo nombre: los helpers de cada archivo de prueba llevan nombres propios. Solo se comparten los de `tests/Pest.php` y `tests/Support/*`.
- Todos los comandos se ejecutan desde `api/` salvo que se indique otra cosa.

## Review Focus

1. **Multipart malformado en las altas**: `attachments` enviado como un solo archivo (sin `[]`), como texto, con 11 archivos o con un archivo cuyo nombre dice `.jpg` y su contenido es texto: 422 en `attachments` o `attachments.N`, nunca un 500 ni un archivo guardado. `attachments: []` en el alta se acepta como «sin adjuntos» (201, ningún fichero); en `POST /incidents/{id}/attachments` es 422 (obligatorio). Lo prueba la tarea 5 (y la 8 para `POST /incidents/{id}/attachments`).
2. **Marcas de mención malformadas o tramposas**: `data-id` no numérico, un id de otro cliente, el mismo usuario mencionado dos veces, un `span` sin `data-type="mention"` y quien se menciona a sí mismo: 422 «No puedes mencionar a este usuario» para el ajeno, una sola fila para el repetido, nada para lo que no es mención y ningún aviso a uno mismo. Lo prueban las tareas 4 y 9.
3. **El borde exacto de los 15 minutos y comentarios de otra incidencia**: a los 14:59 el autor edita; a los 15:00 recibe 403 con el motivo; `PUT/DELETE /incidents/{A}/comments/{id de un comentario de B}` y el id de una entrada de estado responden 404. Lo prueba la tarea 7.
4. **Centro borrado (y restaurado) con incidencias**: sus incidencias desaparecen del listado, la ficha responde 404, los candidatos a mención responden 422 y no sale ningún aviso; al restaurar el centro vuelven a verse. Lo prueba la tarea 5.
5. **Parámetros de listado malformados**: `filter[from]=2026-13-45`, `filter[to]=ayer`, `filter[mine]=1`, `filter[status][]=open`, `sort=-description` y `search[]=x` se ignoran (listado completo y orden por defecto), nunca un 500. Lo prueba la tarea 5.

## Mapa de archivos

| Archivo | Responsabilidad | Tarea |
|---|---|---|
| `app/Notifications/Billing/{BillingNotification,AccountBlockedNotification,PaymentFailedNotification,PurgeWarningNotification,TrialEndingNotification}.php` | `afterCommit()` en el constructor de la base | 1 |
| `composer.json`, `composer.lock` | `symfony/html-sanitizer` | 2 |
| `database/migrations/2026_10_12_000000_create_incidents_tables.php` | Tablas `incidents`, `incident_comments`, `incident_mentions` | 2 |
| `app/Models/{Incident,IncidentComment,IncidentMention}.php`, `app/Models/File.php` | Modelos, cifrado, relaciones; categoría `attachment` | 2 |
| `app/Support/Incidents/{IncidentHtml,MentionAttributeSanitizer}.php` | Saneado, «vacío» y extracción de menciones | 2 |
| `database/factories/IncidentFactory.php`, `tests/Pest.php` | Factoría y helpers `incidentScenario()`, `makeIncident()`, `makeIncidentComment()` | 2 |
| `app/Models/Incident.php` (scope) | `visibleTo` / `isVisibleTo` | 3 |
| `app/Support/Incidents/{IncidentStateMachine,IncidentAbilities}.php`, `app/Policies/IncidentPolicy.php` | Estados, reglas de §3.4 y Policy | 3 |
| `app/Services/Incidents/{IncidentAudience,IncidentMentions}.php` | Mencionables, candidatos, quién resuelve; sincronización de menciones | 4 |
| `app/Support/Incidents/IncidentCodes.php`, `app/Services/Incidents/{IncidentService,IncidentAttachments}.php`, `app/Services/Files/{FileStorage,PendingUpload}.php` | Alta, edición y borrado; subida de ficheros antes de la transacción (`put`/`attach`/`discard`); adjuntos | 5 |
| `app/Rules/RichText.php`, `app/Http/Requests/Incidents/{IncidentRules,StoreIncidentRequest,UpdateIncidentRequest,MentionCandidatesRequest}.php` | Validación | 5 |
| `app/Http/Resources/{IncidentResource,IncidentListResource}.php` | Ficha y fila del listado | 5 |
| `app/Http/Controllers/Incidents/{IncidentController,MentionCandidatesController}.php`, `routes/api.php` | Endpoints de incidencias y candidatos | 5 |
| `app/Services/Incidents/IncidentWorkflow.php`, `app/Http/Controllers/Incidents/IncidentActionController.php`, `app/Http/Requests/Incidents/ResolveIncidentRequest.php` | start / resolve / reopen | 6 |
| `app/Services/Incidents/IncidentComments.php`, `app/Http/Controllers/Incidents/IncidentCommentController.php`, `app/Http/Requests/Incidents/{StoreIncidentCommentRequest,UpdateIncidentCommentRequest}.php` | Comentarios | 7 |
| `app/Http/Controllers/Incidents/IncidentAttachmentController.php`, `app/Http/Requests/Incidents/StoreIncidentAttachmentsRequest.php`, `app/Policies/FilePolicy.php`, `app/Http/Controllers/Files/FileController.php` | Añadir, ver y borrar adjuntos | 8 |
| `app/Notifications/Incidents/*.php`, `app/Services/Incidents/IncidentNotifier.php` | Avisos | 9 |
| `app/Support/Notifications/NotificationPreferences.php`, `app/Http/Requests/Notifications/UpdateNotificationPreferencesRequest.php` | Grupo `incidents` | 9 |
| `app/Services/Purge/IncidentsPurger.php`, `app/Providers/AppServiceProvider.php` | Purga | 10 |
| `CLAUDE.md`, `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md` | Reglas nuevas; pendiente de seguridad del hito 7 | 11 |

Pruebas nuevas en `tests/Feature/Incidents/` (una por tarea de la 2 a la 9) y `tests/Feature/Files/PendingUploadsTest.php` y cambios en `tests/Feature/Notifications/{BillingNoticesTest,NotificationModelTest,NotificationPreferencesApiTest}.php` y `tests/Feature/Billing/PurgeTenantsTest.php`.

## Orden de las tareas (respecto al encargo)

Se sigue el orden propuesto con un cambio: **las menciones (y `IncidentAudience`) pasan a la tarea 4, antes de los endpoints**, y su endpoint de candidatos va con los de incidencias (tarea 5). Motivo: guardar la descripción y un comentario ya sincroniza y valida menciones (§4.2); si llegaran después, las tareas 5 y 7 escribirían un alta y un comentario sin menciones que la tarea de menciones tendría que reabrir. Los avisos siguen en la tarea 9: añaden una línea `notify(...)` en cada servicio ya probado y sus pruebas se agrupan por `kind`.

## Decisiones donde la especificación no concreta

1. **Visibilidad sin `incidents.view`:** `Incident::visibleTo` no devuelve nada; la ficha responde 404 y el listado 403 (`viewAny`). Un creador que pierde `incidents.view` ya no ve su incidencia.
2. **Solo se validan las menciones nuevas** (decisión del controlador; la especificación se actualizará para recogerla). Una mención que ya estaba en ese texto se conserva aunque esa persona ya no se pueda mencionar (inactiva, sin el centro): si no, editar una errata bloquearía la incidencia. Las nuevas se validan todas; una no válida → 422 en `description` o `body`.
3. **Las notas de resolución no admiten menciones** (§4.2 solo nombra descripción y comentarios): se sanean con `IncidentHtml::sanitizeNotes()`, la misma lista blanca sin `span`; una marca de mención queda como texto («@Luis Gil»), sin fila en `incident_mentions` ni aviso.
4. **Editar un comentario con una mención nueva avisa** con `incident.mentioned` (§4.2: «al guardar … un comentario»), igual que editar la descripción.
5. **Los ficheros se escriben ANTES de la transacción** (§3.5) con `FileStorage::put()` en `tenants/{tenant_id}/incidents/{uuid}.{ext}`, una ruta que no depende del id del dueño; dentro de la transacción `FileStorage::attach()` crea la fila de `files` con su dueño, y si la transacción falla se borran los ficheros subidos (`FileStorage::discard()`). Si falla la escritura de uno, se borran los ya escritos antes de responder.
6. **Orden:** ficheros al disco → transacción (fila → filas de adjuntos → menciones → aviso). Una mención no válida deshace todo y borra los ficheros subidos.
7. **Elementos no permitidos:** los de bloque y en línea habituales (`div`, `h1`–`h6`, `blockquote`, `pre`, `code`, `s`, `u`, `b`, `i`, `hr`, tablas…, lista `IncidentHtml::BLOCKED`) se eliminan conservando su texto (`blockElement`); un `span` que no es una mención válida se desenvuelve (queda su texto); `script`, `style`, `iframe`, `img` y cualquier otro elemento no listado se eliminan con su contenido (acción por defecto `drop`).
8. **Fecha «no futura»:** `incident_date` ≤ hoy en `display_timezone` (Europe/Madrid).
9. **Filtros:** `filter[status]` con valor exacto; `filter[center_id]` y `filter[pharmacy_id]` solo si son enteros (`ctype_digit`), si no se ignoran; `filter[from]`/`filter[to]` solo si son fechas `YYYY-MM-DD` válidas (inclusivas); `filter[mine]` solo con el valor exacto `true`. Desempate del orden: `id` descendente.
10. **`comments_count`** cuenta solo las entradas `comment`, no las de estado.
11. **«Participantes»** se evalúan después de guardar la acción: incluyen a quien comenta en ese momento (que se excluye por ser el autor) y a los recién mencionados (que reciben solo `incident.mentioned`).
12. **Textos de los avisos** (título / cuerpo; el asunto del email es «{título}: {código}» y el botón «Ver incidencia»):
    - `incident.created`: «Nueva incidencia» / «INC-2026-0003 · Residencia Los Olivos: abierta por Ana Ruiz»;
    - `incident.mentioned`: «Te han mencionado en una incidencia» / «Ana Ruiz te ha mencionado en INC-2026-0003 · Residencia Los Olivos»;
    - `incident.commented`: «Nuevo comentario en una incidencia» / «INC-2026-0003 · Residencia Los Olivos: comentario de Ana Ruiz»;
    - `incident.started`: «Incidencia en curso» / «INC-2026-0003 · Residencia Los Olivos: pasada a en curso por Luis Gil»;
    - `incident.resolved`: «Incidencia resuelta» / «INC-2026-0003 · Residencia Los Olivos: resuelta por Luis Gil»;
    - `incident.reopened`: «Incidencia reabierta» / «INC-2026-0003 · Residencia Los Olivos: reabierta por Luis Gil».
13. **Borrar un adjunto** (`DELETE /files/{id}`) bloquea la incidencia, exige que no esté resuelta (422 `INVALID_TRANSITION`) y revalida con la fila bloqueada la visibilidad (404) y la regla de editar la incidencia o el comentario del que cuelga (403 con el motivo); el fichero se quita del disco tras el commit. Lo mismo al editar o borrar un comentario: tras el `lockForUpdate` se revalidan visibilidad, autoría y ventana de 15 minutos con `IncidentAbilities`.
14. **`IncidentsPurger`** borra las filas de las tres tablas; las filas de `files` y los ficheros (todos bajo `tenants/{id}`) los borran `FilesPurger` y `TenantFilesPurger`, como en albaranes. Va justo después de `ShipmentsPurger` (antes de `FilesPurger`, `CentersPurger` y `CoreTenantPurger`).
15. **Comprobación del centro en el alta:** dentro de la transacción, `Center::query()->visibleTo($actor)->whereKey($id)->sharedLock()->first()`; si no está (borrado o ya no visible), 422 en `center_id` (lo mismo que responde `StoreIncidentRequest`). Se elige el bloqueo compartido de la fila del centro y no `TenantLock`: `CenterService::delete` actualiza esa fila (borrado lógico) y espera a que el alta confirme, sin serializar todas las altas del cliente. No hay ciclo de bloqueos: el borrado toma `TenantLock` → fila del centro y el alta, fila del centro → fila de `tenant_sequences`.
16. **Unicidad de `incident_mentions`:** el índice único (`incident_id`, `incident_comment_id`, `user_id`) no impide duplicados con `incident_comment_id` NULL (MariaDB admite varios NULL). La unicidad de las menciones de la descripción la garantiza `IncidentMentions::sync`, que siempre se ejecuta con la fila de la incidencia bloqueada (`lockForUpdate`); no se añade columna generada.
17. **Borrar una incidencia borra sus avisos de campana** (`notifications` con `data.subject = {type: incident, id}`) en la misma transacción: sin la incidencia, la campana llevaría a un 404.

## Contrato para la web (6B-2)

Formas exactas que devuelve la API. Fechas y horas en ISO 8601 UTC (`2026-10-12T10:00:00+00:00`); `incident_date` en `YYYY-MM-DD`. Una persona es siempre `{id, name}` con `name` = nombre y apellidos.

**Fila del listado** (`GET /incidents` → `{data: Fila[], meta: {current_page, per_page, total, last_page}}`):

```json
{
  "id": 12,
  "code": "INC-2026-0003",
  "title": "Nevera de la planta 2 sin frío",
  "status": "open",
  "incident_date": "2026-10-12",
  "center": { "id": 4, "name": "Residencia Los Olivos" },
  "created_by": { "id": 9, "name": "Ana Ruiz" },
  "comments_count": 2,
  "created_at": "2026-10-12T10:00:00+00:00"
}
```

Parámetros: `search`, `filter[status]` (`open`|`in_progress`|`resolved`), `filter[center_id]`, `filter[pharmacy_id]`, `filter[from]`, `filter[to]` (`YYYY-MM-DD`), `filter[mine]=true`, `sort` (`incident_date`, `created_at`, `code`, `status`, con `-` para descendente; por defecto `-incident_date`), `page`, `per_page`.

**Ficha** (`GET /incidents/{id}`, y respuesta de `POST /incidents` (201), `PUT /incidents/{id}`, `POST /incidents/{id}/start|resolve|reopen`, `POST /incidents/{id}/attachments`, `POST /incidents/{id}/comments` (201) y `PUT /incidents/{id}/comments/{comment}` → `{data: Ficha}`):

```json
{
  "id": 12,
  "code": "INC-2026-0003",
  "title": "Nevera de la planta 2 sin frío",
  "status": "resolved",
  "incident_date": "2026-10-12",
  "description": "<p>No enfría desde <strong>anoche</strong>. <span data-type=\"mention\" data-id=\"7\" data-label=\"Luis Gil\">&#64;Luis Gil</span></p>",
  "resolution_notes": "<p>Cambiado el termostato.</p>",
  "resolved_at": "2026-10-12T12:00:00+00:00",
  "resolved_by": { "id": 7, "name": "Luis Gil" },
  "center": { "id": 4, "name": "Residencia Los Olivos", "visible": true },
  "created_by": { "id": 9, "name": "Ana Ruiz" },
  "attachments": [
    {
      "id": 31,
      "category": "attachment",
      "original_name": "parte.pdf",
      "mime": "application/pdf",
      "size": 48213,
      "uploaded_by": { "id": 9, "name": "Ana Ruiz" },
      "created_at": "2026-10-12T10:00:00+00:00"
    }
  ],
  "timeline": [
    {
      "id": 40,
      "type": "comment",
      "author": { "id": 7, "name": "Luis Gil" },
      "body": "<p>Voy para allá.</p>",
      "status_from": null,
      "status_to": null,
      "edited_at": null,
      "created_at": "2026-10-12T10:30:00+00:00",
      "attachments": [],
      "can_edit": false,
      "can_delete": false
    },
    {
      "id": 41,
      "type": "status_changed",
      "author": { "id": 7, "name": "Luis Gil" },
      "body": null,
      "status_from": "open",
      "status_to": "in_progress",
      "edited_at": null,
      "created_at": "2026-10-12T11:00:00+00:00",
      "attachments": [],
      "can_edit": false,
      "can_delete": false
    },
    {
      "id": 42,
      "type": "resolved",
      "author": { "id": 7, "name": "Luis Gil" },
      "body": "<p>Cambiado el termostato.</p>",
      "status_from": "in_progress",
      "status_to": "resolved",
      "edited_at": null,
      "created_at": "2026-10-12T12:00:00+00:00",
      "attachments": [],
      "can_edit": false,
      "can_delete": false
    }
  ],
  "abilities": { "update": false, "start": false, "resolve": false, "reopen": true, "comment": false, "delete": false },
  "created_at": "2026-10-12T10:00:00+00:00",
  "updated_at": "2026-10-12T12:00:00+00:00"
}
```

- `status`: `open` | `in_progress` | `resolved`. `type` de la línea de tiempo: `comment` | `status_changed` | `resolved` | `reopened` (un `reopened` lleva `status_from: "resolved"`, `status_to: "open"` y `body: null`).
- `attachments` (de la incidencia y de cada entrada) tiene la forma de `FileResource` (la misma que `/pharmacies/{id}/files`). Se descargan con `GET /files/{id}/url` y se borran con `DELETE /files/{id}`.
- `timeline` va en orden de creación (la más antigua primero).
- `resolution_notes`, `resolved_at` y `resolved_by` son `null` salvo con la incidencia resuelta.
- `abilities`: `update` (editar fecha, título y descripción, y añadir o borrar adjuntos de la incidencia), `start`, `resolve`, `reopen`, `comment`, `delete`.

**Candidatos a mención** (`GET /incidents/mention-candidates?center_id=4&search=lu` → `{data: Persona[]}`, hasta 20, ordenados por nombre y apellidos):

```json
{ "data": [ { "id": 7, "name": "Luis Gil" }, { "id": 3, "name": "Lucía Mora" } ] }
```

Sin `center_id` o con un centro que quien pide no ve → 422 en `center_id`. Sin `incidents.view` → 403.

**Marca de mención que debe producir el editor** (la única que la API reconoce): `<span data-type="mention" data-id="7" data-label="Luis Gil">@Luis Gil</span>`. La API devuelve el `@` como `&#64;` y las comillas del texto como `&#34;` (HTML equivalente).

**Preferencias** (`GET|PUT /me/notification-preferences` → `{data: Preferencias}`):

```json
{ "data": { "shipments": true, "billing": null, "incidents": true } }
```

`incidents` es `null` para quien no tiene `incidents.view`; en el `PUT` es opcional (si falta se conserva lo guardado) y se ignora sin validar para quien no tiene `incidents.view`.

**Errores que la web trata de forma especial:** 422 `INVALID_TRANSITION` (estado cambiado entre medias), 422 en `description`/`body` con «No puedes mencionar a este usuario», 422 en `attachments`/`attachments.N`, 403 `FORBIDDEN` con el motivo de los 15 minutos.

---

### Task 1: `afterCommit()` en el constructor de `BillingNotification`

**Files:**
- Modify: `api/app/Notifications/Billing/BillingNotification.php`
- Modify: `api/app/Notifications/Billing/AccountBlockedNotification.php`, `PaymentFailedNotification.php`, `PurgeWarningNotification.php`, `TrialEndingNotification.php`
- Test: `api/tests/Feature/Notifications/BillingNoticesTest.php`

**Interfaces:**
- Consumes: nada nuevo.
- Produces: `BillingNotification::__construct()` (sin parámetros) llama a `afterCommit()`; toda subclase con constructor propio llama a `parent::__construct()`.

- [ ] **Step 1: Escribir la prueba que falla**

Añadir al final de `api/tests/Feature/Notifications/BillingNoticesTest.php`:

```php
it('BillingNotification activa afterCommit en su constructor, también en una subclase sin constructor propio', function () {
    $bare = new class extends BillingNotification
    {
        /**
         * @return list<string>
         */
        public function via(object $notifiable): array
        {
            return ['mail'];
        }
    };

    expect($bare->afterCommit)->toBeTrue()
        ->and((new PaymentFailedNotification)->afterCommit)->toBeTrue()
        ->and((new TrialEndingNotification(3, now()->addDays(3)))->afterCommit)->toBeTrue()
        ->and((new AccountBlockedNotification(now()->addDays(30)))->afterCommit)->toBeTrue()
        ->and((new PurgeWarningNotification(7, now()->addDays(7)))->afterCommit)->toBeTrue();
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Notifications/BillingNoticesTest.php --filter="subclase sin constructor"`
Expected: FAIL (`$bare->afterCommit` es `null`).

- [ ] **Step 3: Constructor en la base y subclases**

En `api/app/Notifications/Billing/BillingNotification.php`, añadir tras `public ?int $tenantId = null;`:

```php
    /**
     * Todos los avisos de facturación salen después del commit: si la transacción del webhook o del comando se deshace,
     * no se envía nada.
     */
    public function __construct()
    {
        $this->afterCommit();
    }
```

En `PaymentFailedNotification.php`, borrar el constructor entero:

```php
    public function __construct()
    {
        $this->afterCommit();
    }

```

En `AccountBlockedNotification.php`, `PurgeWarningNotification.php` y `TrialEndingNotification.php`, sustituir dentro del constructor la línea `$this->afterCommit();` por `parent::__construct();`. Quedan así:

```php
    // AccountBlockedNotification
    public function __construct(public readonly Carbon $purgeAt)
    {
        parent::__construct();
    }

    // PurgeWarningNotification
    public function __construct(public readonly int $daysLeft, public readonly Carbon $purgeAt)
    {
        parent::__construct();
    }

    // TrialEndingNotification
    public function __construct(public readonly int $daysLeft, public readonly Carbon $trialEndsAt)
    {
        parent::__construct();
    }
```

Comprobar que ninguna subclase llama ya a `afterCommit()`:

Run: `grep -rn "afterCommit" app/Notifications/Billing`
Expected: una sola línea, en `BillingNotification.php`.

- [ ] **Step 4: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Notifications/BillingNoticesTest.php tests/Feature/Billing`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Notifications/Billing tests/Feature/Notifications/BillingNoticesTest.php
git commit -m "$(cat <<'MSG'
refactor(api): afterCommit en el constructor de BillingNotification

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 2: Dependencia, tablas, modelos, cifrado y saneado

**Files:**
- Modify: `api/composer.json`, `api/composer.lock` (con `composer require`)
- Create: `api/database/migrations/2026_10_12_000000_create_incidents_tables.php`
- Create: `api/app/Models/Incident.php`, `api/app/Models/IncidentComment.php`, `api/app/Models/IncidentMention.php`
- Modify: `api/app/Models/File.php` (constante `CATEGORY_ATTACHMENT`)
- Create: `api/app/Support/Incidents/IncidentHtml.php`, `api/app/Support/Incidents/MentionAttributeSanitizer.php`
- Create: `api/database/factories/IncidentFactory.php`
- Modify: `api/tests/Pest.php` (tres helpers)
- Test: `api/tests/Feature/Incidents/IncidentModelTest.php`

**Interfaces:**
- Consumes: `BelongsToTenant`, `HasFiles`, `Center`, `User`, `File`, `makeTenant()`, `makeTenantUser()`, `makeCenter()`, `inTenant()`.
- Produces:
  - `App\Models\Incident` (constantes `STATUS_OPEN = 'open'`, `STATUS_IN_PROGRESS = 'in_progress'`, `STATUS_RESOLVED = 'resolved'`, `STATUSES`, `STATUS_LABELS`; `$fillable = ['incident_date', 'title', 'description']`; relaciones `center()` (con borrados), `creator()`, `resolver()`, `timeline()` (todas las entradas, por `created_at` e `id`), `comments()` (solo `type = comment`), `mentions()`, `attachments()` (files de categoría `attachment`); `files()` de `HasFiles`).
  - `App\Models\IncidentComment` (constantes `TYPE_COMMENT`, `TYPE_STATUS_CHANGED`, `TYPE_RESOLVED`, `TYPE_REOPENED`; `$fillable = ['user_id', 'type', 'body', 'status_from', 'status_to']`; relaciones `incident()`, `author()`, `attachments()`, `mentions()`; `files()`).
  - `App\Models\IncidentMention` (`$fillable = ['incident_id', 'incident_comment_id', 'user_id']`, sin `updated_at`).
  - `File::CATEGORY_ATTACHMENT = 'attachment'`.
  - `App\Support\Incidents\IncidentHtml::sanitize(?string $html): string` (con menciones), `::sanitizeNotes(?string $html): string` (sin menciones), `::isBlank(string $sanitized): bool`, `::mentionIds(string $sanitized): list<int>`, constante `BLOCKED`.
  - Helpers de prueba: `incidentScenario(): array{tenant: Tenant, pharmacy: Pharmacy, center: Center, otherCenter: Center, owner: User, pharmacist: User, technician: User, outsider: User}`, `makeIncident(Tenant $tenant, Center $center, User $creator, array $attributes = []): Incident`, `makeIncidentComment(Incident $incident, User $author, string $body = '<p>Comentario</p>', array $attributes = []): IncidentComment`.

- [ ] **Step 1: Instalar la dependencia**

Run: `composer require symfony/html-sanitizer:^7.4`
Expected: se instala `symfony/html-sanitizer` v7.4.x y `composer.json` lo lista en `require`.

- [ ] **Step 2: Escribir la prueba que falla**

Crear `api/tests/Feature/Incidents/IncidentModelTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Support\Incidents\IncidentHtml;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('las tres tablas llevan tenant_id con FK a tenants y los índices de la especificación', function () {
    foreach (['incidents', 'incident_comments', 'incident_mentions'] as $table) {
        $foreign = collect(Schema::getForeignKeys($table))->firstWhere('columns', ['tenant_id']);
        expect($foreign['foreign_table'] ?? null)->toBe('tenants', "{$table}.tenant_id");
    }

    $indexes = collect(Schema::getIndexes('incidents'));
    expect($indexes->firstWhere('columns', ['tenant_id', 'code'])['unique'] ?? null)->toBeTrue()
        ->and($indexes->pluck('columns')->all())->toContain(['tenant_id', 'status'])
        ->toContain(['tenant_id', 'center_id'])
        ->toContain(['tenant_id', 'incident_date'])
        ->and(collect(Schema::getIndexes('incident_mentions'))->firstWhere('columns', ['incident_id', 'incident_comment_id', 'user_id'])['unique'] ?? null)->toBeTrue()
        ->and(Schema::hasColumns('incident_comments', ['incident_id', 'user_id', 'type', 'body', 'status_from', 'status_to', 'edited_at']))->toBeTrue();
});

it('descripción, notas y comentarios se guardan cifrados y se leen en claro', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], [
        'description' => '<p>Texto con datos de salud</p>',
        'resolution_notes' => '<p>Notas reservadas</p>',
    ]);
    makeIncidentComment($incident, $s['pharmacist'], '<p>Comentario reservado</p>');

    $raw = DB::table('incidents')->where('id', $incident->id)->first();
    $rawComment = (string) DB::table('incident_comments')->value('body');

    expect((string) $raw->description)->not->toContain('datos de salud')
        ->and(Crypt::decryptString((string) $raw->description))->toBe('<p>Texto con datos de salud</p>')
        ->and((string) $raw->resolution_notes)->not->toContain('reservadas')
        ->and($rawComment)->not->toContain('reservado')
        ->and(Crypt::decryptString($rawComment))->toBe('<p>Comentario reservado</p>')
        ->and((string) $raw->title)->toBe($incident->title)
        ->and(inTenant($s['tenant'], fn () => Incident::query()->findOrFail($incident->id)->description))->toBe('<p>Texto con datos de salud</p>');
});

it('relaciones: línea de tiempo en orden, comments solo con los comentarios y menciones', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $first = makeIncidentComment($incident, $s['pharmacist'], '<p>Uno</p>');
    $status = makeIncidentComment($incident, $s['pharmacist'], '', ['type' => IncidentComment::TYPE_STATUS_CHANGED, 'body' => null, 'status_from' => 'open', 'status_to' => 'in_progress']);
    $second = makeIncidentComment($incident, $s['technician'], '<p>Dos</p>');

    inTenant($s['tenant'], function () use ($incident, $first, $status, $second, $s): void {
        IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => null, 'user_id' => $s['pharmacist']->id]);

        $fresh = Incident::query()->findOrFail($incident->id);
        expect($fresh->timeline->modelKeys())->toBe([$first->id, $status->id, $second->id])
            ->and($fresh->comments->modelKeys())->toBe([$first->id, $second->id])
            ->and($fresh->mentions->pluck('user_id')->all())->toBe([$s['pharmacist']->id])
            ->and($fresh->center?->is($s['center']))->toBeTrue()
            ->and($fresh->creator?->is($s['technician']))->toBeTrue()
            ->and($first->author?->is($s['pharmacist']))->toBeTrue()
            ->and($fresh->status)->toBe(Incident::STATUS_OPEN);
    });
});

dataset('html peligroso', [
    'script' => ['<p>Hola<script>alert(1)</script></p>', '<p>Hola</p>'],
    'atributos de evento' => ['<p onclick="alert(1)">Hola</p><img src="x" onerror="alert(1)">', '<p>Hola</p>'],
    'javascript:' => ['<p><a href="javascript:alert(1)">pulsa</a></p>', '<p><a target="_blank" rel="noopener noreferrer">pulsa</a></p>'],
    'style e iframe, con su contenido' => ['<style>p{}</style><iframe src="https://example.com">marco</iframe><p>queda</p>', '<p>queda</p>'],
]);

it('el saneado elimina lo peligroso con su contenido', function (string $input, string $expected) {
    expect(IncidentHtml::sanitize($input))->toBe($expected);
})->with('html peligroso');

it('los elementos de bloque y en línea no permitidos se quitan conservando su texto', function (string $input, string $expected) {
    expect(IncidentHtml::sanitize($input))->toBe($expected);
})->with([
    'título, cita, subrayado, tachado y separador' => ['<h1>Título</h1><blockquote>cita <u>sub</u> <s>tachado</s></blockquote><hr><p>queda</p>', 'Títulocita sub tachado<p>queda</p>'],
    'div y code' => ['<div><p>Dentro de <code>div</code></p></div>', '<p>Dentro de div</p>'],
    'span que no es mención' => ['<p><span data-type="link" data-id="abc" data-label="x">texto</span></p>', '<p>texto</p>'],
    'span con estilo alrededor de una mención' => [
        '<p><span style="x">a <span data-type="mention" data-id="3" data-label="Ana">@Ana</span> b</span></p>',
        '<p>a <span data-type="mention" data-id="3" data-label="Ana">&#64;Ana</span> b</p>',
    ],
]);

it('las notas de resolución no admiten menciones: la marca queda como texto', function () {
    $notes = IncidentHtml::sanitizeNotes('<p>Avisado <span data-type="mention" data-id="5" data-label="Luis Gil">@Luis Gil</span><script>x</script></p>');

    expect($notes)->toBe('<p>Avisado &#64;Luis Gil</p>')
        ->and(IncidentHtml::mentionIds($notes))->toBe([])
        ->and(IncidentHtml::sanitizeNotes('<p><strong>Hecho</strong></p>'))->toBe('<p><strong>Hecho</strong></p>');
});

it('el saneado conserva el formato básico, los enlaces http(s) y mailto (con target y rel forzados) y las menciones', function () {
    expect(IncidentHtml::sanitize('<p><strong>Negrita</strong> <em>cursiva</em><br></p><ul><li>uno</li></ul><ol><li>dos</li></ol>'))
        ->toBe('<p><strong>Negrita</strong> <em>cursiva</em><br /></p><ul><li>uno</li></ul><ol><li>dos</li></ol>')
        ->and(IncidentHtml::sanitize('<p><a href="https://example.com" target="_self" rel="opener">web</a> <a href="mailto:ana@example.com">correo</a></p>'))
        ->toBe('<p><a href="https://example.com" target="_blank" rel="noopener noreferrer">web</a> <a href="mailto:ana&#64;example.com" target="_blank" rel="noopener noreferrer">correo</a></p>')
        ->and(IncidentHtml::sanitize('<p>Hola <span data-type="mention" data-id="12" data-label="Luis Gil" class="m" style="color:red">@Luis Gil</span></p>'))
        ->toBe('<p>Hola <span data-type="mention" data-id="12" data-label="Luis Gil">&#64;Luis Gil</span></p>')
        ->and(IncidentHtml::sanitize(null))->toBe('');
});

it('un texto que queda sin contenido tras sanear cuenta como vacío', function (string $input, bool $blank) {
    expect(IncidentHtml::isBlank(IncidentHtml::sanitize($input)))->toBe($blank);
})->with([
    'espacios y nbsp' => ['<p>&nbsp;</p><p><br></p>', true],
    'solo script' => ['<script>alert(1)</script>', true],
    'solo un iframe' => ['<iframe>texto</iframe>', true],
    'solo un div con texto' => ['<div>texto</div>', false],
    'texto' => ['<p>a</p>', false],
    'solo una mención' => ['<span data-type="mention" data-id="3" data-label="Ana">@Ana</span>', false],
]);

it('extrae los ids de las menciones válidas, sin repetir y en orden de aparición', function () {
    $html = IncidentHtml::sanitize(
        '<p><span data-id="7" data-type="mention" data-label="A">@A</span>'
        .'<span data-type="mention" data-id="7">@A</span>'
        .'<span data-type="mention" data-id="9">@B</span>'
        .'<span data-type="mention" data-id="x1">@C</span>'
        .'<span data-type="link" data-id="5">@D</span></p>'
    );

    expect(IncidentHtml::mentionIds($html))->toBe([7, 9]);
});
```

- [ ] **Step 3: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentModelTest.php`
Expected: FAIL (`Call to undefined function incidentScenario()` / clases inexistentes).

- [ ] **Step 4: Migración**

Crear `api/database/migrations/2026_10_12_000000_create_incidents_tables.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incidencias (hito 6B, §3.1). La línea de tiempo (comentarios y cambios de estado) es incident_comments con un `type`.
 * Los textos HTML van cifrados con el cast `encrypted`: mediumText, porque un HTML de 20 000 caracteres cifrado no cabe
 * en un TEXT. Las FK hacia users son restrict: los usuarios solo se borran de verdad en la purga, que borra antes las
 * incidencias (IncidentsPurger). Los adjuntos van en `files` (categoría attachment).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->foreignId('center_id')->constrained()->restrictOnDelete();
            $table->date('incident_date');
            $table->string('title', 160);
            $table->mediumText('description');
            $table->string('status', 20)->default('open');
            $table->mediumText('resolution_notes')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'center_id']);
            $table->index(['tenant_id', 'incident_date']);
        });

        Schema::create('incident_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 20);
            $table->mediumText('body')->nullable();
            $table->string('status_from', 20)->nullable();
            $table->string('status_to', 20)->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();

            $table->index(['incident_id', 'created_at']);
        });

        Schema::create('incident_mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            // null: la mención está en la descripción.
            $table->foreignId('incident_comment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->nullable();

            // Nombre explícito: el automático roza el límite de 64 caracteres de MariaDB. Con incident_comment_id NULL
            // (menciones de la descripción) MariaDB admite duplicados: la unicidad la garantiza IncidentMentions::sync,
            // que siempre se ejecuta con la fila de la incidencia bloqueada (lockForUpdate). Sin columna generada.
            $table->unique(['incident_id', 'incident_comment_id', 'user_id'], 'incident_mentions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_mentions');
        Schema::dropIfExists('incident_comments');
        Schema::dropIfExists('incidents');
    }
};
```

- [ ] **Step 5: Modelos y categoría de archivo**

En `api/app/Models/File.php`, añadir tras `CATEGORY_PHOTO`:

```php
    /** Adjunto de una incidencia o de un comentario (hito 6B). */
    public const CATEGORY_ATTACHMENT = 'attachment';
```

y cambiar el comentario de `fileable()` a `Ficha dueña (Pharmacy, User, Center, Shipment, Incident o IncidentComment). Es null si la ficha está borrada: sus archivos ya no se sirven.`

Crear `api/app/Models/Incident.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Tenancy\BelongsToTenant;
use Database\Factories\IncidentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Incidencia de un centro (hito 6B). description y resolution_notes van cifrados y ya saneados (IncidentHtml).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $code
 * @property int $center_id
 * @property Carbon $incident_date
 * @property string $title
 * @property string $description
 * @property string $status
 * @property string|null $resolution_notes
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property int $created_by
 * @property int $updated_by
 * @property int|null $comments_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Incident extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<IncidentFactory> */
    use HasFactory;

    use HasFiles;

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_IN_PROGRESS, self::STATUS_RESOLVED];

    public const STATUS_LABELS = [
        self::STATUS_OPEN => 'Abierta',
        self::STATUS_IN_PROGRESS => 'En curso',
        self::STATUS_RESOLVED => 'Resuelta',
    ];

    /** code, center_id, status, la resolución y los autores se asignan con forceFill desde los servicios. */
    protected $fillable = ['incident_date', 'title', 'description'];

    protected $attributes = ['status' => self::STATUS_OPEN];

    protected function casts(): array
    {
        return [
            'center_id' => 'integer',
            'incident_date' => 'date',
            'description' => 'encrypted',
            'resolution_notes' => 'encrypted',
            'resolved_at' => 'datetime',
            'resolved_by' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    /**
     * También borrado (los avisos y la ficha conservan su nombre); un centro borrado oculta sus incidencias (visibleTo).
     *
     * @return BelongsTo<Center, $this>
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by')->withTrashed();
    }

    /**
     * Línea de tiempo completa (comentarios y cambios de estado), de la más antigua a la más reciente.
     *
     * @return HasMany<IncidentComment, $this>
     */
    public function timeline(): HasMany
    {
        return $this->hasMany(IncidentComment::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Solo los comentarios. La usa el route binding con scopeBindings de /incidents/{incident}/comments/{comment}: una
     * entrada de estado no se puede editar ni borrar (404).
     *
     * @return HasMany<IncidentComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(IncidentComment::class)
            ->where('type', IncidentComment::TYPE_COMMENT)
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * @return HasMany<IncidentMention, $this>
     */
    public function mentions(): HasMany
    {
        return $this->hasMany(IncidentMention::class);
    }

    /**
     * Adjuntos de la incidencia (no los de sus comentarios), del más antiguo al más reciente.
     *
     * @return MorphMany<File, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(File::class, 'fileable')
            ->where('category', File::CATEGORY_ATTACHMENT)
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
```

Crear `api/app/Models/IncidentComment.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Entrada de la línea de tiempo de una incidencia (hito 6B, §3.1): un comentario o un cambio de estado. body va cifrado
 * y saneado; lo llevan los comentarios y las resoluciones (sus notas).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $incident_id
 * @property int $user_id
 * @property string $type
 * @property string|null $body
 * @property string|null $status_from
 * @property string|null $status_to
 * @property Carbon|null $edited_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class IncidentComment extends Model
{
    use BelongsToTenant;
    use HasFiles;

    public const TYPE_COMMENT = 'comment';

    public const TYPE_STATUS_CHANGED = 'status_changed';

    public const TYPE_RESOLVED = 'resolved';

    public const TYPE_REOPENED = 'reopened';

    /** edited_at se asigna con forceFill al editar. */
    protected $fillable = ['user_id', 'type', 'body', 'status_from', 'status_to'];

    protected function casts(): array
    {
        return [
            'incident_id' => 'integer',
            'user_id' => 'integer',
            'body' => 'encrypted',
            'edited_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Incident, $this>
     */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * @return MorphMany<File, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(File::class, 'fileable')
            ->where('category', File::CATEGORY_ATTACHMENT)
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * @return HasMany<IncidentMention, $this>
     */
    public function mentions(): HasMany
    {
        return $this->hasMany(IncidentMention::class);
    }
}
```

Crear `api/app/Models/IncidentMention.php`:

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Persona mencionada en la descripción (incident_comment_id null) o en un comentario. La sincroniza solo
 * IncidentMentions a partir de las marcas del HTML guardado (hito 6B, §4.2).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $incident_id
 * @property int|null $incident_comment_id
 * @property int $user_id
 * @property Carbon|null $created_at
 */
class IncidentMention extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['incident_id', 'incident_comment_id', 'user_id'];

    protected function casts(): array
    {
        return ['incident_id' => 'integer', 'incident_comment_id' => 'integer', 'user_id' => 'integer'];
    }
}
```

- [ ] **Step 6: Saneado**

Crear `api/app/Support/Incidents/MentionAttributeSanitizer.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Atributos de las marcas de mención: data-type solo si vale «mention» y data-id solo si es un entero positivo. Si no,
 * el atributo se quita (y el span deja de ser una mención).
 */
final class MentionAttributeSanitizer implements AttributeSanitizerInterface
{
    public function getSupportedElements(): ?array
    {
        return ['span'];
    }

    public function getSupportedAttributes(): ?array
    {
        return ['data-type', 'data-id', 'data-label'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        return match ($attribute) {
            'data-type' => $value === 'mention' ? $value : null,
            'data-id' => preg_match('/^[1-9]\d{0,9}$/', $value) === 1 ? $value : null,
            default => mb_substr($value, 0, 160),
        };
    }
}
```

Crear `api/app/Support/Incidents/IncidentHtml.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * HTML de descripciones, comentarios y notas de resolución (hito 6B, §4.3). Lista blanca: p, br, strong, em, ul, ol,
 * li; a con href http(s) o mailto (target y rel forzados); span de mención (data-type, data-id, data-label), salvo en
 * las notas. Los elementos de BLOCKED se quitan conservando su texto; un span que no es una mención válida se
 * desenvuelve; todo lo demás (script, style, iframe, img…) se elimina con su contenido. La salida es la que se guarda
 * (cifrada) y la que se devuelve a la web.
 */
final class IncidentHtml
{
    /** Elementos que se quitan conservando su contenido (blockElement). */
    public const BLOCKED = [
        'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code', 's', 'u', 'del', 'ins', 'b', 'i',
        'sub', 'sup', 'small', 'mark', 'hr', 'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'font',
        'label', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'dl', 'dt', 'dd', 'figure', 'figcaption',
    ];

    private static ?HtmlSanitizer $rich = null;

    private static ?HtmlSanitizer $notes = null;

    /**
     * Descripción y comentarios: admite marcas de mención.
     */
    public static function sanitize(?string $html): string
    {
        return self::unwrapNonMentionSpans(trim(self::rich()->sanitize($html ?? '')));
    }

    /**
     * Notas de resolución: la misma lista blanca sin span (una marca de mención queda como texto).
     */
    public static function sanitizeNotes(?string $html): string
    {
        return trim(self::notes()->sanitize($html ?? ''));
    }

    /**
     * Sin texto visible (etiquetas vacías, espacios o &nbsp;). Una mención sola cuenta como texto.
     */
    public static function isBlank(string $sanitized): bool
    {
        $text = html_entity_decode(strip_tags($sanitized), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(str_replace("\u{00A0}", ' ', $text)) === '';
    }

    /**
     * Ids de las marcas <span data-type="mention" data-id="N"> de un HTML YA SANEADO (atributos con comillas dobles y
     * valores validados por MentionAttributeSanitizer), sin repetir y en orden de aparición.
     *
     * @return list<int>
     */
    public static function mentionIds(string $sanitized): array
    {
        preg_match_all('/<span\b([^>]*)>/i', $sanitized, $tags);
        $ids = [];

        foreach ($tags[1] as $attributes) {
            $map = self::attributes($attributes);

            if (self::isMention($map)) {
                $ids[] = (int) $map['data-id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Quita las etiquetas de los span que no son una mención válida y conserva su contenido. La salida del sanitizer
     * está bien formada, así que basta una pila para emparejar aperturas y cierres.
     */
    private static function unwrapNonMentionSpans(string $html): string
    {
        $parts = preg_split('/(<span\b[^>]*>|<\/span>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $output = '';
        $stack = [];

        foreach ($parts === false ? [] : $parts as $part) {
            if (preg_match('/^<span\b([^>]*)>$/i', $part, $match) === 1) {
                $keep = self::isMention(self::attributes($match[1]));
                $stack[] = $keep;
                $output .= $keep ? $part : '';

                continue;
            }

            if (strcasecmp($part, '</span>') === 0) {
                $output .= array_pop($stack) === true ? $part : '';

                continue;
            }

            $output .= $part;
        }

        return $output;
    }

    /**
     * @return array<string, string>
     */
    private static function attributes(string $attributes): array
    {
        preg_match_all('/\b(data-[a-z]+)="([^"]*)"/', $attributes, $pairs, PREG_SET_ORDER);
        $map = [];

        foreach ($pairs as [, $name, $value]) {
            $map[$name] = $value;
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private static function isMention(array $attributes): bool
    {
        return ($attributes['data-type'] ?? null) === 'mention' && isset($attributes['data-id']);
    }

    private static function base(): HtmlSanitizerConfig
    {
        $config = (new HtmlSanitizerConfig)
            ->allowElement('p')
            ->allowElement('br')
            ->allowElement('strong')
            ->allowElement('em')
            ->allowElement('ul')
            ->allowElement('ol')
            ->allowElement('li')
            ->allowElement('a', ['href'])
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks(false)
            ->forceAttribute('a', 'target', '_blank')
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            // El tamaño ya lo limita la validación (IncidentRules::MAX_HTML): nunca truncar en medio de una etiqueta.
            ->withMaxInputLength(-1);

        foreach (self::BLOCKED as $element) {
            $config = $config->blockElement($element);
        }

        return $config;
    }

    private static function rich(): HtmlSanitizer
    {
        return self::$rich ??= new HtmlSanitizer(
            self::base()
                ->allowElement('span', ['data-type', 'data-id', 'data-label'])
                ->withAttributeSanitizer(new MentionAttributeSanitizer)
        );
    }

    private static function notes(): HtmlSanitizer
    {
        return self::$notes ??= new HtmlSanitizer(self::base()->blockElement('span'));
    }
}
```

- [ ] **Step 7: Factoría y helpers de prueba**

Crear `api/database/factories/IncidentFactory.php`:

```php
<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Incident;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Incidencia de ejemplo. center_id y los autores los pone quien la crea (makeIncident() en las pruebas). El código no
 * consume la secuencia del cliente.
 *
 * @extends Factory<Incident>
 */
class IncidentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => 'INC-TEST-'.fake()->unique()->numerify('######'),
            'incident_date' => now()->toDateString(),
            'title' => 'Nevera de la planta 2 sin frío',
            'description' => '<p>La nevera no enfría.</p>',
            'status' => Incident::STATUS_OPEN,
        ];
    }
}
```

En `api/tests/Pest.php`, añadir a los `use` (en orden alfabético):

```php
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Support\Permissions\BaseRole;
```

y al final del archivo:

```php
/**
 * Cliente de las pruebas de incidencias: «Farmacia Norte» atiende «Residencia Los Olivos» ($center) y «Residencia El
 * Pinar» ($otherCenter). Olga Pérez es Titular; Luis Gil, Farmacéutico con la farmacia; Ana Ruiz, Técnica asignada a
 * Los Olivos; Eva Sanz, Técnica asignada solo a El Pinar (no ve Los Olivos).
 *
 * @return array{tenant: Tenant, pharmacy: Pharmacy, center: Center, otherCenter: Center, owner: User, pharmacist: User, technician: User, outsider: User}
 */
function incidentScenario(): array
{
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $center = makeCenter($tenant, [$pharmacy], ['nombre_centro' => 'Residencia Los Olivos']);
    $otherCenter = makeCenter($tenant, [$pharmacy], ['nombre_centro' => 'Residencia El Pinar']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil']);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $outsider = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Eva', 'last_name' => 'Sanz']);

    foreach ([$pharmacist, $technician, $outsider] as $user) {
        $user->pharmacies()->attach($pharmacy->id);
    }

    $technician->centers()->attach($center->id);
    $outsider->centers()->attach($otherCenter->id);

    return compact('tenant', 'pharmacy', 'center', 'otherCenter', 'owner', 'pharmacist', 'technician', 'outsider');
}

/**
 * Incidencia de la factoría (abierta) en $center, creada por $creator.
 *
 * @param  array<string, mixed>  $attributes
 */
function makeIncident(Tenant $tenant, Center $center, User $creator, array $attributes = []): Incident
{
    return inTenant($tenant, fn (): Incident => Incident::factory()->create([
        'center_id' => $center->id,
        'created_by' => $creator->id,
        'updated_by' => $creator->id,
        ...$attributes,
    ]));
}

/**
 * Entrada de la línea de tiempo (un comentario salvo que $attributes diga otro `type`), sin menciones ni avisos.
 *
 * @param  array<string, mixed>  $attributes
 */
function makeIncidentComment(Incident $incident, User $author, string $body = '<p>Comentario</p>', array $attributes = []): IncidentComment
{
    $tenant = Tenant::query()->findOrFail($incident->tenant_id);

    return inTenant($tenant, fn (): IncidentComment => $incident->timeline()->create([
        'user_id' => $author->id,
        'type' => IncidentComment::TYPE_COMMENT,
        'body' => $body,
        ...$attributes,
    ]));
}
```

- [ ] **Step 8: Ejecutar la prueba y comprobar que pasa**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentModelTest.php`
Expected: PASS.

- [ ] **Step 9: Commit**

```bash
git add composer.json composer.lock database/migrations/2026_10_12_000000_create_incidents_tables.php app/Models/Incident.php app/Models/IncidentComment.php app/Models/IncidentMention.php app/Models/File.php app/Support/Incidents database/factories/IncidentFactory.php tests/Pest.php tests/Feature/Incidents/IncidentModelTest.php
git commit -m "$(cat <<'MSG'
feat(api): tablas, modelos cifrados y saneado HTML de incidencias

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 3: Visibilidad, estados, reglas y Policy

**Files:**
- Modify: `api/app/Models/Incident.php` (scope `visibleTo` e `isVisibleTo`)
- Create: `api/app/Support/Incidents/IncidentStateMachine.php`
- Create: `api/app/Support/Incidents/IncidentAbilities.php`
- Create: `api/app/Policies/IncidentPolicy.php`
- Test: `api/tests/Feature/Incidents/IncidentRulesTest.php`

**Interfaces:**
- Consumes: `Center::scopeVisibleTo`, `ApiException::invalidTransition()`, `ErrorCode::Forbidden`, modelos de la tarea 2, `incidentScenario()`, `makeIncident()`, `makeIncidentComment()`.
- Produces:
  - `Incident::scopeVisibleTo(Builder $query, User $user): void` y `Incident::isVisibleTo(User $user): bool`.
  - `IncidentStateMachine`: `TRANSITIONS` (acciones `start`, `resolve`, `reopen`), `ENTRY_TYPES` (acción → `type` de la entrada), `RESOLVED` (mensaje), `can(string $action, string $status): bool`, `target(string $action, string $status): string` (o 422 `INVALID_TRANSITION`; `LogicException` con una acción desconocida), `isResolved(string $status): bool`, `assertNotResolved(string $status): void`.
  - `IncidentAbilities`: `COMMENT_EDIT_MINUTES = 15`, `COMMENT_WINDOW_EXPIRED`, `NOT_COMMENT_AUTHOR`, `mayEdit(User, Incident): bool`, `mayProgress(User, Incident): bool`, `mayReopen(User): bool`, `mayComment(User): bool`, `mayDelete(User): bool`, `commentDenial(User, IncidentComment): ?string`, `for(Incident, User): array{update: bool, start: bool, resolve: bool, reopen: bool, comment: bool, delete: bool}`, `forEntry(IncidentComment, Incident, User): array{can_edit: bool, can_delete: bool}`.
  - `IncidentPolicy`: `viewAny(User): bool`, `create(User): bool` (`incidents.create` e `incidents.view`), y con `Response` (404 si no se ve): `view`, `update`, `addAttachments`, `start`, `resolve`, `reopen`, `comment`, `delete` (`User, Incident`), `updateComment` y `deleteComment` (`User, Incident, IncidentComment`).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Incidents/IncidentRulesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Support\Api\ErrorCode;
use App\Support\Incidents\IncidentAbilities;
use App\Support\Incidents\IncidentStateMachine;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

it('la técnica solo ve las incidencias de sus centros; el farmacéutico y la Titular, todas', function () {
    $s = incidentScenario();
    $mine = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $other = makeIncident($s['tenant'], $s['otherCenter'], $s['pharmacist']);

    inTenant($s['tenant'], function () use ($s, $mine, $other): void {
        $ids = fn (User $user): array => Incident::query()->visibleTo($user)->orderBy('id')->pluck('id')->all();

        expect($ids($s['technician']))->toBe([$mine->id])
            ->and($ids($s['outsider']))->toBe([$other->id])
            ->and($ids($s['pharmacist']))->toBe([$mine->id, $other->id])
            ->and($ids($s['owner']))->toBe([$mine->id, $other->id])
            ->and($mine->isVisibleTo($s['technician']))->toBeTrue()
            ->and($mine->isVisibleTo($s['outsider']))->toBeFalse();
    });
});

it('sin incidents.view no se ve ninguna, y las de un centro borrado dejan de verse', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($s['pharmacy']->id);

    inTenant($s['tenant'], function () use ($s, $incident, $driver): void {
        expect(Incident::query()->visibleTo($driver)->count())->toBe(0)
            ->and($incident->isVisibleTo($driver))->toBeFalse();

        $s['center']->delete();

        expect($incident->isVisibleTo($s['owner']))->toBeFalse()
            ->and(Incident::query()->visibleTo($s['owner'])->count())->toBe(0);
    });
});

dataset('transiciones válidas', [
    'abierta → en curso' => ['start', 'open', 'in_progress'],
    'abierta → resuelta' => ['resolve', 'open', 'resolved'],
    'en curso → resuelta' => ['resolve', 'in_progress', 'resolved'],
    'resuelta → abierta' => ['reopen', 'resolved', 'open'],
]);

it('IncidentStateMachine conoce las transiciones válidas', function (string $action, string $from, string $to) {
    expect(IncidentStateMachine::can($action, $from))->toBeTrue()
        ->and(IncidentStateMachine::target($action, $from))->toBe($to);
})->with('transiciones válidas');

it('una transición no válida es 422 INVALID_TRANSITION con el motivo', function (string $action, string $from, string $message) {
    try {
        IncidentStateMachine::target($action, $from);
        $this->fail('Debería haber lanzado ApiException');
    } catch (ApiException $e) {
        expect($e->errorCode)->toBe(ErrorCode::InvalidTransition)
            ->and($e->status)->toBe(422)
            ->and($e->getMessage())->toBe($message);
    }
})->with([
    'en curso → en curso' => ['start', 'in_progress', 'No se puede pasar a «En curso» una incidencia en estado «En curso».'],
    'resuelta → en curso' => ['start', 'resolved', 'No se puede pasar a «En curso» una incidencia en estado «Resuelta».'],
    'resolver una resuelta' => ['resolve', 'resolved', 'No se puede resolver una incidencia en estado «Resuelta».'],
    'reabrir una abierta' => ['reopen', 'open', 'No se puede reabrir una incidencia en estado «Abierta».'],
    'reabrir una en curso' => ['reopen', 'in_progress', 'No se puede reabrir una incidencia en estado «En curso».'],
]);

it('una acción desconocida es un error de programación, no un 422', function () {
    expect(fn () => IncidentStateMachine::target('archive', 'open'))->toThrow(LogicException::class, 'Acción de incidencia desconocida: archive.');
});

it('assertNotResolved deja pasar abiertas y en curso y para las resueltas con 422', function () {
    IncidentStateMachine::assertNotResolved('open');
    IncidentStateMachine::assertNotResolved('in_progress');

    expect(fn () => IncidentStateMachine::assertNotResolved('resolved'))
        ->toThrow(ApiException::class, IncidentStateMachine::RESOLVED);
});

dataset('abilities por persona y estado', [
    'técnica creadora, abierta' => ['technician', 'technician', 'open', ['update' => true, 'start' => true, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => false]],
    'técnica creadora, en curso' => ['technician', 'technician', 'in_progress', ['update' => true, 'start' => false, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => false]],
    'técnica creadora, resuelta' => ['technician', 'technician', 'resolved', ['update' => false, 'start' => false, 'resolve' => false, 'reopen' => false, 'comment' => false, 'delete' => false]],
    'técnica que no la creó, abierta' => ['pharmacist', 'technician', 'open', ['update' => false, 'start' => false, 'resolve' => false, 'reopen' => false, 'comment' => true, 'delete' => false]],
    'farmacéutico, abierta' => ['technician', 'pharmacist', 'open', ['update' => true, 'start' => true, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => false]],
    'farmacéutico, resuelta' => ['technician', 'pharmacist', 'resolved', ['update' => false, 'start' => false, 'resolve' => false, 'reopen' => true, 'comment' => false, 'delete' => false]],
    'Titular, en curso' => ['technician', 'owner', 'in_progress', ['update' => true, 'start' => false, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => true]],
]);

it('IncidentAbilities combina permiso, autoría y estado', function (string $creator, string $viewer, string $status, array $expected) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s[$creator], ['status' => $status]);

    expect(inTenant($s['tenant'], fn () => IncidentAbilities::for($incident, $s[$viewer])))->toBe($expected);
})->with('abilities por persona y estado');

it('el autor edita o borra su comentario durante 15 minutos; después, solo con incidents.update', function () {
    $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC'));
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $denial = fn (User $user): ?string => inTenant($s['tenant'], fn () => IncidentAbilities::commentDenial($user, $comment));

    expect($denial($s['technician']))->toBeNull()
        ->and($denial($s['outsider']))->toBe(IncidentAbilities::NOT_COMMENT_AUTHOR)
        ->and($denial($s['pharmacist']))->toBeNull();

    $this->travelTo(Carbon::parse('2026-10-12 10:14:59', 'UTC'));
    expect($denial($s['technician']))->toBeNull();

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));
    expect($denial($s['technician']))->toBe(IncidentAbilities::COMMENT_WINDOW_EXPIRED)
        ->and($denial($s['pharmacist']))->toBeNull();
});

it('can_edit y can_delete solo en comentarios de incidencias sin resolver', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $status = makeIncidentComment($incident, $s['pharmacist'], '', ['type' => IncidentComment::TYPE_STATUS_CHANGED, 'body' => null]);

    inTenant($s['tenant'], function () use ($s, $incident, $comment, $status): void {
        expect(IncidentAbilities::forEntry($comment, $incident, $s['technician']))->toBe(['can_edit' => true, 'can_delete' => true])
            ->and(IncidentAbilities::forEntry($status, $incident, $s['pharmacist']))->toBe(['can_edit' => false, 'can_delete' => false]);

        $incident->status = Incident::STATUS_RESOLVED;

        expect(IncidentAbilities::forEntry($comment, $incident, $s['pharmacist']))->toBe(['can_edit' => false, 'can_delete' => false]);
    });
});

it('la Policy responde 404 si no se ve, 403 si falta el permiso y da el motivo de los 15 minutos', function () {
    $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC'));
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);

    inTenant($s['tenant'], function () use ($s, $incident, $comment): void {
        $inspect = fn (string $who, string $ability, array $extra = []) => Gate::forUser($s[$who])->inspect($ability, [$incident, ...$extra]);

        expect($inspect('outsider', 'view')->status())->toBe(404)
            ->and($inspect('outsider', 'comment')->status())->toBe(404)
            ->and($inspect('technician', 'view')->allowed())->toBeTrue()
            ->and($inspect('technician', 'comment')->allowed())->toBeTrue()
            ->and($inspect('technician', 'update')->allowed())->toBeFalse()
            ->and($inspect('technician', 'update')->status())->toBeNull()
            ->and($inspect('technician', 'start')->allowed())->toBeFalse()
            ->and($inspect('technician', 'reopen')->allowed())->toBeFalse()
            ->and($inspect('technician', 'addAttachments')->allowed())->toBeFalse()
            ->and($inspect('pharmacist', 'update')->allowed())->toBeTrue()
            ->and($inspect('pharmacist', 'reopen')->allowed())->toBeTrue()
            ->and($inspect('pharmacist', 'delete')->allowed())->toBeFalse()
            ->and($inspect('owner', 'delete')->allowed())->toBeTrue()
            ->and($inspect('technician', 'updateComment', [$comment])->allowed())->toBeTrue()
            ->and($inspect('outsider', 'deleteComment', [$comment])->status())->toBe(404)
            ->and(Gate::forUser($s['technician'])->allows('viewAny', Incident::class))->toBeTrue()
            ->and(Gate::forUser($s['technician'])->allows('create', Incident::class))->toBeTrue();
    });

    // Crear exige también incidents.view (no se puede crear lo que no se va a ver).
    $creatorOnly = makeTenantUser($s['tenant'], ['incidents.create', 'pharmacies.access_all']);
    expect(inTenant($s['tenant'], fn () => Gate::forUser($creatorOnly)->allows('create', Incident::class)))->toBeFalse();

    $this->travelTo(Carbon::parse('2026-10-12 10:16:00', 'UTC'));

    inTenant($s['tenant'], function () use ($s, $incident, $comment): void {
        $response = Gate::forUser($s['technician'])->inspect('deleteComment', [$incident, $comment]);

        expect($response->allowed())->toBeFalse()
            ->and($response->message())->toBe(IncidentAbilities::COMMENT_WINDOW_EXPIRED)
            ->and($response->code())->toBe(ErrorCode::Forbidden->value)
            ->and(Gate::forUser($s['pharmacist'])->inspect('updateComment', [$incident, $comment])->allowed())->toBeTrue();
    });
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentRulesTest.php`
Expected: FAIL (`Call to undefined method … visibleTo()` y clases inexistentes).

- [ ] **Step 3: Visibilidad en el modelo**

En `api/app/Models/Incident.php`, añadir `use Illuminate\Database\Eloquent\Builder;` y, al final de la clase:

```php
    /**
     * Visibilidad (hito 6B, §3.2): con incidents.view, las incidencias de los centros que ve (Center::visibleTo, que ya
     * aplica pharmacies.access_all y centers.view_assigned_only). Center::query() excluye los centros borrados: sus
     * incidencias dejan de verse. Sin incidents.view, ninguna.
     *
     * @param  Builder<Incident>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->checkPermissionTo('incidents.view')) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn($this->qualifyColumn('center_id'), Center::query()->visibleTo($user)->select('centers.id'));
    }

    /**
     * El mismo scope sobre esta fila (lo usan la Policy, los destinatarios de los avisos y FilePolicy).
     */
    public function isVisibleTo(User $user): bool
    {
        return self::query()->visibleTo($user)->whereKey($this->id)->exists();
    }
```

- [ ] **Step 4: Estados y reglas**

Crear `api/app/Support/Incidents/IncidentStateMachine.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use App\Exceptions\ApiException;
use App\Models\Incident;
use App\Models\IncidentComment;
use LogicException;

/**
 * Único sitio que conoce los estados de una incidencia (hito 6B, §3.3). Lo usan IncidentWorkflow (con la fila
 * bloqueada), los servicios que solo actúan sin resolver (editar, comentar, adjuntos) e IncidentAbilities.
 */
final class IncidentStateMachine
{
    /** Acción → estados de origen y estado de destino. */
    public const TRANSITIONS = [
        'start' => ['from' => [Incident::STATUS_OPEN], 'to' => Incident::STATUS_IN_PROGRESS],
        'resolve' => ['from' => [Incident::STATUS_OPEN, Incident::STATUS_IN_PROGRESS], 'to' => Incident::STATUS_RESOLVED],
        'reopen' => ['from' => [Incident::STATUS_RESOLVED], 'to' => Incident::STATUS_OPEN],
    ];

    /** Entrada de la línea de tiempo que deja cada transición. */
    public const ENTRY_TYPES = [
        'start' => IncidentComment::TYPE_STATUS_CHANGED,
        'resolve' => IncidentComment::TYPE_RESOLVED,
        'reopen' => IncidentComment::TYPE_REOPENED,
    ];

    public const RESOLVED = 'La incidencia está resuelta. Reábrela para hacer cambios.';

    private const ACTION_LABELS = [
        'start' => 'pasar a «En curso»',
        'resolve' => 'resolver',
        'reopen' => 'reabrir',
    ];

    public static function can(string $action, string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$action]['from'] ?? [], true);
    }

    /**
     * Estado de destino de la acción desde $status, o 422 INVALID_TRANSITION. Una acción desconocida es un error de
     * programación (LogicException), nunca un 422.
     */
    public static function target(string $action, string $status): string
    {
        if (! isset(self::TRANSITIONS[$action])) {
            throw new LogicException("Acción de incidencia desconocida: {$action}.");
        }

        if (! self::can($action, $status)) {
            $label = Incident::STATUS_LABELS[$status] ?? $status;

            throw ApiException::invalidTransition('No se puede '.self::ACTION_LABELS[$action]." una incidencia en estado «{$label}».");
        }

        return self::TRANSITIONS[$action]['to'];
    }

    public static function isResolved(string $status): bool
    {
        return $status === Incident::STATUS_RESOLVED;
    }

    /**
     * Editar, comentar, editar o borrar un comentario y añadir o borrar adjuntos solo sin resolver (si no, 422).
     */
    public static function assertNotResolved(string $status): void
    {
        if (self::isResolved($status)) {
            throw ApiException::invalidTransition(self::RESOLVED);
        }
    }
}
```

Crear `api/app/Support/Incidents/IncidentAbilities.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;

/**
 * Quién puede qué sobre una incidencia (hito 6B, §3.4). La Policy usa la parte de permisos y autoría (403); la ficha
 * (`abilities`, `can_edit`, `can_delete`) la combina con el estado. No comprueba la visibilidad: quien recibe la ficha
 * ya ve la incidencia.
 */
final class IncidentAbilities
{
    public const COMMENT_EDIT_MINUTES = 15;

    public const COMMENT_WINDOW_EXPIRED = 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.';

    public const NOT_COMMENT_AUTHOR = 'Solo quien escribió el comentario puede editarlo o borrarlo.';

    /**
     * Editar fecha, título y descripción, y añadir o borrar adjuntos de la incidencia.
     */
    public static function mayEdit(User $user, Incident $incident): bool
    {
        return $user->checkPermissionTo('incidents.update') || $incident->created_by === $user->id;
    }

    /**
     * Pasar a «en curso» y resolver.
     */
    public static function mayProgress(User $user, Incident $incident): bool
    {
        return $user->checkPermissionTo('incidents.resolve') || $incident->created_by === $user->id;
    }

    public static function mayReopen(User $user): bool
    {
        return $user->checkPermissionTo('incidents.resolve');
    }

    public static function mayComment(User $user): bool
    {
        return $user->checkPermissionTo('incidents.comment');
    }

    public static function mayDelete(User $user): bool
    {
        return $user->checkPermissionTo('incidents.delete');
    }

    /**
     * null si puede editar o borrar el comentario; si no, el motivo. Con incidents.update, siempre; si no, solo su autor
     * y antes de que pasen COMMENT_EDIT_MINUTES desde su creación.
     */
    public static function commentDenial(User $user, IncidentComment $comment): ?string
    {
        if ($user->checkPermissionTo('incidents.update')) {
            return null;
        }

        if ($comment->user_id !== $user->id) {
            return self::NOT_COMMENT_AUTHOR;
        }

        $deadline = $comment->created_at?->copy()->addMinutes(self::COMMENT_EDIT_MINUTES);

        return $deadline !== null && now()->lessThan($deadline) ? null : self::COMMENT_WINDOW_EXPIRED;
    }

    /**
     * @return array{update: bool, start: bool, resolve: bool, reopen: bool, comment: bool, delete: bool}
     */
    public static function for(Incident $incident, User $viewer): array
    {
        $status = $incident->status;
        $unresolved = ! IncidentStateMachine::isResolved($status);

        return [
            'update' => $unresolved && self::mayEdit($viewer, $incident),
            'start' => IncidentStateMachine::can('start', $status) && self::mayProgress($viewer, $incident),
            'resolve' => IncidentStateMachine::can('resolve', $status) && self::mayProgress($viewer, $incident),
            'reopen' => IncidentStateMachine::can('reopen', $status) && self::mayReopen($viewer),
            'comment' => $unresolved && self::mayComment($viewer),
            'delete' => self::mayDelete($viewer),
        ];
    }

    /**
     * @return array{can_edit: bool, can_delete: bool}
     */
    public static function forEntry(IncidentComment $entry, Incident $incident, User $viewer): array
    {
        $allowed = $entry->type === IncidentComment::TYPE_COMMENT
            && ! IncidentStateMachine::isResolved($incident->status)
            && self::commentDenial($viewer, $entry) === null;

        return ['can_edit' => $allowed, 'can_delete' => $allowed];
    }
}
```

- [ ] **Step 5: Policy**

Crear `api/app/Policies/IncidentPolicy.php`:

```php
<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Support\Api\ErrorCode;
use App\Support\Incidents\IncidentAbilities;
use Illuminate\Auth\Access\Response;

/**
 * 404 si la incidencia no es visible (no se revela que existe), 403 si se ve pero falta el permiso (hito 6B, §3.4).
 * El estado lo validan los servicios con la fila bloqueada (422 INVALID_TRANSITION), no la Policy.
 */
final class IncidentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('incidents.view');
    }

    /**
     * incidents.create y también incidents.view: no se crea lo que no se va a poder ver. Que el centro sea visible y no
     * esté borrado lo valida StoreIncidentRequest (422 en center_id) y lo revalida IncidentService dentro de la transacción.
     */
    public function create(User $user): bool
    {
        return $user->checkPermissionTo('incidents.create') && $user->checkPermissionTo('incidents.view');
    }

    public function view(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? Response::allow();
    }

    public function update(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayEdit($user, $incident));
    }

    /**
     * Añadir adjuntos a una incidencia ya creada: la misma regla que editarla.
     */
    public function addAttachments(User $user, Incident $incident): Response
    {
        return $this->update($user, $incident);
    }

    public function start(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayProgress($user, $incident));
    }

    public function resolve(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayProgress($user, $incident));
    }

    public function reopen(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayReopen($user));
    }

    public function comment(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayComment($user));
    }

    public function delete(User $user, Incident $incident): Response
    {
        return $this->hidden($user, $incident) ?? $this->allowIf(IncidentAbilities::mayDelete($user));
    }

    /**
     * El comentario llega por scopeBindings: es de esta incidencia y de tipo comment.
     */
    public function updateComment(User $user, Incident $incident, IncidentComment $comment): Response
    {
        return $this->hidden($user, $incident) ?? $this->commentResponse($user, $comment);
    }

    public function deleteComment(User $user, Incident $incident, IncidentComment $comment): Response
    {
        return $this->hidden($user, $incident) ?? $this->commentResponse($user, $comment);
    }

    private function hidden(User $user, Incident $incident): ?Response
    {
        return $incident->isVisibleTo($user) ? null : Response::denyAsNotFound();
    }

    private function allowIf(bool $allowed): Response
    {
        return $allowed ? Response::allow() : Response::deny();
    }

    private function commentResponse(User $user, IncidentComment $comment): Response
    {
        $denial = IncidentAbilities::commentDenial($user, $comment);

        return $denial === null ? Response::allow() : Response::deny($denial, ErrorCode::Forbidden->value);
    }
}
```

- [ ] **Step 6: Ejecutar la prueba y comprobar que pasa**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentRulesTest.php`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Models/Incident.php app/Support/Incidents/IncidentStateMachine.php app/Support/Incidents/IncidentAbilities.php app/Policies/IncidentPolicy.php tests/Feature/Incidents/IncidentRulesTest.php
git commit -m "$(cat <<'MSG'
feat(api): visibilidad, estados y reglas de las incidencias

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 4: Mencionables, candidatos, quién resuelve y sincronización de menciones

**Files:**
- Create: `api/app/Services/Incidents/IncidentAudience.php`
- Create: `api/app/Services/Incidents/IncidentMentions.php`
- Test: `api/tests/Feature/Incidents/IncidentMentionsTest.php`

**Interfaces:**
- Consumes: `Incident::isVisibleTo`, `Center::isVisibleTo`, `User::scopeInCurrentTenant`, `IncidentHtml::mentionIds`, `ListQuery::like`, `IncidentMention`.
- Produces:
  - `IncidentAudience::CANDIDATES_LIMIT = 20`; `canBeMentioned(User $user, Center $center): bool`; `mentionCandidates(Center $center, ?string $search): Illuminate\Database\Eloquent\Collection<int, User>` (SQL acota a quien podría ver el centro; recorre por lotes y corta en 20); `resolvers(Incident $incident): Illuminate\Database\Eloquent\Collection<int, User>`; `canSee(User $user, Incident $incident): bool` (activo, no borrado y `Incident::isVisibleTo`).
  - `IncidentMentions::NOT_MENTIONABLE = 'No puedes mencionar a este usuario'`; `sync(Incident $incident, ?IncidentComment $comment, string $html, string $field): list<int>` (ids NUEVOS; 422 en `$field` si alguno no es válido).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Incidents/IncidentMentionsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\IncidentMention;
use App\Models\User;
use App\Services\Incidents\IncidentAudience;
use App\Services\Incidents\IncidentMentions;
use App\Support\Permissions\BaseRole;
use Illuminate\Validation\ValidationException;

function mentionMark(User $user): string
{
    return "<span data-type=\"mention\" data-id=\"{$user->id}\" data-label=\"{$user->name}\">@{$user->name}</span>";
}

/**
 * @return list<int>
 */
function storedMentions(int $incidentId, ?int $commentId): array
{
    return IncidentMention::query()->where('incident_id', $incidentId)->where('incident_comment_id', $commentId)
        ->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
}

it('se puede mencionar a usuarios activos del cliente que ven el centro y tienen incidents.view', function () {
    $s = incidentScenario();
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($s['pharmacy']->id);
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST, attributes: ['active' => false]);
    $inactive->pharmacies()->attach($s['pharmacy']->id);
    $deleted = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST);
    $deleted->pharmacies()->attach($s['pharmacy']->id);
    inTenant($s['tenant'], fn () => $deleted->delete());
    $foreign = makeTenantUser(makeTenant(), role: BaseRole::OWNER);
    $audience = app(IncidentAudience::class);

    inTenant($s['tenant'], function () use ($s, $audience, $driver, $inactive, $deleted, $foreign): void {
        $center = $s['center'];

        expect($audience->canBeMentioned($s['technician'], $center))->toBeTrue()
            ->and($audience->canBeMentioned($s['pharmacist'], $center))->toBeTrue()
            ->and($audience->canBeMentioned($s['owner'], $center))->toBeTrue()
            ->and($audience->canBeMentioned($s['outsider'], $center))->toBeFalse()
            ->and($audience->canBeMentioned($driver, $center))->toBeFalse()
            ->and($audience->canBeMentioned($inactive->fresh(), $center))->toBeFalse()
            ->and($audience->canBeMentioned(User::withTrashed()->findOrFail($deleted->id), $center))->toBeFalse()
            ->and($audience->canBeMentioned($foreign, $center))->toBeFalse();
    });
});

it('sync guarda las menciones de la descripción y devuelve las nuevas; al editar solo devuelve las añadidas', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $mentions = app(IncidentMentions::class);

    inTenant($s['tenant'], function () use ($s, $incident, $mentions): void {
        $first = $mentions->sync($incident, null, '<p>'.mentionMark($s['pharmacist']).' y '.mentionMark($s['owner']).'</p>', 'description');

        expect($first)->toBe([$s['pharmacist']->id, $s['owner']->id])
            ->and(storedMentions($incident->id, null))->toBe(collect([$s['pharmacist']->id, $s['owner']->id])->sort()->values()->all());

        // Quita a Olga, conserva a Luis y añade a Ana: solo Ana es nueva.
        $second = $mentions->sync($incident, null, '<p>'.mentionMark($s['pharmacist']).' '.mentionMark($s['technician']).'</p>', 'description');

        expect($second)->toBe([$s['technician']->id])
            ->and(storedMentions($incident->id, null))->toBe(collect([$s['pharmacist']->id, $s['technician']->id])->sort()->values()->all());

        expect($mentions->sync($incident, null, '<p>Sin menciones</p>', 'description'))->toBe([])
            ->and(storedMentions($incident->id, null))->toBe([]);
    });
});

it('las menciones de un comentario van aparte de las de la descripción', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $mentions = app(IncidentMentions::class);

    inTenant($s['tenant'], function () use ($s, $incident, $comment, $mentions): void {
        $mentions->sync($incident, null, '<p>'.mentionMark($s['pharmacist']).'</p>', 'description');

        expect($mentions->sync($incident, $comment, '<p>'.mentionMark($s['pharmacist']).'</p>', 'body'))->toBe([$s['pharmacist']->id])
            ->and(storedMentions($incident->id, null))->toBe([$s['pharmacist']->id])
            ->and(storedMentions($incident->id, $comment->id))->toBe([$s['pharmacist']->id]);
    });
});

it('una mención no válida es 422 en el campo y no guarda ninguna', function (string $who) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $target = match ($who) {
        'sin el centro' => $s['outsider'],
        'de otro cliente' => makeTenantUser(makeTenant(), role: BaseRole::OWNER),
    };
    $html = '<p>'.mentionMark($s['pharmacist']).' '.mentionMark($target).'</p>';

    inTenant($s['tenant'], function () use ($incident, $html): void {
        try {
            app(IncidentMentions::class)->sync($incident, null, $html, 'description');
            $this->fail('Debería haber lanzado ValidationException');
        } catch (ValidationException $e) {
            expect($e->errors())->toBe(['description' => [IncidentMentions::NOT_MENTIONABLE]]);
        }
    });

    expect(IncidentMention::withoutGlobalScopes()->count())->toBe(0);
})->with(['sin el centro', 'de otro cliente']);

it('una mención que ya estaba se conserva aunque esa persona ya no se pueda mencionar', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $mentions = app(IncidentMentions::class);
    $html = '<p>'.mentionMark($s['pharmacist']).'</p>';
    inTenant($s['tenant'], fn () => $mentions->sync($incident, null, $html, 'description'));
    $s['pharmacist']->forceFill(['active' => false])->save();

    expect(inTenant($s['tenant'], fn () => $mentions->sync($incident, null, $html.'<p>editado</p>', 'description')))->toBe([])
        ->and(inTenant($s['tenant'], fn () => storedMentions($incident->id, null)))->toBe([$s['pharmacist']->id]);
});

it('los candidatos son activos con incidents.view que ven el centro, por nombre, filtrables y hasta 20', function () {
    $s = incidentScenario();
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($s['pharmacy']->id);
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST, attributes: ['name' => 'Inés', 'last_name' => 'Activa', 'active' => false]);
    $inactive->pharmacies()->attach($s['pharmacy']->id);
    $audience = app(IncidentAudience::class);

    $names = fn (?string $search): array => inTenant($s['tenant'], fn () => $audience->mentionCandidates($s['center'], $search)
        ->map(fn (User $user): string => trim($user->name.' '.$user->last_name))->all());

    expect($names(null))->toBe(['Ana Ruiz', 'Luis Gil', 'Olga Pérez'])
        ->and($names('ana r'))->toBe(['Ana Ruiz'])
        ->and($names('gil'))->toBe(['Luis Gil'])
        ->and($names('100%'))->toBe([]);

    foreach (range(1, 20) as $n) {
        makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST, attributes: ['name' => 'Zoe', 'last_name' => sprintf('Extra %02d', $n)])
            ->pharmacies()->attach($s['pharmacy']->id);
    }

    expect($names(null))->toHaveCount(IncidentAudience::CANDIDATES_LIMIT);
});

it('quienes resuelven son los activos con incidents.resolve que ven la incidencia', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST, attributes: ['active' => false]);
    $inactive->pharmacies()->attach($s['pharmacy']->id);
    $blind = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST);

    $ids = inTenant($s['tenant'], fn () => app(IncidentAudience::class)->resolvers($incident)->modelKeys());

    expect(collect($ids)->sort()->values()->all())->toBe(collect([$s['owner']->id, $s['pharmacist']->id])->sort()->values()->all());
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentMentionsTest.php`
Expected: FAIL (`Class "App\Services\Incidents\IncidentAudience" not found`).

- [ ] **Step 3: `IncidentAudience`**

Crear `api/app/Services/Incidents/IncidentAudience.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Center;
use App\Models\Incident;
use App\Models\User;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A quién afecta una incidencia (hito 6B, §4.1, §4.2 y §5): quién puede ser mencionado, los candidatos del editor,
 * quiénes la resuelven y quién puede recibir un aviso. La visibilidad exacta del centro sigue siendo la de
 * Center::isVisibleTo (única fuente); en SQL solo se aplica una condición necesaria (couldSeeCenter) que deja una lista
 * corta, y los candidatos se recorren por lotes (lazy) cortando en CANDIDATES_LIMIT.
 */
final class IncidentAudience
{
    public const CANDIDATES_LIMIT = 20;

    /**
     * Usuario activo del cliente, con incidents.view y que ve el centro.
     */
    public function canBeMentioned(User $user, Center $center): bool
    {
        return $user->active
            && ! $user->trashed()
            && $user->tenant_id === $center->tenant_id
            && $user->checkPermissionTo('incidents.view')
            && $center->isVisibleTo($user);
    }

    /**
     * Destinatario posible de un aviso: activo, no borrado y que ve la incidencia (incidents.view incluido).
     */
    public function canSee(User $user, Incident $incident): bool
    {
        return $user->active && ! $user->trashed() && $incident->isVisibleTo($user);
    }

    /**
     * Hasta CANDIDATES_LIMIT mencionables del centro, por nombre y apellidos; $search busca en el nombre completo.
     *
     * @return Collection<int, User>
     */
    public function mentionCandidates(Center $center, ?string $search): Collection
    {
        $candidates = new Collection;

        $query = $this->activeWith('incidents.view')
            ->where(fn (Builder $query) => $this->couldSeeCenter($query, $center))
            ->when($search !== null, fn (Builder $query) => $query->whereRaw(
                "CONCAT(users.name, ' ', COALESCE(users.last_name, '')) LIKE ?",
                [ListQuery::like((string) $search)],
            ))
            ->orderBy('users.name')->orderBy('users.last_name')->orderBy('users.id');

        foreach ($query->lazy(50) as $user) {
            if (! $center->isVisibleTo($user)) {
                continue;
            }

            $candidates->push($user);

            if ($candidates->count() === self::CANDIDATES_LIMIT) {
                break;
            }
        }

        return $candidates;
    }

    /**
     * Quienes ven la incidencia y pueden resolverla (avisos de alta y de reapertura).
     *
     * @return Collection<int, User>
     */
    public function resolvers(Incident $incident): Collection
    {
        $center = Center::withTrashed()->findOrFail($incident->center_id);

        return $this->activeWith('incidents.resolve')
            ->where(fn (Builder $query) => $this->couldSeeCenter($query, $center))
            ->get()
            ->filter(fn (User $user): bool => $incident->isVisibleTo($user))
            ->values();
    }

    /**
     * Usuarios activos del cliente actual con el permiso, por rol o directo (como DriverEligibility). Las relaciones de
     * Spatie filtran por el equipo del cliente actual.
     *
     * @return Builder<User>
     */
    private function activeWith(string $permission): Builder
    {
        return User::query()->inCurrentTenant()
            ->where('users.active', true)
            ->where(fn (Builder $query) => $this->withPermission($query, $permission));
    }

    /**
     * @param  Builder<User>  $query
     */
    private function withPermission(Builder $query, string $permission): void
    {
        $query->whereHas('roles', fn (Builder $roles) => $roles
            ->whereHas('permissions', fn (Builder $p) => $p->where('permissions.name', $permission)))
            ->orWhereHas('permissions', fn (Builder $p) => $p->where('permissions.name', $permission));
    }

    /**
     * Condición necesaria (no suficiente) para ver el centro: pharmacies.access_all o tener asignada una farmacia viva
     * que lo atiende. centers.view_assigned_only y la excepción del Titular los decide después Center::isVisibleTo.
     *
     * @param  Builder<User>  $query
     */
    private function couldSeeCenter(Builder $query, Center $center): void
    {
        $query->where(fn (Builder $all) => $this->withPermission($all, 'pharmacies.access_all'))
            ->orWhereIn('users.id', DB::table('pharmacy_user')
                ->join('center_pharmacy', 'center_pharmacy.pharmacy_id', '=', 'pharmacy_user.pharmacy_id')
                ->join('pharmacies', 'pharmacies.id', '=', 'pharmacy_user.pharmacy_id')
                ->where('center_pharmacy.center_id', $center->id)
                ->whereNull('pharmacies.deleted_at')
                ->select('pharmacy_user.user_id'));
    }
}
```

- [ ] **Step 4: `IncidentMentions`**

Crear `api/app/Services/Incidents/IncidentMentions.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Center;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Models\User;
use App\Support\Incidents\IncidentHtml;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Menciones de la descripción o de un comentario (hito 6B, §4.2). La única fuente son las marcas del HTML ya saneado;
 * incident_mentions se sincroniza con ellas. Se llama dentro de la transacción de quien guarda el texto.
 */
final class IncidentMentions
{
    public const NOT_MENTIONABLE = 'No puedes mencionar a este usuario';

    public function __construct(private readonly IncidentAudience $audience) {}

    /**
     * Sincroniza las menciones del texto ($comment null = descripción) y devuelve los ids nuevos (los que no estaban
     * antes en ese texto), que son los que avisan. Solo se validan los nuevos: una mención que ya estaba se conserva
     * aunque esa persona ya no se pueda mencionar. Un id nuevo no válido → 422 en $field y no se guarda nada.
     *
     * @return list<int>
     */
    public function sync(Incident $incident, ?IncidentComment $comment, string $html, string $field): array
    {
        $ids = IncidentHtml::mentionIds($html);
        $current = $this->query($incident, $comment)->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();
        $new = array_values(array_diff($ids, $current));

        if ($new !== []) {
            $center = Center::withTrashed()->findOrFail($incident->center_id);
            $valid = User::query()->inCurrentTenant()->whereKey($new)->get()
                ->filter(fn (User $user): bool => $this->audience->canBeMentioned($user, $center));

            if ($valid->count() !== count($new)) {
                throw ValidationException::withMessages([$field => [self::NOT_MENTIONABLE]]);
            }
        }

        $this->query($incident, $comment)->whereNotIn('user_id', $ids)->delete();

        foreach ($new as $userId) {
            IncidentMention::query()->create([
                'incident_id' => $incident->id,
                'incident_comment_id' => $comment?->id,
                'user_id' => $userId,
            ]);
        }

        return $new;
    }

    /**
     * @return Builder<IncidentMention>
     */
    private function query(Incident $incident, ?IncidentComment $comment): Builder
    {
        $query = IncidentMention::query()->where('incident_id', $incident->id);

        return $comment === null
            ? $query->whereNull('incident_comment_id')
            : $query->where('incident_comment_id', $comment->id);
    }
}
```

- [ ] **Step 5: Ejecutar la prueba y comprobar que pasa**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentMentionsTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Incidents/IncidentAudience.php app/Services/Incidents/IncidentMentions.php tests/Feature/Incidents/IncidentMentionsTest.php
git commit -m "$(cat <<'MSG'
feat(api): menciones y destinatarios de las incidencias

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 5: Endpoints de incidencias y candidatos a mención

**Files:**
- Create: `api/app/Support/Incidents/IncidentCodes.php`
- Create: `api/app/Services/Incidents/IncidentAttachments.php`
- Create: `api/app/Services/Incidents/IncidentService.php`
- Create: `api/app/Services/Files/PendingUpload.php`
- Modify: `api/app/Services/Files/FileStorage.php` (`put()`, `attach()`, `discard()`; dueños `Incident` e `IncidentComment`)
- Create: `api/app/Rules/RichText.php`
- Create: `api/app/Http/Requests/Incidents/IncidentRules.php`, `StoreIncidentRequest.php`, `UpdateIncidentRequest.php`, `MentionCandidatesRequest.php`
- Create: `api/app/Http/Resources/IncidentResource.php`, `api/app/Http/Resources/IncidentListResource.php`
- Create: `api/app/Http/Controllers/Incidents/IncidentController.php`, `api/app/Http/Controllers/Incidents/MentionCandidatesController.php`
- Modify: `api/routes/api.php`
- Test: `api/tests/Feature/Incidents/IncidentsApiTest.php`, `api/tests/Feature/Files/PendingUploadsTest.php`

**Interfaces:**
- Consumes: tareas 2–4 (`Incident`, `IncidentHtml`, `IncidentStateMachine`, `IncidentAbilities`, `IncidentPolicy`, `IncidentAudience`, `IncidentMentions`), `TenantSequence::next()`, `FileStorage::store()`, `FileResource`, `TenantExists`, `VisibleTo`, `ListQuery`, `ApiResponse`, `assertTenantIsolation()`, `uploadWithContent()`, `pdfUpload()`.
- Produces:
  - `IncidentCodes::next(): string` (`INC-{año}-{0000}`, clave `incidents.{año}`).
  - `App\Services\Files\PendingUpload(string $path, string $originalName, string $mime, int $size)`; `FileStorage::put(string $area, UploadedFile $upload): PendingUpload` (escribe en `tenants/{tenant_id}/{area}/{uuid}.{ext}` sin fila), `FileStorage::attach(Pharmacy|User|Center|Shipment|Incident|IncidentComment $owner, PendingUpload $pending, string $category, ?User $uploader): File`, `FileStorage::discard(iterable<PendingUpload> $pending): void`.
  - `IncidentAttachments` (`MAX = 10`, `FULL`, `AREA = 'incidents'`): `upload(list<UploadedFile> $uploads): list<PendingUpload>` (antes de la transacción), `attach(Incident|IncidentComment $owner, list<PendingUpload> $pending, User $actor): void` (dentro), `discardPending(list<PendingUpload> $pending): void` (si falla), `assertRoom(Incident $incident, int $adding): void`, `static discard(iterable<File> $files): void`, `static discardAfterCommit(Collection<int, File> $files): void`. La tarea 8 le añade `owns()`, `add()` y `delete()`.
  - `IncidentService` (`CENTER_GONE`): `create(array{center_id: int, incident_date: string, title: string, description: string} $attributes, list<UploadedFile> $uploads, User $actor): Incident` (centro revalidado con `sharedLock` dentro de la transacción), `update(Incident $incident, array{incident_date: string, title: string, description: string} $attributes, User $actor): Incident`, `delete(Incident $incident): void` (borra también los avisos de campana de la incidencia).
  - `RichText(string $requiredMessage)` (regla: vacío tras sanear → falla con ese mensaje).
  - `IncidentRules`: `MAX_HTML = 20000`, mensajes `DESCRIPTION_REQUIRED`, `BODY_REQUIRED`, `NOTES_REQUIRED`, `FUTURE_DATE`, `TOO_MANY`, `BAD_TYPE`; `html(string $requiredMessage): list<mixed>`, `incidentFields(): array<string, list<mixed>>`, `fieldValues(FormRequest $request): array{incident_date: string, title: string, description: string}`, `attachments(bool $required): array<string, list<mixed>>`, `messages(): array<string, string>`, `uploads(FormRequest $request): list<UploadedFile>`, `today(): string`.
  - `IncidentResource::detail(Incident $incident): IncidentResource` y `IncidentResource::person(?User $user): array{id: int, name: string}|null`.
  - Rutas `GET|POST /incidents`, `GET /incidents/mention-candidates`, `GET|PUT|DELETE /incidents/{incident}`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Incidents/IncidentsApiTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Models\Notification as BellNotification;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Incidents\IncidentService;
use App\Support\Notifications\BellData;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

/**
 * @param  array{center: Center}  $s
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function incidentBody(array $s, array $overrides = []): array
{
    return array_replace([
        'center_id' => $s['center']->id,
        'incident_date' => '2026-10-12',
        'title' => 'Nevera de la planta 2 sin frío',
        'description' => '<p>No enfría desde <strong>anoche</strong>.</p>',
    ], $overrides);
}

/**
 * Técnica asignada a Los Olivos que no creó nada (Marta Vidal).
 *
 * @param  array{tenant: \App\Models\Tenant, pharmacy: Pharmacy, center: Center}  $s
 */
function colleagueTechnician(array $s): User
{
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Marta', 'last_name' => 'Vidal']);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);

    return $marta;
}

it('crea la incidencia con un adjunto y responde 201 con la ficha', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $response = $this->post('/api/incidents', incidentBody($s, [
        'description' => '<p>No enfría desde <strong>anoche</strong>.<script>alert(1)</script></p>',
        'attachments' => [pdfUpload('parte.pdf')],
    ]), ['Accept' => 'application/json'])->assertCreated();

    $id = $response->json('data.id');
    $file = inTenant($s['tenant'], fn () => File::query()->sole());

    expect($response->json('data'))->toEqual([
        'id' => $id,
        'code' => 'INC-2026-0001',
        'title' => 'Nevera de la planta 2 sin frío',
        'status' => 'open',
        'incident_date' => '2026-10-12',
        'description' => '<p>No enfría desde <strong>anoche</strong>.</p>',
        'resolution_notes' => null,
        'resolved_at' => null,
        'resolved_by' => null,
        'center' => ['id' => $s['center']->id, 'name' => 'Residencia Los Olivos', 'visible' => true],
        'created_by' => ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
        'attachments' => [[
            'id' => $file->id,
            'category' => 'attachment',
            'original_name' => 'parte.pdf',
            'mime' => 'application/pdf',
            'size' => $file->size,
            'uploaded_by' => ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
            'created_at' => '2026-10-12T10:00:00+00:00',
        ]],
        'timeline' => [],
        'abilities' => ['update' => true, 'start' => true, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => false],
        'created_at' => '2026-10-12T10:00:00+00:00',
        'updated_at' => '2026-10-12T10:00:00+00:00',
    ])
        ->and($file->fileable_type)->toBe(Incident::class)
        // Subido antes de la transacción: la ruta no lleva el id de la incidencia.
        ->and($file->path)->toMatch('#^tenants/'.$s['tenant']->id.'/incidents/[0-9a-f-]{36}\.pdf$#')
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue();
});

it('la descripción se guarda saneada y cifrada; el título, en claro', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $id = $this->postJson('/api/incidents', incidentBody($s, [
        'description' => '<p onclick="alert(1)">Caída de <a href="javascript:alert(1)">la nevera</a></p>',
    ]))->assertCreated()->json('data.id');

    $raw = DB::table('incidents')->where('id', $id)->first();
    expect((string) $raw->description)->not->toContain('Caída')
        ->and(Crypt::decryptString((string) $raw->description))->toBe('<p>Caída de <a target="_blank" rel="noopener noreferrer">la nevera</a></p>')
        ->and($raw->title)->toBe('Nevera de la planta 2 sin frío');
});

it('los códigos son consecutivos por cliente y por año', function () {
    $s = incidentScenario();
    $other = incidentScenario();

    Sanctum::actingAs($s['technician']);
    expect($this->postJson('/api/incidents', incidentBody($s))->json('data.code'))->toBe('INC-2026-0001')
        ->and($this->postJson('/api/incidents', incidentBody($s))->json('data.code'))->toBe('INC-2026-0002');

    Sanctum::actingAs($other['technician']);
    expect($this->postJson('/api/incidents', incidentBody($other))->json('data.code'))->toBe('INC-2026-0001');

    $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'UTC'));
    Sanctum::actingAs($s['technician']);
    expect($this->postJson('/api/incidents', incidentBody($s, ['incident_date' => '2027-01-02']))->json('data.code'))->toBe('INC-2027-0001');
});

dataset('altas no válidas', [
    'fecha futura' => [['incident_date' => '2026-10-13'], 'incident_date'],
    'fecha mal formada' => [['incident_date' => '12/10/2026'], 'incident_date'],
    'sin título' => [['title' => ''], 'title'],
    'título de más de 160' => [['title' => str_repeat('a', 161)], 'title'],
    'sin descripción' => [['description' => null], 'description'],
    'descripción vacía tras sanear' => [['description' => '<p><script>alert(1)</script>&nbsp;</p>'], 'description'],
    'descripción de más de 20 000' => [['description' => '<p>'.str_repeat('a', 20000).'</p>'], 'description'],
    'sin centro' => [['center_id' => null], 'center_id'],
]);

it('valida el alta y no guarda nada', function (array $overrides, string $field) {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $this->postJson('/api/incidents', incidentBody($s, $overrides))->assertStatus(422)->assertJsonValidationErrors($field);

    expect(DB::table('incidents')->count())->toBe(0);
})->with('altas no válidas');

it('no deja crear en un centro que no se ve (o borrado), ni sin incidents.create', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);
    $this->postJson('/api/incidents', incidentBody($s, ['center_id' => $s['otherCenter']->id]))
        ->assertStatus(422)->assertJsonValidationErrors('center_id');

    inTenant($s['tenant'], fn () => $s['center']->delete());
    $this->postJson('/api/incidents', incidentBody($s))->assertStatus(422)->assertJsonValidationErrors('center_id');

    $viewer = makeTenantUser($s['tenant'], ['incidents.view', 'pharmacies.access_all']);
    Sanctum::actingAs($viewer);
    $this->postJson('/api/incidents', incidentBody($s, ['center_id' => $s['otherCenter']->id]))->assertForbidden();
});

dataset('adjuntos malformados', [
    'once archivos' => [fn (): array => array_map(fn (int $n): UploadedFile => pdfUpload("parte-{$n}.pdf"), range(1, 11)), 'attachments'],
    'un archivo sin []' => [fn (): UploadedFile => pdfUpload(), 'attachments'],
    'texto' => ['hola', 'attachments'],
    'extensión de imagen con contenido de texto' => [fn (): array => [uploadWithContent('foto.jpg', 'esto es texto')], 'attachments.0'],
]);

// Sin `mixed`: Pest no resuelve los Closure del dataset si el parámetro es mixed, Closure o callable.
it('rechaza adjuntos malformados sin guardar la incidencia ni ningún fichero', function (array|UploadedFile|string $attachments, string $field) {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $this->post('/api/incidents', incidentBody($s, ['attachments' => $attachments]), ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors($field);

    expect(DB::table('incidents')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
})->with('adjuntos malformados');

it('attachments vacío en el alta cuenta como «sin adjuntos»', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $this->postJson('/api/incidents', incidentBody($s, ['attachments' => []]))
        ->assertCreated()
        ->assertJsonPath('data.attachments', []);

    expect(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('una mención no válida deshace el alta y borra los adjuntos ya escritos', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);
    $mark = "<span data-type=\"mention\" data-id=\"{$s['outsider']->id}\" data-label=\"Eva\">@Eva</span>";

    $this->post('/api/incidents', incidentBody($s, [
        'description' => "<p>Mira esto {$mark}</p>",
        'attachments' => [pdfUpload('parte.pdf')],
    ]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.description.0', 'No puedes mencionar a este usuario');

    expect(DB::table('incidents')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(DB::table('incident_mentions')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('el alta guarda las menciones de la descripción', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);
    $mark = "<span data-type=\"mention\" data-id=\"{$s['pharmacist']->id}\" data-label=\"Luis Gil\">@Luis Gil</span>";

    $id = $this->postJson('/api/incidents', incidentBody($s, ['description' => "<p>{$mark}</p>"]))->assertCreated()->json('data.id');

    expect(inTenant($s['tenant'], fn () => IncidentMention::query()->where('incident_id', $id)->whereNull('incident_comment_id')->pluck('user_id')->all()))
        ->toBe([$s['pharmacist']->id]);
});

/**
 * Tres incidencias: A (Los Olivos, de Ana, 1 oct, abierta, 2 comentarios y una entrada de estado), B (Los Olivos, de
 * Luis, 5 oct, en curso) y C (El Pinar, de Luis, 10 oct, resuelta; El Pinar lo atiende también «Farmacia Sur»).
 *
 * @return array{0: array<string, mixed>, 1: Incident, 2: Incident, 3: Incident, 4: Pharmacy}
 */
function incidentListScenario(): array
{
    $s = incidentScenario();
    $a = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0001', 'incident_date' => '2026-10-01', 'title' => 'Nevera rota']);
    $b = makeIncident($s['tenant'], $s['center'], $s['pharmacist'], ['code' => 'INC-2026-0002', 'incident_date' => '2026-10-05', 'title' => 'Puerta del almacén', 'status' => 'in_progress']);
    $c = makeIncident($s['tenant'], $s['otherCenter'], $s['pharmacist'], ['code' => 'INC-2026-0003', 'incident_date' => '2026-10-10', 'title' => 'Nevera ruidosa', 'status' => 'resolved']);
    makeIncidentComment($a, $s['pharmacist']);
    makeIncidentComment($a, $s['technician']);
    makeIncidentComment($a, $s['pharmacist'], '', ['type' => IncidentComment::TYPE_STATUS_CHANGED, 'body' => null]);
    $south = inTenant($s['tenant'], fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $s['otherCenter']->pharmacies()->attach($south->id);

    return [$s, $a, $b, $c, $south];
}

it('lista con la fila del contrato, filtros, búsqueda y orden', function () {
    [$s, $a, $b, $c, $south] = incidentListScenario();
    Sanctum::actingAs($s['pharmacist']);
    $ids = fn (string $query): array => $this->getJson('/api/incidents'.$query)->assertOk()->json('data.*.id');

    $row = collect($this->getJson('/api/incidents')->json('data'))->firstWhere('id', $a->id);
    expect($row)->toBe([
        'id' => $a->id,
        'code' => 'INC-2026-0001',
        'title' => 'Nevera rota',
        'status' => 'open',
        'incident_date' => '2026-10-01',
        'center' => ['id' => $s['center']->id, 'name' => 'Residencia Los Olivos'],
        'created_by' => ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
        'comments_count' => 2,
        'created_at' => '2026-10-12T10:00:00+00:00',
    ])
        ->and($ids(''))->toBe([$c->id, $b->id, $a->id])
        ->and($ids('?filter[status]=open'))->toBe([$a->id])
        ->and($ids("?filter[center_id]={$s['center']->id}"))->toBe([$b->id, $a->id])
        ->and($ids("?filter[pharmacy_id]={$south->id}"))->toBe([$c->id])
        ->and($ids('?filter[from]=2026-10-02&filter[to]=2026-10-05'))->toBe([$b->id])
        ->and($ids('?filter[mine]=true'))->toBe([$c->id, $b->id])
        ->and($ids('?search=nevera'))->toBe([$c->id, $a->id])
        ->and($ids('?search=0002'))->toBe([$b->id])
        ->and($ids('?sort=code'))->toBe([$a->id, $b->id, $c->id])
        ->and($ids('?sort=-status'))->toBe([$c->id, $a->id, $b->id])
        ->and($this->getJson('/api/incidents?per_page=2')->json('meta'))->toBe(['current_page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2]);
});

it('ignora parámetros de listado malformados', function () {
    [$s, $a, $b, $c] = incidentListScenario();
    Sanctum::actingAs($s['pharmacist']);

    $this->getJson('/api/incidents?filter[from]=2026-13-45&filter[to]=ayer&filter[mine]=1&filter[status][]=open&filter[center_id]=abc&filter[pharmacy_id]=1x&sort=-description&search[]=x')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$c->id, $b->id, $a->id]);
});

it('cada cual ve solo las incidencias de sus centros; sin incidents.view, 403 al listar y 404 en la ficha', function () {
    [$s, $a, $b, $c] = incidentListScenario();
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($s['pharmacy']->id);

    Sanctum::actingAs($s['technician']);
    $this->getJson('/api/incidents')->assertOk()->assertJsonPath('data.*.id', [$b->id, $a->id]);
    $this->getJson("/api/incidents/{$c->id}")->assertNotFound();
    $this->getJson("/api/incidents/{$a->id}")->assertOk()->assertJsonPath('data.code', 'INC-2026-0001');

    Sanctum::actingAs($s['outsider']);
    $this->getJson('/api/incidents')->assertOk()->assertJsonPath('data.*.id', [$c->id]);
    $this->getJson("/api/incidents/{$a->id}")->assertNotFound();

    Sanctum::actingAs($driver);
    $this->getJson('/api/incidents')->assertForbidden();
    $this->getJson("/api/incidents/{$a->id}")->assertNotFound();
});

it('las incidencias de un centro borrado desaparecen y vuelven al restaurarlo', function () {
    [$s, $a, $b, $c] = incidentListScenario();
    Sanctum::actingAs($s['pharmacist']);
    inTenant($s['tenant'], fn () => $s['center']->delete());

    $this->getJson('/api/incidents')->assertOk()->assertJsonPath('data.*.id', [$c->id]);
    $this->getJson("/api/incidents/{$a->id}")->assertNotFound();
    $this->getJson("/api/incidents/mention-candidates?center_id={$s['center']->id}")->assertStatus(422)->assertJsonValidationErrors('center_id');

    inTenant($s['tenant'], fn () => Center::withTrashed()->findOrFail($s['center']->id)->restore());

    $this->getJson('/api/incidents')->assertOk()->assertJsonPath('data.*.id', [$c->id, $b->id, $a->id]);
    $this->getJson("/api/incidents/{$a->id}")->assertOk();
});

it('center.visible es false para quien ve la incidencia pero no puede abrir el centro', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $reader = makeTenantUser($s['tenant'], ['incidents.view', 'pharmacies.access_all']);
    Sanctum::actingAs($reader);

    $this->getJson("/api/incidents/{$incident->id}")->assertOk()->assertJsonPath('data.center.visible', false);
});

it('edita fecha, título y descripción quien la creó o tiene incidents.update, solo sin resolver', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $body = ['incident_date' => '2026-10-11', 'title' => 'Nevera averiada', 'description' => '<p>Editado<script>x</script></p>'];

    Sanctum::actingAs($s['technician']);
    $this->putJson("/api/incidents/{$incident->id}", $body)->assertOk()
        ->assertJsonPath('data.title', 'Nevera averiada')
        ->assertJsonPath('data.incident_date', '2026-10-11')
        ->assertJsonPath('data.description', '<p>Editado</p>');
    $this->putJson("/api/incidents/{$incident->id}", [...$body, 'incident_date' => '2026-10-13'])
        ->assertStatus(422)->assertJsonValidationErrors('incident_date');

    Sanctum::actingAs(colleagueTechnician($s));
    $this->putJson("/api/incidents/{$incident->id}", $body)->assertForbidden();

    Sanctum::actingAs($s['pharmacist']);
    $this->putJson("/api/incidents/{$incident->id}", [...$body, 'title' => 'Por Luis'])->assertOk()->assertJsonPath('data.title', 'Por Luis');

    inTenant($s['tenant'], fn () => $incident->forceFill(['status' => Incident::STATUS_RESOLVED])->save());
    $this->putJson("/api/incidents/{$incident->id}", $body)->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

/**
 * Incidencia de Ana con un adjunto, un comentario de Luis con otro adjunto y una mención de Luis en la descripción.
 *
 * @param  array<string, mixed>  $s
 * @return array{0: Incident, 1: File, 2: File}
 */
function incidentWithFiles(array $s): array
{
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $comment = makeIncidentComment($incident, $s['pharmacist']);

    return inTenant($s['tenant'], function () use ($s, $incident, $comment): array {
        IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => null, 'user_id' => $s['pharmacist']->id]);
        $storage = app(FileStorage::class);

        return [
            $incident,
            $storage->store($incident, pdfUpload('parte.pdf'), File::CATEGORY_ATTACHMENT, $s['technician']),
            $storage->store($comment, pdfUpload('foto.pdf'), File::CATEGORY_ATTACHMENT, $s['pharmacist']),
        ];
    });
}

it('borra la incidencia definitivamente con comentarios, menciones, adjuntos (también del disco) y sus avisos de campana', function () {
    $s = incidentScenario();
    [$incident, $incidentFile, $commentFile] = incidentWithFiles($s);
    $bell = fn (string $type, int $subjectId): BellNotification => inTenant($s['tenant'], fn (): BellNotification => $s['pharmacist']->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'Tests\\IncidentBell',
        'data' => BellData::make("{$type}.created", 'Aviso', 'INC-2026-0001 · Residencia Los Olivos', "/incidencias/{$subjectId}", null, ['type' => $type, 'id' => $subjectId]),
    ]));
    $bell('incident', $incident->id);
    $otherIncident = $bell('incident', $incident->id + 1000);
    $sameIdShipment = $bell('shipment', $incident->id);

    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/incidents/{$incident->id}")->assertForbidden();

    Sanctum::actingAs($s['owner']);
    $this->deleteJson("/api/incidents/{$incident->id}")->assertNoContent();

    expect(DB::table('incidents')->count())->toBe(0)
        ->and(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('incident_mentions')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->exists($incidentFile->path))->toBeFalse()
        ->and(Storage::disk('files')->exists($commentFile->path))->toBeFalse()
        ->and(DB::table('notifications')->orderBy('id')->pluck('id')->all())->toEqualCanonicalizing([$otherIncident->id, $sameIdShipment->id]);
});

it('si la transacción del borrado se deshace, los ficheros siguen en el disco', function () {
    $s = incidentScenario();
    [$incident, $incidentFile, $commentFile] = incidentWithFiles($s);

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($incident): void {
        app(IncidentService::class)->delete($incident);

        throw new RuntimeException('Fallo posterior al borrado');
    })))->toThrow(RuntimeException::class);

    expect(DB::table('incidents')->count())->toBe(1)
        ->and(DB::table('files')->count())->toBe(2)
        ->and(Storage::disk('files')->exists($incidentFile->path))->toBeTrue()
        ->and(Storage::disk('files')->exists($commentFile->path))->toBeTrue();
});

it('candidatos a mención: {id, name} de quienes ven el centro, filtrables; 422 sin centro visible y 403 sin incidents.view', function () {
    $s = incidentScenario();
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    Sanctum::actingAs($s['technician']);

    $this->getJson("/api/incidents/mention-candidates?center_id={$s['center']->id}")->assertOk()->assertExactJson(['data' => [
        ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
        ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'],
        ['id' => $s['owner']->id, 'name' => 'Olga Pérez'],
    ]]);
    $this->getJson("/api/incidents/mention-candidates?center_id={$s['center']->id}&search=gil")->assertOk()
        ->assertExactJson(['data' => [['id' => $s['pharmacist']->id, 'name' => 'Luis Gil']]]);
    $this->getJson("/api/incidents/mention-candidates?center_id={$s['otherCenter']->id}")->assertStatus(422)->assertJsonValidationErrors('center_id');
    $this->getJson('/api/incidents/mention-candidates')->assertStatus(422)->assertJsonValidationErrors('center_id');

    Sanctum::actingAs($driver);
    $this->getJson("/api/incidents/mention-candidates?center_id={$s['center']->id}")->assertForbidden();
});

it('aísla las incidencias entre clientes', function () {
    $victim = incidentScenario();
    $incident = makeIncident($victim['tenant'], $victim['center'], $victim['technician']);
    $intruder = incidentScenario()['owner'];

    assertTenantIsolation($this, $intruder, $incident->id, [
        'list' => '/api/incidents',
        'show' => '/api/incidents/{id}',
        'update' => ['/api/incidents/{id}', ['incident_date' => '2026-10-12', 'title' => 'Intrusa', 'description' => '<p>x</p>']],
        'delete' => '/api/incidents/{id}',
        'link' => [['POST', '/api/incidents', incidentBody($victim), 'center_id']],
    ]);

    $this->getJson("/api/incidents/mention-candidates?center_id={$victim['center']->id}")->assertStatus(422)->assertJsonValidationErrors('center_id');
    expect(DB::table('incidents')->where('id', $incident->id)->value('title'))->toBe('Nevera de la planta 2 sin frío');
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentsApiTest.php`
Expected: FAIL (404 en `/api/incidents`: la ruta no existe).

- [ ] **Step 3: Código, subida previa de ficheros y adjuntos**

Crear `api/app/Support/Incidents/IncidentCodes.php`:

```php
<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use App\Models\TenantSequence;

final class IncidentCodes
{
    /**
     * INC-{año}-{0000} con la clave `incidents.{año}`; el año, en display_timezone. Se llama dentro de la transacción del
     * alta: si el alta falla, el número no se consume.
     */
    public static function next(): string
    {
        $year = now()->timezone((string) config('gesfar.app.display_timezone'))->year;

        return sprintf('INC-%d-%04d', $year, TenantSequence::next("incidents.{$year}"));
    }
}
```

Crear `api/app/Services/Files/PendingUpload.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Files;

/**
 * Fichero ya escrito en el disco por FileStorage::put() y aún sin fila en `files` (la crea attach() dentro de la
 * transacción de quien lo sube).
 */
final readonly class PendingUpload
{
    public function __construct(
        public string $path,
        public string $originalName,
        public string $mime,
        public int $size,
    ) {}
}
```

En `api/app/Services/Files/FileStorage.php`:

1. Añadir `use App\Models\Incident;` y `use App\Models\IncidentComment;`.
2. Cambiar la firma de `store()` a `public function store(Pharmacy|User|Center|Shipment|Incident|IncidentComment $owner, UploadedFile $upload, string $category, ?User $uploader): File` (las pruebas la usan para preparar adjuntos) y, dentro, sustituir la línea `$extension = array_search($mime, self::OFFICE_MIMES, true) ?: ($upload->guessExtension() ?? 'bin');` por `$extension = self::extensionFor($upload, $mime);`.
3. Añadir tras `storeContents()`:

```php
    /**
     * Sube un fichero ANTES de la transacción que creará su fila (hito 6B, §3.5). La ruta no depende del id del dueño,
     * que aún puede no existir: tenants/{tenant_id}/{area}/{uuid}.{ext} (la extensión, por el contenido). La fila la crea
     * attach() dentro de la transacción; si la transacción falla, quien llama borra el fichero con discard().
     */
    public function put(string $area, UploadedFile $upload): PendingUpload
    {
        $directory = sprintf('tenants/%d/%s', $this->context->id(), $area);
        $mime = self::detectMime($upload);
        $name = Str::uuid()->toString().'.'.self::extensionFor($upload, $mime);

        $this->disk()->putFileAs($directory, $upload, $name);

        return new PendingUpload($directory.'/'.$name, self::cleanName($upload->getClientOriginalName()), $mime, (int) $upload->getSize());
    }

    /**
     * Fila de un fichero ya subido con put(), colgada de su dueño. Se llama dentro de la transacción.
     */
    public function attach(Pharmacy|User|Center|Shipment|Incident|IncidentComment $owner, PendingUpload $pending, string $category, ?User $uploader): File
    {
        return $owner->files()->create([
            'category' => $category,
            'disk' => self::DISK,
            'path' => $pending->path,
            'original_name' => $pending->originalName,
            'mime' => $pending->mime,
            'size' => $pending->size,
            'uploaded_by' => $uploader?->id,
        ]);
    }

    /**
     * Borra del disco ficheros subidos con put() cuya fila no llegó a confirmarse.
     *
     * @param  iterable<PendingUpload>  $pending
     */
    public function discard(iterable $pending): void
    {
        foreach ($pending as $upload) {
            $this->disk()->delete($upload->path);
        }
    }
```

4. Añadir junto a los otros métodos privados estáticos:

```php
    private static function extensionFor(UploadedFile $upload, string $mime): string
    {
        return array_search($mime, self::OFFICE_MIMES, true) ?: ($upload->guessExtension() ?? 'bin');
    }
```

Crear `api/tests/Feature/Files/PendingUploadsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\File;
use App\Models\Incident;
use App\Services\Files\FileStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

it('put sube el fichero sin fila y con una ruta que no depende del dueño; attach crea la fila; discard lo borra', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $storage = app(FileStorage::class);
    $tenantId = $s['tenant']->id;

    $pending = inTenant($s['tenant'], fn () => $storage->put('incidents', pdfUpload('parte.pdf')));

    expect($pending->path)->toMatch("#^tenants/{$tenantId}/incidents/[0-9a-f-]{36}\\.pdf$#")
        ->and($pending->originalName)->toBe('parte.pdf')
        ->and($pending->mime)->toBe('application/pdf')
        ->and(Storage::disk('files')->exists($pending->path))->toBeTrue()
        ->and(DB::table('files')->count())->toBe(0);

    $file = inTenant($s['tenant'], fn (): File => $storage->attach($incident, $pending, File::CATEGORY_ATTACHMENT, $s['technician']));

    expect($file->path)->toBe($pending->path)
        ->and($file->tenant_id)->toBe($tenantId)
        ->and($file->fileable_type)->toBe(Incident::class)
        ->and($file->fileable_id)->toBe($incident->id)
        ->and($file->size)->toBe($pending->size)
        ->and($file->uploaded_by)->toBe($s['technician']->id);

    $orphan = inTenant($s['tenant'], fn () => $storage->put('incidents', pdfUpload('huérfano.pdf')));
    $storage->discard([$orphan]);

    expect(Storage::disk('files')->exists($orphan->path))->toBeFalse()
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue();
});
```

Crear `api/app/Services/Incidents/IncidentAttachments.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Files\PendingUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Adjuntos de incidencias y comentarios (hito 6B, §3.1 y §3.5): files de categoría attachment, hasta MAX por dueño.
 * Los ficheros se suben ANTES de la transacción (upload), sus filas se crean dentro (attach) y, si la transacción falla,
 * quien llama los borra (discardPending). Los ficheros de lo que se borra salen del disco después del commit.
 */
final class IncidentAttachments
{
    public const MAX = 10;

    public const FULL = 'Esta incidencia ya tiene el máximo de 10 adjuntos.';

    /** Carpeta de tenants/{id}/ donde se suben los adjuntos de incidencias y de sus comentarios. */
    public const AREA = 'incidents';

    public function __construct(private readonly FileStorage $files) {}

    /**
     * Sube los ficheros al disco, fuera de cualquier transacción. Si falla uno, borra los ya subidos.
     *
     * @param  list<UploadedFile>  $uploads
     * @return list<PendingUpload>
     */
    public function upload(array $uploads): array
    {
        $pending = [];

        try {
            foreach ($uploads as $upload) {
                $pending[] = $this->files->put(self::AREA, $upload);
            }
        } catch (Throwable $e) {
            $this->files->discard($pending);

            throw $e;
        }

        return $pending;
    }

    /**
     * Dentro de la transacción: crea las filas de files de los ficheros ya subidos.
     *
     * @param  list<PendingUpload>  $pending
     */
    public function attach(Incident|IncidentComment $owner, array $pending, User $actor): void
    {
        foreach ($pending as $upload) {
            $this->files->attach($owner, $upload, File::CATEGORY_ATTACHMENT, $actor);
        }
    }

    /**
     * Si la transacción falla: borra del disco los ficheros subidos con upload().
     *
     * @param  list<PendingUpload>  $pending
     */
    public function discardPending(array $pending): void
    {
        $this->files->discard($pending);
    }

    /**
     * Con la incidencia bloqueada: los que tiene más los que llegan no superan MAX (si no, 422 en attachments).
     */
    public function assertRoom(Incident $incident, int $adding): void
    {
        if ($incident->attachments()->count() + $adding > self::MAX) {
            throw ValidationException::withMessages(['attachments' => [self::FULL]]);
        }
    }

    /**
     * @param  iterable<File>  $files
     */
    public static function discard(iterable $files): void
    {
        foreach ($files as $file) {
            Storage::disk($file->disk)->delete($file->path);
        }
    }

    /**
     * Quita los ficheros del disco cuando se confirme la transacción en curso; si se deshace, se quedan (sus filas
     * vuelven con ella). Fuera de una transacción, en el momento.
     *
     * @param  Collection<int, File>  $files
     */
    public static function discardAfterCommit(Collection $files): void
    {
        DB::afterCommit(fn () => self::discard($files));
    }
}
```

- [ ] **Step 4: Servicio**

Crear `api/app/Services/Incidents/IncidentService.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Center;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\Notification;
use App\Models\User;
use App\Support\Incidents\IncidentCodes;
use App\Support\Incidents\IncidentStateMachine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Alta, edición y borrado de incidencias (hito 6B, §4.1 y §3.5). Cada acción va en una transacción; la edición y el
 * borrado vuelven a leer la incidencia con lockForUpdate.
 */
final class IncidentService
{
    public const CENTER_GONE = 'El centro seleccionado no existe.';

    public function __construct(
        private readonly IncidentMentions $mentions,
        private readonly IncidentAttachments $attachments,
    ) {}

    /**
     * Ficheros al disco → transacción (centro con bloqueo compartido → fila → filas de adjuntos → menciones). El código
     * sale dentro de la transacción; si algo falla (una mención no válida), se deshace todo y se borran los ficheros.
     *
     * @param  array{center_id: int, incident_date: string, title: string, description: string}  $attributes
     * @param  list<UploadedFile>  $uploads
     */
    public function create(array $attributes, array $uploads, User $actor): Incident
    {
        $pending = $this->attachments->upload($uploads);

        try {
            return DB::transaction(function () use ($attributes, $pending, $actor): Incident {
                $this->assertCenter($attributes['center_id'], $actor);

                $incident = new Incident([
                    'incident_date' => $attributes['incident_date'],
                    'title' => $attributes['title'],
                    'description' => $attributes['description'],
                ]);
                $incident->forceFill([
                    'center_id' => $attributes['center_id'],
                    'code' => IncidentCodes::next(),
                    'status' => Incident::STATUS_OPEN,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ])->save();

                $this->attachments->attach($incident, $pending, $actor);
                $this->mentions->sync($incident, null, $attributes['description'], 'description');

                return $incident->refresh();
            });
        } catch (Throwable $e) {
            $this->attachments->discardPending($pending);

            throw $e;
        }
    }

    /**
     * @param  array{incident_date: string, title: string, description: string}  $attributes
     */
    public function update(Incident $incident, array $attributes, User $actor): Incident
    {
        return DB::transaction(function () use ($incident, $attributes, $actor): Incident {
            $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            IncidentStateMachine::assertNotResolved($locked->status);

            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $this->mentions->sync($locked, null, $attributes['description'], 'description');

            return $locked->refresh();
        });
    }

    /**
     * Borrado definitivo: comentarios y menciones caen en cascada; las filas de files de la incidencia y de sus
     * comentarios y sus avisos de campana se borran aquí, y los ficheros, después del commit.
     */
    public function delete(Incident $incident): void
    {
        DB::transaction(function () use ($incident): void {
            $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            $commentIds = IncidentComment::query()->where('incident_id', $locked->id)->pluck('id');

            $files = File::query()
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $own) => $own->where('fileable_type', $locked->getMorphClass())->where('fileable_id', $locked->id))
                    ->orWhere(fn (Builder $comments) => $comments
                        ->where('fileable_type', (new IncidentComment)->getMorphClass())
                        ->whereIn('fileable_id', $commentIds)))
                ->get();

            // Sin la incidencia, la campana llevaría a un 404.
            Notification::query()
                ->where('data->subject->type', 'incident')
                ->where('data->subject->id', $locked->id)
                ->delete();

            $locked->delete();
            File::query()->whereKey($files->modelKeys())->delete();
            IncidentAttachments::discardAfterCommit($files);
        });
    }

    /**
     * Dentro de la transacción, con bloqueo compartido de la fila del centro: un borrado del centro (CenterService::delete,
     * que actualiza esa fila) espera a que el alta confirme, sin serializar todas las altas del cliente con TenantLock.
     * Si el centro ya no existe o ya no es visible para quien crea, 422 en center_id (como StoreIncidentRequest).
     */
    private function assertCenter(int $centerId, User $actor): void
    {
        $center = Center::query()->visibleTo($actor)->whereKey($centerId)->sharedLock()->first();

        if ($center === null) {
            throw ValidationException::withMessages(['center_id' => [self::CENTER_GONE]]);
        }
    }
}
```

- [ ] **Step 5: Validación**

Crear `api/app/Rules/RichText.php`:

```php
<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Incidents\IncidentHtml;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * HTML de incidencias: un texto que queda vacío tras sanear (IncidentHtml) cuenta como vacío para «requerido».
 */
final class RichText implements ValidationRule
{
    public function __construct(private readonly string $requiredMessage) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || IncidentHtml::isBlank(IncidentHtml::sanitize($value))) {
            $fail($this->requiredMessage);
        }
    }
}
```

Crear `api/app/Http/Requests/Incidents/IncidentRules.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Rules\RichText;
use App\Services\Files\FileStorage;
use App\Services\Incidents\IncidentAttachments;
use App\Support\Incidents\IncidentHtml;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Reglas compartidas por los FormRequest de incidencias (hito 6B, §4.1 y §4.3).
 */
final class IncidentRules
{
    /** Tamaño máximo del HTML recibido, en caracteres (antes de sanear). */
    public const MAX_HTML = 20000;

    public const DESCRIPTION_REQUIRED = 'Escribe la descripción.';

    public const BODY_REQUIRED = 'Escribe el comentario.';

    public const NOTES_REQUIRED = 'Escribe las notas de resolución.';

    public const FUTURE_DATE = 'La fecha no puede ser posterior a hoy.';

    public const TOO_MANY = 'Puedes adjuntar como máximo 10 archivos.';

    public const BAD_TYPE = 'Tipo de archivo no permitido. Sube un PDF, una imagen (JPG, PNG o WEBP) o un documento de Word, Excel u OpenDocument.';

    /**
     * @return list<mixed>
     */
    public static function html(string $requiredMessage): array
    {
        return ['bail', 'required', 'string', 'max:'.self::MAX_HTML, new RichText($requiredMessage)];
    }

    /**
     * Fecha (no futura en display_timezone), título y descripción: alta y edición.
     *
     * @return array<string, list<mixed>>
     */
    public static function incidentFields(): array
    {
        return [
            'incident_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::today()],
            'title' => ['required', 'string', 'max:160'],
            'description' => self::html(self::DESCRIPTION_REQUIRED),
        ];
    }

    /**
     * @return array{incident_date: string, title: string, description: string}
     */
    public static function fieldValues(FormRequest $request): array
    {
        return [
            'incident_date' => (string) $request->validated('incident_date'),
            'title' => (string) $request->validated('title'),
            'description' => IncidentHtml::sanitize((string) $request->validated('description')),
        ];
    }

    /**
     * attachments[] (hasta IncidentAttachments::MAX), con el tipo por el contenido y el tamaño de config/gesfar/files.php.
     *
     * @return array<string, list<mixed>>
     */
    public static function attachments(bool $required): array
    {
        /** @var list<string> $mimes */
        $mimes = config('gesfar.files.mimes');

        return [
            'attachments' => [$required ? 'required' : 'sometimes', 'array', 'max:'.IncidentAttachments::MAX],
            'attachments.*' => ['bail', 'file', 'max:'.(int) config('gesfar.files.max_kb'), function (string $attribute, mixed $value, Closure $fail) use ($mimes): void {
                if (! $value instanceof UploadedFile || ! in_array(FileStorage::detectMime($value), $mimes, true)) {
                    $fail(self::BAD_TYPE);
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'incident_date.before_or_equal' => self::FUTURE_DATE,
            'description.required' => self::DESCRIPTION_REQUIRED,
            'body.required' => self::BODY_REQUIRED,
            'resolution_notes.required' => self::NOTES_REQUIRED,
            'attachments.required' => 'Elige al menos un archivo.',
            'attachments.array' => 'Los adjuntos deben enviarse como una lista de archivos (attachments[]).',
            'attachments.max' => self::TOO_MANY,
            'attachments.*.file' => 'El adjunto no es un archivo válido.',
            'attachments.*.max' => 'El archivo supera el tamaño máximo permitido (:max KB).',
        ];
    }

    /**
     * @return list<UploadedFile>
     */
    public static function uploads(FormRequest $request): array
    {
        $files = $request->file('attachments');

        return is_array($files)
            ? array_values(array_filter($files, fn (mixed $file): bool => $file instanceof UploadedFile))
            : [];
    }

    public static function today(): string
    {
        return now()->timezone((string) config('gesfar.app.display_timezone'))->toDateString();
    }
}
```

Crear `api/app/Http/Requests/Incidents/StoreIncidentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Models\Center;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /incidents (multipart): centro visible y no borrado, fecha no futura, título, descripción y adjuntos.
 */
class StoreIncidentRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $actor = $this->user();
        assert($actor instanceof User);

        return [
            'center_id' => ['bail', 'required', 'integer', new TenantExists(Center::class), new VisibleTo(Center::class, $actor)],
            ...IncidentRules::incidentFields(),
            ...IncidentRules::attachments(required: false),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    /**
     * @return array{center_id: int, incident_date: string, title: string, description: string}
     */
    public function incidentAttributes(): array
    {
        return ['center_id' => (int) $this->validated('center_id'), ...IncidentRules::fieldValues($this)];
    }

    /**
     * @return list<UploadedFile>
     */
    public function uploads(): array
    {
        return IncidentRules::uploads($this);
    }
}
```

Crear `api/app/Http/Requests/Incidents/UpdateIncidentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /incidents/{id}: fecha, título y descripción (el centro no cambia).
 */
class UpdateIncidentRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return IncidentRules::incidentFields();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    /**
     * @return array{incident_date: string, title: string, description: string}
     */
    public function incidentAttributes(): array
    {
        return IncidentRules::fieldValues($this);
    }
}
```

Crear `api/app/Http/Requests/Incidents/MentionCandidatesRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Models\Center;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use App\Support\Api\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /incidents/mention-candidates?center_id=&search=: el centro debe ser visible (y no borrado) para quien pide.
 */
class MentionCandidatesRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $actor = $this->user();
        assert($actor instanceof User);

        return [
            'center_id' => ['bail', 'required', 'integer', new TenantExists(Center::class), new VisibleTo(Center::class, $actor)],
        ];
    }

    public function centerId(): int
    {
        return (int) $this->validated('center_id');
    }

    public function search(): ?string
    {
        return ListQuery::stringParam($this, 'search');
    }
}
```

- [ ] **Step 6: Recursos**

Crear `api/app/Http/Resources/IncidentResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Center;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Support\Incidents\IncidentAbilities;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * Ficha de la incidencia (contrato del hito 6B). Usar siempre IncidentResource::detail(), que carga las relaciones.
 * `abilities`, `center.visible` y `can_edit`/`can_delete` dependen de quien consulta.
 *
 * @mixin Incident
 */
class IncidentResource extends JsonResource
{
    public static function detail(Incident $incident): self
    {
        $incident->load([
            'center', 'creator', 'resolver', 'attachments.uploader',
            'timeline.author', 'timeline.attachments.uploader',
        ]);

        return new self($incident);
    }

    /**
     * @return array{id: int, name: string}|null
     */
    public static function person(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => trim($user->name.' '.$user->last_name)];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        assert($viewer instanceof User);
        $incident = $this->resource;
        assert($incident instanceof Incident);
        $center = $incident->center;
        assert($center instanceof Center);

        return [
            'id' => $incident->id,
            'code' => $incident->code,
            'title' => $incident->title,
            'status' => $incident->status,
            'incident_date' => $incident->incident_date->format('Y-m-d'),
            'description' => $incident->description,
            'resolution_notes' => $incident->resolution_notes,
            'resolved_at' => $incident->resolved_at?->toIso8601String(),
            'resolved_by' => self::person($incident->resolver),
            // visible = quien consulta puede abrir la ficha del centro (centers.view y el centro visible).
            'center' => [
                'id' => $center->id,
                'name' => $center->nombre_centro,
                'visible' => Gate::forUser($viewer)->allows('view', $center),
            ],
            'created_by' => self::person($incident->creator),
            'attachments' => FileResource::collection($incident->attachments)->resolve($request),
            'timeline' => $incident->timeline->map(fn (IncidentComment $entry): array => [
                'id' => $entry->id,
                'type' => $entry->type,
                'author' => self::person($entry->author),
                'body' => $entry->body,
                'status_from' => $entry->status_from,
                'status_to' => $entry->status_to,
                'edited_at' => $entry->edited_at?->toIso8601String(),
                'created_at' => $entry->created_at?->toIso8601String(),
                'attachments' => FileResource::collection($entry->attachments)->resolve($request),
                ...IncidentAbilities::forEntry($entry, $incident, $viewer),
            ])->values()->all(),
            'abilities' => IncidentAbilities::for($incident, $viewer),
            'created_at' => $incident->created_at?->toIso8601String(),
            'updated_at' => $incident->updated_at?->toIso8601String(),
        ];
    }
}
```

Crear `api/app/Http/Resources/IncidentListResource.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Center;
use App\Models\Incident;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fila del listado de incidencias. Necesita `center` y `creator` cargados y `comments_count` (withCount('comments')).
 *
 * @mixin Incident
 */
class IncidentListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $center = $this->center;
        assert($center instanceof Center);

        return [
            'id' => $this->id,
            'code' => $this->code,
            'title' => $this->title,
            'status' => $this->status,
            'incident_date' => $this->incident_date->format('Y-m-d'),
            'center' => ['id' => $center->id, 'name' => $center->nombre_centro],
            'created_by' => IncidentResource::person($this->creator),
            'comments_count' => (int) $this->comments_count,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
```

- [ ] **Step 7: Controladores y rutas**

Crear `api/app/Http/Controllers/Incidents/IncidentController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\StoreIncidentRequest;
use App\Http\Requests\Incidents\UpdateIncidentRequest;
use App\Http\Resources\IncidentListResource;
use App\Http\Resources\IncidentResource;
use App\Models\Incident;
use App\Models\User;
use App\Services\Incidents\IncidentService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class IncidentController extends Controller
{
    public function __construct(private readonly IncidentService $incidents) {}

    /**
     * Listado de incidencias visibles (hito 6B, §4.1). Los filtros solo estrechan lo visible.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $search = ListQuery::stringParam($request, 'search');

        $query = Incident::query()->visibleTo($actor)
            ->with(['center', 'creator'])
            ->withCount('comments')
            ->when($search !== null, fn (Builder $q) => $q->where(fn (Builder $match) => $match
                ->where('code', 'like', ListQuery::like((string) $search))
                ->orWhere('title', 'like', ListQuery::like((string) $search))));

        $status = ListQuery::filter($request, 'status');

        if ($status !== null) {
            $query->where('status', $status);
        }

        // Ids solo si son enteros; cualquier otro valor se ignora.
        $centerId = ListQuery::filter($request, 'center_id');

        if ($centerId !== null && ctype_digit($centerId)) {
            $query->where('center_id', (int) $centerId);
        }

        $pharmacyId = ListQuery::filter($request, 'pharmacy_id');

        if ($pharmacyId !== null && ctype_digit($pharmacyId)) {
            $query->whereIn('center_id', DB::table('center_pharmacy')->where('pharmacy_id', (int) $pharmacyId)->select('center_id'));
        }

        $from = self::day(ListQuery::filter($request, 'from'));
        $to = self::day(ListQuery::filter($request, 'to'));

        if ($from !== null) {
            $query->where('incident_date', '>=', $from);
        }

        if ($to !== null) {
            $query->where('incident_date', '<=', $to);
        }

        if (ListQuery::filter($request, 'mine') === 'true') {
            $query->where('created_by', $actor->id);
        }

        ListQuery::applySort($query, $request, ['incident_date', 'created_at', 'code', 'status'], '-incident_date');
        $query->orderByDesc('id');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), IncidentListResource::class);
    }

    public function store(StoreIncidentRequest $request): JsonResponse
    {
        $incident = $this->incidents->create($request->incidentAttributes(), $request->uploads(), $this->actor($request));

        return IncidentResource::detail($incident)->response()->setStatusCode(201);
    }

    public function show(Incident $incident): IncidentResource
    {
        return IncidentResource::detail($incident);
    }

    public function update(UpdateIncidentRequest $request, Incident $incident): IncidentResource
    {
        return IncidentResource::detail($this->incidents->update($incident, $request->incidentAttributes(), $this->actor($request)));
    }

    public function destroy(Incident $incident): Response
    {
        $this->incidents->delete($incident);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }

    /**
     * YYYY-MM-DD válido, o null (el filtro se ignora).
     */
    private static function day(?string $value): ?string
    {
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $value;
    }
}
```

Crear `api/app/Http/Controllers/Incidents/MentionCandidatesController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\MentionCandidatesRequest;
use App\Http\Resources\IncidentResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Incidents\IncidentAudience;
use Illuminate\Http\JsonResponse;

/**
 * Candidatos a mención del editor (hito 6B, §4.1): {id, name}, sin emails, así que no exige users.view.
 */
class MentionCandidatesController extends Controller
{
    public function __invoke(MentionCandidatesRequest $request, IncidentAudience $audience): JsonResponse
    {
        $center = Center::query()->findOrFail($request->centerId());
        $users = $audience->mentionCandidates($center, $request->search());

        return response()->json(['data' => $users->map(fn (User $user): ?array => IncidentResource::person($user))->values()->all()]);
    }
}
```

En `api/routes/api.php`, añadir los `use`:

```php
use App\Http\Controllers\Incidents\IncidentController;
use App\Http\Controllers\Incidents\MentionCandidatesController;
use App\Models\Incident;
```

y, dentro del grupo `['auth:sanctum', 'tenant']`, justo después de la línea `Route::get('/shipments/{shipment}/pdf', …)`:

```php
    Route::get('/incidents', [IncidentController::class, 'index'])->can('viewAny', Incident::class);
    Route::get('/incidents/mention-candidates', MentionCandidatesController::class)->can('viewAny', Incident::class);
    Route::post('/incidents', [IncidentController::class, 'store'])->can('create', Incident::class);
    Route::get('/incidents/{incident}', [IncidentController::class, 'show'])->can('view', 'incident');
    Route::put('/incidents/{incident}', [IncidentController::class, 'update'])->can('update', 'incident');
    Route::delete('/incidents/{incident}', [IncidentController::class, 'destroy'])->can('delete', 'incident');
```

- [ ] **Step 8: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Incidents tests/Feature/Security/RouteAuditTest.php tests/Feature/Files`
Expected: PASS (las rutas nuevas cumplen la auditoría: grupo `tenant`, `can:` y orden de middleware; `FileStorage::store()` sigue igual para farmacias, usuarios, centros y albaranes).

- [ ] **Step 9: Commit**

```bash
git add app/Support/Incidents/IncidentCodes.php app/Services/Incidents app/Services/Files/FileStorage.php app/Services/Files/PendingUpload.php app/Rules/RichText.php app/Http/Requests/Incidents app/Http/Resources/IncidentResource.php app/Http/Resources/IncidentListResource.php app/Http/Controllers/Incidents routes/api.php tests/Feature/Incidents/IncidentsApiTest.php tests/Feature/Files/PendingUploadsTest.php
git commit -m "$(cat <<'MSG'
feat(api): listado, alta, ficha, edición y borrado de incidencias

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 6: Transiciones (en curso, resolver y reabrir)

**Files:**
- Create: `api/app/Services/Incidents/IncidentWorkflow.php`
- Create: `api/app/Http/Requests/Incidents/ResolveIncidentRequest.php`
- Create: `api/app/Http/Controllers/Incidents/IncidentActionController.php`
- Modify: `api/routes/api.php`
- Test: `api/tests/Feature/Incidents/IncidentTransitionsTest.php`

**Interfaces:**
- Consumes: `IncidentStateMachine::{target, ENTRY_TYPES}`, `IncidentRules::{html, messages, NOTES_REQUIRED}`, `IncidentHtml::{sanitizeNotes, isBlank}`, `IncidentResource::detail`, `IncidentPolicy::{start, resolve, reopen}`.
- Produces: `IncidentWorkflow::start(Incident $incident, User $actor): Incident`, `resolve(Incident $incident, User $actor, string $notes): Incident` (`LogicException` si `$notes` está en blanco), `reopen(Incident $incident, User $actor): Incident`; rutas `POST /incidents/{incident}/start|resolve|reopen` (200 con la ficha).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Incidents/IncidentTransitionsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\Incident;
use App\Services\Incidents\IncidentWorkflow;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

it('en curso, resolver y reabrir dejan su entrada en la línea de tiempo y conservan las notas anteriores', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/start")->assertOk()
        ->assertJsonPath('data.status', 'in_progress')
        ->assertJsonPath('data.abilities.start', false);

    $this->travel(1)->hours();
    $resolved = $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Cambiado el <em>termostato</em>.<script>x</script></p>'])
        ->assertOk()->json('data');

    expect($resolved['status'])->toBe('resolved')
        ->and($resolved['resolution_notes'])->toBe('<p>Cambiado el <em>termostato</em>.</p>')
        ->and($resolved['resolved_at'])->toBe('2026-10-12T11:00:00+00:00')
        ->and($resolved['resolved_by'])->toBe(['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'])
        ->and($resolved['abilities'])->toBe(['update' => false, 'start' => false, 'resolve' => false, 'reopen' => true, 'comment' => false, 'delete' => false]);

    $reopened = $this->postJson("/api/incidents/{$incident->id}/reopen")->assertOk()->json('data');
    expect($reopened['status'])->toBe('open')
        ->and($reopened['resolution_notes'])->toBeNull()
        ->and($reopened['resolved_at'])->toBeNull()
        ->and($reopened['resolved_by'])->toBeNull();

    $final = $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Segunda vez</p>'])->assertOk()->json('data');

    $entries = collect($final['timeline'])->map(fn (array $e): array => [$e['type'], $e['status_from'], $e['status_to'], $e['body'], $e['author']['name']])->all();
    expect($entries)->toBe([
        ['status_changed', 'open', 'in_progress', null, 'Luis Gil'],
        ['resolved', 'in_progress', 'resolved', '<p>Cambiado el <em>termostato</em>.</p>', 'Luis Gil'],
        ['reopened', 'resolved', 'open', null, 'Luis Gil'],
        ['resolved', 'open', 'resolved', '<p>Segunda vez</p>', 'Luis Gil'],
    ])
        ->and($final['resolution_notes'])->toBe('<p>Segunda vez</p>')
        ->and(collect($final['timeline'])->pluck('attachments')->flatten()->all())->toBe([])
        ->and(collect($final['timeline'])->pluck('can_edit')->unique()->all())->toBe([false])
        ->and((int) DB::table('incidents')->where('id', $incident->id)->value('updated_by'))->toBe($s['pharmacist']->id);
});

it('una transición no válida responde 422 INVALID_TRANSITION y no deja entrada', function (string $status, string $action, string $message) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['status' => $status]);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/{$action}", ['resolution_notes' => '<p>Notas</p>'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'INVALID_TRANSITION')
        ->assertJsonPath('message', $message);

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe($status);
})->with([
    'en curso → en curso' => ['in_progress', 'start', 'No se puede pasar a «En curso» una incidencia en estado «En curso».'],
    'resuelta → en curso' => ['resolved', 'start', 'No se puede pasar a «En curso» una incidencia en estado «Resuelta».'],
    'resolver una resuelta' => ['resolved', 'resolve', 'No se puede resolver una incidencia en estado «Resuelta».'],
    'reabrir una abierta' => ['open', 'reopen', 'No se puede reabrir una incidencia en estado «Abierta».'],
]);

it('resolver exige notas que no queden vacías tras sanear', function (?string $notes) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => $notes])
        ->assertStatus(422)
        ->assertJsonPath('errors.resolution_notes.0', 'Escribe las notas de resolución.');
})->with([null, '', '<p>&nbsp;</p>', '<script>alert(1)</script>']);

it('las notas no admiten menciones: la marca queda como texto y no se guarda ninguna mención', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['pharmacist']);
    $mark = "<span data-type=\"mention\" data-id=\"{$s['owner']->id}\" data-label=\"Olga Pérez\">@Olga Pérez</span>";

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => "<p>Avisada {$mark}</p>"])
        ->assertOk()
        ->assertJsonPath('data.resolution_notes', '<p>Avisada &#64;Olga Pérez</p>');

    expect(DB::table('incident_mentions')->count())->toBe(0);
});

it('IncidentWorkflow::resolve no acepta notas en blanco aunque se salte la validación', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);

    expect(fn () => inTenant($s['tenant'], fn () => app(IncidentWorkflow::class)->resolve($incident, $s['pharmacist'], '<p> </p>')))
        ->toThrow(LogicException::class);
    expect(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe(Incident::STATUS_OPEN);
});

it('quien la creó puede pasarla a en curso y resolverla, pero no reabrirla; otra técnica, nada', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);

    Sanctum::actingAs($marta);
    $this->postJson("/api/incidents/{$incident->id}/start")->assertForbidden();
    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>x</p>'])->assertForbidden();

    Sanctum::actingAs($s['technician']);
    $this->postJson("/api/incidents/{$incident->id}/start")->assertOk();
    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Arreglado</p>'])->assertOk();
    $this->postJson("/api/incidents/{$incident->id}/reopen")->assertForbidden();

    Sanctum::actingAs($s['outsider']);
    $this->postJson("/api/incidents/{$incident->id}/reopen")->assertNotFound();
});

it('aísla las transiciones entre clientes', function () {
    $victim = incidentScenario();
    $incident = makeIncident($victim['tenant'], $victim['center'], $victim['technician']);

    assertTenantIsolation($this, incidentScenario()['owner'], $incident->id, [
        'post' => ['/api/incidents/{id}/start', '/api/incidents/{id}/resolve', '/api/incidents/{id}/reopen'],
    ]);

    expect(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe(Incident::STATUS_OPEN);
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentTransitionsTest.php`
Expected: FAIL (404: las rutas no existen).

- [ ] **Step 3: Servicio**

Crear `api/app/Services/Incidents/IncidentWorkflow.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Incident;
use App\Models\User;
use App\Support\Incidents\IncidentHtml;
use App\Support\Incidents\IncidentStateMachine;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Cambios de estado de una incidencia (hito 6B, §3.3). Cada uno vuelve a leer la fila con lockForUpdate dentro de la
 * transacción, revalida el estado con IncidentStateMachine y deja su entrada en la línea de tiempo.
 */
final class IncidentWorkflow
{
    public function start(Incident $incident, User $actor): Incident
    {
        return $this->transition($incident, 'start', $actor, null);
    }

    /**
     * Rellena resolution_notes, resolved_at y resolved_by; la entrada `resolved` guarda también las notas. $notes llega
     * ya saneado (IncidentHtml::sanitizeNotes); unas notas en blanco son un error de programación (la validación las
     * rechaza antes con 422).
     */
    public function resolve(Incident $incident, User $actor, string $notes): Incident
    {
        if (IncidentHtml::isBlank($notes)) {
            throw new LogicException('Resolver una incidencia exige notas de resolución.');
        }

        return $this->transition($incident, 'resolve', $actor, $notes);
    }

    /**
     * Vacía la resolución vigente; las notas anteriores siguen en su entrada `resolved`.
     */
    public function reopen(Incident $incident, User $actor): Incident
    {
        return $this->transition($incident, 'reopen', $actor, null);
    }

    private function transition(Incident $incident, string $action, User $actor, ?string $notes): Incident
    {
        return DB::transaction(function () use ($incident, $action, $actor, $notes): Incident {
            $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            $to = IncidentStateMachine::target($action, $from);

            $resolution = match ($action) {
                'resolve' => ['resolution_notes' => $notes, 'resolved_at' => now(), 'resolved_by' => $actor->id],
                'reopen' => ['resolution_notes' => null, 'resolved_at' => null, 'resolved_by' => null],
                default => [],
            };

            $locked->forceFill([...$resolution, 'status' => $to, 'updated_by' => $actor->id])->save();

            $locked->timeline()->create([
                'user_id' => $actor->id,
                'type' => IncidentStateMachine::ENTRY_TYPES[$action],
                'body' => $action === 'resolve' ? $notes : null,
                'status_from' => $from,
                'status_to' => $to,
            ]);

            return $locked;
        });
    }
}
```

- [ ] **Step 4: FormRequest, controlador y rutas**

Crear `api/app/Http/Requests/Incidents/ResolveIncidentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Support\Incidents\IncidentHtml;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /incidents/{id}/resolve: notas de resolución obligatorias (HTML saneado; vacío tras sanear = vacío).
 */
class ResolveIncidentRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['resolution_notes' => IncidentRules::html(IncidentRules::NOTES_REQUIRED)];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    /**
     * Las notas no admiten menciones: se sanean sin la marca de mención (queda como texto).
     */
    public function notes(): string
    {
        return IncidentHtml::sanitizeNotes((string) $this->validated('resolution_notes'));
    }
}
```

Crear `api/app/Http/Controllers/Incidents/IncidentActionController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\ResolveIncidentRequest;
use App\Http\Resources\IncidentResource;
use App\Models\Incident;
use App\Models\User;
use App\Services\Incidents\IncidentWorkflow;
use Illuminate\Http\Request;

/**
 * Cambios de estado. Cada uno responde 200 con la ficha actualizada.
 */
class IncidentActionController extends Controller
{
    public function __construct(private readonly IncidentWorkflow $workflow) {}

    public function start(Request $request, Incident $incident): IncidentResource
    {
        return IncidentResource::detail($this->workflow->start($incident, $this->actor($request)));
    }

    public function resolve(ResolveIncidentRequest $request, Incident $incident): IncidentResource
    {
        return IncidentResource::detail($this->workflow->resolve($incident, $this->actor($request), $request->notes()));
    }

    public function reopen(Request $request, Incident $incident): IncidentResource
    {
        return IncidentResource::detail($this->workflow->reopen($incident, $this->actor($request)));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

En `api/routes/api.php`, añadir `use App\Http\Controllers\Incidents\IncidentActionController;` y, tras la ruta `Route::delete('/incidents/{incident}', …)`:

```php
    Route::post('/incidents/{incident}/start', [IncidentActionController::class, 'start'])->can('start', 'incident');
    Route::post('/incidents/{incident}/resolve', [IncidentActionController::class, 'resolve'])->can('resolve', 'incident');
    Route::post('/incidents/{incident}/reopen', [IncidentActionController::class, 'reopen'])->can('reopen', 'incident');
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Incidents tests/Feature/Security/RouteAuditTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Incidents/IncidentWorkflow.php app/Http/Requests/Incidents/ResolveIncidentRequest.php app/Http/Controllers/Incidents/IncidentActionController.php routes/api.php tests/Feature/Incidents/IncidentTransitionsTest.php
git commit -m "$(cat <<'MSG'
feat(api): pasar a en curso, resolver y reabrir incidencias

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 7: Comentarios (alta con adjuntos, edición y borrado)

**Files:**
- Create: `api/app/Services/Incidents/IncidentComments.php`
- Create: `api/app/Http/Requests/Incidents/StoreIncidentCommentRequest.php`, `api/app/Http/Requests/Incidents/UpdateIncidentCommentRequest.php`
- Create: `api/app/Http/Controllers/Incidents/IncidentCommentController.php`
- Modify: `api/routes/api.php`
- Test: `api/tests/Feature/Incidents/IncidentCommentsTest.php`

**Interfaces:**
- Consumes: `IncidentMentions::sync`, `IncidentAttachments::{upload, attach, discardPending, discardAfterCommit}`, `IncidentAbilities::commentDenial`, `IncidentStateMachine::assertNotResolved`, `IncidentRules::{html, attachments, messages, uploads, BODY_REQUIRED}`, `IncidentPolicy::{comment, updateComment, deleteComment}`, `Incident::comments()`.
- Produces: `IncidentComments::add(Incident $incident, string $body, list<UploadedFile> $uploads, User $actor): Incident`, `edit(Incident $incident, IncidentComment $comment, string $body, User $actor): Incident`, `delete(Incident $incident, IncidentComment $comment, User $actor): void` (editar y borrar revalidan visibilidad, autoría y ventana con las filas bloqueadas); rutas `POST /incidents/{incident}/comments` (201 con la ficha), `PUT /incidents/{incident}/comments/{comment}` (200 con la ficha), `DELETE /incidents/{incident}/comments/{comment}` (204), con `scopeBindings()`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Incidents/IncidentCommentsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Services\Files\FileStorage;
use App\Services\Incidents\IncidentComments;
use App\Support\Permissions\BaseRole;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

it('comenta con un adjunto y responde 201 con la ficha y la entrada del contrato', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['pharmacist']);

    $response = $this->post("/api/incidents/{$incident->id}/comments", [
        'body' => '<p>Voy para allá<img src="x" onerror="alert(1)"></p>',
        'attachments' => [pdfUpload('presupuesto.pdf')],
    ], ['Accept' => 'application/json'])->assertCreated();

    $file = inTenant($s['tenant'], fn () => File::query()->sole());
    $entry = $response->json('data.timeline.0');

    expect($entry)->toBe([
        'id' => $entry['id'],
        'type' => 'comment',
        'author' => ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'],
        'body' => '<p>Voy para allá</p>',
        'status_from' => null,
        'status_to' => null,
        'edited_at' => null,
        'created_at' => '2026-10-12T10:00:00+00:00',
        'attachments' => [[
            'id' => $file->id,
            'category' => 'attachment',
            'original_name' => 'presupuesto.pdf',
            'mime' => 'application/pdf',
            'size' => $file->size,
            'uploaded_by' => ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'],
            'created_at' => '2026-10-12T10:00:00+00:00',
        ]],
        'can_edit' => true,
        'can_delete' => true,
    ])
        ->and($response->json('data.attachments'))->toBe([])
        ->and($file->fileable_type)->toBe(IncidentComment::class)
        ->and($file->fileable_id)->toBe($entry['id'])
        ->and($file->path)->toMatch('#^tenants/'.$s['tenant']->id.'/incidents/[0-9a-f-]{36}\.pdf$#')
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue()
        ->and((string) DB::table('incident_comments')->value('body'))->not->toContain('Voy para allá');
});

it('valida el comentario: obligatorio, no vacío tras sanear y hasta 10 adjuntos por su contenido', function (array $body, string $field) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['technician']);

    $this->post("/api/incidents/{$incident->id}/comments", $body, ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors($field);

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
})->with([
    'sin texto' => [['body' => ''], 'body'],
    'vacío tras sanear' => [['body' => '<p><br></p><style>p{}</style>'], 'body'],
    'once adjuntos' => [fn (): array => ['body' => '<p>x</p>', 'attachments' => array_map(fn (int $n): UploadedFile => pdfUpload("a{$n}.pdf"), range(1, 11))], 'attachments'],
    'tipo por contenido' => [fn (): array => ['body' => '<p>x</p>', 'attachments' => [uploadWithContent('foto.png', 'no soy un png')]], 'attachments.0'],
]);

it('una mención no válida en el comentario deshace todo y borra el adjunto ya escrito', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['technician']);

    $this->post("/api/incidents/{$incident->id}/comments", [
        'body' => "<p><span data-type=\"mention\" data-id=\"{$s['outsider']->id}\" data-label=\"Eva\">@Eva</span></p>",
        'attachments' => [pdfUpload()],
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.body.0', 'No puedes mencionar a este usuario');

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->allFiles())->toBe([]);
});

it('comentar exige incidents.comment y la incidencia sin resolver', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $reader = makeTenantUser($s['tenant'], ['incidents.view', 'pharmacies.access_all']);

    Sanctum::actingAs($reader);
    $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>x</p>'])->assertForbidden();

    Sanctum::actingAs($s['outsider']);
    $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>x</p>'])->assertNotFound();

    inTenant($s['tenant'], fn () => $incident->forceFill(['status' => Incident::STATUS_RESOLVED])->save());
    Sanctum::actingAs($s['technician']);
    $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>x</p>'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('el autor edita su comentario durante 15 minutos (edited_at y menciones); después, 403 con el motivo', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician'], '<p>Primera versión</p>');
    $url = "/api/incidents/{$incident->id}/comments/{$comment->id}";
    $mark = "<span data-type=\"mention\" data-id=\"{$s['pharmacist']->id}\" data-label=\"Luis Gil\">@Luis Gil</span>";
    Sanctum::actingAs($s['technician']);

    $this->travelTo(Carbon::parse('2026-10-12 10:14:59', 'UTC'));
    $entry = collect($this->putJson($url, ['body' => "<p>Corregido {$mark}</p>"])->assertOk()->json('data.timeline'))->firstWhere('id', $comment->id);

    expect($entry['body'])->toBe('<p>Corregido <span data-type="mention" data-id="'.$s['pharmacist']->id.'" data-label="Luis Gil">&#64;Luis Gil</span></p>')
        ->and($entry['edited_at'])->toBe('2026-10-12T10:14:59+00:00')
        ->and($entry['created_at'])->toBe('2026-10-12T10:00:00+00:00')
        ->and(inTenant($s['tenant'], fn () => IncidentMention::query()->where('incident_comment_id', $comment->id)->pluck('user_id')->all()))->toBe([$s['pharmacist']->id]);

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));
    $this->putJson($url, ['body' => '<p>Tarde</p>'])
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.');
    $this->deleteJson($url)->assertForbidden();

    Sanctum::actingAs($s['pharmacist']);
    $this->putJson($url, ['body' => '<p>Corregido por Luis</p>'])->assertOk();
});

it('otra técnica no edita ni borra un comentario ajeno', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);
    Sanctum::actingAs($marta);

    $this->putJson("/api/incidents/{$incident->id}/comments/{$comment->id}", ['body' => '<p>x</p>'])
        ->assertForbidden()->assertJsonPath('message', 'Solo quien escribió el comentario puede editarlo o borrarlo.');
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$comment->id}")->assertForbidden();
});

it('borra el comentario con sus menciones y adjuntos (el fichero, tras el commit)', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $file = inTenant($s['tenant'], function () use ($s, $incident, $comment): File {
        IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => $comment->id, 'user_id' => $s['pharmacist']->id]);

        return app(FileStorage::class)->store($comment, pdfUpload(), File::CATEGORY_ATTACHMENT, $s['technician']);
    });
    Sanctum::actingAs($s['technician']);

    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$comment->id}")->assertNoContent();

    expect(DB::table('incident_comments')->count())->toBe(0)
        ->and(DB::table('incident_mentions')->count())->toBe(0)
        ->and(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->exists($file->path))->toBeFalse();
});

it('si la transacción del borrado de un comentario se deshace, el comentario y su fichero siguen', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $file = inTenant($s['tenant'], fn (): File => app(FileStorage::class)->store($comment, pdfUpload(), File::CATEGORY_ATTACHMENT, $s['technician']));

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($incident, $comment, $s): void {
        app(IncidentComments::class)->delete($incident, $comment, $s['technician']);

        throw new RuntimeException('Fallo posterior al borrado');
    })))->toThrow(RuntimeException::class);

    expect(DB::table('incident_comments')->count())->toBe(1)
        ->and(DB::table('files')->count())->toBe(1)
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue();
});

it('el servicio revalida con la fila bloqueada la ventana, la autoría y la visibilidad', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $comments = app(IncidentComments::class);

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));

    expect(fn () => inTenant($s['tenant'], fn () => $comments->edit($incident, $comment, '<p>Tarde</p>', $s['technician'])))
        ->toThrow(ApiException::class, 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.')
        ->and(fn () => inTenant($s['tenant'], fn () => $comments->delete($incident, $comment, $s['technician'])))
        ->toThrow(ApiException::class)
        ->and(fn () => inTenant($s['tenant'], fn () => $comments->delete($incident, $comment, $s['outsider'])))
        ->toThrow(ModelNotFoundException::class);

    expect(DB::table('incident_comments')->count())->toBe(1);
});

it('no se editan ni borran entradas de estado, comentarios de otra incidencia ni comentarios de una resuelta', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $other = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $status = makeIncidentComment($incident, $s['pharmacist'], '', ['type' => IncidentComment::TYPE_STATUS_CHANGED, 'body' => null]);
    $foreign = makeIncidentComment($other, $s['pharmacist']);
    $own = makeIncidentComment($incident, $s['pharmacist']);
    Sanctum::actingAs($s['pharmacist']);

    $this->putJson("/api/incidents/{$incident->id}/comments/{$status->id}", ['body' => '<p>x</p>'])->assertNotFound();
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$status->id}")->assertNotFound();
    $this->putJson("/api/incidents/{$incident->id}/comments/{$foreign->id}", ['body' => '<p>x</p>'])->assertNotFound();
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$foreign->id}")->assertNotFound();

    inTenant($s['tenant'], fn () => $incident->forceFill(['status' => Incident::STATUS_RESOLVED])->save());
    $this->putJson("/api/incidents/{$incident->id}/comments/{$own->id}", ['body' => '<p>x</p>'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$own->id}")
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('can_edit y can_delete dependen de quien consulta y del reloj', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    makeIncidentComment($incident, $s['technician']);
    $flags = function () use ($incident): array {
        $entry = $this->getJson("/api/incidents/{$incident->id}")->assertOk()->json('data.timeline.0');

        return [$entry['can_edit'], $entry['can_delete']];
    };

    Sanctum::actingAs($s['technician']);
    expect($flags())->toBe([true, true]);

    $this->travelTo(Carbon::parse('2026-10-12 10:20:00', 'UTC'));
    expect($flags())->toBe([false, false]);

    Sanctum::actingAs($s['pharmacist']);
    expect($flags())->toBe([true, true]);
});

it('aísla los comentarios entre clientes', function () {
    $victim = incidentScenario();
    $incident = makeIncident($victim['tenant'], $victim['center'], $victim['technician']);
    $comment = makeIncidentComment($incident, $victim['technician']);

    assertTenantIsolation($this, incidentScenario()['owner'], $incident->id, [
        'post' => ['/api/incidents/{id}/comments'],
    ]);

    $this->putJson("/api/incidents/{$incident->id}/comments/{$comment->id}", ['body' => '<p>x</p>'])->assertNotFound();
    $this->deleteJson("/api/incidents/{$incident->id}/comments/{$comment->id}")->assertNotFound();
    expect(DB::table('incident_comments')->count())->toBe(1);
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentCommentsTest.php`
Expected: FAIL (404/405: las rutas no existen).

- [ ] **Step 3: Servicio**

Crear `api/app/Services/Incidents/IncidentComments.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Exceptions\ApiException;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Support\Incidents\IncidentAbilities;
use App\Support\Incidents\IncidentStateMachine;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Comentarios de una incidencia (hito 6B, §4.1). Cada acción bloquea la incidencia (lockForUpdate) y exige que no esté
 * resuelta. Editar y borrar revalidan con las filas bloqueadas lo que la Policy comprobó antes (visibilidad, autoría y
 * ventana de 15 minutos): pudo cambiar mientras se esperaba el bloqueo.
 */
final class IncidentComments
{
    public function __construct(
        private readonly IncidentMentions $mentions,
        private readonly IncidentAttachments $attachments,
    ) {}

    /**
     * Ficheros al disco → transacción (entrada → filas de adjuntos → menciones). Si algo falla, se deshace todo y se
     * borran los ficheros subidos.
     *
     * @param  list<UploadedFile>  $uploads
     */
    public function add(Incident $incident, string $body, array $uploads, User $actor): Incident
    {
        $pending = $this->attachments->upload($uploads);

        try {
            return DB::transaction(function () use ($incident, $body, $pending, $actor): Incident {
                $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
                IncidentStateMachine::assertNotResolved($locked->status);

                $comment = $locked->timeline()->create([
                    'user_id' => $actor->id,
                    'type' => IncidentComment::TYPE_COMMENT,
                    'body' => $body,
                ]);

                $this->attachments->attach($comment, $pending, $actor);
                $this->mentions->sync($locked, $comment, $body, 'body');

                return $locked;
            });
        } catch (Throwable $e) {
            $this->attachments->discardPending($pending);

            throw $e;
        }
    }

    public function edit(Incident $incident, IncidentComment $comment, string $body, User $actor): Incident
    {
        return DB::transaction(function () use ($incident, $comment, $body, $actor): Incident {
            [$locked, $row] = $this->lockComment($incident, $comment, $actor);

            $row->forceFill(['body' => $body, 'edited_at' => now()])->save();
            $this->mentions->sync($locked, $row, $body, 'body');

            return $locked;
        });
    }

    /**
     * Las menciones del comentario caen en cascada; sus adjuntos se borran aquí y sus ficheros, después del commit.
     */
    public function delete(Incident $incident, IncidentComment $comment, User $actor): void
    {
        DB::transaction(function () use ($incident, $comment, $actor): void {
            [, $row] = $this->lockComment($incident, $comment, $actor);
            $files = $row->files()->get();

            $row->delete();
            File::query()->whereKey($files->modelKeys())->delete();
            IncidentAttachments::discardAfterCommit($files);
        });
    }

    /**
     * Incidencia y comentario bloqueados y revalidados: visible para $actor (si no, 404), $actor puede todavía editar o
     * borrar el comentario (si no, 403 con el motivo de IncidentAbilities) y la incidencia sin resolver (si no, 422).
     *
     * @return array{0: Incident, 1: IncidentComment}
     */
    private function lockComment(Incident $incident, IncidentComment $comment, User $actor): array
    {
        $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isVisibleTo($actor)) {
            throw (new ModelNotFoundException)->setModel(Incident::class, [$incident->id]);
        }

        $row = $locked->comments()->whereKey($comment->id)->lockForUpdate()->firstOrFail();
        $denial = IncidentAbilities::commentDenial($actor, $row);

        if ($denial !== null) {
            throw ApiException::forbidden($denial);
        }

        IncidentStateMachine::assertNotResolved($locked->status);

        return [$locked, $row];
    }
}
```

- [ ] **Step 4: FormRequests, controlador y rutas**

Crear `api/app/Http/Requests/Incidents/StoreIncidentCommentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Support\Incidents\IncidentHtml;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /incidents/{id}/comments (multipart): body (HTML) y attachments[] (hasta 10).
 */
class StoreIncidentCommentRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['body' => IncidentRules::html(IncidentRules::BODY_REQUIRED), ...IncidentRules::attachments(required: false)];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    public function body(): string
    {
        return IncidentHtml::sanitize((string) $this->validated('body'));
    }

    /**
     * @return list<UploadedFile>
     */
    public function uploads(): array
    {
        return IncidentRules::uploads($this);
    }
}
```

Crear `api/app/Http/Requests/Incidents/UpdateIncidentCommentRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Support\Incidents\IncidentHtml;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /incidents/{id}/comments/{comment}: body (HTML).
 */
class UpdateIncidentCommentRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['body' => IncidentRules::html(IncidentRules::BODY_REQUIRED)];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    public function body(): string
    {
        return IncidentHtml::sanitize((string) $this->validated('body'));
    }
}
```

Crear `api/app/Http/Controllers/Incidents/IncidentCommentController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\StoreIncidentCommentRequest;
use App\Http\Requests\Incidents\UpdateIncidentCommentRequest;
use App\Http\Resources\IncidentResource;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Services\Incidents\IncidentComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class IncidentCommentController extends Controller
{
    public function __construct(private readonly IncidentComments $comments) {}

    public function store(StoreIncidentCommentRequest $request, Incident $incident): JsonResponse
    {
        $updated = $this->comments->add($incident, $request->body(), $request->uploads(), $this->actor($request));

        return IncidentResource::detail($updated)->response()->setStatusCode(201);
    }

    public function update(UpdateIncidentCommentRequest $request, Incident $incident, IncidentComment $comment): IncidentResource
    {
        return IncidentResource::detail($this->comments->edit($incident, $comment, $request->body(), $this->actor($request)));
    }

    public function destroy(Request $request, Incident $incident, IncidentComment $comment): Response
    {
        $this->comments->delete($incident, $comment, $this->actor($request));

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
```

En `api/routes/api.php`, añadir `use App\Http\Controllers\Incidents\IncidentCommentController;` y, tras la ruta `…/reopen`:

```php
    Route::post('/incidents/{incident}/comments', [IncidentCommentController::class, 'store'])->can('comment', 'incident');
    // scopeBindings: el comentario se busca en $incident->comments() (de esa incidencia y de tipo comment; si no, 404).
    Route::put('/incidents/{incident}/comments/{comment}', [IncidentCommentController::class, 'update'])
        ->scopeBindings()->can('updateComment', ['incident', 'comment']);
    Route::delete('/incidents/{incident}/comments/{comment}', [IncidentCommentController::class, 'destroy'])
        ->scopeBindings()->can('deleteComment', ['incident', 'comment']);
```

- [ ] **Step 5: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Incidents tests/Feature/Security/RouteAuditTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Incidents/IncidentComments.php app/Http/Requests/Incidents/StoreIncidentCommentRequest.php app/Http/Requests/Incidents/UpdateIncidentCommentRequest.php app/Http/Controllers/Incidents/IncidentCommentController.php routes/api.php tests/Feature/Incidents/IncidentCommentsTest.php
git commit -m "$(cat <<'MSG'
feat(api): comentarios de incidencias con adjuntos y ventana de edición

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 8: Adjuntos (añadir, descargar y borrar)

**Files:**
- Modify: `api/app/Services/Incidents/IncidentAttachments.php` (`add()` y `delete()`)
- Create: `api/app/Http/Requests/Incidents/StoreIncidentAttachmentsRequest.php`
- Create: `api/app/Http/Controllers/Incidents/IncidentAttachmentController.php`
- Modify: `api/app/Policies/FilePolicy.php`
- Modify: `api/app/Http/Controllers/Files/FileController.php`
- Modify: `api/routes/api.php`
- Test: `api/tests/Feature/Incidents/IncidentAttachmentsTest.php`

**Interfaces:**
- Consumes: `IncidentAttachments::{upload, attach, discardPending, assertRoom, discardAfterCommit, MAX, FULL}`, `IncidentAbilities::{mayEdit, commentDenial}`, `IncidentPolicy::{view, update, addAttachments, updateComment}`, `IncidentRules::{attachments, messages, uploads}`, `FileStorage::temporaryUrl()`.
- Produces: `IncidentAttachments::owns(File $file): bool` (por `fileable_type`), `IncidentAttachments::add(Incident $incident, list<UploadedFile> $uploads, User $actor): Incident` y `IncidentAttachments::delete(File $file, User $actor): void` (revalida visibilidad, reglas y estado con la incidencia bloqueada); ruta `POST /incidents/{incident}/attachments` (200 con la ficha); `GET /files/{id}/url` y `DELETE /files/{id}` funcionan con adjuntos de incidencias y comentarios.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `api/tests/Feature/Incidents/IncidentAttachmentsTest.php`:

```php
<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Services\Files\FileStorage;
use App\Services\Incidents\IncidentAttachments;
use App\Support\Permissions\BaseRole;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

/**
 * @param  array<string, mixed>  $s
 */
function storeIncidentFile(array $s, Incident|IncidentComment $owner, string $name = 'parte.pdf'): File
{
    return inTenant($s['tenant'], fn (): File => app(FileStorage::class)->store($owner, pdfUpload($name), File::CATEGORY_ATTACHMENT, $s['technician']));
}

it('quien puede editarla añade adjuntos hasta el máximo de 10', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    foreach (range(1, 8) as $n) {
        storeIncidentFile($s, $incident, "previo-{$n}.pdf");
    }
    Sanctum::actingAs($s['technician']);
    $url = "/api/incidents/{$incident->id}/attachments";

    $this->post($url, ['attachments' => [pdfUpload('a.pdf'), pdfUpload('b.pdf'), pdfUpload('c.pdf')]], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.attachments.0', IncidentAttachments::FULL);
    expect(DB::table('files')->count())->toBe(8)
        ->and(Storage::disk('files')->allFiles())->toHaveCount(8);

    $this->post($url, ['attachments' => [pdfUpload('a.pdf'), pdfUpload('b.pdf')]], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonCount(10, 'data.attachments')
        ->assertJsonPath('data.attachments.9.original_name', 'b.pdf');
});

// Sin `mixed`: Pest no resuelve los Closure del dataset si el parámetro es mixed, Closure o callable.
it('valida los adjuntos que se añaden: obligatorios, en lista y por su contenido', function (array|UploadedFile|null $attachments, string $field) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    Sanctum::actingAs($s['technician']);

    $this->post("/api/incidents/{$incident->id}/attachments", $attachments === null ? [] : ['attachments' => $attachments], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors($field);

    expect(Storage::disk('files')->allFiles())->toBe([]);
})->with([
    'sin adjuntos' => [null, 'attachments'],
    'un archivo sin []' => [fn (): UploadedFile => pdfUpload(), 'attachments'],
    'contenido que no es del tipo' => [fn (): array => [uploadWithContent('informe.pdf', 'texto plano')], 'attachments.0'],
]);

it('añadir adjuntos exige poder editarla y que no esté resuelta', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $url = "/api/incidents/{$incident->id}/attachments";

    Sanctum::actingAs($s['technician']);
    $this->post($url, ['attachments' => [pdfUpload()]], ['Accept' => 'application/json'])->assertForbidden();

    Sanctum::actingAs($s['outsider']);
    $this->post($url, ['attachments' => [pdfUpload()]], ['Accept' => 'application/json'])->assertNotFound();

    inTenant($s['tenant'], fn () => $incident->forceFill(['status' => Incident::STATUS_RESOLVED])->save());
    Sanctum::actingAs($s['pharmacist']);
    $this->post($url, ['attachments' => [pdfUpload()]], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    expect(Storage::disk('files')->allFiles())->toBe([]);
});

it('los adjuntos de la incidencia y de sus comentarios se descargan con URL firmada si se ve la incidencia', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['pharmacist']);
    $own = storeIncidentFile($s, $incident);
    $onComment = storeIncidentFile($s, $comment);

    Sanctum::actingAs($s['technician']);
    $this->getJson("/api/files/{$own->id}/url")->assertOk()->assertJsonStructure(['data' => ['url', 'expires_at']]);
    $this->getJson("/api/files/{$onComment->id}/url")->assertOk();

    Sanctum::actingAs($s['outsider']);
    $this->getJson("/api/files/{$own->id}/url")->assertNotFound();
    $this->getJson("/api/files/{$onComment->id}/url")->assertNotFound();
});

it('borra un adjunto de la incidencia quien puede editarla, y el fichero sale del disco', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $file = storeIncidentFile($s, $incident);
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);

    Sanctum::actingAs($s['outsider']);
    $this->deleteJson("/api/files/{$file->id}")->assertNotFound();

    Sanctum::actingAs($marta);
    $this->deleteJson("/api/files/{$file->id}")->assertForbidden();

    Sanctum::actingAs($s['technician']);
    $this->deleteJson("/api/files/{$file->id}")->assertNoContent();

    expect(DB::table('files')->count())->toBe(0)
        ->and(Storage::disk('files')->exists($file->path))->toBeFalse();
});

it('no se borran adjuntos de una incidencia resuelta', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['status' => Incident::STATUS_RESOLVED]);
    $file = storeIncidentFile($s, $incident);
    Sanctum::actingAs($s['pharmacist']);

    $this->deleteJson("/api/files/{$file->id}")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    expect(Storage::disk('files')->exists($file->path))->toBeTrue();
});

it('el adjunto de un comentario sigue la regla de editar el comentario', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $first = storeIncidentFile($s, $comment, 'uno.pdf');
    $second = storeIncidentFile($s, $comment, 'dos.pdf');
    Sanctum::actingAs($s['technician']);

    $this->deleteJson("/api/files/{$first->id}")->assertNoContent();

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));
    $this->deleteJson("/api/files/{$second->id}")->assertForbidden()
        ->assertJsonPath('message', 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.');

    Sanctum::actingAs($s['pharmacist']);
    $this->deleteJson("/api/files/{$second->id}")->assertNoContent();
});

it('si la transacción del borrado de un adjunto se deshace, el fichero sigue en el disco', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $file = storeIncidentFile($s, $incident);

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($file, $s): void {
        app(IncidentAttachments::class)->delete($file, $s['technician']);

        throw new RuntimeException('Fallo posterior');
    })))->toThrow(RuntimeException::class);

    expect(DB::table('files')->count())->toBe(1)
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue();
});

it('el borrado de un adjunto revalida con la incidencia bloqueada la ventana del comentario y la visibilidad', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $file = storeIncidentFile($s, $comment);
    $attachments = app(IncidentAttachments::class);

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));

    expect(fn () => inTenant($s['tenant'], fn () => $attachments->delete($file, $s['technician'])))
        ->toThrow(ApiException::class, 'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.')
        ->and(fn () => inTenant($s['tenant'], fn () => $attachments->delete($file, $s['outsider'])))
        ->toThrow(ModelNotFoundException::class);

    expect(DB::table('files')->count())->toBe(1)
        ->and(IncidentAttachments::owns($file))->toBeTrue();
});

it('aísla los adjuntos entre clientes', function () {
    $victim = incidentScenario();
    $incident = makeIncident($victim['tenant'], $victim['center'], $victim['technician']);
    $file = storeIncidentFile($victim, $incident);

    assertTenantIsolation($this, incidentScenario()['owner'], $incident->id, [
        'post' => ['/api/incidents/{id}/attachments'],
    ]);

    $this->getJson("/api/files/{$file->id}/url")->assertNotFound();
    $this->deleteJson("/api/files/{$file->id}")->assertNotFound();
    expect(Storage::disk('files')->exists($file->path))->toBeTrue();
});
```

- [ ] **Step 2: Ejecutar la prueba y comprobar que falla**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentAttachmentsTest.php`
Expected: FAIL (la ruta de adjuntos no existe y `FilePolicy` responde 404 para dueños `Incident`/`IncidentComment`).

- [ ] **Step 3: Servicio**

En `api/app/Services/Incidents/IncidentAttachments.php`, añadir los `use`:

```php
use App\Exceptions\ApiException;
use App\Support\Incidents\IncidentAbilities;
use App\Support\Incidents\IncidentStateMachine;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;
```

y estos tres métodos tras `assertRoom()`:

```php
    /**
     * El archivo es un adjunto de incidencia o de comentario. Decide por fileable_type, sin cargar el dueño.
     */
    public static function owns(File $file): bool
    {
        return in_array($file->fileable_type, [(new Incident)->getMorphClass(), (new IncidentComment)->getMorphClass()], true);
    }

    /**
     * POST /incidents/{id}/attachments: ficheros al disco → transacción (incidencia bloqueada y sin resolver, sin pasar
     * de MAX → filas). Si algo falla, se borran los ficheros subidos.
     *
     * @param  list<UploadedFile>  $uploads
     */
    public function add(Incident $incident, array $uploads, User $actor): Incident
    {
        $pending = $this->upload($uploads);

        try {
            return DB::transaction(function () use ($incident, $pending, $actor): Incident {
                $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
                IncidentStateMachine::assertNotResolved($locked->status);
                $this->assertRoom($locked, count($pending));

                $this->attach($locked, $pending, $actor);
                $locked->forceFill(['updated_by' => $actor->id])->save();

                return $locked;
            });
        } catch (Throwable $e) {
            $this->discardPending($pending);

            throw $e;
        }
    }

    /**
     * DELETE /files/{id} de un adjunto de incidencia o de comentario. FilePolicy autorizó antes; aquí, con la incidencia
     * bloqueada, se revalida: visible para $actor (404), regla de editar la incidencia o el comentario del que cuelga
     * (403 con el motivo) y sin resolver (422). El fichero sale del disco después del commit.
     */
    public function delete(File $file, User $actor): void
    {
        DB::transaction(function () use ($file, $actor): void {
            $comment = match ($file->fileable_type) {
                (new IncidentComment)->getMorphClass() => IncidentComment::query()->findOrFail($file->fileable_id),
                (new Incident)->getMorphClass() => null,
                default => throw new LogicException('El archivo no es un adjunto de incidencia.'),
            };

            $locked = Incident::query()->whereKey($comment?->incident_id ?? $file->fileable_id)->lockForUpdate()->firstOrFail();

            if (! $locked->isVisibleTo($actor)) {
                throw (new ModelNotFoundException)->setModel(Incident::class, [$locked->id]);
            }

            if ($comment === null && ! IncidentAbilities::mayEdit($actor, $locked)) {
                throw ApiException::forbidden();
            }

            $denial = $comment === null ? null : IncidentAbilities::commentDenial($actor, $comment);

            if ($denial !== null) {
                throw ApiException::forbidden($denial);
            }

            IncidentStateMachine::assertNotResolved($locked->status);

            File::query()->whereKey($file->id)->delete();
            self::discardAfterCommit(collect([$file]));
        });
    }
```

- [ ] **Step 4: FormRequest, controlador y ruta**

Crear `api/app/Http/Requests/Incidents/StoreIncidentAttachmentsRequest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /incidents/{id}/attachments (multipart): attachments[] obligatorio; el máximo total lo comprueba
 * IncidentAttachments con la incidencia bloqueada.
 */
class StoreIncidentAttachmentsRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return IncidentRules::attachments(required: true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return IncidentRules::messages();
    }

    /**
     * @return list<UploadedFile>
     */
    public function uploads(): array
    {
        return IncidentRules::uploads($this);
    }
}
```

Crear `api/app/Http/Controllers/Incidents/IncidentAttachmentController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\StoreIncidentAttachmentsRequest;
use App\Http\Resources\IncidentResource;
use App\Models\Incident;
use App\Models\User;
use App\Services\Incidents\IncidentAttachments;

/**
 * Adjuntos añadidos a una incidencia ya creada. Responde 200 con la ficha. La descarga y el borrado van por /files.
 */
class IncidentAttachmentController extends Controller
{
    public function store(StoreIncidentAttachmentsRequest $request, Incident $incident, IncidentAttachments $attachments): IncidentResource
    {
        $actor = $request->user();
        assert($actor instanceof User);

        return IncidentResource::detail($attachments->add($incident, $request->uploads(), $actor));
    }
}
```

En `api/routes/api.php`, añadir `use App\Http\Controllers\Incidents\IncidentAttachmentController;` y, tras las rutas de comentarios:

```php
    Route::post('/incidents/{incident}/attachments', [IncidentAttachmentController::class, 'store'])->can('addAttachments', 'incident');
```

- [ ] **Step 5: `FilePolicy` y `FileController`**

En `api/app/Policies/FilePolicy.php`, añadir `use App\Models\Incident;` y `use App\Models\IncidentComment;`. En `view()`, añadir antes de la primera rama `$owner instanceof User …`:

```php
            // Adjuntos de una incidencia o de sus comentarios: los ve quien ve la incidencia.
            $owner instanceof Incident => $this->ownerAbility($user, 'view', $owner),
            $owner instanceof IncidentComment => $this->incidentCommentAbility($user, 'view', $owner),
```

En `delete()`, añadir antes de la primera rama `$owner instanceof User …`:

```php
            // Regla de editar la incidencia o el comentario del que cuelgan (hito 6B, §3.4). El estado (sin resolver) lo
            // revalida IncidentAttachments::delete con la incidencia bloqueada.
            $owner instanceof Incident => $this->ownerAbility($user, 'update', $owner),
            $owner instanceof IncidentComment => $this->incidentCommentAbility($user, 'updateComment', $owner),
```

Cambiar la firma de `ownerAbility()` a:

```php
    private function ownerAbility(User $user, string $ability, Pharmacy|User|Center|Shipment|Incident $owner): Response
```

y añadir al final de la clase:

```php
    /**
     * Un comentario se autoriza con IncidentPolicy sobre su incidencia: `view` (ver la incidencia) o `updateComment`
     * (autor en 15 minutos o incidents.update).
     */
    private function incidentCommentAbility(User $user, string $ability, IncidentComment $comment): Response
    {
        $incident = $comment->incident;

        if (! $incident instanceof Incident) {
            return Response::denyAsNotFound();
        }

        return $ability === 'view'
            ? Gate::forUser($user)->inspect('view', $incident)
            : Gate::forUser($user)->inspect($ability, [$incident, $comment]);
    }
```

Cambiar el comentario de la clase a: `Un archivo se autoriza con la Policy de su ficha dueña (los adjuntos de un comentario, con la de su incidencia). Si la ficha no existe o está borrada, 404.`

En `api/app/Http/Controllers/Files/FileController.php`, sustituir `destroy()` por:

```php
    /**
     * Los adjuntos de incidencias se borran con la incidencia bloqueada y las reglas revalidadas (IncidentAttachments);
     * el resto, directamente.
     */
    public function destroy(Request $request, File $file, IncidentAttachments $attachments): Response
    {
        if (IncidentAttachments::owns($file)) {
            $actor = $request->user();
            assert($actor instanceof User);
            $attachments->delete($file, $actor);
        } else {
            $this->storage->delete($file);
        }

        return response()->noContent();
    }
```

y añadir los `use`:

```php
use App\Models\User;
use App\Services\Incidents\IncidentAttachments;
use Illuminate\Http\Request;
```

- [ ] **Step 6: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Incidents tests/Feature/Files tests/Feature/Centers/CenterFilesTest.php tests/Feature/Shipments/ShipmentEvidenceTest.php tests/Feature/Security/RouteAuditTest.php`
Expected: PASS (los archivos de farmacias, usuarios, centros y albaranes se autorizan y borran igual que antes).

- [ ] **Step 7: Commit**

```bash
git add app/Services/Incidents/IncidentAttachments.php app/Http/Requests/Incidents/StoreIncidentAttachmentsRequest.php app/Http/Controllers/Incidents/IncidentAttachmentController.php app/Policies/FilePolicy.php app/Http/Controllers/Files/FileController.php routes/api.php tests/Feature/Incidents/IncidentAttachmentsTest.php
git commit -m "$(cat <<'MSG'
feat(api): adjuntos de incidencias y comentarios

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 9: Avisos de incidencias y preferencia «Incidencias»

**Files:**
- Create: `api/app/Notifications/Incidents/IncidentSnapshot.php`, `IncidentNotification.php`, `IncidentCreatedNotification.php`, `IncidentMentionedNotification.php`, `IncidentCommentedNotification.php`, `IncidentStartedNotification.php`, `IncidentResolvedNotification.php`, `IncidentReopenedNotification.php`
- Create: `api/app/Services/Incidents/IncidentNotifier.php`
- Modify: `api/app/Services/Incidents/IncidentService.php`, `IncidentWorkflow.php`, `IncidentComments.php` (llamadas a `notify`)
- Modify: `api/app/Support/Notifications/NotificationPreferences.php`
- Modify: `api/app/Http/Requests/Notifications/UpdateNotificationPreferencesRequest.php`
- Modify: `api/tests/Feature/Notifications/NotificationPreferencesApiTest.php` (se reescribe), `api/tests/Feature/Notifications/NotificationModelTest.php` (tres pruebas)
- Test: `api/tests/Feature/Incidents/IncidentNoticesTest.php`

**Interfaces:**
- Consumes: `BellData::{make, actor}`, `SetTenantContext`, `TenantContext::id()`, `IncidentAudience::{resolvers, canSee}`, `IncidentMentions::sync` (devuelve los ids nuevos), `recordSentNotifications()`.
- Produces:
  - `IncidentNotifier` (constantes `CREATED = 'incident.created'`, `MENTIONED = 'incident.mentioned'`, `COMMENTED = 'incident.commented'`, `STARTED = 'incident.started'`, `RESOLVED = 'incident.resolved'`, `REOPENED = 'incident.reopened'`, `KINDS`): `notify(Incident $incident, string $kind, User $actor, list<int> $mentioned = []): void`.
  - `IncidentNotification::__construct(int $tenantId, IncidentSnapshot $incident, array{id: int, name: string} $actor)`; `kind()`, `title()`, `body()`, `path()`, `url()`, `toDatabase()`, `toMail()`.
  - `IncidentSnapshot(int $id, string $code, string $centerName)`, `IncidentSnapshot::of(Incident): self`, `label(): string`.
  - `NotificationPreferences::INCIDENTS = 'incidents'`; `forUser(User): array{shipments: bool, billing: bool|null, incidents: bool|null}`; `update(User, array{shipments?: bool, billing?: bool, incidents?: bool}): void`.

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `api/tests/Feature/Incidents/IncidentNoticesTest.php`:

```php
<?php

declare(strict_types=1);

use App\Jobs\Middleware\SetTenantContext;
use App\Models\Incident;
use App\Models\IncidentMention;
use App\Models\User;
use App\Notifications\Incidents\IncidentCommentedNotification;
use App\Notifications\Incidents\IncidentCreatedNotification;
use App\Notifications\Incidents\IncidentMentionedNotification;
use App\Notifications\Incidents\IncidentNotification;
use App\Notifications\Incidents\IncidentReopenedNotification;
use App\Notifications\Incidents\IncidentResolvedNotification;
use App\Notifications\Incidents\IncidentStartedNotification;
use App\Services\Incidents\IncidentNotifier;
use App\Services\Incidents\IncidentWorkflow;
use App\Support\Permissions\BaseRole;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC')));

function incidentNoticeMark(User $user): string
{
    $name = trim($user->name.' '.$user->last_name);

    return "<span data-type=\"mention\" data-id=\"{$user->id}\" data-label=\"{$name}\">@{$name}</span>";
}

/**
 * Marta Vidal: técnica asignada a Los Olivos (ve la incidencia, no la resuelve).
 *
 * @param  array<string, mixed>  $s
 */
function noticeColleague(array $s): User
{
    $marta = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Marta', 'last_name' => 'Vidal']);
    $marta->pharmacies()->attach($s['pharmacy']->id);
    $marta->centers()->attach($s['center']->id);

    return $marta;
}

/**
 * @param  array<string, mixed>  $s
 * @return array<string, mixed>
 */
function noticeIncidentBody(array $s, string $description = '<p>No enfría</p>'): array
{
    return ['center_id' => $s['center']->id, 'incident_date' => '2026-10-12', 'title' => 'Nevera', 'description' => $description];
}

it('el alta avisa a quienes ven el centro y pueden resolverla, con su texto y por campana y email', function () {
    Notification::fake();
    $s = incidentScenario();
    $marta = noticeColleague($s);
    Sanctum::actingAs($s['technician']);

    $id = $this->postJson('/api/incidents', noticeIncidentBody($s))->assertCreated()->json('data.id');

    foreach ([$s['pharmacist'], $s['owner']] as $resolver) {
        Notification::assertSentTo($resolver, IncidentCreatedNotification::class, fn (IncidentCreatedNotification $n, array $channels): bool => $channels === ['database', 'mail']
            && $n->toDatabase($resolver) === [
                'kind' => 'incident.created',
                'title' => 'Nueva incidencia',
                'body' => 'INC-2026-0001 · Residencia Los Olivos: abierta por Ana Ruiz',
                'url' => "/incidencias/{$id}",
                'actor' => ['id' => $s['technician']->id, 'name' => 'Ana Ruiz'],
                'subject' => ['type' => 'incident', 'id' => $id],
            ]);
    }
    Notification::assertNotSentTo([$s['technician'], $s['outsider'], $marta], IncidentCreatedNotification::class);
    Notification::assertCount(2);
});

it('una mención en el alta: el mencionado recibe solo incident.mentioned y nadie se avisa a sí mismo', function () {
    Notification::fake();
    $s = incidentScenario();
    $marta = noticeColleague($s);
    Sanctum::actingAs($s['technician']);
    $marks = incidentNoticeMark($s['pharmacist']).incidentNoticeMark($marta).incidentNoticeMark($s['technician']);

    $this->postJson('/api/incidents', noticeIncidentBody($s, "<p>{$marks}</p>"))->assertCreated();

    Notification::assertSentTo($s['pharmacist'], IncidentMentionedNotification::class, fn (IncidentMentionedNotification $n, array $channels): bool => $channels === ['database', 'mail']
        && $n->toDatabase($s['pharmacist'])['title'] === 'Te han mencionado en una incidencia'
        && $n->toDatabase($s['pharmacist'])['body'] === 'Ana Ruiz te ha mencionado en INC-2026-0001 · Residencia Los Olivos');
    Notification::assertSentTo($marta, IncidentMentionedNotification::class);
    Notification::assertNotSentTo($s['pharmacist'], IncidentCreatedNotification::class);
    Notification::assertSentTo($s['owner'], IncidentCreatedNotification::class);
    Notification::assertNothingSentTo($s['technician']);
    Notification::assertCount(3);
});

it('editar la descripción solo avisa a las menciones nuevas', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['description' => '<p>'.incidentNoticeMark($s['pharmacist']).'</p>']);
    inTenant($s['tenant'], fn () => IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => null, 'user_id' => $s['pharmacist']->id]));
    Notification::fake();
    Sanctum::actingAs($s['technician']);

    $this->putJson("/api/incidents/{$incident->id}", [
        'incident_date' => '2026-10-12',
        'title' => 'Nevera',
        'description' => '<p>'.incidentNoticeMark($s['pharmacist']).' '.incidentNoticeMark($marta).'</p>',
    ])->assertOk();

    Notification::assertSentTo($marta, IncidentMentionedNotification::class);
    Notification::assertCount(1);
});

it('un comentario avisa a los participantes solo por campana, y al mencionado solo con la mención', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003']);
    makeIncidentComment($incident, $marta);
    inTenant($s['tenant'], fn () => IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => null, 'user_id' => $s['owner']->id]));
    Notification::fake();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>Mira '.incidentNoticeMark($marta).'</p>'])->assertCreated();

    Notification::assertSentTo($marta, IncidentMentionedNotification::class);
    Notification::assertNotSentTo($marta, IncidentCommentedNotification::class);
    foreach ([$s['technician'], $s['owner']] as $participant) {
        Notification::assertSentTo($participant, IncidentCommentedNotification::class, fn (IncidentCommentedNotification $n, array $channels): bool => $channels === ['database']
            && $n->toDatabase($participant)['title'] === 'Nuevo comentario en una incidencia'
            && $n->toDatabase($participant)['body'] === 'INC-2026-0003 · Residencia Los Olivos: comentario de Luis Gil');
    }
    Notification::assertNothingSentTo($s['pharmacist']);
    Notification::assertCount(3);
});

it('editar un comentario con una mención nueva avisa al nuevo mencionado', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    Notification::fake();
    Sanctum::actingAs($s['technician']);

    $this->putJson("/api/incidents/{$incident->id}/comments/{$comment->id}", ['body' => '<p>'.incidentNoticeMark($marta).'</p>'])->assertOk();

    Notification::assertSentTo($marta, IncidentMentionedNotification::class);
    Notification::assertCount(1);
});

it('pasar a en curso avisa solo a quien la creó, por campana', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003']);
    makeIncidentComment($incident, $marta);
    Notification::fake();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/start")->assertOk();

    Notification::assertSentTo($s['technician'], IncidentStartedNotification::class, fn (IncidentStartedNotification $n, array $channels): bool => $channels === ['database']
        && $n->toDatabase($s['technician'])['title'] === 'Incidencia en curso'
        && $n->toDatabase($s['technician'])['body'] === 'INC-2026-0003 · Residencia Los Olivos: pasada a en curso por Luis Gil');
    Notification::assertCount(1);
});

it('resolver avisa a los participantes por campana y email', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003']);
    makeIncidentComment($incident, $marta);
    Notification::fake();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Hecho</p>'])->assertOk();

    foreach ([$s['technician'], $marta] as $participant) {
        Notification::assertSentTo($participant, IncidentResolvedNotification::class, fn (IncidentResolvedNotification $n, array $channels): bool => $channels === ['database', 'mail']
            && $n->toDatabase($participant)['title'] === 'Incidencia resuelta'
            && $n->toDatabase($participant)['body'] === 'INC-2026-0003 · Residencia Los Olivos: resuelta por Luis Gil');
    }
    Notification::assertNothingSentTo($s['owner']);
    Notification::assertCount(2);
});

it('reabrir avisa a los participantes y a quienes pueden resolverla, sin repetir', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003', 'status' => Incident::STATUS_RESOLVED]);
    makeIncidentComment($incident, $marta);
    makeIncidentComment($incident, $s['pharmacist']);
    Notification::fake();
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/incidents/{$incident->id}/reopen")->assertOk();

    foreach ([$s['technician'], $marta, $s['pharmacist']] as $recipient) {
        Notification::assertSentTo($recipient, IncidentReopenedNotification::class, fn (IncidentReopenedNotification $n, array $channels): bool => $channels === ['database', 'mail']
            && $n->toDatabase($recipient)['body'] === 'INC-2026-0003 · Residencia Los Olivos: reabierta por Olga Pérez');
    }
    Notification::assertSentToTimes($s['pharmacist'], IncidentReopenedNotification::class, 1);
    Notification::assertNothingSentTo($s['owner']);
    Notification::assertCount(3);
});

// En el alta el destinatario es Luis (puede resolverla); en el resto, Ana (quien la creó y única participante).
it('no avisa a quien está inactivo, borrado, ya no ve la incidencia o perdió incidents.view', function (string $kind, string $case) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $target = $kind === 'created' ? $s['pharmacist'] : $s['technician'];
    inTenant($s['tenant'], fn () => match ($case) {
        'inactiva' => $target->forceFill(['active' => false])->save(),
        'borrada' => $target->delete(),
        'sin el centro' => $kind === 'created' ? $target->pharmacies()->detach() : $target->centers()->detach(),
        'sin incidents.view' => $target->syncRoles([BaseRole::DRIVER]),
    });
    Notification::fake();

    if ($kind === 'created') {
        Sanctum::actingAs($s['technician']);
        $this->postJson('/api/incidents', noticeIncidentBody($s))->assertCreated();
    } else {
        Sanctum::actingAs($s['pharmacist']);
        match ($kind) {
            'commented' => $this->postJson("/api/incidents/{$incident->id}/comments", ['body' => '<p>Hola</p>'])->assertCreated(),
            'started' => $this->postJson("/api/incidents/{$incident->id}/start")->assertOk(),
            'resolved' => $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Hecho</p>'])->assertOk(),
        };
    }

    Notification::assertNothingSentTo($target);
})->with(['created', 'commented', 'started', 'resolved'])->with(['inactiva', 'borrada', 'sin el centro', 'sin incidents.view']);

it('con el centro borrado no sale ningún aviso de sus incidencias', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    makeIncidentComment($incident, $marta);
    inTenant($s['tenant'], fn () => $s['center']->delete());
    Notification::fake();

    inTenant($s['tenant'], function () use ($incident, $s): void {
        foreach ([IncidentNotifier::RESOLVED, IncidentNotifier::REOPENED, IncidentNotifier::COMMENTED] as $kind) {
            app(IncidentNotifier::class)->notify($incident, $kind, $s['owner'], [$s['pharmacist']->id]);
        }
    });

    Notification::assertNothingSent();
});

it('con «Incidencias» desactivado los avisos con email solo van a la campana', function () {
    Notification::fake();
    $s = incidentScenario();
    $s['pharmacist']->forceFill(['notification_preferences' => ['shipments' => true, 'billing' => true, 'incidents' => false]])->save();
    Sanctum::actingAs($s['technician']);

    $this->postJson('/api/incidents', noticeIncidentBody($s))->assertCreated();

    Notification::assertSentTo($s['pharmacist'], IncidentCreatedNotification::class, fn ($n, array $channels): bool => $channels === ['database']);
    Notification::assertSentTo($s['owner'], IncidentCreatedNotification::class, fn ($n, array $channels): bool => $channels === ['database', 'mail']);
});

it('ni la campana ni el email llevan título, descripción, comentarios ni notas', function () {
    $s = incidentScenario();
    $marta = noticeColleague($s);
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], [
        'code' => 'INC-2026-0003',
        'title' => 'Caída de Juan Pérez',
        'description' => '<p>Juan Pérez con fiebre</p>',
    ]);
    makeIncidentComment($incident, $marta, '<p>Juan sigue con fiebre</p>');
    Notification::fake();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Juan Pérez trasladado</p>'])->assertOk();

    Notification::assertSentTo($s['technician'], IncidentResolvedNotification::class, function (IncidentResolvedNotification $n) use ($s): bool {
        $bell = (string) json_encode($n->toDatabase($s['technician']), JSON_UNESCAPED_UNICODE);
        $mail = (string) $n->toMail($s['technician'])->render();

        return ! str_contains($bell, 'Juan') && ! str_contains($mail, 'Juan') && ! str_contains($mail, 'fiebre')
            && str_contains($mail, 'INC-2026-0003') && str_contains($mail, 'Ver incidencia')
            && $n->toMail($s['technician'])->subject === 'Incidencia resuelta: INC-2026-0003';
    });
});

it('el aviso guardado lleva el cliente y el data del contrato, y sale el email', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0003']);
    $sent = recordSentNotifications();
    Sanctum::actingAs($s['pharmacist']);

    $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution_notes' => '<p>Hecho</p>'])->assertOk();

    $row = DB::table('notifications')->sole();
    expect((int) $row->tenant_id)->toBe($s['tenant']->id)
        ->and((int) $row->notifiable_id)->toBe($s['technician']->id)
        ->and($row->type)->toBe(IncidentResolvedNotification::class)
        ->and(json_decode((string) $row->data, true))->toEqual([
            'kind' => 'incident.resolved',
            'title' => 'Incidencia resuelta',
            'body' => 'INC-2026-0003 · Residencia Los Olivos: resuelta por Luis Gil',
            'url' => "/incidencias/{$incident->id}",
            'actor' => ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil'],
            'subject' => ['type' => 'incident', 'id' => $incident->id],
        ])
        ->and($sent->getArrayCopy())->toEqual([
            ['channel' => 'database', 'notification' => IncidentResolvedNotification::class, 'notifiable' => $s['technician']->id],
            ['channel' => 'mail', 'notification' => IncidentResolvedNotification::class, 'notifiable' => $s['technician']->id],
        ]);
});

it('si la transacción se deshace no se crea ningún aviso ni sale ningún email', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $sent = recordSentNotifications();
    $workflow = app(IncidentWorkflow::class);

    expect(fn () => inTenant($s['tenant'], fn () => DB::transaction(function () use ($workflow, $incident, $s): void {
        $workflow->resolve($incident, $s['pharmacist'], '<p>Hecho</p>');

        throw new RuntimeException('Fallo posterior a la acción');
    })))->toThrow(RuntimeException::class, 'Fallo posterior a la acción');

    expect(DB::table('notifications')->count())->toBe(0)
        ->and($sent)->toHaveCount(0)
        ->and(DB::table('incidents')->where('id', $incident->id)->value('status'))->toBe(Incident::STATUS_OPEN);

    // Control: la misma acción confirmada sí deja la campana.
    inTenant($s['tenant'], fn () => $workflow->resolve($incident, $s['pharmacist'], '<p>Hecho</p>'));

    expect(DB::table('notifications')->where('notifiable_id', $s['technician']->id)->count())->toBe(1);
});

it('los avisos van en cola, cifrados, después del commit y con su cliente', function () {
    Notification::fake();
    $s = incidentScenario();
    Sanctum::actingAs($s['technician']);

    $this->postJson('/api/incidents', noticeIncidentBody($s))->assertCreated();

    Notification::assertSentTo($s['pharmacist'], IncidentCreatedNotification::class, function (IncidentNotification $n) use ($s): bool {
        $middleware = $n->middleware($s['pharmacist'], 'database');

        return $n instanceof ShouldQueue
            && $n instanceof ShouldBeEncrypted
            && $n->afterCommit === true
            && $n->tenantId === $s['tenant']->id
            && $middleware[0] instanceof SetTenantContext
            && $middleware[0]->tenantId === $s['tenant']->id;
    });
});
```

Sustituir el contenido de `api/tests/Feature/Notifications/NotificationPreferencesApiTest.php` por:

```php
<?php

declare(strict_types=1);

use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

it('GET devuelve todo activado por defecto, billing null para quien no es Titular e incidents null sin incidents.view', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);

    Sanctum::actingAs($owner);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => true, 'incidents' => true]]);

    Sanctum::actingAs($pharmacist);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => null, 'incidents' => true]]);

    Sanctum::actingAs($driver);
    $this->getJson('/api/me/notification-preferences')->assertOk()->assertExactJson(['data' => ['shipments' => true, 'billing' => null, 'incidents' => null]]);
});

it('PUT de un Titular cambia los tres grupos y conserva lo que no envía', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    Sanctum::actingAs($owner);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'billing' => false, 'incidents' => false])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => false, 'incidents' => false]]);

    expect($owner->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false, 'incidents' => false]);

    $this->putJson('/api/me/notification-preferences', ['shipments' => true])->assertOk()
        ->assertExactJson(['data' => ['shipments' => true, 'billing' => false, 'incidents' => false]]);
});

it('PUT de quien no es Titular ignora billing, aunque no sea booleano, y conserva lo guardado', function () {
    $tenant = makeTenant();
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    Sanctum::actingAs($pharmacist);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'billing' => 'sí', 'incidents' => false])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => null, 'incidents' => false]]);

    expect($pharmacist->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => true, 'incidents' => false]);
});

it('PUT de quien no tiene incidents.view ignora incidents, aunque no sea booleano', function () {
    $tenant = makeTenant();
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER);
    Sanctum::actingAs($driver);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false, 'incidents' => 'no'])->assertOk()
        ->assertExactJson(['data' => ['shipments' => false, 'billing' => null, 'incidents' => null]]);

    expect($driver->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => true, 'incidents' => true]);
});

it('valida shipments obligatorio y booleano, billing booleano para el Titular e incidents booleano con incidents.view', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->putJson('/api/me/notification-preferences', [])->assertStatus(422)->assertJsonValidationErrors('shipments');
    $this->putJson('/api/me/notification-preferences', ['shipments' => 'quizá'])->assertStatus(422)->assertJsonValidationErrors('shipments');
    $this->putJson('/api/me/notification-preferences', ['shipments' => true, 'billing' => null])->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('billing');
    $this->putJson('/api/me/notification-preferences', ['shipments' => true, 'incidents' => 'quizá'])->assertStatus(422)
        ->assertJsonValidationErrors('incidents');
});

it('cada usuario cambia solo sus preferencias', function () {
    $tenant = makeTenant();
    $ana = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $bruno = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    Sanctum::actingAs($ana);

    $this->putJson('/api/me/notification-preferences', ['shipments' => false])->assertOk();

    expect($bruno->fresh()?->notification_preferences)->toBeNull();
});
```

En `api/tests/Feature/Notifications/NotificationModelTest.php`:

1. En «un grupo desactivado no recibe email y un grupo desconocido es un error», sustituir

```php
        ->and(fn () => NotificationPreferences::wantsMail($user, 'incidents'))->toThrow(InvalidArgumentException::class);
```

por

```php
        ->and(NotificationPreferences::wantsMail($user, 'incidents'))->toBeTrue()
        ->and(fn () => NotificationPreferences::wantsMail($user, 'desconocido'))->toThrow(InvalidArgumentException::class);
```

2. En «forUser: billing es null para quien no es Titular», sustituir

```php
        expect(NotificationPreferences::forUser($owner))->toBe(['shipments' => true, 'billing' => true])
            ->and(NotificationPreferences::forUser($pharmacist))->toBe(['shipments' => true, 'billing' => null]);
```

por

```php
        expect(NotificationPreferences::forUser($owner))->toBe(['shipments' => true, 'billing' => true, 'incidents' => true])
            ->and(NotificationPreferences::forUser($pharmacist))->toBe(['shipments' => true, 'billing' => null, 'incidents' => true]);
```

3. En «update: el Titular cambia los dos grupos; …», sustituir

```php
    expect($owner->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false])
        ->and($pharmacist->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false]);
```

por

```php
    expect($owner->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false, 'incidents' => true])
        ->and($pharmacist->fresh()?->notification_preferences)->toEqual(['shipments' => false, 'billing' => false, 'incidents' => true]);
```

- [ ] **Step 2: Ejecutar las pruebas y comprobar que fallan**

Run: `./vendor/bin/pest tests/Feature/Incidents/IncidentNoticesTest.php tests/Feature/Notifications`
Expected: FAIL (`Class "App\Notifications\Incidents\IncidentCreatedNotification" not found`; preferencias sin `incidents`).

- [ ] **Step 3: Preferencias**

En `api/app/Support/Notifications/NotificationPreferences.php`, sustituir las constantes y los métodos `forUser()` y `update()` (deja `wantsMail()` igual):

```php
    public const SHIPMENTS = 'shipments';

    public const BILLING = 'billing';

    public const INCIDENTS = 'incidents';

    public const GROUPS = [self::SHIPMENTS, self::BILLING, self::INCIDENTS];
```

```php
    /**
     * Lo que devuelve GET /me/notification-preferences: billing no aplica (null) a quien no es Titular; incidents, a
     * quien no tiene incidents.view.
     *
     * @return array{shipments: bool, billing: bool|null, incidents: bool|null}
     */
    public static function forUser(User $user): array
    {
        return [
            'shipments' => self::wantsMail($user, self::SHIPMENTS),
            'billing' => $user->isOwner() ? self::wantsMail($user, self::BILLING) : null,
            'incidents' => $user->checkPermissionTo('incidents.view') ? self::wantsMail($user, self::INCIDENTS) : null,
        ];
    }

    /**
     * Guarda los tres grupos; billing solo lo cambia un Titular e incidents quien tiene incidents.view (a los demás se
     * les conserva lo guardado).
     *
     * @param  array{shipments?: bool, billing?: bool, incidents?: bool}  $changes
     */
    public static function update(User $user, array $changes): void
    {
        $preferences = [];

        foreach (self::GROUPS as $group) {
            $preferences[$group] = self::wantsMail($user, $group);
        }

        if (array_key_exists(self::SHIPMENTS, $changes)) {
            $preferences[self::SHIPMENTS] = (bool) $changes[self::SHIPMENTS];
        }

        if (array_key_exists(self::BILLING, $changes) && $user->isOwner()) {
            $preferences[self::BILLING] = (bool) $changes[self::BILLING];
        }

        if (array_key_exists(self::INCIDENTS, $changes) && $user->checkPermissionTo('incidents.view')) {
            $preferences[self::INCIDENTS] = (bool) $changes[self::INCIDENTS];
        }

        $user->forceFill(['notification_preferences' => $preferences])->save();
    }
```

En `api/app/Http/Requests/Notifications/UpdateNotificationPreferencesRequest.php`, sustituir `rules()` y `changes()` y el comentario de la clase:

```php
/**
 * PUT /me/notification-preferences (hito 6A, §4.2; hito 6B, §5). Solo el Titular recibe avisos de facturación y solo
 * quien tiene incidents.view, de incidencias: a los demás se les ignora ese grupo sin validarlo.
 */
```

```php
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'shipments' => ['required', 'boolean'],
            'billing' => $this->actor()->isOwner() ? ['sometimes', 'boolean'] : ['exclude'],
            'incidents' => $this->actor()->checkPermissionTo('incidents.view') ? ['sometimes', 'boolean'] : ['exclude'],
        ];
    }

    /**
     * @return array{shipments: bool, billing?: bool, incidents?: bool}
     */
    public function changes(): array
    {
        $changes = ['shipments' => $this->boolean('shipments')];
        $validated = (array) $this->validated();

        foreach (['billing', 'incidents'] as $group) {
            if (array_key_exists($group, $validated)) {
                $changes[$group] = $this->boolean($group);
            }
        }

        return $changes;
    }
```

- [ ] **Step 4: Clases de aviso**

Crear `api/app/Notifications/Incidents/IncidentSnapshot.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Models\Incident;

/**
 * Datos ya resueltos de una incidencia para sus avisos (no el modelo): solo código y centro, nunca título, descripción,
 * comentarios ni notas (hito 6B, §5).
 */
final readonly class IncidentSnapshot
{
    public function __construct(
        public int $id,
        public string $code,
        public string $centerName,
    ) {}

    public static function of(Incident $incident): self
    {
        $incident->loadMissing('center');

        return new self($incident->id, $incident->code, (string) $incident->center?->nombre_centro);
    }

    /**
     * «INC-2026-0003 · Residencia Los Olivos».
     */
    public function label(): string
    {
        return $this->centerName === '' ? $this->code : "{$this->code} · {$this->centerName}";
    }
}
```

Crear `api/app/Notifications/Incidents/IncidentNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use App\Support\Notifications\BellData;
use App\Support\Notifications\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base de los avisos de incidencias (hito 6B, §5): campana siempre y email (grupo «incidents») en los que lo llevan.
 * En cola, cifrados, después del commit y dentro del cliente. Los crea únicamente IncidentNotifier.
 */
abstract class IncidentNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * @param  array{id: int, name: string}  $actor
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly IncidentSnapshot $incident,
        public readonly array $actor,
    ) {
        $this->afterCommit();
    }

    abstract public function kind(): string;

    abstract public function title(): string;

    abstract public function body(): string;

    /**
     * Si el aviso sale también por email (según la preferencia «incidents» de quien lo recibe).
     */
    abstract protected function sendsMail(): bool;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $mail = $this->sendsMail()
            && $notifiable instanceof User
            && NotificationPreferences::wantsMail($notifiable, NotificationPreferences::INCIDENTS);

        return $mail ? ['database', 'mail'] : ['database'];
    }

    /**
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new SetTenantContext($this->tenantId)];
    }

    /**
     * Ruta interna de la web (campana).
     */
    public function path(): string
    {
        return '/incidencias/'.$this->incident->id;
    }

    /**
     * URL completa (botón del email).
     */
    public function url(): string
    {
        return (string) config('gesfar.app.front_url').$this->path();
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return BellData::make($this->kind(), $this->title(), $this->body(), $this->path(), $this->actor, ['type' => 'incident', 'id' => $this->incident->id]);
    }

    /**
     * El mismo texto que la campana y un botón a la incidencia.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->title()}: {$this->incident->code}")
            ->greeting('Hola')
            ->line($this->body())
            ->action('Ver incidencia', $this->url());
    }

    protected function actorName(): string
    {
        return $this->actor['name'];
    }
}
```

Crear `api/app/Notifications/Incidents/IncidentCreatedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Incidencia nueva: a quienes ven el centro y pueden resolverla. Campana y email.
 */
final class IncidentCreatedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::CREATED;
    }

    public function title(): string
    {
        return 'Nueva incidencia';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: abierta por {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return true;
    }
}
```

Crear `api/app/Notifications/Incidents/IncidentMentionedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Mención nueva (alta, edición de la descripción o comentario): al mencionado. Campana y email.
 */
final class IncidentMentionedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::MENTIONED;
    }

    public function title(): string
    {
        return 'Te han mencionado en una incidencia';
    }

    public function body(): string
    {
        return "{$this->actorName()} te ha mencionado en {$this->incident->label()}";
    }

    protected function sendsMail(): bool
    {
        return true;
    }
}
```

Crear `api/app/Notifications/Incidents/IncidentCommentedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Comentario nuevo: a los participantes. Solo campana.
 */
final class IncidentCommentedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::COMMENTED;
    }

    public function title(): string
    {
        return 'Nuevo comentario en una incidencia';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: comentario de {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return false;
    }
}
```

Crear `api/app/Notifications/Incidents/IncidentStartedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Pasa a «en curso»: a quien la creó. Solo campana.
 */
final class IncidentStartedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::STARTED;
    }

    public function title(): string
    {
        return 'Incidencia en curso';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: pasada a en curso por {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return false;
    }
}
```

Crear `api/app/Notifications/Incidents/IncidentResolvedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Resuelta: a los participantes. Campana y email (sin las notas).
 */
final class IncidentResolvedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::RESOLVED;
    }

    public function title(): string
    {
        return 'Incidencia resuelta';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: resuelta por {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return true;
    }
}
```

Crear `api/app/Notifications/Incidents/IncidentReopenedNotification.php`:

```php
<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Services\Incidents\IncidentNotifier;

/**
 * Reabierta: a los participantes y a quienes ven el centro y pueden resolverla. Campana y email.
 */
final class IncidentReopenedNotification extends IncidentNotification
{
    public function kind(): string
    {
        return IncidentNotifier::REOPENED;
    }

    public function title(): string
    {
        return 'Incidencia reabierta';
    }

    public function body(): string
    {
        return "{$this->incident->label()}: reabierta por {$this->actorName()}";
    }

    protected function sendsMail(): bool
    {
        return true;
    }
}
```

- [ ] **Step 5: `IncidentNotifier`**

Crear `api/app/Services/Incidents/IncidentNotifier.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Models\User;
use App\Notifications\Incidents\IncidentCommentedNotification;
use App\Notifications\Incidents\IncidentCreatedNotification;
use App\Notifications\Incidents\IncidentMentionedNotification;
use App\Notifications\Incidents\IncidentNotification;
use App\Notifications\Incidents\IncidentReopenedNotification;
use App\Notifications\Incidents\IncidentResolvedNotification;
use App\Notifications\Incidents\IncidentSnapshot;
use App\Notifications\Incidents\IncidentStartedNotification;
use App\Support\Notifications\BellData;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use InvalidArgumentException;

/**
 * Único punto que decide los destinatarios de los avisos de incidencias (hito 6B, §5). Nunca avisa al autor de la
 * acción, a inactivos o borrados, ni a quien no ve la incidencia en ese momento. Un aviso por persona y acción: quien
 * está entre los mencionados nuevos de la acción recibe solo incident.mentioned. Se llama dentro de la transacción de
 * cada acción: los avisos van con afterCommit y no salen si se deshace.
 */
final class IncidentNotifier
{
    public const CREATED = 'incident.created';

    public const MENTIONED = 'incident.mentioned';

    public const COMMENTED = 'incident.commented';

    public const STARTED = 'incident.started';

    public const RESOLVED = 'incident.resolved';

    public const REOPENED = 'incident.reopened';

    public const KINDS = [self::CREATED, self::MENTIONED, self::COMMENTED, self::STARTED, self::RESOLVED, self::REOPENED];

    public function __construct(
        private readonly TenantContext $context,
        private readonly IncidentAudience $audience,
    ) {}

    /**
     * @param  list<int>  $mentioned  ids de las menciones NUEVAS de esta acción (IncidentMentions::sync)
     */
    public function notify(Incident $incident, string $kind, User $actor, array $mentioned = []): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Tipo de aviso de incidencia desconocido: {$kind}.");
        }

        $tenantId = $this->context->id();
        $snapshot = IncidentSnapshot::of($incident);
        $by = BellData::actor($actor);

        $mentionedUsers = $this->eligible($incident, $mentioned, $actor);

        if ($mentionedUsers->isNotEmpty()) {
            NotificationFacade::send($mentionedUsers->values(), new IncidentMentionedNotification($tenantId, $snapshot, $by));
        }

        if ($kind === self::MENTIONED) {
            return;
        }

        $others = $this->eligible($incident, $this->recipientIds($incident, $kind), $actor)
            ->except($mentionedUsers->modelKeys());

        if ($others->isNotEmpty()) {
            NotificationFacade::send($others->values(), $this->build($kind, $tenantId, $snapshot, $by));
        }
    }

    /**
     * @return list<int>
     */
    private function recipientIds(Incident $incident, string $kind): array
    {
        $ids = match ($kind) {
            self::CREATED => $this->audience->resolvers($incident)->modelKeys(),
            self::COMMENTED, self::RESOLVED => $this->participants($incident),
            self::STARTED => [$incident->created_by],
            self::REOPENED => [...$this->participants($incident), ...$this->audience->resolvers($incident)->modelKeys()],
            default => [],
        };

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * Quien la creó, quien ha escrito algún comentario y quien ha sido mencionado en ella.
     *
     * @return list<int>
     */
    private function participants(Incident $incident): array
    {
        $commenters = IncidentComment::query()->where('incident_id', $incident->id)
            ->where('type', IncidentComment::TYPE_COMMENT)->pluck('user_id');
        $mentioned = IncidentMention::query()->where('incident_id', $incident->id)->pluck('user_id');

        return $commenters->merge($mentioned)->push($incident->created_by)
            ->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * Usuarios del cliente que pueden recibir el aviso, indexados por id: sin el autor, activos, no borrados y que ven
     * la incidencia (incidents.view + Incident::isVisibleTo).
     *
     * @param  list<int>  $ids
     * @return Collection<int, User>
     */
    private function eligible(Incident $incident, array $ids, User $actor): Collection
    {
        $ids = array_values(array_diff(array_unique($ids), [$actor->id]));

        if ($ids === []) {
            return new Collection;
        }

        return User::query()->inCurrentTenant()->whereKey($ids)->get()
            ->filter(fn (User $user): bool => $this->audience->canSee($user, $incident))
            ->keyBy('id');
    }

    /**
     * @param  array{id: int, name: string}  $by
     */
    private function build(string $kind, int $tenantId, IncidentSnapshot $snapshot, array $by): IncidentNotification
    {
        return match ($kind) {
            self::CREATED => new IncidentCreatedNotification($tenantId, $snapshot, $by),
            self::COMMENTED => new IncidentCommentedNotification($tenantId, $snapshot, $by),
            self::STARTED => new IncidentStartedNotification($tenantId, $snapshot, $by),
            self::RESOLVED => new IncidentResolvedNotification($tenantId, $snapshot, $by),
            self::REOPENED => new IncidentReopenedNotification($tenantId, $snapshot, $by),
            default => throw new InvalidArgumentException("Tipo de aviso de incidencia sin clase: {$kind}."),
        };
    }
}
```

- [ ] **Step 6: Llamadas desde los servicios**

En `api/app/Services/Incidents/IncidentService.php`:
- añadir `private readonly IncidentNotifier $notifier,` como tercer parámetro del constructor;
- en `create()`, sustituir `$this->mentions->sync($incident, null, $attributes['description'], 'description');` por:

```php
                $mentioned = $this->mentions->sync($incident, null, $attributes['description'], 'description');
                $this->notifier->notify($incident, IncidentNotifier::CREATED, $actor, $mentioned);
```

- en `update()`, sustituir `$this->mentions->sync($locked, null, $attributes['description'], 'description');` por:

```php
            $mentioned = $this->mentions->sync($locked, null, $attributes['description'], 'description');

            if ($mentioned !== []) {
                $this->notifier->notify($locked, IncidentNotifier::MENTIONED, $actor, $mentioned);
            }
```

En `api/app/Services/Incidents/IncidentWorkflow.php`:
- añadir tras la llave de apertura de la clase:

```php
    /** Aviso de cada transición. */
    private const NOTICES = [
        'start' => IncidentNotifier::STARTED,
        'resolve' => IncidentNotifier::RESOLVED,
        'reopen' => IncidentNotifier::REOPENED,
    ];

    public function __construct(private readonly IncidentNotifier $notifier) {}
```

- en `transition()`, justo antes de `return $locked;`:

```php
            $this->notifier->notify($locked, self::NOTICES[$action], $actor);
```

En `api/app/Services/Incidents/IncidentComments.php`:
- añadir `private readonly IncidentNotifier $notifier,` como tercer parámetro del constructor;
- en `add()`, sustituir `$this->mentions->sync($locked, $comment, $body, 'body');` por:

```php
                $mentioned = $this->mentions->sync($locked, $comment, $body, 'body');
                $this->notifier->notify($locked, IncidentNotifier::COMMENTED, $actor, $mentioned);
```

- en `edit()`, sustituir `$this->mentions->sync($locked, $row, $body, 'body');` por:

```php
            $mentioned = $this->mentions->sync($locked, $row, $body, 'body');

            if ($mentioned !== []) {
                $this->notifier->notify($locked, IncidentNotifier::MENTIONED, $actor, $mentioned);
            }
```

- [ ] **Step 7: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Incidents tests/Feature/Notifications`
Expected: PASS.

- [ ] **Step 8: Commit**

```bash
git add app/Notifications/Incidents app/Services/Incidents app/Support/Notifications/NotificationPreferences.php app/Http/Requests/Notifications/UpdateNotificationPreferencesRequest.php tests/Feature/Incidents/IncidentNoticesTest.php tests/Feature/Notifications/NotificationPreferencesApiTest.php tests/Feature/Notifications/NotificationModelTest.php
git commit -m "$(cat <<'MSG'
feat(api): avisos de incidencias y preferencia de email «Incidencias»

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 10: Purga de incidencias

**Files:**
- Create: `api/app/Services/Purge/IncidentsPurger.php`
- Modify: `api/app/Providers/AppServiceProvider.php` (tag `gesfar.purgers`)
- Modify: `api/tests/Feature/Billing/PurgeTenantsTest.php`

**Interfaces:**
- Consumes: `TenantDataPurger`, `makeIncident()`, `makeIncidentComment()`, `FileStorage::store()`, `IncidentMention`.
- Produces: `App\Services\Purge\IncidentsPurger::purge(Tenant $tenant): void`, registrado justo después de `ShipmentsPurger`.

- [ ] **Step 1: Escribir la prueba que falla**

En `api/tests/Feature/Billing/PurgeTenantsTest.php`, añadir a los `use`:

```php
use App\Models\IncidentMention;
use App\Services\Purge\CentersPurger;
use App\Services\Purge\CoreTenantPurger;
use App\Services\Purge\IncidentsPurger;
```

En `fullTenant()`, justo antes de `return $tenant;`, añadir:

```php
    // Incidencias (hito 6B): una con adjunto, un comentario con adjunto, una mención y la secuencia del año.
    $incident = makeIncident($tenant, $center, $owner);
    $comment = makeIncidentComment($incident, $owner);
    inTenant($tenant, function () use ($incident, $comment, $owner): void {
        DB::transaction(fn (): int => TenantSequence::next('incidents.2026'));
        IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => $comment->id, 'user_id' => $owner->id]);
        app(FileStorage::class)->store($incident, pdfUpload('parte.pdf'), File::CATEGORY_ATTACHMENT, $owner);
        app(FileStorage::class)->store($comment, pdfUpload('foto.pdf'), File::CATEGORY_ATTACHMENT, $owner);
    });
```

En «borra todos los datos del cliente vencido y deja intactos los demás», cambiar `->and($survivor('files'))->toBe(4)` por `->and($survivor('files'))->toBe(6)` y `->and($survivor('tenant_sequences'))->toBe(1)` por `->and($survivor('tenant_sequences'))->toBe(2)`, y añadir tras `->and($survivor('shipment_signatures'))->toBe(1)`:

```php
        ->and($survivor('incidents'))->toBe(1)
        ->and($survivor('incident_comments'))->toBe(1)
        ->and($survivor('incident_mentions'))->toBe(1)
```

Añadir al final del archivo:

```php
it('IncidentsPurger va antes de CentersPurger y de CoreTenantPurger', function () {
    $order = array_map(fn (object $purger): string => $purger::class, iterator_to_array(app()->tagged('gesfar.purgers'), false));
    $position = fn (string $class): int|false => array_search($class, $order, true);

    expect($position(IncidentsPurger::class))->toBeInt()
        ->and($position(IncidentsPurger::class))->toBeLessThan($position(CentersPurger::class))
        ->and($position(IncidentsPurger::class))->toBeLessThan($position(CoreTenantPurger::class));
});
```

- [ ] **Step 2: Ejecutar las pruebas y comprobar que fallan**

Run: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php`
Expected: FAIL (la purga choca con la FK restrict de `incidents.center_id` al borrar los centros, y `IncidentsPurger` no existe).

- [ ] **Step 3: Purgador y registro**

Crear `api/app/Services/Purge/IncidentsPurger.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Incidencias del cliente con su línea de tiempo y sus menciones (hito 6B, §4.4). Va justo después de ShipmentsPurger
 * y antes de CentersPurger y CoreTenantPurger: incidents apunta a centers y las tres tablas a users (restrict). Los
 * adjuntos son filas de files (FilesPurger) y sus ficheros están bajo tenants/{id}, que borra TenantFilesPurger después
 * del commit. La secuencia incidents.{año} la borra ShipmentsPurger con el resto de tenant_sequences.
 */
final class IncidentsPurger implements TenantDataPurger
{
    private const TABLES = ['incident_mentions', 'incident_comments', 'incidents'];

    public function purge(Tenant $tenant): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
    }
}
```

En `api/app/Providers/AppServiceProvider.php`, añadir `use App\Services\Purge\IncidentsPurger;` y sustituir el comentario y la línea del tag por:

```php
        // Los purgadores de módulos van en ESTE mismo array, ANTES de CoreTenantPurger (tag() añade al final).
        // ShipmentsPurger, el primero: la firma de un albarán apunta a files y los albaranes, a centros y farmacias.
        // IncidentsPurger, antes de CentersPurger: las incidencias apuntan a centros y a usuarios.
        $this->app->tag([ShipmentsPurger::class, IncidentsPurger::class, FilesPurger::class, CentersPurger::class, NotificationsPurger::class, CoreTenantPurger::class], 'gesfar.purgers');
```

- [ ] **Step 4: Ejecutar las pruebas y comprobar que pasan**

Run: `./vendor/bin/pest tests/Feature/Billing/PurgeTenantsTest.php tests/Feature/Incidents`
Expected: PASS (no queda ninguna fila con el `tenant_id` del cliente purgado, tampoco en las tres tablas nuevas, y el otro cliente conserva las suyas).

- [ ] **Step 5: Commit**

```bash
git add app/Services/Purge/IncidentsPurger.php app/Providers/AppServiceProvider.php tests/Feature/Billing/PurgeTenantsTest.php
git commit -m "$(cat <<'MSG'
feat(api): purga de incidencias con el cliente

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 11: CLAUDE.md y comprobaciones finales

**Files:**
- Modify: `CLAUDE.md` (raíz del repositorio)
- Modify: `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`

**Interfaces:**
- Consumes: todo lo anterior.
- Produces: reglas documentadas del módulo de incidencias para 6B-2 y siguientes; pendiente de seguridad para el hito 7.

- [ ] **Step 1: Actualizar `CLAUDE.md`**

En «Reglas de arquitectura (no negociables)», en la línea de helpers de prueba (`tests/Pest.php`), sustituir `` `shipmentPayload($pharmacyId, $centerId, $overrides)` y `signatureDataUri()` (con `SIGNATURE_PNG_BASE64`). `` por:

```markdown
`shipmentPayload($pharmacyId, $centerId, $overrides)`, `signatureDataUri()` (con `SIGNATURE_PNG_BASE64`), `incidentScenario()` (cliente con una farmacia, dos centros, Titular, farmacéutico, una técnica de cada centro), `makeIncident($tenant, $centro, $creador, $atributos)` y `makeIncidentComment($incidencia, $autor, $html, $atributos)` (entrada de la línea de tiempo sin menciones ni avisos).
```

Añadir al final de «Reglas de arquitectura (no negociables)»:

```markdown
- **Incidencias (hito 6B):** especificación `docs/superpowers/specs/2026-10-12-gesfar-hito6b-incidencias-design.md`. Tablas `incidents`, `incident_comments` (línea de tiempo: `comment`, `status_changed`, `resolved`, `reopened`) e `incident_mentions`; adjuntos en `files` (categoría `attachment`, dueño `Incident` o `IncidentComment`, hasta 10 por dueño). `description`, `resolution_notes` y `body` llevan el cast `encrypted` (columnas `mediumText`) y se guardan ya saneados con `IncidentHtml::sanitize()` (`symfony/html-sanitizer`; lista blanca p, br, strong, em, ul, ol, li, a http(s)/mailto con `target`/`rel` forzados y `span` de mención; los elementos de `IncidentHtml::BLOCKED` y los `span` que no son mención se quitan conservando su texto; script, style, iframe y el resto, con su contenido). Las notas de resolución usan `IncidentHtml::sanitizeNotes()` (sin menciones). El título va en claro y la búsqueda es por código y título. El HTML se valida con `IncidentRules::html()` (regla `RichText`: vacío tras sanear = vacío). Código `INC-{año}-{0000}` con `IncidentCodes::next()` dentro de la transacción del alta.
- Reglas de incidencias en un solo sitio: `Incident::visibleTo`/`isVisibleTo` (centros de `Center::visibleTo` y `incidents.view`; un centro borrado oculta sus incidencias), `IncidentStateMachine` (transiciones y `assertNotResolved`), `IncidentAbilities` (quién puede qué y la ventana de 15 minutos de los comentarios; la usan `IncidentPolicy`, la ficha y `FilePolicy`), `IncidentAudience` (mencionables, candidatos, quién resuelve, quién puede recibir un aviso) e `IncidentMentions::sync` (única fuente: las marcas `span[data-type=mention][data-id]` del HTML saneado; solo se validan y avisan las nuevas; 422 «No puedes mencionar a este usuario»). `IncidentPolicy::create` exige `incidents.create` e `incidents.view`. La Policy solo mira permisos y autoría (404/403); los servicios, con la fila bloqueada (`lockForUpdate`), revalidan el estado (422 `INVALID_TRANSITION`) y, al editar o borrar comentarios y borrar adjuntos, también visibilidad, autoría y ventana (404/403). El alta revalida el centro con `Center::query()->visibleTo($actor)->sharedLock()`. Los comentarios se enlazan con `scopeBindings()` sobre `Incident::comments()` (solo `type = comment`).
- Adjuntos de incidencias: se suben ANTES de la transacción con `FileStorage::put()` (ruta `tenants/{id}/incidents/{uuid}.{ext}`, sin depender del dueño; `IncidentAttachments::upload`), sus filas se crean dentro con `FileStorage::attach()` y, si la transacción falla, se borran con `discardPending`. Los ficheros de lo que se borra salen del disco con `IncidentAttachments::discardAfterCommit` (`DB::afterCommit`). `DELETE /files/{id}` de un adjunto (`IncidentAttachments::owns`, por `fileable_type`) pasa por `IncidentAttachments::delete($file, $actor)`. Borrar una incidencia borra también sus avisos de campana (`data.subject`).
- Los avisos de incidencias solo salen por `IncidentNotifier::notify($incidencia, IncidentNotifier::X, $autor, $mencionesNuevas)`, dentro de la transacción de cada acción: un aviso por persona y acción (los mencionados nuevos reciben solo `incident.mentioned`), nunca al autor, a inactivos o borrados ni a quien no ve la incidencia, y con textos de solo código, centro y autor. Grupo de email `incidents` en `NotificationPreferences` (`null` en `GET /me/notification-preferences` sin `incidents.view`). `IncidentsPurger` va justo después de `ShipmentsPurger` en `gesfar.purgers`.
```

- [ ] **Step 2: Pendiente para el hito 7**

En `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`, sección «Hito 7 (despliegue; antes llamado hito 6)» → «### Seguridad de los datos», añadir al final de la lista:

```markdown
- Los adjuntos de incidencias pueden contener datos de salud: cifrado del bucket en reposo (SSE) y nombres de archivo; la exportación por cliente debe incluir las incidencias descifradas.
```

- [ ] **Step 3: Formato**

Run: `composer format`
Expected: Pint corrige el estilo de los archivos nuevos o modificados (si cambia algo, revisar el diff).

- [ ] **Step 4: Lint**

Run: `composer lint`
Expected: PASS sin archivos pendientes.

- [ ] **Step 5: Análisis estático**

Run: `composer analyse`
Expected: `[OK] No errors`. Si marca `$user->active` en `IncidentAudience`, usar `(bool) $user->active`; si marca el `match` con brazos no constantes de `IncidentAttachments::delete()`, sustituirlo por un `if`/`elseif` sobre `$file->fileable_type` con el mismo `LogicException` final. No se añaden entradas a `phpstan.neon`.

- [ ] **Step 6: Suite completa**

Run: `composer test`
Expected: PASS (toda la suite, contra `gesfar_test`). No ejecutar `migrate`, `migrate:fresh`, `migrate:refresh`, `migrate:reset` ni `db:wipe` contra `gesfar`.

- [ ] **Step 7: Auditoría de dependencias**

Run: `composer audit`
Expected: `No security vulnerability advisories found.` (incluida `symfony/html-sanitizer`).

- [ ] **Step 8: Commit**

```bash
git add ../CLAUDE.md ../docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md
git commit -m "$(cat <<'MSG'
docs: reglas de incidencias del hito 6B en CLAUDE.md y pendiente del hito 7

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

Si `composer format` cambió archivos de tareas anteriores, añadirlos antes en un commit `style(api): formato de Pint` con el mismo trailer.

---

## Cobertura de §7 (API)

| Línea de §7 «API» | Prueba |
|---|---|
| Aislamiento entre clientes en todas las rutas | Tareas 5 (listado, ficha, edición, borrado, alta con centro ajeno, candidatos), 6 (transiciones), 7 (comentarios), 8 (adjuntos y `/files`) |
| Visibilidad: la técnica solo ve las de sus centros; las de un centro borrado no se ven | Tarea 3 (scope) y tarea 5 (listado, ficha, borrado y restauración del centro) |
| Cada regla de §3.4, con la ventana de 15 minutos y el reloj simulado | Tarea 3 (abilities por persona y estado, `commentDenial`, Policy), 5 (editar, borrar), 6 (en curso, resolver, reabrir), 7 (comentar, editar y borrar comentarios, 14:59/15:00), 8 (añadir y borrar adjuntos) |
| Transiciones válidas y no válidas, y entradas en la línea de tiempo | Tarea 3 (máquina de estados) y tarea 6 (HTTP, notas conservadas al reabrir) |
| Saneado: scripts, atributos de evento y `javascript:`; vacío tras sanear rechazado | Tarea 2 (`IncidentHtml`) y tareas 5, 6, 7 (validación de descripción, notas y comentarios) |
| Cifrado: la columna no contiene el texto en claro | Tarea 2 (las tres columnas) y tareas 5 y 7 (por HTTP) |
| Menciones: válidas, no válidas (422), sincronización al editar y solo avisan las nuevas | Tarea 4 (`sync`), tareas 5 y 7 (422 por HTTP con rollback), tarea 9 (avisos) |
| Avisos: cada `kind`, no al autor, inactivos ni a quien no ve; un aviso por persona; preferencia `incidents` | Tarea 9 |
| Si la transacción se deshace, no hay aviso ni archivo | Tarea 5 (alta con mención no válida, borrado deshecho), 7 (comentario con mención no válida, borrado de comentario deshecho), 8 (borrado de adjunto deshecho), 9 (aviso con canales reales) |
| Adjuntos: límite de 10, tipo por contenido, borrado del disco tras el commit | Tareas 5, 7 y 8 |
| Candidatos a mención | Tarea 4 (servicio) y tarea 5 (endpoint) |
| Purga, `RouteAuditTest`, `afterCommit` en `BillingNotification` | Tarea 10, tareas 5–8 (`RouteAuditTest` en cada ejecución), tarea 1 |

## Autorrevisión

1. **Cobertura de la especificación:** §2 (decisiones) → tareas 2, 4, 5, 8, 9. §3.1 (tablas, adjuntos) → tarea 2 y 5/8. §3.2 (visibilidad) → tarea 3. §3.3 (estados) → tareas 3 y 6. §3.4 (quién puede qué) → tareas 3, 5–8. §3.5 (concurrencia, ficheros) → tareas 5–8. §4.1 (endpoints) → tareas 5–8. §4.2 (menciones) → tareas 4, 5, 7, 9. §4.3 (saneado) → tarea 2. §4.4 (purga) → tarea 10. §5 (avisos y preferencia; `afterCommit` previo) → tareas 1 y 9. §7 API → tabla anterior. §8 6B-1 → las 11 tareas; ninguna toca la base `gesfar`. §9 (guardar `APP_KEY`) queda para el hito 7, como dice la especificación.
2. **Marcadores:** ningún «TBD», «TODO» ni «similar a la tarea N»; todo paso de código lleva el código. Las únicas instrucciones condicionales (Larastan en la tarea 11) indican el cambio exacto.
3. **Coherencia de nombres y firmas:** `IncidentMentions::sync(Incident, ?IncidentComment, string, string): list<int>` igual en las tareas 4, 5, 7 y 9; `FileStorage::{put, attach, discard}` y `IncidentAttachments::{upload, attach, discardPending, discard, discardAfterCommit}` (tarea 5), `owns()`, `add()` y `delete(File, User)` (tarea 8); `IncidentComments::delete(Incident, IncidentComment, User)` igual en el controlador y las pruebas; `IncidentNotifier::notify(Incident, string, User, list<int>)` y sus seis constantes iguales en las clases de aviso; `IncidentAbilities::{mayEdit, mayProgress, mayReopen, mayComment, mayDelete, commentDenial, for, forEntry}` iguales en Policy, recurso y pruebas; `IncidentRules::{html, incidentFields, fieldValues, attachments, messages, uploads, today}` iguales en los cinco FormRequest; helpers `incidentScenario()`, `makeIncident()`, `makeIncidentComment()` con la misma firma en todas las pruebas; los helpers locales de cada archivo de prueba tienen nombres únicos (`mentionMark`, `storedMentions`, `incidentBody`, `colleagueTechnician`, `incidentListScenario`, `incidentWithFiles`, `storeIncidentFile`, `incidentNoticeMark`, `noticeColleague`, `noticeIncidentBody`).
4. **Review Focus:** las cinco líneas tienen prueba en su tarea (5 y 8; 2, 4 y 9; 3 y 7; 5; 5).
