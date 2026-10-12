# Gesfar — Hito 6B: incidencias

> Amplía la especificación de fase 1 (`2026-10-06-gesfar-fase1-design.md`, §5.6 y §5.8) y usa el sistema de avisos del hito 6A (`2026-10-10-gesfar-hito6a-notificaciones-design.md`). Donde este documento concreta o cambia algo, manda este documento.

## 1. Objetivo

Registrar y seguir las incidencias de cada centro: quién la abre, qué pasó, quién la atiende y cómo se resolvió. Todo queda en una línea de tiempo con comentarios, menciones y adjuntos, y los avisos llegan a quien tiene que actuar.

**Caso de éxito:**
1. Una técnica crea una incidencia en su centro con una foto y menciona al farmacéutico.
2. Él recibe el aviso por campana y email, comenta, la pasa a «en curso» y la resuelve.
3. La técnica recibe cada paso.

**Fuera de 6B:**
- Imágenes dentro del texto del editor: los adjuntos van en una lista aparte. Se pueden añadir después sin cambiar lo guardado.
- Categorías y prioridad.
- Papelera de incidencias: el borrado es definitivo.
- Panel de inicio y auditoría (6C).

## 2. Decisiones

| Tema | Decisión |
|---|---|
| Línea de tiempo | Una sola tabla (`incident_comments`) con un `type`: comentarios y cambios de estado juntos y en orden. |
| Código | `INC-{año}-{0000}` con `TenantSequence` (clave propia por año, como los albaranes). |
| Datos de salud | `description`, `resolution_notes` y `incident_comments.body` cifrados con el cast `encrypted`. El título va en claro: el formulario pide no incluir nombres de pacientes. La búsqueda es por código y título. |
| Avisos | Nunca llevan título, descripción, comentarios ni notas: solo código, centro y autor. |
| Editor | Tiptap 3 con formato básico y menciones. Sin imágenes dentro del texto. |
| HTML | Se sanea en el servidor con `symfony/html-sanitizer` (lista blanca, §4.3). |
| Menciones | Salen de las marcas de mención del HTML guardado (única fuente) y se guardan en `incident_mentions`. |
| Adjuntos | En `files` (categoría `attachment`), colgados de la incidencia o del comentario. Se envían en la misma petición multipart que crea la incidencia o el comentario. |
| Destinatarios de una incidencia nueva | Quienes ven el centro y tienen `incidents.resolve`, más los mencionados. |
| Borrado | Definitivo, con comentarios, menciones, adjuntos y los avisos de campana que apuntan a ella (`incidents.delete`). |

## 3. Modelo

### 3.1 Tablas

**`incidents`** (`BelongsToTenant`):
- `id`, `tenant_id` (FK restrict);
- `code` (único por cliente);
- `center_id` (FK restrict);
- `incident_date` (fecha), `title` (string 160);
- `description` (text, cifrado);
- `status` (`open`, `in_progress`, `resolved`; por defecto `open`);
- `resolution_notes` (text, cifrado, nullable), `resolved_at`, `resolved_by` (FK users, nullable);
- `created_by`, `updated_by` (FK users), timestamps.
- Índices: (`tenant_id`, `code`) único, (`tenant_id`, `status`), (`tenant_id`, `center_id`), (`tenant_id`, `incident_date`).

**`incident_comments`** (`BelongsToTenant`):
- `id`, `tenant_id`, `incident_id` (FK cascade);
- `user_id` (FK users);
- `type` (`comment`, `status_changed`, `resolved`, `reopened`);
- `body` (text, cifrado, nullable: lo llevan los `comment` y los `resolved`, que guardan sus notas de resolución);
- `status_from`, `status_to` (nullable);
- `edited_at` (nullable), timestamps.

Las notas vigentes están en `incidents.resolution_notes`; cada entrada `resolved` guarda las suyas, así que al reabrir y volver a resolver no se pierden las anteriores.

**`incident_mentions`** (`BelongsToTenant`):
- `id`, `tenant_id`, `incident_id` (FK cascade), `incident_comment_id` (FK cascade, nullable: null si la mención está en la descripción), `user_id` (FK users), `created_at`.
- Índice único (`incident_id`, `incident_comment_id`, `user_id`).

**Adjuntos:** `files` con `category = attachment` y `fileable` = `Incident` o `IncidentComment`. Hasta 10 por incidencia o comentario. El tamaño y los tipos son los de `config/gesfar/files.php`; el tipo se valida por el contenido.

### 3.2 Visibilidad

`Incident::visibleTo($user)`: incidencias de los centros de `Center::visibleTo($user)` (que ya aplica `pharmacies.access_all` y `centers.view_assigned_only`), y solo con `incidents.view`. Las incidencias de un centro borrado dejan de verse. `isVisibleTo($user)` para una sola.

### 3.3 Estados

En un único sitio, `IncidentStateMachine`:
- `open → in_progress`
- `open | in_progress → resolved`, que exige `resolution_notes` y rellena `resolved_at` y `resolved_by`.
- `resolved → open` (reabrir), que vacía `resolution_notes`, `resolved_at` y `resolved_by`; las notas anteriores siguen en su entrada `resolved` de la línea de tiempo.

Cada transición crea su entrada en `incident_comments` (`status_changed`, `resolved` o `reopened`) con `status_from` y `status_to`. Una transición no válida responde 422 `INVALID_TRANSITION`.

### 3.4 Quién puede qué

`IncidentAbilities` calcula las `abilities` de la ficha. La Policy y los endpoints usan las mismas reglas:

| Acción | Regla (además de ver la incidencia) |
|---|---|
| Crear | `incidents.create` y el centro visible y no borrado |
| Editar fecha, título y descripción | (`incidents.update` o ser quien la creó) y no resuelta |
| Pasar a «en curso» | (`incidents.resolve` o ser quien la creó) y estado `open` |
| Resolver | (`incidents.resolve` o ser quien la creó) y no resuelta |
| Reabrir | `incidents.resolve` y resuelta |
| Comentar | `incidents.comment` y no resuelta |
| Editar o borrar un comentario | Ser su autor y no haber pasado 15 minutos desde su creación, o `incidents.update`. En ambos casos, incidencia no resuelta. Solo entradas `comment`. |
| Borrar la incidencia | `incidents.delete` |
| Añadir adjuntos a una incidencia ya creada | La misma regla que editarla |
| Borrar un adjunto | La regla de editar la incidencia o el comentario del que cuelga |

Si se ve la incidencia pero falta el permiso, 403. Si no se ve, 404. Fuera de los 15 minutos, 403 `FORBIDDEN` con el motivo.

### 3.5 Concurrencia

Toda acción (editar, transiciones, comentar, editar o borrar un comentario, borrar) se hace en `DB::transaction` y vuelve a leer la incidencia con `lockForUpdate`, revalidando estado y reglas. El alta obtiene el código con `TenantSequence::next()` dentro de su transacción.

Los archivos subidos se escriben antes de la transacción y se borran si esta falla. Los archivos de una incidencia, un comentario o un adjunto borrados se eliminan del disco solo después del commit.

## 4. API

### 4.1 Endpoints

Todas las rutas van en el grupo `tenant` y declaran `->can(...)`. Están cubiertas por `RouteAuditTest` y por pruebas de aislamiento con `assertTenantIsolation`.

- `GET /incidents` → `{data, meta}`.
  - Filtros: `filter[status]`, `filter[center_id]`, `filter[pharmacy_id]` (centros atendidos por esa farmacia), `filter[from]`/`filter[to]` (sobre `incident_date`, `YYYY-MM-DD`), `filter[mine]=true` (creadas por quien consulta).
  - `search` sobre código y título.
  - Orden por `incident_date`, `created_at`, `code` o `status`; por defecto `-incident_date`.
  - Cada fila: `{id, code, title, status, incident_date, center: {id, name}, created_by: {id, name}, comments_count, created_at}`.
- `POST /incidents` (multipart): `center_id` (`TenantExists` + visible), `incident_date` (no futura), `title` (requerido, ≤160), `description` (requerida, HTML), `attachments[]` (≤10). Responde 201 con la ficha.
- `GET /incidents/{id}` → la ficha:
  - campos de la incidencia;
  - `center: {id, name, visible}`;
  - autor, quien la resolvió;
  - `attachments`;
  - `timeline`: entradas en orden de creación, con autor, `body`, `type`, `status_from`/`status_to`, `edited_at`, adjuntos y `can_edit`/`can_delete` en los `comment`;
  - `abilities: {update, start, resolve, reopen, comment, delete}`.
- `PUT /incidents/{id}`: `incident_date`, `title`, `description`.
- `POST /incidents/{id}/attachments` (multipart): `attachments[]`, respetando el máximo de 10.
- `DELETE /incidents/{id}` → 204.
- `POST /incidents/{id}/start`, `POST /incidents/{id}/resolve` (`resolution_notes` requerido, HTML), `POST /incidents/{id}/reopen` → la ficha.
- `POST /incidents/{id}/comments` (multipart): `body` (requerido, HTML) y `attachments[]` (≤10). Responde 201 con la ficha.
- `PUT /incidents/{id}/comments/{comment}`: `body`. Rellena `edited_at` y responde con la ficha.
- `DELETE /incidents/{id}/comments/{comment}` → 204.
- `GET /incidents/mention-candidates?center_id=&search=`: hasta 20 `{id, name}` de usuarios activos del cliente que ven el centro y tienen `incidents.view`. No exige `users.view` porque no devuelve emails. Exige `incidents.view` y el centro visible para quien pide.
- Adjuntos: la descarga es `GET /files/{id}/url` y el borrado `DELETE /files/{id}`. `FilePolicy` delega en `IncidentPolicy` según el dueño (incidencia o comentario) con las reglas de §3.4.

### 4.2 Menciones

- Al guardar la descripción o un comentario, el servidor extrae los `data-id` de las marcas `<span data-type="mention" data-id="N">` del HTML ya saneado.
- Cada id nuevo (que no estaba ya en ese texto) debe ser un usuario activo del cliente que ve el centro y tiene `incidents.view`. Las menciones que ya estaban se conservan aunque esa persona ya no se pueda mencionar, para no bloquear la edición. Si no, 422 en el campo (`description` o `body`) con el mensaje «No puedes mencionar a este usuario».
- `incident_mentions` se sincroniza con lo que hay en el texto. Las menciones nuevas (las que no estaban antes en ese texto) son las que avisan (§5).
- El nombre visible de la mención se toma del texto guardado. La API no lo reescribe.

### 4.3 Saneado

`IncidentHtml::sanitize()` (con `symfony/html-sanitizer`) lo usan descripción, comentarios y notas de resolución.

**Se permite:**
- `p`, `br`, `strong`, `em`, `ul`, `ol`, `li`;
- `a` con `href` `http(s)` o `mailto`, al que el servidor fuerza `target="_blank"` y `rel="noopener noreferrer"`;
- `span` con `data-type="mention"`, `data-id` y `data-label`.

Las notas de resolución no admiten menciones. Los elementos de formato no permitidos (encabezados, citas, código…) se quitan conservando su texto; `script`, `style`, `iframe` y similares se quitan con su contenido. Un texto que queda vacío tras sanear cuenta como vacío para la validación «requerido».

### 4.4 Purga

`IncidentsPurger` va antes del purgador de centros y de `CoreTenantPurger` en el tag `gesfar.purgers`. Borra menciones, comentarios, incidencias y sus archivos (de la tabla y del disco), y pasa `PurgeTenantsTest`.

## 5. Avisos

Grupo nuevo `incidents` en `NotificationPreferences::GROUPS`. `GET /me/notification-preferences` devuelve `incidents: bool` a quien tiene `incidents.view`, y `null` a quien no. Quien no lo tiene no puede cambiarlo; si lo envía, se ignora, como `billing`.

`IncidentNotifier::notify($incidencia, IncidentNotifier::X, $autor, ...)` es el único punto que decide los destinatarios. Se llama dentro de la transacción de cada acción, y las clases siguen el patrón del 6A: `ShouldQueue`, `ShouldBeEncrypted`, `afterCommit`, `SetTenantContext` y `BellData`.

**Participantes:** quien creó la incidencia, quien ha escrito algún comentario y quien ha sido mencionado en ella.

| `kind` | Evento | Destinatarios | Campana | Email (`incidents`) |
|---|---|---|---|---|
| `incident.created` | Alta | Quienes ven el centro y tienen `incidents.resolve` | Sí | Sí |
| `incident.mentioned` | Mención nueva al crear, editar la descripción o comentar | El mencionado | Sí | Sí |
| `incident.commented` | Comentario nuevo | Participantes | Sí | No |
| `incident.started` | Pasa a «en curso» | Quien la creó | Sí | No |
| `incident.resolved` | Resuelta | Participantes | Sí | Sí |
| `incident.reopened` | Reabierta | Participantes y quienes ven el centro y tienen `incidents.resolve` | Sí | Sí |

**Reglas**
- Nunca se avisa al autor de la acción, a inactivos o borrados, ni a quien no ve la incidencia (`incidents.view` + `isVisibleTo`), evaluado en el momento de la acción.
- **Un aviso por persona y acción:** si alguien está entre los mencionados de esa acción, recibe solo `incident.mentioned`.
- **Texto:** código, centro y autor. Por ejemplo, «Ana Ruiz te ha mencionado en INC-2026-0003 · Residencia Los Olivos» o «INC-2026-0003 · Residencia Los Olivos: resuelta por Luis Gil». Nunca título, descripción, comentarios ni notas. `url` = `/incidencias/{id}`.
- El email usa el mismo texto y un botón a la incidencia.

**Previo:** antes de añadir estas clases, `afterCommit()` pasa al constructor de `BillingNotification` (pendiente del 6A).

## 6. Web

Todo va en `src/features/incidents/`, con los textos en `es.ts`.

### 6.1 Listado

- Entrada «Incidencias» en `tenantNav` con `incidents.view`.
- `/incidencias` usa `useServerList` + `DataTable`.
  - Columnas: código (`LinkCell`), título, centro, estado (chip: abierta `warning`, en curso `info`, resuelta `success`), fecha, autor.
  - Filtros (`FilterSelect`): estado, centro, farmacia, «Creadas por mí» y rango de fechas.
  - Búsqueda con debounce.
- «Nueva incidencia» con `incidents.create`.

### 6.2 Alta y edición

- Páginas `/incidencias/nueva` (admite `?center_id=`) y `/incidencias/[id]/editar`.
- Campos:
  - centro (desplegable de centros visibles);
  - fecha (por defecto hoy, no futura);
  - título, con la ayuda «No incluyas nombres de pacientes»;
  - descripción;
  - adjuntos, solo en el alta.
- 422 con `applyFieldErrors`, `useStepFocus` y `useUnsavedChangesGuard`.

### 6.3 Editor

`RichTextEditor` (Tiptap 3: StarterKit reducido, Link y Mention):
- barra con negrita, cursiva, lista con viñetas, lista numerada y enlace;
- @ abre la lista de `GET /incidents/mention-candidates` (con debounce) para el centro elegido; sin centro, la lista dice «Elige primero un centro»;
- nombre accesible y `aria-invalid` en error;
- modo solo lectura para mostrar el HTML guardado, sin `dangerouslySetInnerHTML`.

### 6.4 Ficha `/incidencias/[id]`

- **Cabecera:** código, título y chip de estado; centro (enlace si `center.visible`), fecha y autor; botones según `abilities` (Editar, Pasar a en curso, Resolver, Reabrir, Borrar).
- **Contenido:** descripción en solo lectura y adjuntos (`IncidentAttachments`): las imágenes con miniatura (`useSignedFileUrl`), que se abren con `openUrl()`; el resto con icono y nombre. Con `abilities.update`, «Añadir adjuntos» y borrar.
- **Si está resuelta:** recuadro con las notas, quién y cuándo.
- **Línea de tiempo:**
  - comentarios con autor, hora relativa, «(editado)», adjuntos y Editar/Borrar según `can_edit`/`can_delete`;
  - entradas de estado como líneas breves («Luis Gil la pasó a en curso»).
- **Comentar:** caja al final (editor, adjuntos y «Comentar») si `abilities.comment`.
- **Diálogos:** Resolver (notas obligatorias, editor); Reabrir y Borrar (confirmación; Borrar avisa de que no se puede deshacer). Un 422 `INVALID_TRANSITION` muestra el mensaje y vuelve a pedir la ficha.

### 6.5 Otros

- **Pestaña «Incidencias» de la ficha del centro:** listado con `filter[center_id]` y «Nueva incidencia» con el centro elegido.
- **Perfil:** interruptor «Incidencias» en «Avisos por email» si la API envía `incidents` distinto de `null`.

## 7. Pruebas

**API**
- Aislamiento entre clientes en todas las rutas.
- Visibilidad: la técnica solo ve las incidencias de sus centros, y las de un centro borrado no se ven.
- Cada regla de §3.4, incluida la ventana de 15 minutos (con el reloj simulado).
- Transiciones válidas y no válidas, y entradas en la línea de tiempo.
- Saneado: scripts, atributos de evento y `javascript:` eliminados; texto vacío tras sanear rechazado.
- Cifrado: la columna en la base no contiene el texto en claro.
- Menciones: válidas, no válidas (422), sincronización al editar, y que solo avisan las nuevas.
- Avisos: cada `kind` llega a sus destinatarios y no al autor, a inactivos ni a quien no ve; la regla de un aviso por persona; preferencia `incidents`.
- Si la transacción se deshace, no hay aviso ni archivo.
- Adjuntos: límite de 10, tipo por contenido, borrado del disco tras el commit.
- Candidatos a mención.
- Purga, `RouteAuditTest`, `afterCommit` en `BillingNotification`.

**Web**
- Listado con filtros.
- Formulario (validación, 422, centro de la URL).
- Editor (barra, menciones con el centro, solo lectura).
- Ficha según `abilities`, diálogos, comentarios (editar y borrar), adjuntos, pestaña del centro y preferencia.

**Navegador**
- El caso de éxito de §1, con los emails en Mailtrap.
- Otra técnica sin ese centro no ve la incidencia.
- La descripción aparece cifrada en la base.

## 8. Planes

- **6B-1, API:**
  - `afterCommit` en `BillingNotification`;
  - modelo, cifrado y saneado;
  - visibilidad, reglas y estados;
  - endpoints de incidencias y comentarios;
  - menciones y candidatos;
  - adjuntos;
  - avisos y preferencia;
  - purga.
- **6B-2, web:**
  - editor;
  - listado y menú;
  - alta y edición;
  - ficha, línea de tiempo y diálogos;
  - pestaña del centro y preferencia.

Ambos van en la rama `feature/hito6b-incidencias` y se fusionan juntos. Ninguna tarea ejecuta comandos destructivos contra la base de desarrollo (`gesfar`): las comprobaciones de migraciones van contra `gesfar_test`.

## 9. Pendientes para el hito 7

- Guardar `APP_KEY` (y las anteriores, `APP_PREVIOUS_KEYS`) fuera del servidor y aparte de las copias: sin ella, lo cifrado no se puede recuperar.
