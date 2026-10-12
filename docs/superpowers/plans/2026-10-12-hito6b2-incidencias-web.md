# Hito 6B-2: Plan de implementación de las incidencias en la web

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo (Goal):** que cada usuario del cliente registre y siga en la web las incidencias de sus centros: listado `/incidencias` con filtros, alta y edición con editor de texto con formato y menciones, ficha con adjuntos, recuadro de resolución, línea de tiempo con comentarios y diálogos de resolver, reabrir y borrar, pestaña «Incidencias» en la ficha del centro e interruptor «Incidencias» en «Avisos por email».

**Arquitectura (Architecture):**
- Una feature `src/features/incidents/` que imita a `shipments`: `api.ts` (TanStack Query con `useApi()` e `incidentKeys`; las acciones que devuelven la ficha la guardan en caché y, si fallan, la vuelven a pedir), `labels.ts`, `schemas.ts` (Zod + paso de 422 de adjuntos a su campo), componentes de listado, formulario, ficha y diálogos, y páginas finas en `src/app/(app)/(main)/incidencias`.
- El editor vive en `features/incidents/editor/`: `richTextExtensions()` (StarterKit 3 reducido a lo que conserva el saneado de la API + `Mention`), `RichTextEditor` (barra, enlace, menciones con los candidatos de React Query, el teclado y los atributos ARIA de combobox en el propio editor; `MentionMenu` solo pinta la lista) y `RichTextView` (el mismo esquema en solo lectura, sin `dangerouslySetInnerHTML`). Tiptap se prueba de verdad en jsdom con tres piezas de geometría en `vitest.setup.ts` (comprobado antes de escribir este plan: escribir, la barra, las menciones con @ y el teclado funcionan).
- Los adjuntos nuevos viajan en la misma petición multipart (`attachments[]`) del alta, del comentario y de «Añadir adjuntos»; se descargan con la URL firmada (`useSignedFileUrl` para las miniaturas, `useFileUrl` + `openUrl()` para el resto) y se borran con `DELETE /files/{id}`.
- Los botones de la ficha salen solo de `abilities` y los de cada comentario de `can_edit`/`can_delete`. Un 422 `INVALID_TRANSITION` o el 403 `FORBIDDEN` de los 15 minutos se avisan con el mensaje de la API y la ficha se vuelve a pedir (`onError`/`onSettled` de las mutaciones).

**Stack técnico (Tech Stack):** Next.js 16 (App Router), React 19 con React Compiler, MUI 7 y MUI X DataGrid 8, TanStack Query 5, React Hook Form + Zod 4, NextAuth 4, notistack, Vitest + Testing Library (jsdom), pnpm 11. Dependencias nuevas: Tiptap 3.31.4 (`@tiptap/react`, `@tiptap/pm`, `@tiptap/core`, `@tiptap/starter-kit`, `@tiptap/extension-mention`, `@tiptap/suggestion`).

**Especificación (Spec):** `docs/superpowers/specs/2026-10-12-gesfar-hito6b-incidencias-design.md` (§6 es la web; la parte «Web» y «Navegador» de §7). El contrato de la API es la sección «Contrato para la web (6B-2)» de `docs/superpowers/plans/2026-10-12-hito6b1-incidencias-api.md`: los tipos de este plan lo copian tal cual. Las tareas 1–7 se prueban con la API simulada; la prueba en el navegador (tarea 8) necesita la API de 6B-1 terminada.

## Desviaciones del contrato

Ninguna en rutas, cuerpos ni campos: los tipos de `src/lib/api/types.ts` copian el contrato de 6B-1 (incluida la forma uniforme de la línea de tiempo, `center.visible`, los 422 en `attachments`/`attachments.N`, el 403 `FORBIDDEN` de los 15 minutos y el 422 `INVALID_TRANSITION`). Concreciones de la web donde la spec no llega:
- **«Nueva incidencia» exige `incidents.create` y `centers.view`** (el botón y la página `/incidencias/nueva`, que responde 404 sin cualquiera de los dos). El desplegable de centros sale de `GET /centers` (`useCenterChoices`, los 100 primeros por nombre), que exige `centers.view`; sin él no habría centro que elegir. Los roles base que crean (Titular, Farmacéutico, Técnico) lo tienen.
- **`?center_id=`:** si no está entre esos 100, se pide su ficha (`useCenter`) y se añade a la lista, para que «Nueva incidencia» desde la ficha de cualquier centro funcione; si no se ve (404), se ignora. Con un único centro visible, llega elegido. Un valor no numérico se ignora (`parseId`). En la edición el centro no se cambia (se muestra como texto), así que no depende de esa lista. El selector limitado a 100 queda en el backlog.
- **La página de edición exige solo `incidents.view`:** quien la creó la edita sin `incidents.update` (spec §3.4); decide `abilities.update` (si es `false`, aviso y enlace a la ficha).
- **Notas de resolución sin menciones:** el editor del diálogo «Resolver» no ofrece @ (la API no crea menciones en las notas; decisión 3 de 6B-1).
- **Los adjuntos de un comentario se borran con su `can_edit`** (decisión 13 de 6B-1: la regla de editar ese comentario).
- **Diálogos de resolver y editar comentario:** un 422 `INVALID_TRANSITION` o un 403 `FORBIDDEN` cierran el diálogo, se avisa con el mensaje de la API y la ficha se vuelve a pedir. Escape con la lista de menciones abierta solo cierra la lista, no el diálogo.
- **Borrar una incidencia invalida también la campana** (`notificationKeys.unreadCount` y `notificationKeys.lists`): la API borra sus avisos.
- **Enlaces del editor:** solo `http(s)://` y `mailto:` (el diálogo de enlace y `isAllowedUri` de la extensión, que también filtra lo que llega al pegar o al mostrar HTML guardado); `www.x.es` pasa a `https://www.x.es`; `//host` y `javascript:` se quedan en texto. La extensión Link llega con StarterKit 3 (no hace falta `@tiptap/extension-link` como dependencia directa).
- Las comparaciones con HTML devuelto por la API no se hacen en crudo: el saneador codifica `@`, `"`, `+`, `=` y `` ` `` como entidades. Las pruebas comparan texto visible, o usan fixtures con el HTML tal como lo devuelve la API.

## Global Constraints (restricciones globales)

- Se mantienen las reglas de la web de `CLAUDE.md`:
  - TS estricto, sin `any` ni `@ts-ignore`; `import type` para los tipos (`@typescript-eslint/consistent-type-imports`);
  - todos los textos en `src/i18n/es.ts` (bloque `incidents`, `nav.incidents`, `centers.tabs.incidents`, `notifications.email.incidents`);
  - TanStack Query con `useApi()` y claves por feature (`incidentKeys`); listados con `useServerList` + `DataTable` + `FilterSelect`, `sortingOrder` de `DataTable`, solo columnas ordenables que admite la API (`code`, `status`, `incident_date`, `created_at`) y orden por defecto `-incident_date`;
  - React Compiler: nada de `watch()` (usar `useWatch`), ni `setState` síncrono dentro de un `useEffect`, ni escribir refs durante el render (los refs que se escriben en efectos acaban en `Ref`);
  - páginas de servidor finas: `requireTenantPermission(...)` + `parseId()`; nunca `component={Link}` de `next/link` en un componente de MUI dentro de una página de servidor (lo hacen los componentes `'use client'`);
  - 422 con `applyFieldErrors` (vía `applyIncidentErrors`/`useActionRunner`); los que no corresponden a un campo, aviso con notistack; formularios y diálogos con `useStepFocus` y `shouldFocusError: false`; alta y edición con `useUnsavedChangesGuard`;
  - imágenes privadas con `useSignedFileUrl`; abrir con `openUrl()` (tras un `await`, además aviso con enlace directo, como `FileList`); todo control propio con error pone `aria-invalid` (el editor lo pone en su `contenteditable`, con `tabindex="0"` salvo desactivado, que lleva `aria-disabled` y `aria-readonly`).
- Spec §6.3: el editor no admite imágenes, títulos, citas, código, tachado, subrayado ni líneas: solo `p`, `br`, `strong`, `em`, `ul`, `ol`, `li`, `a` y la marca de mención `<span data-type="mention" data-id="N" data-label="Nombre">@Nombre</span>`. El HTML guardado se muestra con `RichTextView`, nunca con `dangerouslySetInnerHTML`.
- Chips de estado (spec §6.1): abierta `warning`, en curso `info`, resuelta `success`. Ayuda del título: «No incluyas nombres de pacientes». Sin centro, la lista de menciones dice «Elige primero un centro».
- Máximo 10 adjuntos por incidencia o comentario; 10 MB por archivo y los tipos de `features/files/rules.ts` (la API lo vuelve a comprobar por el contenido).
- **Única dependencia nueva:** Tiptap 3.31.4 (los seis paquetes de arriba). Ninguna otra.
- **Ningún comando destructivo contra la base de desarrollo `gesfar`** (ni `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, `DROP` ni seeders que vacían tablas). Este plan no toca la API; la prueba en el navegador usa la base de desarrollo tal cual, solo con altas por la interfaz y `LocalDemoSeeder` si hace falta un cliente de prueba.
- `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test` en verde al final de cada tarea; `pnpm build` además en la tarea 8.
- Commits convencionales en español (`feat(web): …`, `test(web): …`, `docs: …`) con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Todos los comandos se lanzan desde `web/`; los de git, desde la raíz (`cd ..`).

## Review Focus (puntos de atención en la revisión)

1. **Escribir deprisa en un editor controlado.** Si `useEditor` recibe opciones nuevas en cada render (extensiones recreadas, `content: value`) o un efecto recarga `value` mientras se escribe, Tiptap redibuja el documento antes de leer la tecla siguiente y se pierden letras alternas («Nevera rota» → «Nvroa»; ocurrió al preparar este plan). Extensiones y contenido inicial se fijan al montar, `editorProps` va memorizado y `value` solo se recarga si el editor no tiene el foco. Lo prueba la tarea 2 (`RichTextEditor.test.tsx`, con el editor controlado por un `useState`).
2. **HTML con elementos que la API no conserva** (títulos, citas, código, tachado, `<script>`, `<img onerror>`): el esquema del editor solo tiene lo permitido, así que al pegarlo o al mostrar un HTML antiguo se queda el texto sin ese formato y nunca se pinta un script ni una imagen. Lo prueba la tarea 2 (`extensions.test.ts`, que fija los nodos y marcas del esquema, y `RichTextView.test.tsx`).
3. **422 de adjuntos y menciones en el alta y en un comentario.** `attachments.1` («el tipo no está permitido») no corresponde a ningún control: se lleva a `attachments` con el nombre del archivo; «No puedes mencionar a este usuario» se pinta en el editor y el foco va al primer campo con error. Lo prueban la tarea 4 (`schemas.test.ts`, `IncidentForm.test.tsx`) y la tarea 5 (`CommentBox.test.tsx`, `IncidentAttachments.test.tsx`).
4. **El estado cambia entre medias** (otro usuario la resuelve, o pasan los 15 minutos de un comentario): la acción responde 422 `INVALID_TRANSITION` o 403 `FORBIDDEN`, se avisa con el mensaje de la API, el diálogo (resolver, editar comentario) se cierra y la ficha se vuelve a pedir para que desaparezcan los botones. Lo prueban la tarea 1 (`api.test.tsx`: `onError`/`onSettled` invalidan la ficha), la 5 (`IncidentTimeline.test.tsx`, `EditCommentDialog.test.tsx`) y la 6 (`IncidentDetail.test.tsx`, `ResolveDialog.test.tsx`).
5. **`?center_id=` fuera de la lista** (un centro más allá de los 100 primeros, de otro cliente, que ya no se ve, `abc`): el alta no se monta con un valor fuera del desplegable (MUI avisaría de «out-of-range» y se enviaría un centro que la API rechaza). Si el centro existe y se ve, se pide su ficha y se añade elegido; si no, se ignora y con un solo centro visible se elige ese. Lo prueba la tarea 4 (`IncidentViews.test.tsx`; la página pasa por `parseId`).

## Mapa de archivos

| Tarea | Crear | Modificar |
|---|---|---|
| 1 | `features/incidents/{api.ts,api.test.tsx,labels.ts}` | `package.json`, `pnpm-lock.yaml`, `lib/api/types.ts`, `i18n/es.ts`, `test/fixtures.ts` |
| 2 | `features/incidents/editor/{extensions.ts,extensions.test.ts,html.ts,RichTextEditor.tsx,RichTextEditor.test.tsx,MentionMenu.tsx,LinkDialog.tsx,RichTextView.tsx,RichTextView.test.tsx}` | `vitest.setup.ts` |
| 3 | `features/incidents/{columns.tsx,IncidentsTable.tsx,IncidentsTable.test.tsx}`, `app/(app)/(main)/incidencias/page.tsx` | `features/navigation/{nav.ts,nav.test.ts}` |
| 4 | `features/incidents/{schemas.ts,schemas.test.ts,AttachmentPicker.tsx,AttachmentPicker.test.tsx,IncidentForm.tsx,IncidentForm.test.tsx,NewIncidentView.tsx,IncidentEditView.tsx,IncidentViews.test.tsx}`, `app/(app)/(main)/incidencias/{nueva/page.tsx,[id]/editar/page.tsx}` | `lib/dateTime.ts`, `lib/dateTime.test.ts` |
| 5 | `features/incidents/{AttachmentList.tsx,IncidentAttachments.tsx,IncidentAttachments.test.tsx,IncidentTimeline.tsx,IncidentTimeline.test.tsx,CommentBox.tsx,CommentBox.test.tsx,dialogs/stale.ts,dialogs/EditCommentDialog.tsx,dialogs/EditCommentDialog.test.tsx}` | `features/incidents/schemas.ts` |
| 6 | `features/incidents/{IncidentDetail.tsx,IncidentDetail.test.tsx,dialogs/ResolveDialog.tsx,dialogs/ResolveDialog.test.tsx}`, `app/(app)/(main)/incidencias/[id]/page.tsx` | `features/incidents/schemas.ts` |
| 7 | — | `lib/api/types.ts`, `features/centers/{CenterDetail.tsx,CenterDetail.test.tsx}`, `features/notifications/{preferences.ts,preferences.test.ts,NotificationPreferencesCard.tsx,NotificationPreferencesCard.test.tsx}` |
| 8 | — | `CLAUDE.md`, `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md` |

(Rutas de código relativas a `web/src/`, salvo `package.json`, `pnpm-lock.yaml` y `vitest.setup.ts`, que están en `web/`.)

## Orden de las tareas (respecto al encargo)

Se sigue el orden propuesto con dos cambios. **La ficha se parte en dos tareas por piezas** (5: adjuntos, línea de tiempo, comentarios y editar comentario; 6: la ficha que las monta, el diálogo «Resolver», reabrir y borrar): `IncidentDetail` importa todas esas piezas, así que montarla al final deja cada pieza con su prueba aislada y la tarea 6 prueba solo la composición y las acciones de la cabecera. Por eso **el diálogo de editar un comentario va con la línea de tiempo** (tarea 5) y no con los de la cabecera. **El cambio de `NotificationPreferences` va en la tarea 7** (no en la 1 con el resto de tipos): añadir `incidents` al tipo rompe el `typecheck` de las pruebas de preferencias hasta que se actualizan, y así cada tarea acaba en verde.

---

### Task 1: Dependencias Tiptap, tipos, textos, fixtures y API de incidencias

**Files:**
- Modify: `web/package.json`, `web/pnpm-lock.yaml` (Tiptap)
- Modify: `web/src/lib/api/types.ts` (`StoredFile.category` y tipos de incidencias)
- Modify: `web/src/i18n/es.ts` (`nav.incidents`, `centers.tabs.incidents`, bloque `incidents`, `notifications.email.incidents`)
- Modify: `web/src/test/fixtures.ts` (`NO_INCIDENT_ABILITIES`, `makeAttachment`, `makeIncidentEntry`, `makeIncident`, `makeIncidentListItem`)
- Create: `web/src/features/incidents/api.ts`, `web/src/features/incidents/labels.ts`
- Test: `web/src/features/incidents/api.test.tsx`

**Interfaces:**
- Consumes: `useApi` (`@/lib/api/useApi`), `toListQuery`, `ListParams` (`@/lib/api/list`), `NamedRef`, `Paginated`, `StoredFile` (`@/lib/api/types`), `notificationKeys` (`@/features/notifications/api`), `FilterOption`, `ChipColor`.
- Produces:
  - Tipos: `IncidentStatus`, `IncidentListItem`, `IncidentEntryType`, `IncidentTimelineEntry`, `IncidentAbility`, `IncidentAbilities`, `Incident`, `IncidentPayload = {incident_date; title; description}`, `NewIncidentPayload = IncidentPayload & {center_id: number; attachments: File[]}`; `StoredFile.category` admite `'attachment'`.
  - `features/incidents/api.ts`: `IncidentFilters = {status: '' | IncidentStatus; center_id; pharmacy_id; from; to; mine: '' | 'true'}`, `IncidentListParams`, `IncidentAction = 'start' | 'resolve' | 'reopen'`, `EMPTY_INCIDENT_FILTERS`, `incidentKeys` (`all`, `lists`, `list(params)`, `detail(id)`, `mentionCandidates(centerId, search)`), `useIncidents(params)`, `useIncident(id, enabled = true, options: {refetchOnWindowFocus?: boolean} = {})`, `useMentionCandidates(centerId: number | null, search: string, enabled: boolean)` (query de `NamedRef[]`; conserva la lista anterior mientras cambia la búsqueda, nunca la de otro centro), `useCreateIncident()` (`NewIncidentPayload → Incident`), `useUpdateIncident(id)` (`IncidentPayload → Incident`), `useIncidentTransition(id)` (`{action, body?: {resolution_notes}} → Incident`), `useAddIncidentAttachments(id)` (`File[] → Incident`), `useCreateIncidentComment(id)` (`{body, attachments: File[]} → Incident`), `useUpdateIncidentComment(id)` (`{commentId, body} → Incident`), `useDeleteIncidentComment(id)` (`commentId → void`), `useDeleteIncidentAttachment(id)` (`fileId → void`), `useDeleteIncident(id)` (`() → void`).
  - `features/incidents/labels.ts`: `INCIDENT_STATUSES`, `STATUS_COLORS`, `statusLabel(status)`, `STATUS_OPTIONS`, `MAX_ATTACHMENTS = 10`.
  - `es.incidents.*`, `es.nav.incidents`, `es.centers.tabs.incidents`, `es.notifications.email.incidents`.
  - Fixtures: `NO_INCIDENT_ABILITIES`, `makeAttachment(overrides?)`, `makeIncidentEntry(overrides?)`, `makeIncident(overrides?)`, `makeIncidentListItem(overrides?)`.

- [ ] **Step 1: Instalar Tiptap**

Run: `pnpm add @tiptap/react@3.31.4 @tiptap/pm@3.31.4 @tiptap/core@3.31.4 @tiptap/starter-kit@3.31.4 @tiptap/extension-mention@3.31.4 @tiptap/suggestion@3.31.4`
Expected: `dependencies:` lista los seis paquetes en `3.31.4` y `package.json` los guarda con esa versión exacta. `@tiptap/core` y `@tiptap/suggestion` son dependencias de pares (peer) de `@tiptap/react` y `@tiptap/extension-mention`; se declaran porque el código y las pruebas importan de `@tiptap/core`. Después: `pnpm audit --prod` → `No known vulnerabilities found`.

- [ ] **Step 2: Tipos de la API**

En `web/src/lib/api/types.ts`, en `StoredFile`, sustituir `category: 'document' | 'avatar'` por:

```ts
  /** `attachment`: adjuntos de incidencias y de sus comentarios (hito 6B). */
  category: 'document' | 'avatar' | 'attachment'
```

y añadir al final del archivo:

```ts
export type IncidentStatus = 'open' | 'in_progress' | 'resolved'

/** Fila de `GET /incidents` (contrato 6B-1). `incident_date` en `YYYY-MM-DD`. */
export type IncidentListItem = {
  id: number
  code: string
  title: string
  status: IncidentStatus
  incident_date: string
  center: NamedRef
  created_by: NamedRef
  /** Solo las entradas `comment` de la línea de tiempo. */
  comments_count: number
  created_at: string
}

export type IncidentEntryType = 'comment' | 'status_changed' | 'resolved' | 'reopened'

/**
 * Entrada de la línea de tiempo. Todas llevan las mismas claves: `body` solo en `comment` y `resolved` (sus notas);
 * `attachments`, `can_edit` y `can_delete` solo tienen contenido en `comment`.
 */
export type IncidentTimelineEntry = {
  id: number
  type: IncidentEntryType
  author: NamedRef
  body: string | null
  status_from: IncidentStatus | null
  status_to: IncidentStatus | null
  edited_at: string | null
  created_at: string
  attachments: StoredFile[]
  can_edit: boolean
  can_delete: boolean
}

export type IncidentAbility = 'update' | 'start' | 'resolve' | 'reopen' | 'comment' | 'delete'

/** Lo que puede hacer quien consulta: permiso + autoría + estado (contrato 6B-1). */
export type IncidentAbilities = Record<IncidentAbility, boolean>

/** Ficha (`GET /incidents/{id}` y respuesta de las acciones). El HTML llega ya saneado por la API. */
export type Incident = {
  id: number
  code: string
  title: string
  status: IncidentStatus
  incident_date: string
  description: string
  resolution_notes: string | null
  resolved_at: string | null
  resolved_by: NamedRef | null
  /** `visible`: quien consulta puede abrir la ficha del centro (enlace). */
  center: NamedRef & { visible: boolean }
  created_by: NamedRef
  attachments: StoredFile[]
  /** De la más antigua a la más reciente. */
  timeline: IncidentTimelineEntry[]
  abilities: IncidentAbilities
  created_at: string
  updated_at: string
}

/** Cuerpo de `PUT /incidents/{id}`; el alta añade `center_id` y `attachments[]` (multipart). */
export type IncidentPayload = { incident_date: string; title: string; description: string }

export type NewIncidentPayload = IncidentPayload & { center_id: number; attachments: File[] }
```

- [ ] **Step 3: Textos**

En `web/src/i18n/es.ts`:
- en `nav`, tras `shipments: 'Albaranes',`, añadir `incidents: 'Incidencias',`;
- en `centers.tabs`, tras `shipments: 'Albaranes',`, añadir `incidents: 'Incidencias',`;
- en `notifications.email`, tras `billing: 'Facturación',`, añadir `incidents: 'Incidencias',`;
- justo antes de `notifications: {`, añadir el bloque:

```ts
  incidents: {
    title: 'Incidencias',
    detailTitle: 'Incidencia',
    new: 'Nueva incidencia',
    edit: 'Editar incidencia',
    editTitle: (code: string) => `Editar ${code}`,
    statuses: { open: 'Abierta', in_progress: 'En curso', resolved: 'Resuelta' },
    columns: { code: 'Código', title: 'Título', center: 'Centro', date: 'Fecha', author: 'Creada por' },
    filters: {
      center: 'Centro',
      pharmacy: 'Farmacia',
      mine: 'Creadas por mí',
      dateFrom: 'Desde',
      dateTo: 'Hasta',
    },
    fields: {
      center_id: 'Centro',
      incident_date: 'Fecha',
      title: 'Título',
      titleHelp: 'No incluyas nombres de pacientes.',
      description: 'Descripción',
      attachments: 'Adjuntos',
    },
    validation: {
      futureDate: 'La fecha no puede ser posterior a hoy.',
      date: 'Introduce una fecha válida.',
      textRequired: 'Escribe el texto.',
      textTooLong: 'El texto es demasiado largo.',
      tooManyFiles: (max: number) => `Puedes adjuntar como máximo ${max} archivos.`,
    },
    create: 'Crear incidencia',
    saveChanges: 'Guardar cambios',
    created: (code: string) => `Incidencia ${code} creada.`,
    updated: 'Incidencia guardada.',
    unsavedConfirm: 'Hay cambios sin guardar. Si sales, se perderán. ¿Salir?',
    notEditable: 'Esta incidencia ya no se puede editar.',
    backToDetail: 'Volver a la incidencia',
    noCenters: 'No hay centros en los que puedas abrir incidencias.',
    createdBy: (name: string) => `Creada por ${name}`,
    description: 'Descripción',
    actions: {
      start: 'Pasar a en curso',
      resolve: 'Resolver',
      reopen: 'Reabrir',
    },
    done: {
      start: 'Incidencia en curso.',
      resolve: 'Incidencia resuelta.',
      reopen: 'Incidencia reabierta.',
    },
    resolveTitle: 'Resolver incidencia',
    resolutionNotes: 'Notas de resolución',
    reopenTitle: 'Reabrir incidencia',
    reopenConfirm: (code: string) =>
      `${code} volverá a estar abierta. Las notas de resolución seguirán en la línea de tiempo. ¿Continuar?`,
    deleteTitle: 'Eliminar incidencia',
    deleteConfirm: (code: string) =>
      `Se eliminará ${code} con sus comentarios y adjuntos. No se puede deshacer. ¿Continuar?`,
    deleted: (code: string) => `Incidencia ${code} eliminada.`,
    resolution: {
      title: 'Resolución',
      meta: (by: string, date: string) => `Resuelta por ${by} el ${date}`,
    },
    attachments: {
      title: 'Adjuntos',
      empty: 'Sin adjuntos.',
      add: 'Añadir adjuntos',
      choose: 'Añadir archivos',
      adding: 'Subiendo adjuntos',
      added: (count: number) => (count === 1 ? 'Adjunto añadido.' : `${count} adjuntos añadidos.`),
      remove: (name: string) => `Quitar ${name}`,
      openAria: (name: string) => `Abrir ${name}`,
      deleteAria: (name: string) => `Eliminar ${name}`,
      deleteTitle: 'Eliminar adjunto',
      deleteConfirm: (name: string) => `Se eliminará «${name}» y no se podrá recuperar. ¿Continuar?`,
      deleted: 'Adjunto eliminado.',
      full: (max: number) => `Esta incidencia ya tiene ${max} adjuntos, el máximo.`,
      tooMany: (max: number) => `Puedes adjuntar como máximo ${max} archivos.`,
      room: (room: number) =>
        room === 1 ? 'Solo cabe 1 archivo más: elige menos.' : `Solo caben ${room} archivos más: elige menos.`,
      rules: (max: number) =>
        `Hasta ${max} archivos: PDF, imágenes (JPG, PNG o WEBP), Word, Excel u OpenDocument. Máximo 10 MB cada uno.`,
      loadError: 'No se ha podido cargar la imagen.',
    },
    timeline: {
      title: 'Actividad',
      empty: 'Todavía no hay comentarios.',
      edited: '(editado)',
      statusChanged: (author: string, to: string) => `${author} la pasó a ${to}`,
      resolved: (author: string) => `${author} la resolvió`,
      reopened: (author: string) => `${author} la reabrió`,
      notesOf: (author: string) => `Notas de resolución de ${author}`,
      editAria: (author: string) => `Editar el comentario de ${author}`,
      deleteAria: (author: string) => `Eliminar el comentario de ${author}`,
    },
    comments: {
      label: 'Comentario',
      submit: 'Comentar',
      added: 'Comentario publicado.',
      editTitle: 'Editar comentario',
      updated: 'Comentario guardado.',
      deleteTitle: 'Eliminar comentario',
      deleteConfirm: 'Se eliminará el comentario con sus adjuntos. ¿Continuar?',
      deleted: 'Comentario eliminado.',
      closed: 'La incidencia está resuelta: no admite comentarios.',
    },
    editor: {
      toolbar: (label: string) => `Formato de ${label}`,
      bold: 'Negrita',
      italic: 'Cursiva',
      bulletList: 'Lista con viñetas',
      orderedList: 'Lista numerada',
      link: 'Enlace',
      linkTitle: 'Enlace',
      linkUrl: 'Dirección (https://… o mailto:…)',
      linkInvalid: 'Escribe una dirección que empiece por http://, https:// o mailto:.',
      linkApply: 'Aplicar',
      linkRemove: 'Quitar enlace',
      mentions: 'Personas que puedes mencionar',
      chooseCenterFirst: 'Elige primero un centro',
      searching: 'Buscando…',
      noMatches: 'Nadie coincide con la búsqueda.',
      mentionHelp: 'Escribe @ para mencionar a alguien.',
    },
  },
```

- [ ] **Step 4: Fixtures**

En `web/src/test/fixtures.ts`, añadir a la importación de tipos `Incident`, `IncidentAbilities`, `IncidentListItem`, `IncidentTimelineEntry` y `StoredFile` (en orden alfabético) y, al final del archivo:

```ts
export const NO_INCIDENT_ABILITIES: IncidentAbilities = {
  update: false,
  start: false,
  resolve: false,
  reopen: false,
  comment: false,
  delete: false,
}

/** Adjunto de una incidencia o de un comentario (`FileResource`, categoría `attachment`). */
export function makeAttachment(overrides: Partial<StoredFile> = {}): StoredFile {
  return {
    id: 31,
    category: 'attachment',
    original_name: 'parte.pdf',
    mime: 'application/pdf',
    size: 48213,
    uploaded_by: { id: 9, name: 'Ana Ruiz' },
    created_at: '2026-10-12T10:00:00+00:00',
    ...overrides,
  }
}

export function makeIncidentEntry(overrides: Partial<IncidentTimelineEntry> = {}): IncidentTimelineEntry {
  return {
    id: 40,
    type: 'comment',
    author: { id: 7, name: 'Luis Gil' },
    body: '<p>Voy para allá.</p>',
    status_from: null,
    status_to: null,
    edited_at: null,
    created_at: '2026-10-12T10:30:00+00:00',
    attachments: [],
    can_edit: false,
    can_delete: false,
    ...overrides,
  }
}

/** Una incidencia abierta con un adjunto y un comentario, como la devuelve `GET /incidents/{id}` (contrato 6B-1). */
export function makeIncident(overrides: Partial<Incident> = {}): Incident {
  return {
    id: 12,
    code: 'INC-2026-0003',
    title: 'Nevera de la planta 2 sin frío',
    status: 'open',
    incident_date: '2026-10-12',
    description: '<p>No enfría desde <strong>anoche</strong>.</p>',
    resolution_notes: null,
    resolved_at: null,
    resolved_by: null,
    center: { id: 4, name: 'Residencia Los Olivos', visible: true },
    created_by: { id: 9, name: 'Ana Ruiz' },
    attachments: [makeAttachment()],
    timeline: [makeIncidentEntry()],
    abilities: { update: true, start: true, resolve: true, reopen: false, comment: true, delete: true },
    created_at: '2026-10-12T10:00:00+00:00',
    updated_at: '2026-10-12T10:30:00+00:00',
    ...overrides,
  }
}

export function makeIncidentListItem(overrides: Partial<IncidentListItem> = {}): IncidentListItem {
  return {
    id: 12,
    code: 'INC-2026-0003',
    title: 'Nevera de la planta 2 sin frío',
    status: 'open',
    incident_date: '2026-10-12',
    center: { id: 4, name: 'Residencia Los Olivos' },
    created_by: { id: 9, name: 'Ana Ruiz' },
    comments_count: 2,
    created_at: '2026-10-12T10:00:00+00:00',
    ...overrides,
  }
}
```

- [ ] **Step 5: Escribir la prueba de la API (falla)**

Crear `web/src/features/incidents/api.test.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { notificationKeys } from '@/features/notifications/api'
import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'

import {
  EMPTY_INCIDENT_FILTERS,
  incidentKeys,
  useAddIncidentAttachments,
  useCreateIncident,
  useCreateIncidentComment,
  useDeleteIncident,
  useDeleteIncidentAttachment,
  useDeleteIncidentComment,
  useIncidents,
  useIncidentTransition,
  useMentionCandidates,
  useUpdateIncidentComment,
} from './api'

const get = vi.fn()
const post = vi.fn()
const put = vi.fn()
const del = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, post, put, delete: del }) }))

const page = <T,>(data: T[]) => ({ data, meta: { current_page: 1, per_page: 25, total: data.length, last_page: 1 } })

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

const file = (name: string) => new File(['x'], name, { type: 'application/pdf' })

describe('API de incidencias', () => {
  beforeEach(() => vi.clearAllMocks())

  it('el listado envía búsqueda, orden y los filtros con sus nombres de la API', async () => {
    get.mockResolvedValue({ data: page([]) })
    const { wrapper } = setup()

    const { result } = renderHook(
      () =>
        useIncidents({
          page: 1,
          perPage: 25,
          search: 'nevera',
          sort: '-incident_date',
          filters: { ...EMPTY_INCIDENT_FILTERS, status: 'open', center_id: '4', from: '2026-10-01', mine: 'true' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledWith('/incidents', {
      params: {
        page: 1,
        per_page: 25,
        search: 'nevera',
        sort: '-incident_date',
        'filter[status]': 'open',
        'filter[center_id]': '4',
        'filter[pharmacy_id]': undefined,
        'filter[from]': '2026-10-01',
        'filter[to]': undefined,
        'filter[mine]': 'true',
      },
    })
  })

  it('los candidatos a mención solo se piden con centro', async () => {
    get.mockResolvedValue({ data: { data: [{ id: 7, name: 'Luis Gil' }] } })
    const { wrapper } = setup()

    const without = renderHook(() => useMentionCandidates(null, 'lu', true), { wrapper })
    expect(without.result.current.fetchStatus).toBe('idle')

    const { result } = renderHook(() => useMentionCandidates(4, 'lu', true), { wrapper })
    await waitFor(() => expect(result.current.data).toEqual([{ id: 7, name: 'Luis Gil' }]))
    expect(get).toHaveBeenCalledTimes(1)
    expect(get).toHaveBeenCalledWith('/incidents/mention-candidates', { params: { center_id: 4, search: 'lu' } })
  })

  it('los candidatos conservan la lista al cambiar la búsqueda, pero no al cambiar de centro', async () => {
    get.mockResolvedValueOnce({ data: { data: [{ id: 7, name: 'Luis Gil' }] } })
    get.mockReturnValue(new Promise(() => {}))
    const { wrapper } = setup()
    const { result, rerender } = renderHook(
      ({ centerId, search }: { centerId: number; search: string }) => useMentionCandidates(centerId, search, true),
      { wrapper, initialProps: { centerId: 4, search: 'l' } }
    )
    await waitFor(() => expect(result.current.data).toEqual([{ id: 7, name: 'Luis Gil' }]))

    rerender({ centerId: 4, search: 'lu' })
    expect(result.current.data).toEqual([{ id: 7, name: 'Luis Gil' }])

    rerender({ centerId: 5, search: 'lu' })
    expect(result.current.data).toBeUndefined()
  })

  it('el alta va en multipart con attachments[] y guarda la ficha en caché', async () => {
    const incident = makeIncident()
    post.mockResolvedValue({ data: { data: incident } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    const { result } = renderHook(() => useCreateIncident(), { wrapper })

    await act(() =>
      result.current.mutateAsync({
        center_id: 4,
        incident_date: '2026-10-12',
        title: 'Nevera',
        description: '<p>No enfría</p>',
        attachments: [file('a.pdf'), file('b.pdf')],
      })
    )

    const [url, body, config] = post.mock.calls[0] as [string, FormData, { timeout: number }]
    expect(url).toBe('/incidents')
    expect(body.get('center_id')).toBe('4')
    expect(body.get('incident_date')).toBe('2026-10-12')
    expect(body.get('title')).toBe('Nevera')
    expect(body.get('description')).toBe('<p>No enfría</p>')
    expect(body.getAll('attachments[]').map(entry => (entry as File).name)).toEqual(['a.pdf', 'b.pdf'])
    expect(config.timeout).toBe(120_000)
    expect(client.getQueryData(incidentKeys.detail(12))).toEqual(incident)
    expect(invalidate).toHaveBeenCalledWith({ queryKey: incidentKeys.lists })
  })

  it('un comentario sin adjuntos no envía attachments[]', async () => {
    post.mockResolvedValue({ data: { data: makeIncident() } })
    const { wrapper } = setup()
    const { result } = renderHook(() => useCreateIncidentComment(12), { wrapper })

    await act(() => result.current.mutateAsync({ body: '<p>Hola</p>', attachments: [] }))

    const [url, body] = post.mock.calls[0] as [string, FormData]
    expect(url).toBe('/incidents/12/comments')
    expect(body.get('body')).toBe('<p>Hola</p>')
    expect(body.has('attachments[]')).toBe(false)
  })

  it('las transiciones llaman a su ruta y, si fallan, vuelven a pedir la ficha', async () => {
    post.mockResolvedValueOnce({ data: { data: makeIncident({ status: 'resolved' }) } })
    post.mockRejectedValueOnce(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia ya está resuelta.'))
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    const { result } = renderHook(() => useIncidentTransition(12), { wrapper })

    await act(() => result.current.mutateAsync({ action: 'resolve', body: { resolution_notes: '<p>Hecho</p>' } }))
    expect(post).toHaveBeenLastCalledWith('/incidents/12/resolve', { resolution_notes: '<p>Hecho</p>' })

    await act(async () => {
      await expect(result.current.mutateAsync({ action: 'start' })).rejects.toThrow('La incidencia ya está resuelta.')
    })
    expect(post).toHaveBeenLastCalledWith('/incidents/12/start', {})
    expect(invalidate).toHaveBeenCalledWith({ queryKey: incidentKeys.detail(12) })
  })

  it('editar un comentario es PUT con body; añadir adjuntos es multipart', async () => {
    put.mockResolvedValue({ data: { data: makeIncident() } })
    post.mockResolvedValue({ data: { data: makeIncident() } })
    const { wrapper } = setup()
    const comment = renderHook(() => useUpdateIncidentComment(12), { wrapper })
    const attach = renderHook(() => useAddIncidentAttachments(12), { wrapper })

    await act(() => comment.result.current.mutateAsync({ commentId: 40, body: '<p>Corregido</p>' }))
    await act(() => attach.result.current.mutateAsync([file('foto.pdf')]))

    expect(put).toHaveBeenCalledWith('/incidents/12/comments/40', { body: '<p>Corregido</p>' })
    const [url, body] = post.mock.calls[0] as [string, FormData]
    expect(url).toBe('/incidents/12/attachments')
    expect(body.getAll('attachments[]')).toHaveLength(1)
  })

  it('borrar un comentario o un adjunto vuelve a pedir la ficha y los listados, también si falla', async () => {
    del.mockResolvedValueOnce({}).mockRejectedValueOnce(new ApiError(403, 'FORBIDDEN', 'Fuera de plazo.'))
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    const comment = renderHook(() => useDeleteIncidentComment(12), { wrapper })
    const attachment = renderHook(() => useDeleteIncidentAttachment(12), { wrapper })

    await act(() => comment.result.current.mutateAsync(40))
    await act(async () => {
      await expect(attachment.result.current.mutateAsync(31)).rejects.toThrow('Fuera de plazo.')
    })

    expect(del).toHaveBeenNthCalledWith(1, '/incidents/12/comments/40')
    expect(del).toHaveBeenNthCalledWith(2, '/files/31')
    const detailCalls = invalidate.mock.calls.filter(
      ([filters]) => JSON.stringify(filters?.queryKey) === JSON.stringify(incidentKeys.detail(12))
    )
    expect(detailCalls).toHaveLength(2)
    expect(invalidate).toHaveBeenCalledWith({ queryKey: incidentKeys.lists })
  })

  it('borrar la incidencia invalida los listados y los avisos de la campana', async () => {
    del.mockResolvedValue({})
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    const { result } = renderHook(() => useDeleteIncident(12), { wrapper })

    await act(() => result.current.mutateAsync())

    expect(del).toHaveBeenCalledWith('/incidents/12')
    expect(invalidate).toHaveBeenCalledWith({ queryKey: incidentKeys.lists })
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.unreadCount })
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.lists })
  })
})
```

- [ ] **Step 6: Ejecutarla**

Run: `pnpm test src/features/incidents/api.test.tsx`
Expected: FAIL (`Failed to resolve import "./api"`).

- [ ] **Step 7: Implementar `labels.ts` y `api.ts`**

Crear `web/src/features/incidents/labels.ts`:

```ts
import type { FilterOption } from '@/components/data/FilterSelect'
import type { ChipColor } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { IncidentStatus } from '@/lib/api/types'

const t = es.incidents

export const INCIDENT_STATUSES: readonly IncidentStatus[] = ['open', 'in_progress', 'resolved']

/** Spec §6.1: abierta `warning`, en curso `info`, resuelta `success`. */
export const STATUS_COLORS: Record<IncidentStatus, ChipColor> = {
  open: 'warning',
  in_progress: 'info',
  resolved: 'success',
}

export const statusLabel = (status: IncidentStatus): string => t.statuses[status]

export const STATUS_OPTIONS: FilterOption<IncidentStatus>[] = INCIDENT_STATUSES.map(value => ({
  value,
  label: statusLabel(value),
}))

/** Hasta 10 adjuntos por incidencia o comentario (spec §3.1). */
export const MAX_ATTACHMENTS = 10
```

Crear `web/src/features/incidents/api.ts`:

```ts
'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { notificationKeys } from '@/features/notifications/api'
import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  Incident,
  IncidentListItem,
  IncidentPayload,
  IncidentStatus,
  NamedRef,
  NewIncidentPayload,
  Paginated,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

/** Claves de `filter[...]` de `GET /incidents` (contrato 6B-1). */
export type IncidentFilters = {
  status: '' | IncidentStatus
  center_id: string
  pharmacy_id: string
  from: string
  to: string
  mine: '' | 'true'
}
export type IncidentListParams = ListParams<IncidentFilters>
export type IncidentAction = 'start' | 'resolve' | 'reopen'

export const EMPTY_INCIDENT_FILTERS: IncidentFilters = {
  status: '',
  center_id: '',
  pharmacy_id: '',
  from: '',
  to: '',
  mine: '',
}

/** Adjuntos de hasta 10 MB cada uno: más que el timeout general de 20 s. */
const UPLOAD_TIMEOUT_MS = 120_000

export const incidentKeys = {
  all: ['incidents'] as const,
  lists: ['incidents', 'list'] as const,
  list: (params: IncidentListParams) => [...incidentKeys.lists, params] as const,
  detail: (id: number) => ['incidents', 'detail', id] as const,
  mentionCandidates: (centerId: number, search: string) =>
    ['incidents', 'mention-candidates', centerId, search] as const,
}

/** `attachments[]`: Laravel lo recibe como lista aunque solo haya un archivo. */
function appendFiles(body: FormData, files: readonly File[]): void {
  for (const file of files) body.append('attachments[]', file)
}

/** Listado general y pestaña «Incidencias» del centro (con `center_id` fijo en `params`). */
export function useIncidents(params: IncidentListParams) {
  const api = useApi()

  return useQuery({
    queryKey: incidentKeys.list(params),
    queryFn: async () =>
      (await api.get<Paginated<IncidentListItem>>('/incidents', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/**
 * `enabled` se desactiva al borrar la ficha para que no se vuelva a pedir una incidencia que ya no existe. La edición
 * pasa `refetchOnWindowFocus: false`: volver a la pestaña no debe cambiar los datos bajo un formulario a medias.
 */
export function useIncident(id: number, enabled = true, options: { refetchOnWindowFocus?: boolean } = {}) {
  const api = useApi()

  return useQuery({
    queryKey: incidentKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Incident }>(`/incidents/${id}`)).data.data,
    enabled,
    refetchOnWindowFocus: options.refetchOnWindowFocus ?? true,
  })
}

/** Personas que se pueden mencionar en las incidencias del centro (hasta 20). Sin centro no se pide nada. */
export function useMentionCandidates(centerId: number | null, search: string, enabled: boolean) {
  const api = useApi()

  return useQuery({
    queryKey: incidentKeys.mentionCandidates(centerId ?? 0, search),
    queryFn: async () =>
      (
        await api.get<{ data: NamedRef[] }>('/incidents/mention-candidates', {
          params: { center_id: centerId, search: search || undefined },
        })
      ).data.data,
    enabled: enabled && centerId !== null,
    // Mientras se escribe se conserva la lista anterior, pero nunca la de otro centro.
    placeholderData: (previous, previousQuery) =>
      previousQuery?.queryKey[2] === (centerId ?? 0) ? previous : undefined,
  })
}

/**
 * Acción sobre una incidencia que responde con la ficha: la guarda en caché y marca los listados como desfasados. Si
 * falla (otro usuario la resolvió entre medias, 422 `INVALID_TRANSITION`; o un 403 de los 15 minutos) se vuelve a
 * pedir la ficha para que los botones (`abilities`, `can_edit`) se pongan al día.
 */
function useIncidentMutation<V>(id: number, request: (variables: V) => Promise<Incident>) {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: request,
    onSuccess: incident => {
      queryClient.setQueryData(incidentKeys.detail(incident.id), incident)
      void queryClient.invalidateQueries({ queryKey: incidentKeys.lists })
    },
    onError: () => void queryClient.invalidateQueries({ queryKey: incidentKeys.detail(id) }),
  })
}

/** Alta multipart (spec §4.1): los adjuntos viajan en la misma petición. */
export function useCreateIncident() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async ({ attachments, ...fields }: NewIncidentPayload) => {
      const body = new FormData()
      body.append('center_id', String(fields.center_id))
      body.append('incident_date', fields.incident_date)
      body.append('title', fields.title)
      body.append('description', fields.description)
      appendFiles(body, attachments)

      return (await api.post<{ data: Incident }>('/incidents', body, { timeout: UPLOAD_TIMEOUT_MS })).data.data
    },
    onSuccess: incident => {
      queryClient.setQueryData(incidentKeys.detail(incident.id), incident)
      void queryClient.invalidateQueries({ queryKey: incidentKeys.lists })
    },
  })
}

export function useUpdateIncident(id: number) {
  const api = useApi()

  return useIncidentMutation(
    id,
    async (payload: IncidentPayload) => (await api.put<{ data: Incident }>(`/incidents/${id}`, payload)).data.data
  )
}

/** Pasar a en curso, resolver (con `resolution_notes`) y reabrir. */
export function useIncidentTransition(id: number) {
  const api = useApi()

  return useIncidentMutation(
    id,
    async ({ action, body }: { action: IncidentAction; body?: { resolution_notes: string } }) =>
      (await api.post<{ data: Incident }>(`/incidents/${id}/${action}`, body ?? {})).data.data
  )
}

export function useAddIncidentAttachments(id: number) {
  const api = useApi()

  return useIncidentMutation(id, async (files: File[]) => {
    const body = new FormData()
    appendFiles(body, files)

    return (await api.post<{ data: Incident }>(`/incidents/${id}/attachments`, body, { timeout: UPLOAD_TIMEOUT_MS }))
      .data.data
  })
}

export function useCreateIncidentComment(id: number) {
  const api = useApi()

  return useIncidentMutation(id, async ({ body: html, attachments }: { body: string; attachments: File[] }) => {
    const body = new FormData()
    body.append('body', html)
    appendFiles(body, attachments)

    return (await api.post<{ data: Incident }>(`/incidents/${id}/comments`, body, { timeout: UPLOAD_TIMEOUT_MS })).data
      .data
  })
}

export function useUpdateIncidentComment(id: number) {
  const api = useApi()

  return useIncidentMutation(
    id,
    async ({ commentId, body }: { commentId: number; body: string }) =>
      (await api.put<{ data: Incident }>(`/incidents/${id}/comments/${commentId}`, { body })).data.data
  )
}

/**
 * Borrados que responden 204 (un comentario o un adjunto de la incidencia o de un comentario): se vuelve a pedir la
 * ficha al terminar, también si fallan; el número de comentarios del listado cambia, así que también los listados.
 */
function useIncidentDeletion(id: number, path: (targetId: number) => string) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (targetId: number) => {
      await api.delete(path(targetId))
    },
    onSettled: () => {
      void queryClient.invalidateQueries({ queryKey: incidentKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: incidentKeys.lists })
    },
  })
}

export function useDeleteIncidentComment(id: number) {
  return useIncidentDeletion(id, commentId => `/incidents/${id}/comments/${commentId}`)
}

/** Adjuntos (de la incidencia o de un comentario): `DELETE /files/{id}`, que la API autoriza según su dueño. */
export function useDeleteIncidentAttachment(id: number) {
  return useIncidentDeletion(id, fileId => `/files/${fileId}`)
}

/**
 * Borrado definitivo (204), con sus comentarios, adjuntos y avisos de campana. La ficha no se quita de la caché aquí: la página la sigue observando hasta navegar y la
 * volvería a pedir (404); la ficha desactiva su consulta (`useIncident(id, false)`) antes de salir.
 */
export function useDeleteIncident(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/incidents/${id}`)
    },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: incidentKeys.lists })
      // La API borra también los avisos de campana de la incidencia: el contador y el panel cambian.
      void queryClient.invalidateQueries({ queryKey: notificationKeys.unreadCount })
      void queryClient.invalidateQueries({ queryKey: notificationKeys.lists })
    },
  })
}
```

- [ ] **Step 8: Ejecutar la prueba**

Run: `pnpm test src/features/incidents/api.test.tsx`
Expected: PASS (9 pruebas).

- [ ] **Step 9: Comprobaciones**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

- [ ] **Step 10: Commit**

```bash
cd .. && git add web/package.json web/pnpm-lock.yaml web/src/lib/api/types.ts web/src/i18n/es.ts web/src/test/fixtures.ts web/src/features/incidents
git commit -m "$(cat <<'MSG'
feat(web): tipos, textos y API de incidencias con Tiptap 3

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 2: Editor de texto con formato y menciones (`RichTextEditor`, `RichTextView`)

**Files:**
- Modify: `web/vitest.setup.ts` (geometría que ProseMirror necesita en jsdom)
- Create: `web/src/features/incidents/editor/extensions.ts`, `html.ts`, `RichTextEditor.tsx`, `MentionMenu.tsx`, `LinkDialog.tsx`, `RichTextView.tsx`
- Test: `web/src/features/incidents/editor/extensions.test.ts`, `RichTextEditor.test.tsx`, `RichTextView.test.tsx`

**Interfaces:**
- Consumes: `useMentionCandidates(centerId, search, enabled)` (tarea 1), `SEARCH_DEBOUNCE_MS` (`@/components/data/useServerList`), `es.incidents.editor`, `startsWith` (`@/test/queries`).
- Produces:
  - `richTextExtensions(suggestion?: MentionSuggestion): AnyExtension[]`, `type MentionSuggestion`, `SAFE_LINK`, `normalizeLink(value: string): string | null` (`editor/extensions.ts`).
  - `MAX_HTML = 20_000`, `htmlText(html: string): string` (`editor/html.ts`).
  - `RichTextEditor` con props `{label: string; value: string; onChange(html: string): void; onBlur?(): void; error?: string; helperText?: string; required?: boolean; disabled?: boolean; mentionCenterId?: number | null; debounceMs?: number; autoFocus?: boolean}`. Emite `''` si no hay texto. `mentionCenterId` `undefined` = sin menciones; `null` = «Elige primero un centro». Pide los candidatos (`useMentionCandidates`), maneja las teclas de la lista (flechas, Intro/Tab, Escape sin propagarlo al diálogo que lo contiene) y pone en el `contenteditable` `aria-autocomplete`, `aria-expanded`, `aria-controls` y `aria-activedescendant`.
  - `RichTextView({html: string})`.
  - `MentionMenu({listId, items, current, status, optionId, rect, anchor, onPick})` (solo pinta), `MentionItem`, `MentionSession` y `LinkDialog` (internos del editor).

**Decisión sobre las pruebas:** Tiptap se prueba de verdad en jsdom (no se simula como `SignaturePad`). Antes de escribir este plan se comprobó con Tiptap 3.31.4 + jsdom 30 + user-event 14 que, con `Range.getBoundingClientRect`, `Range.getClientRects` y `document.elementFromPoint` de relleno, funcionan: escribir con `userEvent.type`, la barra (`toggleBold`, listas), `Ctrl+A` + `Backspace`, la sugerencia de @ al escribir (con su `query`), flechas e Intro reenviadas por `onKeyDown`, el modo de solo lectura y `getHTML()`. Lo que no funciona en jsdom son las teclas de movimiento del cursor (`{End}`: user-event lanza «Not implemented»), así que las pruebas no las usan. La posición del desplegable (`clientRect`) no se comprueba en jsdom: queda para el navegador.

- [ ] **Step 1: Geometría para ProseMirror en jsdom**

Añadir al final de `web/vitest.setup.ts`:

```ts
// ProseMirror (editor de incidencias, Tiptap) mide la selección para desplazarse y para los clics: jsdom no tiene
// geometría. Sin estas piezas el editor lanza errores no capturados al escribir o pulsar dentro de él.
const emptyRect = (): DOMRect => new DOMRect(0, 0, 0, 0)
const emptyRects = (): DOMRectList => {
  const list: DOMRect[] = []

  return Object.assign(list, { item: (index: number) => list[index] ?? null }) as unknown as DOMRectList
}

if (typeof Range !== 'undefined') {
  Range.prototype.getBoundingClientRect ??= emptyRect
  Range.prototype.getClientRects ??= emptyRects
}

if (typeof document !== 'undefined') document.elementFromPoint ??= () => null
```

- [ ] **Step 2: Escribir las pruebas (fallan)**

Crear `web/src/features/incidents/editor/extensions.test.ts`:

```ts
import { Editor } from '@tiptap/core'

import { normalizeLink, richTextExtensions } from './extensions'
import { htmlText } from './html'

describe('normalizeLink', () => {
  it.each([
    ['https://gesfar.es/a?b=1', 'https://gesfar.es/a?b=1'],
    ['http://gesfar.es', 'http://gesfar.es'],
    ['  www.gesfar.es ', 'https://www.gesfar.es'],
    ['mailto:info@gesfar.es', 'mailto:info@gesfar.es'],
  ])('%s → %s', (input, expected) => {
    expect(normalizeLink(input)).toBe(expected)
  })

  it.each([
    'javascript:alert(1)',
    'data:text/html,x',
    'ftp://gesfar.es',
    'mailto:nadie',
    '',
    'https://con espacio',
    '//evil.example',
    '/ruta',
  ])('rechaza %s', input => {
    expect(normalizeLink(input)).toBeNull()
  })
})

describe('htmlText', () => {
  it('vacío, párrafos vacíos y espacios no tienen texto', () => {
    expect(htmlText('')).toBe('')
    expect(htmlText('<p></p>')).toBe('')
    expect(htmlText('<p>   </p><p><br></p>')).toBe('')
  })

  it('el texto y las menciones cuentan', () => {
    expect(htmlText('<p><strong>Hola</strong></p>')).toBe('Hola')
    expect(htmlText('<p><span data-type="mention" data-id="7" data-label="Luis Gil">@Luis Gil</span></p>')).toBe(
      '@Luis Gil'
    )
  })
})

describe('richTextExtensions', () => {
  it('solo admite lo que conserva el saneado de la API: p, br, strong, em, ul, ol, li, a y mención', () => {
    const editor = new Editor({ extensions: richTextExtensions() })

    expect(Object.keys(editor.schema.nodes).sort()).toEqual(
      ['bulletList', 'doc', 'hardBreak', 'listItem', 'mention', 'orderedList', 'paragraph', 'text'].sort()
    )
    expect(Object.keys(editor.schema.marks).sort()).toEqual(['bold', 'italic', 'link'])
    editor.destroy()
  })

  it('al cargar HTML con elementos no admitidos conserva el texto sin su formato', () => {
    const editor = new Editor({
      extensions: richTextExtensions(),
      content: '<h1>Título</h1><blockquote>Cita</blockquote><p><s>tachado</s> <code>x</code> <u>sub</u></p><hr>',
    })

    expect(editor.getHTML()).toBe('<p>Título</p><p>Cita</p><p>tachado x sub</p>')
    editor.destroy()
  })
})
```

Crear `web/src/features/incidents/editor/RichTextEditor.test.tsx`:

```tsx
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'

import { es } from '@/i18n/es'
import type { NamedRef } from '@/lib/api/types'
import { startsWith } from '@/test/queries'

import { RichTextEditor } from './RichTextEditor'

const t = es.incidents.editor
const useMentionCandidates = vi.fn()

vi.mock('../api', () => ({
  useMentionCandidates: (centerId: number | null, search: string, enabled: boolean) =>
    useMentionCandidates(centerId, search, enabled),
}))

const candidates = (data: NamedRef[]) => ({ data, isPending: false, isFetching: false })

/** El editor controlado como lo usa un formulario: guarda lo que emite y lo vuelve a pasar. */
function Harness({
  initial = '',
  onChange = () => {},
  ...props
}: Partial<Parameters<typeof RichTextEditor>[0]> & { initial?: string }) {
  const [value, setValue] = useState(initial)

  return (
    <RichTextEditor
      label="Descripción"
      value={value}
      onChange={html => {
        setValue(html)
        onChange(html)
      }}
      debounceMs={0}
      {...props}
    />
  )
}

describe('RichTextEditor', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useMentionCandidates.mockReturnValue(candidates([{ id: 7, name: 'Luis Gil' }]))
  })

  it('tiene nombre accesible, barra de formato y emite el HTML al escribir', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)

    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    expect(box).toHaveAttribute('aria-multiline', 'true')
    expect(box).toHaveAttribute('aria-invalid', 'false')
    const toolbar = screen.getByRole('toolbar', { name: t.toolbar('Descripción') })
    for (const name of [t.bold, t.italic, t.bulletList, t.orderedList, t.link])
      expect(within(toolbar).getByRole('button', { name })).toBeInTheDocument()

    await userEvent.click(box)
    await userEvent.type(box, 'Nevera rota')

    expect(onChange).toHaveBeenLastCalledWith('<p>Nevera rota</p>')
  })

  it('la negrita y la lista se aplican desde la barra', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.click(screen.getByRole('button', { name: t.bold }))
    await userEvent.type(box, 'Urgente')
    expect(onChange).toHaveBeenLastCalledWith('<p><strong>Urgente</strong></p>')
    expect(screen.getByRole('button', { name: t.bold })).toHaveAttribute('aria-pressed', 'true')

    await userEvent.click(screen.getByRole('button', { name: t.bulletList }))
    expect(onChange).toHaveBeenLastCalledWith('<ul><li><p><strong>Urgente</strong></p></li></ul>')
  })

  it('vaciarlo emite cadena vacía (para «obligatorio»)', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, 'ab')
    expect(onChange).toHaveBeenLastCalledWith('<p>ab</p>')
    await userEvent.keyboard('{Control>}a{/Control}{Backspace}')

    expect(onChange).toHaveBeenLastCalledWith('')
  })

  it('con error marca aria-invalid y describe el control con el mensaje', async () => {
    const { rerender } = render(<RichTextEditor label="Descripción" value="" onChange={() => {}} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    expect(box).toHaveAttribute('aria-invalid', 'false')

    rerender(<RichTextEditor label="Descripción" value="" onChange={() => {}} error="Escribe el texto." />)

    await waitFor(() => expect(box).toHaveAttribute('aria-invalid', 'true'))
    expect(box).toHaveAccessibleDescription('Escribe el texto.')
  })

  it('un value nuevo desde fuera (reset del formulario) sustituye el contenido', async () => {
    const { rerender } = render(<RichTextEditor label="Comentario" value="<p>Hola</p>" onChange={() => {}} />)
    const box = await screen.findByRole('textbox', { name: 'Comentario' })
    expect(box).toHaveTextContent('Hola')

    rerender(<RichTextEditor label="Comentario" value="" onChange={() => {}} />)

    await waitFor(() => expect(box).not.toHaveTextContent('Hola'))
  })

  it('@ abre los candidatos del centro y al elegir uno inserta la marca de mención', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} mentionCenterId={4} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@lu')

    const list = await screen.findByRole('listbox', { name: t.mentions })
    await waitFor(() => expect(useMentionCandidates).toHaveBeenLastCalledWith(4, 'lu', true))
    await userEvent.click(within(list).getByRole('option', { name: 'Luis Gil' }))

    const html = onChange.mock.lastCall?.[0] as string
    expect(html).toContain('data-type="mention"')
    expect(html).toContain('data-id="7"')
    expect(html).toContain('data-label="Luis Gil"')
    expect(html).toContain('@Luis Gil')
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
  })

  it('las flechas e Intro eligen un candidato sin salir del editor', async () => {
    useMentionCandidates.mockReturnValue(
      candidates([
        { id: 7, name: 'Luis Gil' },
        { id: 3, name: 'Lucía Mora' },
      ])
    )
    const onChange = vi.fn()
    render(<Harness onChange={onChange} mentionCenterId={4} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@lu')
    await screen.findByRole('listbox', { name: t.mentions })
    await userEvent.keyboard('{ArrowDown}')
    expect(screen.getByRole('option', { name: 'Lucía Mora' })).toHaveAttribute('aria-selected', 'true')
    await userEvent.keyboard('{Enter}')

    expect(onChange.mock.lastCall?.[0]).toContain('data-id="3"')
    expect(box).toHaveFocus()
  })

  it('sin centro, la lista dice «Elige primero un centro» y no pide candidatos', async () => {
    render(<Harness mentionCenterId={null} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@')

    expect(await screen.findByText(t.chooseCenterFirst)).toBeInTheDocument()
    expect(useMentionCandidates).toHaveBeenLastCalledWith(null, '', true)
  })

  it('sin mentionCenterId (notas de resolución) la @ es texto normal', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@lu')

    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
    expect(useMentionCandidates).not.toHaveBeenCalledWith(expect.anything(), expect.anything(), true)
    expect(onChange).toHaveBeenLastCalledWith('<p>@lu</p>')
  })

  it('durante la mención el editor apunta a la lista y a la opción resaltada', async () => {
    useMentionCandidates.mockReturnValue(
      candidates([
        { id: 7, name: 'Luis Gil' },
        { id: 3, name: 'Lucía Mora' },
      ])
    )
    render(<Harness mentionCenterId={4} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    expect(box).toHaveAttribute('aria-expanded', 'false')
    expect(box).not.toHaveAttribute('aria-activedescendant')

    await userEvent.click(box)
    await userEvent.type(box, '@lu')
    const list = await screen.findByRole('listbox', { name: t.mentions })

    expect(box).toHaveAttribute('aria-expanded', 'true')
    expect(box).toHaveAttribute('aria-controls', list.id)
    expect(box).toHaveAttribute('aria-activedescendant', screen.getByRole('option', { name: 'Luis Gil' }).id)
    await userEvent.keyboard('{ArrowDown}')
    await waitFor(() =>
      expect(box).toHaveAttribute('aria-activedescendant', screen.getByRole('option', { name: 'Lucía Mora' }).id)
    )
  })

  it('Escape con la lista abierta la cierra sin llegar al contenedor (un diálogo); sin lista, sí llega', async () => {
    const onParentKeyDown = vi.fn()
    render(
      <div onKeyDown={event => onParentKeyDown(event.key)}>
        <Harness mentionCenterId={4} />
      </div>
    )
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@lu')
    await screen.findByRole('listbox', { name: t.mentions })
    onParentKeyDown.mockClear()
    await userEvent.keyboard('{Escape}')

    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
    expect(onParentKeyDown).not.toHaveBeenCalledWith('Escape')

    await userEvent.keyboard('{Escape}')
    expect(onParentKeyDown).toHaveBeenCalledWith('Escape')
  })

  it('al cambiar de centro con la lista abierta no enseña los candidatos del centro anterior', async () => {
    useMentionCandidates.mockImplementation((centerId: number | null) =>
      centerId === 4
        ? candidates([{ id: 7, name: 'Luis Gil' }])
        : { data: undefined, isPending: true, isFetching: true }
    )
    const { rerender } = render(
      <RichTextEditor label="Descripción" value="" onChange={() => {}} mentionCenterId={4} debounceMs={0} />
    )
    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    await userEvent.click(box)
    await userEvent.type(box, '@lu')
    expect(await screen.findByRole('option', { name: 'Luis Gil' })).toBeInTheDocument()

    rerender(<RichTextEditor label="Descripción" value="" onChange={() => {}} mentionCenterId={5} debounceMs={0} />)

    expect(screen.queryByRole('option', { name: 'Luis Gil' })).not.toBeInTheDocument()
    expect(screen.getByText(t.searching)).toBeInTheDocument()
  })

  it('desactivado: sin tabindex, con aria-disabled y aria-readonly', async () => {
    render(<RichTextEditor label="Descripción" value="<p>Hola</p>" onChange={() => {}} disabled />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    expect(box).not.toHaveAttribute('tabindex')
    expect(box).toHaveAttribute('aria-disabled', 'true')
    expect(box).toHaveAttribute('aria-readonly', 'true')
    expect(box).toHaveAttribute('contenteditable', 'false')
    expect(screen.getByRole('button', { name: t.bold })).toBeDisabled()
  })

  it('con autoFocus pone el cursor en el editor al montar', async () => {
    render(<RichTextEditor label="Notas" value="" onChange={() => {}} autoFocus />)
    const box = await screen.findByRole('textbox', { name: 'Notas' })

    await waitFor(() => expect(box).toHaveFocus())
  })

  it('el enlace se añade a la selección y rechaza javascript:', async () => {
    const onChange = vi.fn()
    render(<Harness initial="<p>web</p>" onChange={onChange} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.keyboard('{Control>}a{/Control}')
    await userEvent.click(screen.getByRole('button', { name: t.link }))
    const dialog = screen.getByRole('dialog', { name: t.linkTitle })
    const url = within(dialog).getByRole('textbox', { name: startsWith(t.linkUrl) })

    await userEvent.type(url, 'javascript:alert(1)')
    await userEvent.click(within(dialog).getByRole('button', { name: t.linkApply }))
    expect(within(dialog).getByText(t.linkInvalid)).toBeInTheDocument()

    await userEvent.clear(url)
    await userEvent.type(url, 'www.gesfar.es')
    await userEvent.click(within(dialog).getByRole('button', { name: t.linkApply }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(onChange.mock.lastCall?.[0]).toContain('href="https://www.gesfar.es"')
  })
})
```

Crear `web/src/features/incidents/editor/RichTextView.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'

import { RichTextView } from './RichTextView'

const SAVED =
  '<p>No enfría desde <strong>anoche</strong>. <span data-type="mention" data-id="7" data-label="Luis Gil">&#64;Luis Gil</span></p>' +
  '<p><a href="https://gesfar.es" target="_blank" rel="noopener noreferrer">manual</a></p>'

describe('RichTextView', () => {
  it('pinta el HTML guardado en solo lectura: formato, mención y enlace seguro', async () => {
    const { container } = render(<RichTextView html={SAVED} />)

    expect(await screen.findByText('anoche')).toContainHTML('anoche')
    expect(screen.getByText('anoche').tagName).toBe('STRONG')
    expect(screen.getByText('@Luis Gil')).toHaveAttribute('data-type', 'mention')
    const link = screen.getByRole('link', { name: 'manual' })
    expect(link).toHaveAttribute('href', 'https://gesfar.es')
    expect(link).toHaveAttribute('target', '_blank')
    expect(link).toHaveAttribute('rel', 'noopener noreferrer')
    expect(container.querySelector('[contenteditable="true"]')).toBeNull()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
  })

  it('lo que no está en el esquema del editor no se pinta (scripts, imágenes, eventos)', async () => {
    const { container } = render(
      <RichTextView html={'<p>Hola<script>alert(1)</script><img src="x" onerror="alert(1)"></p><h1>Grande</h1>'} />
    )

    expect(await screen.findByText('Hola')).toBeInTheDocument()
    expect(container.querySelector('script')).toBeNull()
    expect(container.querySelector('img')).toBeNull()
    expect(container.querySelector('h1')).toBeNull()
    expect(container.innerHTML).not.toContain('onerror')
  })

  it('un enlace javascript: o //host se queda en texto, sin href', async () => {
    const { container } = render(
      <RichTextView html={'<p><a href="javascript:alert(1)">uno</a> <a href="//evil.example/x">dos</a></p>'} />
    )

    expect(await screen.findByText(/uno/)).toBeInTheDocument()
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
    expect(container.innerHTML).not.toContain('javascript:')
    expect(container.innerHTML).not.toContain('evil.example')
  })

  it('se actualiza si cambia el HTML (comentario editado)', async () => {
    const { rerender } = render(<RichTextView html="<p>Antes</p>" />)
    expect(await screen.findByText('Antes')).toBeInTheDocument()

    rerender(<RichTextView html="<p>Después</p>" />)

    expect(await screen.findByText('Después')).toBeInTheDocument()
    expect(screen.queryByText('Antes')).not.toBeInTheDocument()
  })
})
```

- [ ] **Step 3: Ejecutarlas**

Run: `pnpm test src/features/incidents/editor`
Expected: FAIL (`Failed to resolve import "./extensions"`, `"./RichTextEditor"`, `"./RichTextView"`).

- [ ] **Step 4: Extensiones y texto visible**

Crear `web/src/features/incidents/editor/extensions.ts`:

```ts
import type { AnyExtension } from '@tiptap/core'
import Mention, { type MentionOptions } from '@tiptap/extension-mention'
import StarterKit from '@tiptap/starter-kit'

export type MentionSuggestion = MentionOptions['suggestion']

/**
 * Extensiones del editor y de la vista de solo lectura (spec §6.3): StarterKit reducido a lo que admite el saneado de
 * la API (párrafos, saltos de línea, negrita, cursiva, listas y enlaces) y menciones. Sin títulos, citas, código,
 * tachado, subrayado ni líneas: lo que no se puede escribir tampoco se pinta al leer.
 */
export function richTextExtensions(suggestion?: MentionSuggestion): AnyExtension[] {
  return [
    StarterKit.configure({
      heading: false,
      blockquote: false,
      code: false,
      codeBlock: false,
      horizontalRule: false,
      strike: false,
      underline: false,
      trailingNode: false,
      link: {
        openOnClick: false,
        autolink: true,
        defaultProtocol: 'https',
        HTMLAttributes: { target: '_blank', rel: 'noopener noreferrer' },
        // La misma lista blanca que la API: un enlace `javascript:`, `data:` o `//host` se queda en texto.
        isAllowedUri: url => SAFE_LINK.test(url),
      },
    }),
    // La marca que reconoce la API: <span data-type="mention" data-id="7" data-label="Luis Gil">@Luis Gil</span>.
    Mention.configure({
      HTMLAttributes: { class: 'mention' },
      renderText: ({ node }) => `@${String(node.attrs.label ?? node.attrs.id)}`,
      ...(suggestion ? { suggestion } : {}),
    }),
  ]
}

/** `https://`, `http://` o `mailto:`: lo único que la API conserva en un enlace. */
export const SAFE_LINK = /^(https?:\/\/\S+|mailto:\S+@\S+)$/i

/** Dirección escrita en el diálogo de enlace → `href`, o `null` si no es válida. `www.x.es` pasa a `https://www.x.es`. */
export function normalizeLink(value: string): string | null {
  const trimmed = value.trim()

  // `//host` y rutas relativas no son http(s) ni mailto: no se completan con https.
  if (trimmed === '' || trimmed.startsWith('/')) return null

  const href = /^[a-z][a-z0-9+.-]*:/i.test(trimmed) ? trimmed : `https://${trimmed}`

  return SAFE_LINK.test(href) ? href : null
}
```

Crear `web/src/features/incidents/editor/html.ts`:

```ts
/** Igual que `IncidentRules::MAX_HTML` de la API: el HTML de una descripción, comentario o notas. */
export const MAX_HTML = 20_000

/**
 * Texto visible de un HTML del editor (las menciones cuentan: llevan «@Nombre»). La API considera vacío lo que queda
 * sin texto tras sanear (spec §4.3): un `<p></p>` o solo espacios no se envía.
 */
export function htmlText(html: string): string {
  if (html === '') return ''

  return new DOMParser().parseFromString(html, 'text/html').body.textContent?.trim() ?? ''
}
```

- [ ] **Step 5: Lista de menciones y diálogo de enlace**

Crear `web/src/features/incidents/editor/MentionMenu.tsx`:

```tsx
'use client'

import { List, ListItemButton, ListItemText, Paper, Popper, Typography } from '@mui/material'
import type { RefObject } from 'react'

import { es } from '@/i18n/es'
import type { NamedRef } from '@/lib/api/types'

const t = es.incidents.editor

export type MentionItem = NamedRef

/** Lo que Tiptap cuenta de la mención en curso: el texto tras la @, cómo insertarla y dónde está el cursor. */
export type MentionSession = {
  query: string
  command: (attributes: { id: string; label: string }) => void
  rect: (() => DOMRect | null) | null
}

type Props = {
  listId: string
  items: MentionItem[]
  /** Índice resaltado (-1 sin candidatos). */
  current: number
  /** «Elige primero un centro», «Buscando…» o «Nadie coincide»; `null` cuando hay lista. */
  status: string | null
  optionId: (item: MentionItem) => string
  rect: MentionSession['rect']
  anchor: RefObject<HTMLDivElement | null>
  onPick: (item: MentionItem) => void
}

/**
 * Lista de candidatos junto al cursor. El foco se queda en el editor (que apunta a la opción resaltada con
 * `aria-activedescendant`): las teclas las maneja el editor y el ratón no roba el foco (`onMouseDown` con
 * `preventDefault`).
 */
export function MentionMenu({ listId, items, current, status, optionId, rect, anchor, onPick }: Props) {
  const virtualAnchor = {
    getBoundingClientRect: () => rect?.() ?? anchor.current?.getBoundingClientRect() ?? new DOMRect(),
  }

  return (
    <Popper
      open
      anchorEl={virtualAnchor}
      placement="bottom-start"
      // Por encima de un diálogo (editar comentario) y sin capturar el foco.
      sx={{ zIndex: theme => theme.zIndex.modal + 1 }}
    >
      <Paper elevation={4} sx={{ minWidth: 220, maxHeight: 280, overflowY: 'auto' }}>
        {status ? (
          <Typography role="status" variant="body2" color="text.secondary" sx={{ px: 2, py: 1.5 }}>
            {status}
          </Typography>
        ) : (
          <List dense id={listId} role="listbox" aria-label={t.mentions}>
            {items.map((item, index) => (
              <ListItemButton
                key={item.id}
                id={optionId(item)}
                role="option"
                aria-selected={index === current}
                selected={index === current}
                tabIndex={-1}
                onMouseDown={event => event.preventDefault()}
                onClick={() => onPick(item)}
              >
                <ListItemText primary={item.name} />
              </ListItemButton>
            ))}
          </List>
        )}
      </Paper>
    </Popper>
  )
}
```

Crear `web/src/features/incidents/editor/LinkDialog.tsx` (el `stopPropagation` del `submit` evita que el evento, que React propaga a través del portal del diálogo, envíe también el formulario de la incidencia):

```tsx
'use client'

import { Button, Dialog, DialogActions, DialogContent, DialogTitle, TextField } from '@mui/material'
import type { Editor } from '@tiptap/react'
import { useState } from 'react'

import { es } from '@/i18n/es'

import { normalizeLink } from './extensions'

const t = es.incidents.editor

/**
 * Enlace del texto seleccionado (o del enlace en el que está el cursor). Sin selección, inserta la dirección como
 * texto enlazado. Vacío quita el enlace. Solo `http(s)` y `mailto` (lo que conserva la API).
 */
export function LinkDialog({ editor, onClose }: { editor: Editor; onClose: () => void }) {
  const current = editor.getAttributes('link') as { href?: string }
  const [value, setValue] = useState(current.href ?? '')
  const [invalid, setInvalid] = useState(false)

  const apply = () => {
    if (value.trim() === '') {
      editor.chain().focus().extendMarkRange('link').unsetLink().run()
      onClose()
      return
    }

    const href = normalizeLink(value)

    if (href === null) {
      setInvalid(true)
      return
    }

    if (editor.state.selection.empty && !editor.isActive('link')) {
      editor
        .chain()
        .focus()
        .insertContent({ type: 'text', text: href, marks: [{ type: 'link', attrs: { href } }] })
        .run()
    } else {
      editor.chain().focus().extendMarkRange('link').setLink({ href }).run()
    }

    onClose()
  }

  return (
    <Dialog open onClose={onClose} maxWidth="xs" fullWidth>
      <form
        noValidate
        onSubmit={event => {
          event.preventDefault()
          event.stopPropagation()
          apply()
        }}
      >
        <DialogTitle>{t.linkTitle}</DialogTitle>
        <DialogContent>
          <TextField
            autoFocus
            fullWidth
            margin="dense"
            label={t.linkUrl}
            value={value}
            onChange={event => {
              setValue(event.target.value)
              setInvalid(false)
            }}
            error={invalid}
            helperText={invalid ? t.linkInvalid : undefined}
          />
        </DialogContent>
        <DialogActions>
          {current.href && (
            <Button
              color="error"
              onClick={() => {
                editor.chain().focus().extendMarkRange('link').unsetLink().run()
                onClose()
              }}
            >
              {t.linkRemove}
            </Button>
          )}
          <Button onClick={onClose}>{es.common.cancel}</Button>
          <Button type="submit" variant="contained">
            {t.linkApply}
          </Button>
        </DialogActions>
      </form>
    </Dialog>
  )
}
```

- [ ] **Step 6: Editor y vista**

Crear `web/src/features/incidents/editor/RichTextEditor.tsx`:

```tsx
'use client'

import FormatBold from '@mui/icons-material/FormatBold'
import FormatItalic from '@mui/icons-material/FormatItalic'
import FormatListBulleted from '@mui/icons-material/FormatListBulleted'
import FormatListNumbered from '@mui/icons-material/FormatListNumbered'
import InsertLink from '@mui/icons-material/InsertLink'
import { Box, FormControl, FormHelperText, FormLabel, IconButton, Stack, Tooltip } from '@mui/material'
import { EditorContent, useEditor, useEditorState, type Editor } from '@tiptap/react'
import { useEffect, useId, useMemo, useRef, useState, type ReactNode } from 'react'

import { SEARCH_DEBOUNCE_MS } from '@/components/data/useServerList'
import { es } from '@/i18n/es'

import { useMentionCandidates } from '../api'

import { richTextExtensions, type MentionSuggestion } from './extensions'
import { LinkDialog } from './LinkDialog'
import { MentionMenu, type MentionItem, type MentionSession } from './MentionMenu'

const t = es.incidents.editor

type Props = {
  label: string
  value: string
  onChange: (html: string) => void
  onBlur?: () => void
  error?: string
  helperText?: string
  required?: boolean
  disabled?: boolean
  /**
   * Menciones con @ (spec §6.3): el id del centro elegido, o `null` si aún no hay centro («Elige primero un centro»).
   * Sin la prop (`undefined`), el editor no ofrece menciones (notas de resolución).
   */
  mentionCenterId?: number | null
  /** Espera antes de pedir candidatos mientras se escribe tras la @. */
  debounceMs?: number
  /** Pone el cursor al final al montar (diálogos de resolver y editar comentario). */
  autoFocus?: boolean
}

type EditorAttributes = Record<string, string>

type AttributeOptions = {
  labelId: string
  describedBy: string | undefined
  invalid: boolean
  required: boolean
  disabled: boolean
  /** Sesión de mención abierta: la lista (`listId`) y la opción resaltada (`activeId`). */
  listId: string | null
  activeId: string | null
}

/**
 * Atributos del `contenteditable`. Durante una mención es un combobox con autocompletado en lista (`aria-expanded`,
 * `aria-controls`, `aria-activedescendant`): el foco se queda en el editor y el lector anuncia la opción resaltada.
 */
function editorAttributes(options: AttributeOptions): EditorAttributes {
  const attributes: EditorAttributes = {
    role: 'textbox',
    'aria-multiline': 'true',
    'aria-labelledby': options.labelId,
    'aria-invalid': String(options.invalid),
    'aria-required': String(options.required),
    'aria-autocomplete': 'list',
    'aria-expanded': String(options.listId !== null),
  }

  if (options.disabled) {
    attributes['aria-disabled'] = 'true'
    attributes['aria-readonly'] = 'true'
  } else {
    // `useStepFocus` solo enfoca controles con `tabindex`: el contenteditable lo declara (no si está desactivado).
    attributes.tabindex = '0'
  }
  if (options.describedBy) attributes['aria-describedby'] = options.describedBy
  if (options.listId) attributes['aria-controls'] = options.listId
  if (options.activeId) attributes['aria-activedescendant'] = options.activeId

  return attributes
}

/** El valor de un editor sin texto es `''` (no `<p></p>`), para que «obligatorio» funcione igual que en un input. */
const htmlOf = (editor: Editor): string => (editor.isEmpty ? '' : editor.getHTML())

function ToolbarButton({
  label,
  active,
  disabled,
  onClick,
  children,
}: {
  label: string
  active: boolean
  disabled: boolean
  onClick: () => void
  children: ReactNode
}) {
  return (
    <Tooltip title={label}>
      <span>
        <IconButton
          size="small"
          aria-label={label}
          aria-pressed={active}
          disabled={disabled}
          color={active ? 'primary' : 'default'}
          // Sin robar el foco al editor: la selección sigue donde estaba.
          onMouseDown={event => event.preventDefault()}
          onClick={onClick}
        >
          {children}
        </IconButton>
      </span>
    </Tooltip>
  )
}

/**
 * Editor de texto con formato (Tiptap 3) para descripción, comentarios y notas. Devuelve HTML (`''` si está vacío) que
 * la API sanea de nuevo. Las menciones abren una lista con los candidatos del centro (`GET
 * /incidents/mention-candidates`) tras un debounce; las flechas, Intro/Tab y Escape la manejan desde el teclado.
 */
export function RichTextEditor({
  label,
  value,
  onChange,
  onBlur,
  error,
  helperText,
  required = false,
  disabled = false,
  mentionCenterId,
  debounceMs = SEARCH_DEBOUNCE_MS,
  autoFocus = false,
}: Props) {
  const labelId = useId()
  const helpId = useId()
  const message = error ?? helperText
  const describedBy = message ? helpId : undefined
  const mentionsEnabled = mentionCenterId !== undefined
  const containerRef = useRef<HTMLDivElement>(null)
  const onChangeRef = useRef(onChange)
  const onBlurRef = useRef(onBlur)
  const [mention, setMention] = useState<MentionSession | null>(null)
  const [search, setSearch] = useState('')
  const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)
  // Se pone en un efecto: maneja las teclas de la lista con los candidatos y el resaltado actuales.
  const keyHandlerRef = useRef<(event: KeyboardEvent) => boolean>(() => false)
  const [highlight, setHighlight] = useState(0)
  const [linkOpen, setLinkOpen] = useState(false)
  const listId = useId()
  const centerId = mentionCenterId ?? null
  const candidates = useMentionCandidates(centerId, search, mentionsEnabled && mention !== null)
  const items = useMemo(() => (centerId === null ? [] : (candidates.data ?? [])), [centerId, candidates.data])
  const current = items.length === 0 ? -1 : Math.min(highlight, items.length - 1)
  const optionId = (item: MentionItem) => `${listId}-option-${item.id}`
  const mentionStatus =
    centerId === null
      ? t.chooseCenterFirst
      : candidates.isPending || (candidates.isFetching && items.length === 0)
        ? t.searching
        : items.length === 0
          ? t.noMatches
          : null
  const listOpen = mention !== null && mentionStatus === null

  useEffect(() => {
    onChangeRef.current = onChange
    onBlurRef.current = onBlur
  }, [onChange, onBlur])

  useEffect(() => {
    const pending = timer

    return () => clearTimeout(pending.current)
  }, [])

  // Tiptap compara las opciones en cada render y, si cambian, las vuelve a aplicar y redibuja el editor (se perdería la
  // tecla que ProseMirror aún no ha leído). Por eso extensiones y contenido inicial se fijan al montar y `editorProps`
  // solo cambia cuando cambian los atributos ARIA.
  const [extensions] = useState(() =>
    richTextExtensions(
      mentionsEnabled
        ? ({
            char: '@',
            allowSpaces: false,
            // Los candidatos los pide `MentionMenu` con React Query: aquí solo se sigue lo escrito tras la @.
            items: () => [],
            render: () => {
              const follow = (session: MentionSession) => {
                setMention(session)
                clearTimeout(timer.current)
                timer.current = setTimeout(() => setSearch(session.query), debounceMs)
              }

              return {
                onStart: props => {
                  setHighlight(0)
                  follow({ query: props.query, command: props.command, rect: props.clientRect ?? null })
                },
                onUpdate: props =>
                  follow({ query: props.query, command: props.command, rect: props.clientRect ?? null }),
                onExit: () => {
                  clearTimeout(timer.current)
                  setMention(null)
                  setSearch('')
                },
                onKeyDown: ({ event }) => keyHandlerRef.current(event),
              }
            },
          } satisfies MentionSuggestion)
        : undefined
    )
  )
  const [initialContent] = useState(value)
  const invalid = error !== undefined
  const activeId = listOpen && current >= 0 ? optionId(items[current]) : null
  const editorProps = useMemo(
    () => ({
      attributes: editorAttributes({
        labelId,
        describedBy,
        invalid,
        required,
        disabled,
        listId: listOpen ? listId : null,
        activeId,
      }),
    }),
    [labelId, describedBy, invalid, required, disabled, listOpen, listId, activeId]
  )

  const editor = useEditor({
    // Next renderiza en el servidor: el editor se crea al montar en el cliente.
    immediatelyRender: false,
    extensions,
    content: initialContent,
    editable: !disabled,
    autofocus: autoFocus ? 'end' : false,
    editorProps,
    onUpdate: ({ editor: current }) => onChangeRef.current(htmlOf(current)),
    onBlur: () => onBlurRef.current?.(),
  })

  const active = useEditorState({
    editor,
    selector: ({ editor: current }) => ({
      bold: current?.isActive('bold') ?? false,
      italic: current?.isActive('italic') ?? false,
      bulletList: current?.isActive('bulletList') ?? false,
      orderedList: current?.isActive('orderedList') ?? false,
      link: current?.isActive('link') ?? false,
    }),
  })

  // Un `reset()` del formulario (comentario publicado) cambia `value` desde fuera. Mientras se escribe no se toca: el
  // render con el `value` nuevo llega cuando ProseMirror ya ha leído la tecla siguiente, y recargarlo la borraría.
  useEffect(() => {
    if (editor && !editor.isFocused && value !== htmlOf(editor))
      editor.commands.setContent(value, { emitUpdate: false })
  }, [editor, value])

  useEffect(() => {
    editor?.setEditable(!disabled, false)
  }, [editor, disabled])

  const pick = (item: MentionItem) => {
    mention?.command({ id: String(item.id), label: item.name })
  }

  useEffect(() => {
    keyHandlerRef.current = event => {
      if (event.key === 'Escape') {
        setMention(null)
        return true
      }
      if (current < 0) return false
      if (event.key === 'ArrowDown') {
        setHighlight((current + 1) % items.length)
        return true
      }
      if (event.key === 'ArrowUp') {
        setHighlight((current - 1 + items.length) % items.length)
        return true
      }
      if (event.key === 'Enter' || event.key === 'Tab') {
        mention?.command({ id: String(items[current].id), label: items[current].name })
        return true
      }

      return false
    }
  }, [items, current, mention])

  const toolbarDisabled = disabled || !editor

  return (
    <FormControl error={invalid} required={required} fullWidth>
      <FormLabel id={labelId} sx={{ mb: 0.5 }}>
        {label}
      </FormLabel>
      <Box
        ref={containerRef}
        sx={{
          border: 1,
          borderColor: invalid ? 'error.main' : 'divider',
          borderRadius: 1,
          '&:focus-within': { borderColor: invalid ? 'error.main' : 'primary.main' },
          opacity: disabled ? 0.6 : 1,
        }}
      >
        <Stack
          direction="row"
          spacing={0.5}
          role="toolbar"
          aria-label={t.toolbar(label)}
          sx={{ px: 1, py: 0.5, borderBottom: 1, borderColor: 'divider' }}
        >
          <ToolbarButton
            label={t.bold}
            active={active?.bold ?? false}
            disabled={toolbarDisabled}
            onClick={() => editor?.chain().focus().toggleBold().run()}
          >
            <FormatBold fontSize="small" />
          </ToolbarButton>
          <ToolbarButton
            label={t.italic}
            active={active?.italic ?? false}
            disabled={toolbarDisabled}
            onClick={() => editor?.chain().focus().toggleItalic().run()}
          >
            <FormatItalic fontSize="small" />
          </ToolbarButton>
          <ToolbarButton
            label={t.bulletList}
            active={active?.bulletList ?? false}
            disabled={toolbarDisabled}
            onClick={() => editor?.chain().focus().toggleBulletList().run()}
          >
            <FormatListBulleted fontSize="small" />
          </ToolbarButton>
          <ToolbarButton
            label={t.orderedList}
            active={active?.orderedList ?? false}
            disabled={toolbarDisabled}
            onClick={() => editor?.chain().focus().toggleOrderedList().run()}
          >
            <FormatListNumbered fontSize="small" />
          </ToolbarButton>
          <ToolbarButton
            label={t.link}
            active={active?.link ?? false}
            disabled={toolbarDisabled}
            onClick={() => setLinkOpen(true)}
          >
            <InsertLink fontSize="small" />
          </ToolbarButton>
        </Stack>
        <Box
          // Escape con la lista de menciones abierta solo cierra la lista: no llega al diálogo que contiene el editor.
          onKeyDown={event => {
            if (event.key === 'Escape' && mention) event.stopPropagation()
          }}
          sx={{
            px: 1.5,
            '& .ProseMirror': { minHeight: 120, py: 1, outline: 'none' },
            '& .ProseMirror p': { my: 0.5 },
            '& [data-type="mention"]': { color: 'primary.main', fontWeight: 500 },
          }}
        >
          <EditorContent editor={editor} />
        </Box>
      </Box>
      {message && <FormHelperText id={helpId}>{message}</FormHelperText>}
      {mentionsEnabled && !message && <FormHelperText>{t.mentionHelp}</FormHelperText>}
      {mentionsEnabled && mention && (
        <MentionMenu
          listId={listId}
          items={items}
          current={current}
          status={mentionStatus}
          optionId={optionId}
          rect={mention.rect}
          anchor={containerRef}
          onPick={pick}
        />
      )}
      {linkOpen && editor && <LinkDialog editor={editor} onClose={() => setLinkOpen(false)} />}
    </FormControl>
  )
}
```

Crear `web/src/features/incidents/editor/RichTextView.tsx`:

```tsx
'use client'

import { Box } from '@mui/material'
import { EditorContent, useEditor } from '@tiptap/react'
import { useEffect } from 'react'

import { richTextExtensions } from './extensions'

/**
 * HTML guardado (descripción, comentario, notas) en solo lectura, sin `dangerouslySetInnerHTML`: Tiptap lo vuelve a
 * leer con el mismo esquema que el editor, así que lo que no está en él (scripts, imágenes, atributos de evento) no se
 * pinta. Los enlaces abren en otra pestaña con `rel="noopener noreferrer"`.
 */
export function RichTextView({ html }: { html: string }) {
  const editor = useEditor({
    immediatelyRender: false,
    editable: false,
    extensions: richTextExtensions(),
    content: html,
    // Tiptap marca el editor como `textbox`: aquí es texto para leer.
    editorProps: { attributes: { role: 'presentation' } },
  })

  useEffect(() => {
    if (editor && html !== editor.getHTML()) editor.commands.setContent(html, { emitUpdate: false })
  }, [editor, html])

  return (
    <Box
      sx={{
        '& .ProseMirror': { outline: 'none' },
        '& .ProseMirror p': { my: 0.5 },
        '& [data-type="mention"]': { color: 'primary.main', fontWeight: 500 },
        wordBreak: 'break-word',
      }}
    >
      <EditorContent editor={editor} />
    </Box>
  )
}
```

- [ ] **Step 7: Ejecutar las pruebas**

Run: `pnpm test src/features/incidents/editor`
Expected: PASS (3 archivos, 35 pruebas). Si «emite el HTML al escribir» recibe letras alternas (`<p>Nvroa</p>`), el editor está recibiendo opciones nuevas en cada render o recargando `value` con el foco dentro: revisar que `extensions` e `initialContent` salen de `useState` y `editorProps` de `useMemo` (Review Focus 1).

- [ ] **Step 8: Comprobaciones**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde (el lint de React Compiler acepta los refs que se escriben solo en efectos y callbacks). Los atributos ARIA de la mención cambian `editorProps` mientras se escribe tras la @: las pruebas de menciones (que escriben `@lu` con la lista abierta) confirman que eso no pierde teclas.

- [ ] **Step 9: Commit**

```bash
cd .. && git add web/vitest.setup.ts web/src/features/incidents/editor
git commit -m "$(cat <<'MSG'
feat(web): editor de texto con formato y menciones para incidencias

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 3: Listado `/incidencias` y entrada de menú

**Files:**
- Create: `web/src/features/incidents/columns.tsx`, `web/src/features/incidents/IncidentsTable.tsx`
- Create: `web/src/app/(app)/(main)/incidencias/page.tsx`
- Modify: `web/src/features/navigation/nav.ts`, `web/src/features/navigation/nav.test.ts`
- Test: `web/src/features/incidents/IncidentsTable.test.tsx`

**Interfaces:**
- Consumes: `useIncidents`, `EMPTY_INCIDENT_FILTERS`, `IncidentFilters` (tarea 1), `STATUS_OPTIONS`, `STATUS_COLORS`, `statusLabel` (tarea 1), `useCenterChoices(enabled)` (`@/features/centers/api`), `DataTable`, `FilterSelect`, `useServerList`, `LinkCell`, `StatusChip`, `usePermissions`, `formatDate`.
- Produces: `IncidentsTable({centerId?: number})` (la tarea 7 lo monta en la ficha del centro con `centerId`), `INCIDENT_SORT`, `incidentColumns`, `HIDDEN_INCIDENT_FIELDS`; página `/incidencias`; entrada de menú con `incidents.view`.

- [ ] **Step 1: Escribir las pruebas (fallan)**

Crear `web/src/features/incidents/IncidentsTable.test.tsx`:

```tsx
import { fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeIncidentListItem } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import type * as ApiModule from './api'
import type { IncidentListParams } from './api'
import { IncidentsTable } from './IncidentsTable'

const useIncidents = vi.fn()
const useCenterChoices = vi.fn()
const push = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('./api', async importOriginal => ({
  EMPTY_INCIDENT_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_INCIDENT_FILTERS,
  useIncidents: (params: IncidentListParams) => useIncidents(params),
}))
vi.mock('@/features/centers/api', () => ({ useCenterChoices: (enabled: boolean) => useCenterChoices(enabled) }))

const t = es.incidents
const lastParams = () => useIncidents.mock.calls.at(-1)?.[0] as IncidentListParams

describe('IncidentsTable', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useIncidents.mockReturnValue({
      data: { data: [makeIncidentListItem()], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
    useCenterChoices.mockReturnValue({ data: [{ id: 4, nombre_centro: 'Residencia Los Olivos' }] })
    account = makeAccount({ permissions: ['incidents.view', 'incidents.create', 'centers.view'] })
  })

  it('pinta cada incidencia con enlace, título, centro, estado, fecha y autor; por defecto la fecha más reciente', () => {
    render(<IncidentsTable />)

    expect(screen.getByRole('heading', { level: 1, name: t.title })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'INC-2026-0003' })).toHaveAttribute('href', '/incidencias/12')
    expect(screen.getByText('Nevera de la planta 2 sin frío')).toBeInTheDocument()
    expect(screen.getByText('Residencia Los Olivos')).toBeInTheDocument()
    expect(screen.getByText(t.statuses.open)).toBeInTheDocument()
    expect(screen.getByText('12/10/2026')).toBeInTheDocument()
    expect(screen.getByText('Ana Ruiz')).toBeInTheDocument()
    expect(lastParams().sort).toBe('-incident_date')
    expect(screen.getByRole('link', { name: t.new })).toHaveAttribute('href', '/incidencias/nueva')
  })

  it('los filtros envían sus claves de la API y vuelven a la primera página', async () => {
    render(<IncidentsTable />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(es.common.status) }))
    await userEvent.click(screen.getByRole('option', { name: t.statuses.in_progress }))
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.filters.center) }))
    await userEvent.click(screen.getByRole('option', { name: 'Residencia Los Olivos' }))
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.filters.pharmacy) }))
    await userEvent.click(screen.getByRole('option', { name: 'Farmacia Centro' }))
    await userEvent.click(screen.getByRole('switch', { name: t.filters.mine }))
    fireEvent.change(screen.getByLabelText(t.filters.dateFrom), { target: { value: '2026-10-01' } })
    fireEvent.change(screen.getByLabelText(t.filters.dateTo), { target: { value: '2026-10-31' } })

    expect(lastParams()).toMatchObject({
      page: 1,
      filters: {
        status: 'in_progress',
        center_id: '4',
        pharmacy_id: '10',
        mine: 'true',
        from: '2026-10-01',
        to: '2026-10-31',
      },
    })
  })

  it('una fecha «desde» posterior al «hasta» suelta el «hasta»', () => {
    render(<IncidentsTable />)

    fireEvent.change(screen.getByLabelText(t.filters.dateTo), { target: { value: '2026-10-05' } })
    fireEvent.change(screen.getByLabelText(t.filters.dateFrom), { target: { value: '2026-10-10' } })

    expect(lastParams().filters).toMatchObject({ from: '2026-10-10', to: '' })
  })

  it('sin centers.view no pide centros ni ofrece ese filtro ni el alta; sin incidents.create tampoco el alta', () => {
    account = makeAccount({ permissions: ['incidents.view', 'incidents.create'] })
    const { unmount } = render(<IncidentsTable />)

    expect(useCenterChoices).toHaveBeenCalledWith(false)
    expect(screen.queryByRole('combobox', { name: startsWith(t.filters.center) })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: t.new })).not.toBeInTheDocument()
    unmount()

    account = makeAccount({ permissions: ['incidents.view', 'centers.view'] })
    render(<IncidentsTable />)
    expect(screen.queryByRole('link', { name: t.new })).not.toBeInTheDocument()
  })

  it('en la ficha del centro: filtro fijo, sin título ni filtros de centro y farmacia, y alta con el centro', () => {
    render(<IncidentsTable centerId={4} />)

    expect(lastParams().filters.center_id).toBe('4')
    expect(screen.queryByRole('heading', { level: 1 })).not.toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: startsWith(t.filters.center) })).not.toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: startsWith(t.filters.pharmacy) })).not.toBeInTheDocument()
    expect(useCenterChoices).toHaveBeenCalledWith(false)
    expect(screen.getByRole('link', { name: t.new })).toHaveAttribute('href', '/incidencias/nueva?center_id=4')
  })

  it('pulsar la fila abre la ficha', async () => {
    render(<IncidentsTable />)

    await userEvent.click(within(screen.getByRole('grid')).getByText('Nevera de la planta 2 sin frío'))

    expect(push).toHaveBeenCalledWith('/incidencias/12')
  })
})
```

En `web/src/features/navigation/nav.test.ts`, en la primera prueba, añadir `'incidents.view',` tras `'shipments.view',` en la lista de permisos y sustituir la lista esperada por:

```ts
    ).toEqual(['/', '/farmacias', '/centros', '/albaranes', '/incidencias', '/usuarios', '/roles', '/suscripcion'])
```

- [ ] **Step 2: Ejecutarlas**

Run: `pnpm test src/features/incidents/IncidentsTable.test.tsx src/features/navigation`
Expected: FAIL (`Failed to resolve import "./IncidentsTable"`; en `nav.test.ts`, falta `/incidencias`).

- [ ] **Step 3: Columnas y listado**

Crear `web/src/features/incidents/columns.tsx`:

```tsx
'use client'

import type { GridColDef } from '@mui/x-data-grid'

import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { IncidentListItem } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { STATUS_COLORS, statusLabel } from './labels'

const t = es.incidents

/** Campos que `DataTable` no pinta (`hiddenFields`). */
export const HIDDEN_INCIDENT_FIELDS = ['created_at']

/**
 * Columnas del listado (spec §6.1). Solo son ordenables las que admite la API: `code`, `status`, `incident_date` y
 * `created_at` (oculta, para que el DataGrid acepte esa ordenación si llega).
 */
export const incidentColumns: GridColDef<IncidentListItem>[] = [
  {
    field: 'code',
    headerName: t.columns.code,
    width: 150,
    renderCell: ({ row }) => <LinkCell href={`/incidencias/${row.id}`}>{row.code}</LinkCell>,
  },
  { field: 'title', headerName: t.columns.title, flex: 1.5, minWidth: 220, sortable: false },
  {
    field: 'center',
    headerName: t.columns.center,
    flex: 1,
    minWidth: 180,
    sortable: false,
    valueGetter: (_value, row) => row.center.name,
  },
  {
    field: 'status',
    headerName: es.common.status,
    width: 130,
    renderCell: ({ row }) => <StatusChip label={statusLabel(row.status)} color={STATUS_COLORS[row.status]} />,
  },
  {
    field: 'incident_date',
    headerName: t.columns.date,
    width: 120,
    valueFormatter: (value: string) => formatDate(value),
  },
  {
    field: 'created_by',
    headerName: t.columns.author,
    flex: 1,
    minWidth: 150,
    sortable: false,
    valueGetter: (_value, row) => row.created_by.name,
  },
  { field: 'created_at', headerName: es.common.createdAt, sortable: false },
]
```

Crear `web/src/features/incidents/IncidentsTable.tsx`:

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Box, Button, FormControlLabel, Stack, Switch, TextField, Typography } from '@mui/material'
import type { GridSortModel } from '@mui/x-data-grid'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { useServerList } from '@/components/data/useServerList'
import { useCenterChoices } from '@/features/centers/api'
import { es } from '@/i18n/es'
import { usePermissions } from '@/lib/auth/usePermissions'

import { EMPTY_INCIDENT_FILTERS, useIncidents, type IncidentFilters } from './api'
import { HIDDEN_INCIDENT_FIELDS, incidentColumns } from './columns'
import { STATUS_OPTIONS } from './labels'

const t = es.incidents

/** Orden por defecto de la API (contrato 6B-1): la fecha de la incidencia, de la más reciente a la más antigua. */
export const INCIDENT_SORT: GridSortModel = [{ field: 'incident_date', sort: 'desc' }]

/**
 * Listado de incidencias (spec §6.1). Con `centerId` es la pestaña «Incidencias» de la ficha del centro (spec §6.5): sin
 * título ni filtro de centro, y «Nueva incidencia» llega al alta con ese centro elegido.
 */
export function IncidentsTable({ centerId }: { centerId?: number }) {
  const router = useRouter()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const embedded = centerId !== undefined
  const list = useServerList<IncidentFilters>({
    filters: { ...EMPTY_INCIDENT_FILTERS, center_id: embedded ? String(centerId) : '' },
    sort: INCIDENT_SORT,
  })
  const query = useIncidents(list.params)
  // `GET /centers` exige `centers.view`: sin él no se pide ni se ofrece el filtro.
  const showCenterFilter = !embedded && can('centers.view')
  const centers = useCenterChoices(showCenterFilter)
  const newHref = embedded ? `/incidencias/nueva?center_id=${centerId}` : '/incidencias/nueva'

  const setFrom = (value: string) => {
    list.setFilter('from', value)
    // Un rango al revés no devolvería nada: se suelta el otro extremo.
    if (value && list.filters.to && list.filters.to < value) list.setFilter('to', '')
  }

  const setTo = (value: string) => {
    list.setFilter('to', value)
    if (value && list.filters.from && list.filters.from > value) list.setFilter('from', '')
  }

  // El alta elige el centro de `GET /centers`, que exige `centers.view`: sin él no se ofrece.
  const newButton = can('incidents.create') && can('centers.view') && (
    <Button component={Link} href={newHref} variant="contained" startIcon={<AddOutlined />}>
      {t.new}
    </Button>
  )

  const table = (
    <DataTable
      label={t.title}
      list={list}
      query={query}
      columns={incidentColumns}
      hiddenFields={HIDDEN_INCIDENT_FIELDS}
      onRowClick={row => router.push(`/incidencias/${row.id}`)}
      toolbar={
        <>
          <FilterSelect
            label={es.common.status}
            value={list.filters.status}
            options={STATUS_OPTIONS}
            onChange={value => list.setFilter('status', value)}
          />
          {showCenterFilter && (
            <FilterSelect
              label={t.filters.center}
              value={list.filters.center_id}
              options={(centers.data ?? []).map(center => ({ value: String(center.id), label: center.nombre_centro }))}
              onChange={value => list.setFilter('center_id', value)}
            />
          )}
          {!embedded && (
            <FilterSelect
              label={t.filters.pharmacy}
              value={list.filters.pharmacy_id}
              options={(session?.account?.pharmacies ?? []).map(pharmacy => ({
                value: String(pharmacy.id),
                label: pharmacy.name,
              }))}
              onChange={value => list.setFilter('pharmacy_id', value)}
            />
          )}
          <TextField
            type="date"
            label={t.filters.dateFrom}
            value={list.filters.from}
            onChange={event => setFrom(event.target.value)}
            slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: list.filters.to || undefined } }}
            sx={{ maxWidth: 180 }}
          />
          <TextField
            type="date"
            label={t.filters.dateTo}
            value={list.filters.to}
            onChange={event => setTo(event.target.value)}
            slotProps={{ inputLabel: { shrink: true }, htmlInput: { min: list.filters.from || undefined } }}
            sx={{ maxWidth: 180 }}
          />
          <FormControlLabel
            label={t.filters.mine}
            control={
              <Switch
                checked={list.filters.mine === 'true'}
                onChange={(_, checked) => list.setFilter('mine', checked ? 'true' : '')}
              />
            }
          />
        </>
      }
    />
  )

  if (embedded)
    return (
      <Stack spacing={2}>
        {newButton && <Box>{newButton}</Box>}
        {table}
      </Stack>
    )

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {newButton}
      </Stack>
      {table}
    </Stack>
  )
}
```

- [ ] **Step 4: Página y menú**

Crear `web/src/app/(app)/(main)/incidencias/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { IncidentsTable } from '@/features/incidents/IncidentsTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.incidents.title }

export default async function IncidentsPage() {
  await requireTenantPermission('incidents.view')

  return <IncidentsTable />
}
```

En `web/src/features/navigation/nav.ts`, añadir `import ReportProblemOutlined from '@mui/icons-material/ReportProblemOutlined'` tras la importación de `ReceiptLongOutlined` y, en `tenantNav`, tras la entrada de albaranes:

```ts
  { label: es.nav.incidents, href: '/incidencias', icon: ReportProblemOutlined, permission: 'incidents.view' },
```

- [ ] **Step 5: Ejecutar las pruebas**

Run: `pnpm test src/features/incidents/IncidentsTable.test.tsx src/features/navigation`
Expected: PASS.

- [ ] **Step 6: Comprobaciones**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

- [ ] **Step 7: Commit**

```bash
cd .. && git add web/src/features/incidents web/src/features/navigation "web/src/app/(app)/(main)/incidencias/page.tsx"
git commit -m "$(cat <<'MSG'
feat(web): listado de incidencias con filtros y entrada de menú

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 4: Alta y edición de incidencias

**Files:**
- Modify: `web/src/lib/dateTime.ts`, `web/src/lib/dateTime.test.ts` (`todayDate`)
- Create: `web/src/features/incidents/schemas.ts`, `AttachmentPicker.tsx`, `IncidentForm.tsx`, `NewIncidentView.tsx`, `IncidentEditView.tsx`
- Create: `web/src/app/(app)/(main)/incidencias/nueva/page.tsx`, `web/src/app/(app)/(main)/incidencias/[id]/editar/page.tsx`
- Test: `web/src/features/incidents/schemas.test.ts`, `AttachmentPicker.test.tsx`, `IncidentForm.test.tsx`, `IncidentViews.test.tsx`

**Interfaces:**
- Consumes: `useCreateIncident`, `useUpdateIncident`, `useIncident`, `MAX_ATTACHMENTS` (tarea 1), `RichTextEditor`, `htmlText`, `MAX_HTML` (tarea 2), `useCenterChoices`, `useCenter(id, enabled)`, `CenterChoice` (`@/features/centers/api`), `hasAny` (`@/lib/auth/permissions`), `useStepFocus`, `useUnsavedChangesGuard`, `applyFieldErrors`, `requiredString`, `checkFile`, `ACCEPT_ATTRIBUTE`.
- Produces:
  - `todayDate(now?: Date): string` (`@/lib/dateTime`, `YYYY-MM-DD` en Europe/Madrid).
  - `schemas.ts`: `richTextField()`, `attachmentsField(max?)`, `incidentFormSchema`, `IncidentFormValues = {center_id: string; incident_date: string; title: string; description: string; attachments: File[]}`, `INCIDENT_FIELDS`, `emptyIncidentForm(centerId: number | null, today: string)`, `incidentToForm(incident)`, `toIncidentPayload(values)`, `toNewIncidentPayload(values)`, `remapAttachmentErrors(error, files, field?)` (varios `attachments.N` en un solo mensaje), `applyIncidentErrors(error, setError, fields, files?)`.
  - `AttachmentPicker({files, onChange, max?, error?, disabled?})` (la tarea 5 lo reutiliza en el comentario).
  - `IncidentForm({defaultValues, centers?, incident?})`, `NewIncidentView({initialCenterId})`, `IncidentEditView({id})`; páginas `/incidencias/nueva` y `/incidencias/[id]/editar`.

- [ ] **Step 1: `todayDate` (prueba y código)**

En `web/src/lib/dateTime.test.ts`, importar también `todayDate` y añadir al final:

```ts
describe('todayDate', () => {
  it('da la fecha de Madrid aunque en UTC aún sea el día anterior', () => {
    expect(todayDate(new Date('2026-10-11T22:30:00Z'))).toBe('2026-10-12')
    expect(todayDate(new Date('2026-10-12T21:59:00Z'))).toBe('2026-10-12')
  })
})
```

Run: `pnpm test src/lib/dateTime.test.ts`
Expected: FAIL (`todayDate` no existe).

Añadir al final de `web/src/lib/dateTime.ts`:

```ts
const madridDate = new Intl.DateTimeFormat('en-CA', {
  timeZone: 'Europe/Madrid',
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
})

/** Fecha de hoy (`YYYY-MM-DD`) en Europe/Madrid, la zona de los usuarios y la `display_timezone` de la API. */
export function todayDate(now: Date = new Date()): string {
  return madridDate.format(now)
}
```

Run: `pnpm test src/lib/dateTime.test.ts`
Expected: PASS.

- [ ] **Step 2: Escribir las pruebas del formulario (fallan)**

Crear `web/src/features/incidents/schemas.test.ts`:

```ts
import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'

import {
  emptyIncidentForm,
  incidentFormSchema,
  incidentToForm,
  remapAttachmentErrors,
  toNewIncidentPayload,
  type IncidentFormValues,
} from './schemas'

const valid = (overrides: Partial<IncidentFormValues> = {}): IncidentFormValues => ({
  ...emptyIncidentForm(4, '2026-10-12'),
  title: 'Nevera sin frío',
  description: '<p>No enfría</p>',
  ...overrides,
})

const issues = (values: IncidentFormValues) =>
  incidentFormSchema.safeParse(values).error?.issues.map(issue => issue.path.join('.')) ?? []

describe('formulario de incidencia', () => {
  beforeEach(() => vi.useFakeTimers({ now: new Date('2026-10-12T10:00:00Z'), toFake: ['Date'] }))
  afterEach(() => vi.useRealTimers())

  it('acepta una incidencia completa de hoy', () => {
    expect(issues(valid())).toEqual([])
  })

  it('exige centro, título y una descripción con texto; la fecha no puede ser futura', () => {
    expect(issues(valid({ center_id: '', title: '  ', description: '<p> </p>', incident_date: '2026-10-13' }))).toEqual(
      ['center_id', 'incident_date', 'title', 'description']
    )
    expect(issues(valid({ incident_date: '12/10/2026' }))).toEqual(['incident_date'])
    expect(issues(valid({ title: 'x'.repeat(161) }))).toEqual(['title'])
  })

  it('una descripción con solo una mención cuenta como texto', () => {
    const mention = '<p><span data-type="mention" data-id="7" data-label="Luis Gil">@Luis Gil</span></p>'

    expect(issues(valid({ description: mention }))).toEqual([])
  })

  it('no admite más de 10 adjuntos', () => {
    const files = Array.from({ length: 11 }, (_, index) => new File(['x'], `f${index}.pdf`))

    expect(issues(valid({ attachments: files }))).toEqual(['attachments'])
  })

  it('el alta lleva el centro como número, el título recortado y los adjuntos', () => {
    const file = new File(['x'], 'parte.pdf')

    expect(toNewIncidentPayload(valid({ title: ' Nevera ', attachments: [file] }))).toEqual({
      center_id: 4,
      incident_date: '2026-10-12',
      title: 'Nevera',
      description: '<p>No enfría</p>',
      attachments: [file],
    })
  })

  it('la edición parte de la ficha sin adjuntos', () => {
    expect(incidentToForm(makeIncident())).toEqual({
      center_id: '4',
      incident_date: '2026-10-12',
      title: 'Nevera de la planta 2 sin frío',
      description: '<p>No enfría desde <strong>anoche</strong>.</p>',
      attachments: [],
    })
  })
})

describe('remapAttachmentErrors', () => {
  it('une en un mensaje los errores de varios archivos', () => {
    const files = [new File(['x'], 'a.exe'), new File(['x'], 'b.exe')]
    const error = new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
      'attachments.0': ['El tipo no está permitido.'],
      'attachments.1': ['El tipo no está permitido.'],
    })

    expect(remapAttachmentErrors(error, files).fieldErrors).toEqual({
      attachments: ['«a.exe»: El tipo no está permitido. «b.exe»: El tipo no está permitido.'],
    })
  })

  it('reúne attachments y attachments.N en un campo, con el nombre del archivo', () => {
    const files = [new File(['x'], 'a.pdf'), new File(['x'], 'b.exe')]
    const error = new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
      title: ['Obligatorio.'],
      'attachments.1': ['El tipo de archivo no está permitido.'],
    })

    expect(remapAttachmentErrors(error, files).fieldErrors).toEqual({
      title: ['Obligatorio.'],
      attachments: ['«b.exe»: El tipo de archivo no está permitido.'],
    })
  })
})
```

Crear `web/src/features/incidents/AttachmentPicker.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { AttachmentPicker } from './AttachmentPicker'

const enqueueSnackbar = vi.fn()
const onChange = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))

const t = es.incidents.attachments
const pdf = (name: string) => new File(['x'], name, { type: 'application/pdf' })

describe('AttachmentPicker', () => {
  beforeEach(() => vi.clearAllMocks())

  it('añade los archivos válidos y avisa de los de tipo no permitido', async () => {
    render(<AttachmentPicker files={[]} onChange={onChange} />)

    await userEvent.upload(screen.getByLabelText(t.choose, { selector: 'input' }), [pdf('a.pdf'), pdf('b.exe')], {
      applyAccept: false,
    })

    expect(onChange).toHaveBeenCalledWith([expect.objectContaining({ name: 'a.pdf' })])
    expect(enqueueSnackbar).toHaveBeenCalledWith(es.files.invalidType('b.exe'), { variant: 'error' })
  })

  it('si se eligen más de los que caben, añade los que caben y dice cuántos eran', async () => {
    const chosen = Array.from({ length: 8 }, (_, index) => pdf(`f${index}.pdf`))
    render(<AttachmentPicker files={chosen} onChange={onChange} />)

    await userEvent.upload(screen.getByLabelText(t.choose, { selector: 'input' }), [
      pdf('x.pdf'),
      pdf('y.pdf'),
      pdf('z.pdf'),
    ])

    expect(onChange.mock.lastCall?.[0]).toHaveLength(10)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.room(2), { variant: 'warning' })
  })

  it('quita un archivo elegido y marca el error en el botón', async () => {
    render(<AttachmentPicker files={[pdf('a.pdf'), pdf('b.pdf')]} onChange={onChange} error="Demasiados." />)

    expect(screen.getByRole('button', { name: t.choose })).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText('Demasiados.')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.remove('a.pdf') }))

    expect(onChange).toHaveBeenCalledWith([expect.objectContaining({ name: 'b.pdf' })])
  })
})
```

Crear `web/src/features/incidents/IncidentForm.test.tsx`:

```tsx
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { IncidentForm } from './IncidentForm'
import { emptyIncidentForm, incidentToForm } from './schemas'

const create = vi.fn()
const update = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
const guard = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/centers/useUnsavedChangesGuard', () => ({
  useUnsavedChangesGuard: (active: boolean, message: string) => guard(active, message),
}))
vi.mock('./api', () => ({
  useCreateIncident: () => ({ mutateAsync: create }),
  useUpdateIncident: () => ({ mutateAsync: update }),
  useMentionCandidates: () => ({ data: [{ id: 7, name: 'Luis Gil' }], isPending: false, isFetching: false }),
}))

const t = es.incidents
const f = t.fields
const CENTERS = [
  { id: 4, nombre_centro: 'Residencia Los Olivos' },
  { id: 5, nombre_centro: 'Clínica Sur' },
]

async function fillRequired(options: { center?: boolean } = {}) {
  if (options.center !== false) {
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.center_id) }))
    await userEvent.click(screen.getByRole('option', { name: 'Residencia Los Olivos' }))
  }
  await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.title) }), 'Nevera sin frío')
  const description = await screen.findByRole('textbox', { name: startsWith(f.description) })
  await userEvent.click(description)
  await userEvent.type(description, 'No enfría')
}

describe('IncidentForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.useFakeTimers({ now: new Date('2026-10-12T10:00:00Z'), toFake: ['Date'] })
    create.mockResolvedValue(makeIncident())
    update.mockResolvedValue(makeIncident())
  })
  afterEach(() => vi.useRealTimers())

  it('alta: fecha de hoy, ayuda del título y envío con adjuntos', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)

    expect(screen.getByLabelText(startsWith(f.incident_date))).toHaveValue('2026-10-12')
    expect(screen.getByLabelText(startsWith(f.incident_date))).toHaveAttribute('max', '2026-10-12')
    expect(screen.getByText(f.titleHelp)).toBeInTheDocument()
    await fillRequired()
    const file = new File(['%PDF'], 'parte.pdf', { type: 'application/pdf' })
    await userEvent.upload(screen.getByLabelText(t.attachments.choose, { selector: 'input' }), file)
    expect(screen.getByText(/^parte\.pdf/)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    await waitFor(() => expect(create).toHaveBeenCalled())
    expect(create).toHaveBeenCalledWith({
      center_id: 4,
      incident_date: '2026-10-12',
      title: 'Nevera sin frío',
      description: '<p>No enfría</p>',
      attachments: [file],
    })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.created('INC-2026-0003'), { variant: 'success' })
    expect(push).toHaveBeenCalledWith('/incidencias/12')
  })

  it('avisa de cambios sin guardar solo cuando hay cambios, y deja de avisar al guardar', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    expect(guard).toHaveBeenLastCalledWith(false, t.unsavedConfirm)

    await fillRequired()
    expect(guard).toHaveBeenLastCalledWith(true, t.unsavedConfirm)

    await userEvent.click(screen.getByRole('button', { name: t.create }))
    await waitFor(() => expect(push).toHaveBeenCalled())
    expect(guard).toHaveBeenLastCalledWith(false, t.unsavedConfirm)
  })

  it('aplicar un enlace en la descripción no envía el formulario', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    await fillRequired()
    await userEvent.keyboard('{Control>}a{/Control}')

    await userEvent.click(screen.getByRole('button', { name: t.editor.link }))
    const dialog = screen.getByRole('dialog', { name: t.editor.linkTitle })
    await userEvent.type(within(dialog).getByRole('textbox', { name: startsWith(t.editor.linkUrl) }), 'gesfar.es')
    await userEvent.click(within(dialog).getByRole('button', { name: t.editor.linkApply }))

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(create).not.toHaveBeenCalled()
    expect(screen.getByRole('link', { name: 'No enfría' })).toHaveAttribute('href', 'https://gesfar.es')
  })

  it('el centro de la URL llega elegido', () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(5, '2026-10-12')} />)

    expect(screen.getByRole('combobox', { name: startsWith(f.center_id) })).toHaveTextContent('Clínica Sur')
  })

  it('valida en el cliente y lleva el foco al primer campo con error', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    const description = await screen.findByRole('textbox', { name: startsWith(f.description) })

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(create).not.toHaveBeenCalled()
    const center = screen.getByRole('combobox', { name: startsWith(f.center_id) })
    await waitFor(() => expect(center).toHaveFocus())
    expect(screen.getByRole('textbox', { name: startsWith(f.title) })).toHaveAttribute('aria-invalid', 'true')
    expect(description).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText(t.validation.textRequired)).toBeInTheDocument()
  })

  it('sin centro, la @ de la descripción pide elegir uno', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    const description = await screen.findByRole('textbox', { name: startsWith(f.description) })

    await userEvent.click(description)
    await userEvent.type(description, '@')

    expect(await screen.findByText(t.editor.chooseCenterFirst)).toBeInTheDocument()
  })

  it('pinta los 422 de la API en sus campos (mención no válida y adjunto) y enfoca el primero', async () => {
    create.mockRejectedValueOnce(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
        description: ['No puedes mencionar a este usuario'],
        'attachments.0': ['El tipo de archivo no está permitido.'],
      })
    )
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    await fillRequired()
    await userEvent.upload(
      screen.getByLabelText(t.attachments.choose, { selector: 'input' }),
      new File(['x'], 'foto.png', { type: 'image/png' })
    )

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(await screen.findByText('No puedes mencionar a este usuario')).toBeInTheDocument()
    expect(screen.getByText('«foto.png»: El tipo de archivo no está permitido.')).toBeInTheDocument()
    await waitFor(() => expect(screen.getByRole('textbox', { name: startsWith(f.description) })).toHaveFocus())
    expect(push).not.toHaveBeenCalled()
  })

  it('edición: sin selector de centro ni adjuntos; un INVALID_TRANSITION se avisa', async () => {
    update.mockRejectedValueOnce(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia ya está resuelta.'))
    const incident = makeIncident()
    render(<IncidentForm incident={incident} defaultValues={incidentToForm(incident)} />)

    expect(screen.queryByRole('combobox', { name: startsWith(f.center_id) })).not.toBeInTheDocument()
    expect(screen.getByText('Residencia Los Olivos')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.attachments.choose })).not.toBeInTheDocument()
    await screen.findByRole('textbox', { name: startsWith(f.description) })
    await userEvent.clear(screen.getByRole('textbox', { name: startsWith(f.title) }))
    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.title) }), 'Nevera averiada')

    await userEvent.click(screen.getByRole('button', { name: t.saveChanges }))

    await waitFor(() =>
      expect(update).toHaveBeenCalledWith({
        incident_date: '2026-10-12',
        title: 'Nevera averiada',
        description: '<p>No enfría desde <strong>anoche</strong>.</p>',
      })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith('La incidencia ya está resuelta.', { variant: 'error' })
  })
})
```

Crear `web/src/features/incidents/IncidentViews.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
import { makeIncident, NO_INCIDENT_ABILITIES } from '@/test/fixtures'

import { IncidentEditView } from './IncidentEditView'
import { NewIncidentView } from './NewIncidentView'
import type { IncidentFormValues } from './schemas'

const useCenterChoices = vi.fn()
const useCenter = vi.fn()
const useIncident = vi.fn()
const formProps = vi.fn()
const idle = { data: undefined, fetchStatus: 'idle' }

vi.mock('@/features/centers/api', () => ({
  useCenterChoices: (enabled: boolean) => useCenterChoices(enabled),
  useCenter: (id: number, enabled: boolean) => useCenter(id, enabled),
}))
vi.mock('./api', () => ({
  useIncident: (id: number, enabled: boolean, options: unknown) => useIncident(id, enabled, options),
}))
vi.mock('./IncidentForm', () => ({
  IncidentForm: (props: { defaultValues: IncidentFormValues; centers?: unknown[] }) => {
    formProps(props)
    return <div>formulario</div>
  },
}))

const t = es.incidents
const centers = (data: { id: number; nombre_centro: string }[]) => ({
  data,
  isPending: false,
  isSuccess: true,
  isError: false,
  error: null,
  refetch: vi.fn(),
})

describe('NewIncidentView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useCenter.mockReturnValue(idle)
    vi.useFakeTimers({ now: new Date('2026-10-12T10:00:00Z'), toFake: ['Date'] })
  })
  afterEach(() => vi.useRealTimers())

  const lastDefaults = () => (formProps.mock.lastCall?.[0] as { defaultValues: IncidentFormValues }).defaultValues

  it('usa el centro de la URL si es uno de los visibles, y la fecha de hoy', () => {
    useCenterChoices.mockReturnValue(
      centers([
        { id: 4, nombre_centro: 'A' },
        { id: 5, nombre_centro: 'B' },
      ])
    )
    render(<NewIncidentView initialCenterId={5} />)

    expect(lastDefaults()).toMatchObject({ center_id: '5', incident_date: '2026-10-12' })
  })

  it('si el centro de la URL no está entre los 100 primeros, pide su ficha y lo añade elegido', () => {
    useCenterChoices.mockReturnValue(centers([{ id: 4, nombre_centro: 'A' }]))
    useCenter.mockReturnValue({ data: { id: 150, nombre_centro: 'Residencia 150' }, fetchStatus: 'idle' })
    render(<NewIncidentView initialCenterId={150} />)

    expect(useCenter).toHaveBeenLastCalledWith(150, true)
    expect(lastDefaults().center_id).toBe('150')
    expect((formProps.mock.lastCall?.[0] as { centers: unknown[] }).centers).toEqual([
      { id: 4, nombre_centro: 'A' },
      { id: 150, nombre_centro: 'Residencia 150' },
    ])
  })

  it('ignora un centro de la URL que no ve (404); con un solo centro, ese', () => {
    useCenterChoices.mockReturnValue(centers([{ id: 4, nombre_centro: 'A' }]))
    useCenter.mockReturnValue({ data: undefined, fetchStatus: 'idle', isError: true })
    render(<NewIncidentView initialCenterId={99} />)

    expect(lastDefaults().center_id).toBe('4')
  })

  it('un centro de la URL que ya está en la lista no se vuelve a pedir', () => {
    useCenterChoices.mockReturnValue(centers([{ id: 4, nombre_centro: 'A' }]))
    render(<NewIncidentView initialCenterId={4} />)

    expect(useCenter).toHaveBeenLastCalledWith(4, false)
  })

  it('sin centros visibles, avisa en lugar del formulario', () => {
    useCenterChoices.mockReturnValue(centers([]))
    render(<NewIncidentView initialCenterId={null} />)

    expect(screen.getByText(t.noCenters)).toBeInTheDocument()
    expect(screen.queryByText('formulario')).not.toBeInTheDocument()
  })
})

describe('IncidentEditView', () => {
  it('sin abilities.update explica que no se puede editar y enlaza a la ficha', () => {
    useIncident.mockReturnValue({
      data: makeIncident({ abilities: NO_INCIDENT_ABILITIES }),
      isPending: false,
      error: null,
      refetch: vi.fn(),
    })
    render(<IncidentEditView id={12} />)

    expect(screen.getByText(t.notEditable)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.backToDetail })).toHaveAttribute('href', '/incidencias/12')
  })

  it('con abilities.update pinta el formulario con el título de edición, sin refrescar al volver a la pestaña', () => {
    useIncident.mockReturnValue({ data: makeIncident(), isPending: false, error: null, refetch: vi.fn() })
    render(<IncidentEditView id={12} />)

    expect(useIncident).toHaveBeenCalledWith(12, true, { refetchOnWindowFocus: false })

    expect(screen.getByRole('heading', { level: 1, name: t.editTitle('INC-2026-0003') })).toBeInTheDocument()
    expect(screen.getByText('formulario')).toBeInTheDocument()
  })

  it('si falla un refresco con la ficha ya cargada, el formulario sigue montado', () => {
    useIncident.mockReturnValue({ data: makeIncident(), isPending: false, error: new Error('red'), refetch: vi.fn() })
    render(<IncidentEditView id={12} />)

    expect(screen.getByText('formulario')).toBeInTheDocument()
  })
})
```

- [ ] **Step 3: Ejecutarlas**

Run: `pnpm test src/features/incidents/schemas.test.ts src/features/incidents/AttachmentPicker.test.tsx src/features/incidents/IncidentForm.test.tsx src/features/incidents/IncidentViews.test.tsx`
Expected: FAIL (`Failed to resolve import "./schemas"`, `"./AttachmentPicker"`, `"./IncidentForm"`, `"./IncidentEditView"`).

- [ ] **Step 4: Esquemas**

Crear `web/src/features/incidents/schemas.ts`:

```ts
import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { Incident, IncidentPayload, NewIncidentPayload } from '@/lib/api/types'
import { todayDate } from '@/lib/dateTime'
import { requiredString } from '@/lib/forms/fields'

import { htmlText, MAX_HTML } from './editor/html'
import { MAX_ATTACHMENTS } from './labels'

const v = es.incidents.validation

/** HTML del editor obligatorio: con texto visible (spec §4.3: vacío tras sanear = vacío) y dentro del máximo de la API. */
export const richTextField = () =>
  z
    .string()
    .refine(value => htmlText(value) !== '', v.textRequired)
    .refine(value => value.length <= MAX_HTML, v.textTooLong)

export const attachmentsField = (max: number = MAX_ATTACHMENTS) =>
  z.array(z.custom<File>(value => value instanceof File)).max(max, v.tooManyFiles(max))

const DATE = /^\d{4}-\d{2}-\d{2}$/

export const incidentFormSchema = z.object({
  center_id: z.string().min(1, es.validation.required),
  incident_date: z
    .string()
    .regex(DATE, v.date)
    .refine(value => value <= todayDate(), v.futureDate),
  title: requiredString(160),
  description: richTextField(),
  attachments: attachmentsField(),
})

export type IncidentFormValues = z.infer<typeof incidentFormSchema>

export const INCIDENT_FIELDS = ['center_id', 'incident_date', 'title', 'description', 'attachments'] as const

export function emptyIncidentForm(centerId: number | null, today: string): IncidentFormValues {
  return {
    center_id: centerId === null ? '' : String(centerId),
    incident_date: today,
    title: '',
    description: '',
    attachments: [],
  }
}

/** Edición: los adjuntos se gestionan en la ficha, no en el formulario (spec §6.2). */
export function incidentToForm(incident: Incident): IncidentFormValues {
  return {
    center_id: String(incident.center.id),
    incident_date: incident.incident_date,
    title: incident.title,
    description: incident.description,
    attachments: [],
  }
}

export function toIncidentPayload(values: IncidentFormValues): IncidentPayload {
  return { incident_date: values.incident_date, title: values.title.trim(), description: values.description }
}

export function toNewIncidentPayload(values: IncidentFormValues): NewIncidentPayload {
  return { ...toIncidentPayload(values), center_id: Number(values.center_id), attachments: values.attachments }
}

/**
 * Lleva cada 422 de adjuntos a su campo del formulario: `attachments` (cuántos) tal cual y `attachments.N` (tipo o
 * tamaño de uno) a `attachments` con el nombre de ese archivo delante, porque la lista no tiene un control por archivo.
 * Si hay varios, se unen en un solo mensaje.
 */
export function remapAttachmentErrors(error: ApiError, files: readonly File[], field = 'attachments'): ApiError {
  const fieldErrors: Record<string, string[]> = {}

  for (const [key, messages] of Object.entries(error.fieldErrors)) {
    const match = /^attachments\.(\d+)$/.exec(key)
    const target = match || key === 'attachments' ? field : key
    const named = match
      ? messages.map(message => {
          const file = files[Number(match[1])]

          return file ? `«${file.name}»: ${message}` : message
        })
      : messages

    fieldErrors[target] = [...(fieldErrors[target] ?? []), ...named]
  }

  // `applyFieldErrors` pinta solo el primer mensaje: los de varios archivos se unen en uno.
  if ((fieldErrors[field]?.length ?? 0) > 1) fieldErrors[field] = [fieldErrors[field].join(' ')]

  return new ApiError(error.status, error.code, error.message, fieldErrors, error.details)
}

/** Pinta los 422 en el formulario (con los de adjuntos reunidos). Devuelve false si ninguno correspondía a un campo. */
export function applyIncidentErrors<T extends FieldValues>(
  error: ApiError,
  setError: UseFormSetError<T>,
  fields: readonly Path<T>[],
  files: readonly File[] = []
): boolean {
  return applyFieldErrors(remapAttachmentErrors(error, files), setError, fields)
}
```

- [ ] **Step 5: Selector de adjuntos y formulario**

Crear `web/src/features/incidents/AttachmentPicker.tsx`:

```tsx
'use client'

import AttachFileOutlined from '@mui/icons-material/AttachFileOutlined'
import CloseOutlined from '@mui/icons-material/CloseOutlined'
import InsertDriveFileOutlined from '@mui/icons-material/InsertDriveFileOutlined'
import { Box, Button, FormHelperText, IconButton, Stack, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useId, useRef } from 'react'

import { ACCEPT_ATTRIBUTE, checkFile } from '@/features/files/rules'
import { es } from '@/i18n/es'
import { formatBytes } from '@/lib/format'

import { MAX_ATTACHMENTS } from './labels'

const t = es.incidents.attachments

type Props = {
  files: File[]
  onChange: (files: File[]) => void
  /** Huecos que quedan (10 en un alta o un comentario; 10 menos los que ya tiene al añadir a una incidencia). */
  max?: number
  error?: string
  disabled?: boolean
}

/**
 * Archivos elegidos para enviar en la misma petición (alta, comentario o «Añadir adjuntos»). Se comprueban el tipo y
 * el tamaño por la extensión antes de enviar (la API lo vuelve a comprobar por el contenido) y no se pasa del máximo.
 */
export function AttachmentPicker({ files, onChange, max = MAX_ATTACHMENTS, error, disabled = false }: Props) {
  const { enqueueSnackbar } = useSnackbar()
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)
  const helpId = useId()

  const add = (selected: File[]) => {
    const accepted: File[] = []

    for (const file of selected) {
      const problem = checkFile(file)

      if (problem) {
        enqueueSnackbar(problem === 'type' ? es.files.invalidType(file.name) : es.files.tooLarge(file.name), {
          variant: 'error',
        })
        continue
      }

      accepted.push(file)
    }

    const room = Math.max(max - files.length, 0)

    if (accepted.length > room) enqueueSnackbar(room === 0 ? t.tooMany(max) : t.room(room), { variant: 'warning' })
    if (room > 0 && accepted.length > 0) onChange([...files, ...accepted.slice(0, room)])
  }

  return (
    <Stack spacing={1}>
      <Box>
        <Button
          variant="outlined"
          startIcon={<AttachFileOutlined />}
          disabled={disabled || files.length >= max}
          aria-invalid={error !== undefined}
          aria-describedby={helpId}
          onClick={() => inputRef.current?.click()}
        >
          {t.choose}
        </Button>
        <input
          ref={inputRef}
          hidden
          type="file"
          multiple
          accept={ACCEPT_ATTRIBUTE}
          aria-label={t.choose}
          onChange={event => {
            const selected = Array.from(event.target.files ?? [])
            event.target.value = ''
            add(selected)
          }}
        />
      </Box>
      {files.length > 0 && (
        <Stack component="ul" spacing={0.5} sx={{ listStyle: 'none', p: 0, m: 0 }}>
          {files.map((file, index) => (
            <Stack component="li" key={`${file.name}-${index}`} direction="row" spacing={1} alignItems="center">
              <InsertDriveFileOutlined fontSize="small" color="action" />
              <Typography variant="body2" sx={{ wordBreak: 'break-all' }}>
                {`${file.name} · ${formatBytes(file.size)}`}
              </Typography>
              <IconButton
                size="small"
                aria-label={t.remove(file.name)}
                disabled={disabled}
                onClick={() => onChange(files.filter((_, other) => other !== index))}
              >
                <CloseOutlined fontSize="small" />
              </IconButton>
            </Stack>
          ))}
        </Stack>
      )}
      <FormHelperText id={helpId} error={error !== undefined} sx={{ mx: 0 }}>
        {error ?? t.rules(max)}
      </FormHelperText>
    </Stack>
  )
}
```

Crear `web/src/features/incidents/IncidentForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, MenuItem, Stack, TextField, Typography } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { Controller, useForm, useWatch } from 'react-hook-form'

import type { CenterChoice } from '@/features/centers/api'
import { useStepFocus } from '@/features/centers/useStepFocus'
import { useUnsavedChangesGuard } from '@/features/centers/useUnsavedChangesGuard'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Incident } from '@/lib/api/types'
import { todayDate } from '@/lib/dateTime'

import { useCreateIncident, useUpdateIncident } from './api'
import { AttachmentPicker } from './AttachmentPicker'
import { RichTextEditor } from './editor/RichTextEditor'
import {
  applyIncidentErrors,
  INCIDENT_FIELDS,
  incidentFormSchema,
  toIncidentPayload,
  toNewIncidentPayload,
  type IncidentFormValues,
} from './schemas'

const t = es.incidents
const f = t.fields

type Props = {
  defaultValues: IncidentFormValues
  /** Alta: centros que se pueden elegir. */
  centers?: CenterChoice[]
  /** Edición: la incidencia (el centro no cambia y los adjuntos se gestionan en la ficha). */
  incident?: Incident
}

/** Alta y edición (spec §6.2): centro, fecha (no futura), título, descripción y, solo en el alta, adjuntos. */
export function IncidentForm({ defaultValues, centers = [], incident }: Props) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const create = useCreateIncident()
  const update = useUpdateIncident(incident?.id ?? 0)
  const form = useForm<IncidentFormValues>({
    resolver: zodResolver(incidentFormSchema),
    defaultValues,
    // RHF enfocaría el input oculto del desplegable: el foco lo pone `useStepFocus` en el primer `aria-invalid`.
    shouldFocusError: false,
  })
  const { control, register, handleSubmit, setError, formState } = form
  const [saved, setSaved] = useState(false)
  const { fieldsRef, focusFirstError } = useStepFocus()
  const centerId = useWatch({ control, name: 'center_id' })
  // Máximo del campo de fecha: se calcula al montar (no en cada render).
  const [today] = useState(todayDate)

  useUnsavedChangesGuard(formState.isDirty && !saved, t.unsavedConfirm)

  const onSubmit = handleSubmit(async values => {
    try {
      const result = incident
        ? await update.mutateAsync(toIncidentPayload(values))
        : await create.mutateAsync(toNewIncidentPayload(values))
      setSaved(true)
      enqueueSnackbar(incident ? t.updated : t.created(result.code), { variant: 'success' })
      router.push(`/incidencias/${result.id}`)
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'CANCELED') return
      // 422 en campos (también «No puedes mencionar a este usuario» en la descripción y los de adjuntos); si no hay
      // ninguno (INVALID_TRANSITION: la resolvieron entre medias), aviso con el mensaje de la API.
      if (applyIncidentErrors(apiError, setError, INCIDENT_FIELDS, values.attachments)) focusFirstError()
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  }, focusFirstError)

  // Tras guardar, hasta que termina la navegación, no se puede volver a enviar (duplicaría el alta).
  const busy = formState.isSubmitting || saved
  const errors = formState.errors

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      <Stack ref={fieldsRef} spacing={3}>
        {incident ? (
          <Stack spacing={0.5}>
            <Typography variant="body2" color="text.secondary">
              {f.center_id}
            </Typography>
            <Typography>{incident.center.name}</Typography>
          </Stack>
        ) : (
          <Controller
            control={control}
            name="center_id"
            render={({ field, fieldState }) => (
              <TextField
                select
                required
                fullWidth
                label={f.center_id}
                value={field.value}
                onChange={event => field.onChange(event.target.value)}
                onBlur={field.onBlur}
                inputRef={field.ref}
                error={fieldState.error !== undefined}
                helperText={fieldState.error?.message}
              >
                {centers.map(center => (
                  <MenuItem key={center.id} value={String(center.id)}>
                    {center.nombre_centro}
                  </MenuItem>
                ))}
              </TextField>
            )}
          />
        )}
        <TextField
          type="date"
          required
          label={f.incident_date}
          {...register('incident_date')}
          error={errors.incident_date !== undefined}
          helperText={errors.incident_date?.message}
          slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: today } }}
          sx={{ maxWidth: 220 }}
        />
        <TextField
          required
          label={f.title}
          {...register('title')}
          error={errors.title !== undefined}
          helperText={errors.title?.message ?? f.titleHelp}
          slotProps={{ htmlInput: { maxLength: 160 } }}
        />
        <Controller
          control={control}
          name="description"
          render={({ field, fieldState }) => (
            <RichTextEditor
              label={f.description}
              required
              value={field.value}
              onChange={field.onChange}
              onBlur={field.onBlur}
              error={fieldState.error?.message}
              mentionCenterId={centerId === '' ? null : Number(centerId)}
            />
          )}
        />
        {!incident && (
          <Stack spacing={1}>
            <Typography variant="body2" color="text.secondary">
              {f.attachments}
            </Typography>
            <Controller
              control={control}
              name="attachments"
              render={({ field, fieldState }) => (
                <AttachmentPicker
                  files={field.value}
                  onChange={field.onChange}
                  error={fieldState.error?.message}
                  disabled={busy}
                />
              )}
            />
          </Stack>
        )}
      </Stack>
      <Stack direction={{ xs: 'column-reverse', sm: 'row' }} justifyContent="flex-end" spacing={2}>
        <Button component={Link} href={incident ? `/incidencias/${incident.id}` : '/incidencias'}>
          {es.common.cancel}
        </Button>
        <Button type="submit" variant="contained" disabled={busy}>
          {incident ? t.saveChanges : t.create}
        </Button>
      </Stack>
    </Stack>
  )
}
```

- [ ] **Step 6: Vistas de alta y edición**

Crear `web/src/features/incidents/NewIncidentView.tsx`:

```tsx
'use client'

import { Alert, CircularProgress } from '@mui/material'
import { useState } from 'react'

import { LoadError } from '@/components/feedback/LoadError'
import { useCenter, useCenterChoices, type CenterChoice } from '@/features/centers/api'
import { es } from '@/i18n/es'
import { todayDate } from '@/lib/dateTime'

import { IncidentForm } from './IncidentForm'
import { emptyIncidentForm } from './schemas'

/**
 * Alta (spec §6.2). Espera a los centros visibles para montar el formulario con su valor inicial: el de `?center_id=`
 * (pestaña del centro) o, si solo hay uno, ese. `useCenterChoices` trae los 100 primeros por nombre: si el de la URL no
 * está entre ellos se pide su ficha y se añade a la lista; si no se ve (404), se ignora.
 */
export function NewIncidentView({ initialCenterId }: { initialCenterId: number | null }) {
  const centers = useCenterChoices(true)
  const listed = initialCenterId !== null && (centers.data ?? []).some(center => center.id === initialCenterId)
  const extra = useCenter(initialCenterId ?? 0, initialCenterId !== null && centers.isSuccess && !listed)
  const [today] = useState(todayDate)

  if (centers.isPending || extra.fetchStatus === 'fetching') return <CircularProgress aria-label={es.common.loading} />
  if (centers.isError) return <LoadError error={centers.error} onRetry={centers.refetch} />

  const choices: CenterChoice[] =
    !listed && extra.data
      ? [...centers.data, { id: extra.data.id, nombre_centro: extra.data.nombre_centro }]
      : centers.data

  if (choices.length === 0) return <Alert severity="info">{es.incidents.noCenters}</Alert>

  const ids = choices.map(center => center.id)
  const centerId =
    initialCenterId !== null && ids.includes(initialCenterId) ? initialCenterId : ids.length === 1 ? ids[0] : null

  return <IncidentForm centers={choices} defaultValues={emptyIncidentForm(centerId, today)} />
}
```

Crear `web/src/features/incidents/IncidentEditView.tsx`:

```tsx
'use client'

import { Alert, Box, Button, CircularProgress, Stack, Typography } from '@mui/material'
import Link from 'next/link'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'

import { useIncident } from './api'
import { IncidentForm } from './IncidentForm'
import { incidentToForm } from './schemas'

const t = es.incidents

/** Edición: quien la creó o tiene `incidents.update`, y sin resolver (la API lo resume en `abilities.update`). */
export function IncidentEditView({ id }: { id: number }) {
  const { data: incident, isPending, error, refetch } = useIncident(id, true, { refetchOnWindowFocus: false })

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  // Un refresco que falla con la ficha ya cargada no desmonta el formulario (se perdería lo escrito).
  if (!incident) return <LoadError error={error} onRetry={refetch} />

  if (!incident.abilities.update) {
    return (
      <Stack spacing={2}>
        <Alert severity="info">{t.notEditable}</Alert>
        <Box>
          <Button component={Link} href={`/incidencias/${id}`} variant="outlined">
            {t.backToDetail}
          </Button>
        </Box>
      </Stack>
    )
  }

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{t.editTitle(incident.code)}</Typography>
      <IncidentForm key={incident.id} incident={incident} defaultValues={incidentToForm(incident)} />
    </Stack>
  )
}
```

- [ ] **Step 7: Páginas**

Crear `web/src/app/(app)/(main)/incidencias/nueva/page.tsx`:

```tsx
import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { NewIncidentView } from '@/features/incidents/NewIncidentView'
import { es } from '@/i18n/es'
import { hasAny } from '@/lib/auth/permissions'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.incidents.new }

export default async function NewIncidentPage({
  searchParams,
}: {
  searchParams: Promise<{ center_id?: string | string[] }>
}) {
  const { account } = await requireTenantPermission('incidents.create')

  // El centro sale de `GET /centers`, que exige `centers.view`: sin él no hay alta posible (404, como sin permiso).
  if (!hasAny(account.permissions, 'centers.view')) notFound()

  const raw = (await searchParams).center_id
  // `?center_id=` llega desde la pestaña «Incidencias» de la ficha del centro (spec §6.2).
  const centerId = typeof raw === 'string' ? parseId(raw) : null

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.incidents.new}</Typography>
      <NewIncidentView initialCenterId={centerId} />
    </Stack>
  )
}
```

Crear `web/src/app/(app)/(main)/incidencias/[id]/editar/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { IncidentEditView } from '@/features/incidents/IncidentEditView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.incidents.edit }

/** Sin exigir `incidents.update`: quien creó la incidencia también la edita (spec §3.4); decide `abilities.update`. */
export default async function EditIncidentPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('incidents.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <IncidentEditView id={id} />
}
```

- [ ] **Step 8: Ejecutar las pruebas**

Run: `pnpm test src/features/incidents src/lib/dateTime.test.ts`
Expected: PASS (`schemas.test.ts` 8, `AttachmentPicker.test.tsx` 3, `IncidentForm.test.tsx` 8, `IncidentViews.test.tsx` 8, y las de las tareas anteriores).

- [ ] **Step 9: Comprobaciones**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

- [ ] **Step 10: Commit**

```bash
cd .. && git add web/src/lib/dateTime.ts web/src/lib/dateTime.test.ts web/src/features/incidents "web/src/app/(app)/(main)/incidencias"
git commit -m "$(cat <<'MSG'
feat(web): alta y edición de incidencias con adjuntos y menciones

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 5: Adjuntos de la ficha, línea de tiempo y comentarios

**Files:**
- Modify: `web/src/features/incidents/schemas.ts` (esquemas de comentario)
- Create: `web/src/features/incidents/AttachmentList.tsx`, `IncidentAttachments.tsx`, `IncidentTimeline.tsx`, `CommentBox.tsx`, `dialogs/stale.ts`, `dialogs/EditCommentDialog.tsx`
- Test: `web/src/features/incidents/IncidentAttachments.test.tsx`, `IncidentTimeline.test.tsx`, `CommentBox.test.tsx`, `dialogs/EditCommentDialog.test.tsx`

**Interfaces:**
- Consumes: `useAddIncidentAttachments`, `useDeleteIncidentAttachment`, `useDeleteIncidentComment`, `useCreateIncidentComment`, `useUpdateIncidentComment`, `MAX_ATTACHMENTS`, `statusLabel` (tarea 1), `RichTextEditor`, `RichTextView` (tarea 2), `AttachmentPicker`, `applyIncidentErrors`, `remapAttachmentErrors`, `richTextField`, `attachmentsField` (tarea 4), `useSignedFileUrl`, `useFileUrl` (`@/features/files/api`), `openUrl`, `checkFile`, `ACCEPT_ATTRIBUTE`, `ConfirmDialog`, `ActionDialog` y `useActionRunner` (`@/features/shipments/dialogs/*`), `useStepFocus`, `formatRelative`, `formatDateTime`, `formatBytes`.
- Produces: `commentSchema`, `CommentValues`, `COMMENT_FIELDS`, `editCommentSchema`, `EditCommentValues`, `EDIT_COMMENT_FIELDS`; `isStaleError(error)` y `closingWhenStale(request, onClose)` (`dialogs/stale.ts`, la tarea 6 lo usa en «Resolver»); `AttachmentList({incidentId, files, canDelete})`, `IncidentAttachments({incident})`, `IncidentTimeline({incident})`, `statusEntryText(entry)`, `CommentBox({incident})`, `EditCommentDialog({incidentId, centerId, entry, onClose})`.

- [ ] **Step 1: Escribir las pruebas (fallan)**

Crear `web/src/features/incidents/IncidentAttachments.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { ReactNode } from 'react'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeAttachment, makeIncident, NO_INCIDENT_ABILITIES } from '@/test/fixtures'

import { IncidentAttachments } from './IncidentAttachments'

const add = vi.fn()
const remove = vi.fn()
const fileUrl = vi.fn()
const openUrl = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useAddIncidentAttachments: () => ({ mutateAsync: add, isPending: false }),
  useDeleteIncidentAttachment: () => ({ mutateAsync: remove, isPending: false }),
}))
vi.mock('@/features/files/api', () => ({
  useSignedFileUrl: (id: number) => ({ data: `https://files.test/${id}`, isError: false }),
  useFileUrl: () => ({ mutateAsync: fileUrl, isPending: false }),
}))
vi.mock('@/features/files/openUrl', () => ({ openUrl: (url: string) => openUrl(url) }))

const t = es.incidents.attachments
const PHOTO = makeAttachment({ id: 32, original_name: 'nevera.jpg', mime: 'image/jpeg' })

describe('IncidentAttachments', () => {
  beforeEach(() => vi.clearAllMocks())

  it('las imágenes con miniatura y el resto con icono; al pulsar se abren con la URL firmada', async () => {
    fileUrl.mockResolvedValue('https://files.test/firmada-31')
    render(<IncidentAttachments incident={makeIncident({ attachments: [makeAttachment(), PHOTO] })} />)

    expect(screen.getByRole('img', { name: 'nevera.jpg' })).toHaveAttribute('src', 'https://files.test/32')
    await userEvent.click(screen.getByRole('button', { name: t.openAria('nevera.jpg') }))
    expect(openUrl).toHaveBeenLastCalledWith('https://files.test/32')

    await userEvent.click(screen.getByRole('button', { name: t.openAria('parte.pdf') }))
    expect(fileUrl).toHaveBeenCalledWith(31)
    expect(openUrl).toHaveBeenLastCalledWith('https://files.test/firmada-31')
    // Por si el navegador bloquea la pestaña abierta tras el `await`: aviso con un enlace directo.
    const [message, options] = enqueueSnackbar.mock.lastCall as [string, { variant: string; action: () => ReactNode }]
    expect(message).toBe(es.files.ready('parte.pdf'))
    expect(options.variant).toBe('info')
    render(<>{options.action()}</>)
    expect(screen.getByRole('link', { name: es.files.open })).toHaveAttribute('href', 'https://files.test/firmada-31')
  })

  it('con abilities.update añade varios archivos en una petición', async () => {
    add.mockResolvedValue(makeIncident())
    render(<IncidentAttachments incident={makeIncident()} />)
    const files = [new File(['x'], 'a.pdf'), new File(['x'], 'b.png')]

    await userEvent.upload(screen.getByLabelText(t.add, { selector: 'input' }), files)

    expect(add).toHaveBeenCalledWith(files)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.added(2), { variant: 'success' })
  })

  it('un 422 de un adjunto se avisa con el nombre del archivo', async () => {
    add.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', { 'attachments.0': ['El tipo no está permitido.'] })
    )
    render(<IncidentAttachments incident={makeIncident()} />)

    await userEvent.upload(screen.getByLabelText(t.add, { selector: 'input' }), new File(['x'], 'raro.pdf'))

    expect(enqueueSnackbar).toHaveBeenCalledWith('«raro.pdf»: El tipo no está permitido.', { variant: 'error' })
  })

  it('si se eligen más archivos de los que caben, dice cuántos caben y no envía nada', async () => {
    const attachments = Array.from({ length: 9 }, (_, index) => makeAttachment({ id: 100 + index }))
    render(<IncidentAttachments incident={makeIncident({ attachments })} />)

    await userEvent.upload(screen.getByLabelText(t.add, { selector: 'input' }), [
      new File(['x'], 'a.pdf'),
      new File(['x'], 'b.pdf'),
    ])

    expect(add).not.toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.room(1), { variant: 'warning' })
  })

  it('con 10 adjuntos no deja añadir más', () => {
    const attachments = Array.from({ length: 10 }, (_, index) => makeAttachment({ id: 100 + index }))
    render(<IncidentAttachments incident={makeIncident({ attachments })} />)

    expect(screen.getByRole('button', { name: t.add })).toBeDisabled()
    expect(screen.getByText(t.full(10))).toBeInTheDocument()
  })

  it('borrar pide confirmación; sin abilities.update no hay ni añadir ni borrar', async () => {
    remove.mockResolvedValue(undefined)
    const { unmount } = render(<IncidentAttachments incident={makeIncident()} />)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('parte.pdf') }))
    const dialog = screen.getByRole('dialog', { name: t.deleteTitle })
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))
    expect(remove).toHaveBeenCalledWith(31)
    unmount()

    render(<IncidentAttachments incident={makeIncident({ abilities: NO_INCIDENT_ABILITIES })} />)
    expect(screen.queryByRole('button', { name: t.add })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.deleteAria('parte.pdf') })).not.toBeInTheDocument()
  })
})
```

Crear `web/src/features/incidents/IncidentTimeline.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeAttachment, makeIncident, makeIncidentEntry } from '@/test/fixtures'

import { IncidentTimeline } from './IncidentTimeline'

const removeComment = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useDeleteIncidentComment: () => ({ mutateAsync: removeComment, isPending: false }),
  useDeleteIncidentAttachment: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))
vi.mock('@/features/files/api', () => ({
  useSignedFileUrl: () => ({ data: 'https://files.test/x', isError: false }),
  useFileUrl: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))
vi.mock('./dialogs/EditCommentDialog', () => ({
  EditCommentDialog: ({ entry }: { entry: { id: number } }) => <div>{`dialog:edit:${entry.id}`}</div>,
}))

const t = es.incidents.timeline

const TIMELINE = [
  makeIncidentEntry({
    id: 40,
    body: '<p>Voy para &#64;allá.</p>',
    edited_at: '2026-10-12T10:35:00+00:00',
    attachments: [makeAttachment({ id: 50, original_name: 'nevera.jpg', mime: 'image/jpeg' })],
    can_edit: true,
    can_delete: true,
  }),
  makeIncidentEntry({ id: 41, type: 'status_changed', body: null, status_from: 'open', status_to: 'in_progress' }),
  makeIncidentEntry({
    id: 42,
    type: 'resolved',
    body: '<p>Cambiado el termostato.</p>',
    status_from: 'in_progress',
    status_to: 'resolved',
  }),
  makeIncidentEntry({
    id: 43,
    type: 'reopened',
    author: { id: 9, name: 'Ana Ruiz' },
    body: null,
    status_from: 'resolved',
    status_to: 'open',
  }),
]

describe('IncidentTimeline', () => {
  beforeEach(() => vi.clearAllMocks())

  it('comentarios con autor, «(editado)», texto y adjuntos; entradas de estado como líneas breves', async () => {
    render(<IncidentTimeline incident={makeIncident({ timeline: TIMELINE })} />)

    // Solo las entradas (hijas directas): los adjuntos de un comentario son otra lista dentro.
    const items = Array.from(screen.getByRole('list', { name: t.title }).children) as HTMLElement[]
    expect(items).toHaveLength(4)
    expect(items[0]).toHaveTextContent('Luis Gil')
    expect(items[0]).toHaveTextContent(t.edited)
    expect(await within(items[0]).findByText('Voy para @allá.')).toBeInTheDocument()
    expect(within(items[0]).getByRole('img', { name: 'nevera.jpg' })).toHaveAttribute('src', 'https://files.test/x')
    expect(items[1]).toHaveTextContent(t.statusChanged('Luis Gil', 'en curso'))
    expect(items[2]).toHaveTextContent(t.resolved('Luis Gil'))
    expect(await within(items[2]).findByText('Cambiado el termostato.')).toBeInTheDocument()
    expect(items[3]).toHaveTextContent(t.reopened('Ana Ruiz'))
  })

  it('Editar y Borrar solo con can_edit / can_delete', () => {
    render(
      <IncidentTimeline
        incident={makeIncident({ timeline: [makeIncidentEntry({ can_edit: false, can_delete: false })] })}
      />
    )

    expect(screen.queryByRole('button', { name: t.editAria('Luis Gil') })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.deleteAria('Luis Gil') })).not.toBeInTheDocument()
  })

  it('Editar abre el diálogo de ese comentario', async () => {
    render(<IncidentTimeline incident={makeIncident({ timeline: TIMELINE })} />)

    await userEvent.click(screen.getByRole('button', { name: t.editAria('Luis Gil') }))

    expect(screen.getByText('dialog:edit:40')).toBeInTheDocument()
  })

  it('borrar pide confirmación; fuera de los 15 minutos avisa con el motivo de la API', async () => {
    removeComment.mockRejectedValueOnce(
      new ApiError(
        403,
        'FORBIDDEN',
        'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.'
      )
    )
    render(<IncidentTimeline incident={makeIncident({ timeline: TIMELINE })} />)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('Luis Gil') }))
    const dialog = screen.getByRole('dialog', { name: es.incidents.comments.deleteTitle })
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    expect(removeComment).toHaveBeenCalledWith(40)
    expect(enqueueSnackbar).toHaveBeenCalledWith(
      'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.',
      { variant: 'error' }
    )
  })

  it('sin entradas lo dice', () => {
    render(<IncidentTimeline incident={makeIncident({ timeline: [] })} />)

    expect(screen.getByText(t.empty)).toBeInTheDocument()
  })
})
```

Crear `web/src/features/incidents/CommentBox.test.tsx`:

```tsx
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { CommentBox } from './CommentBox'

const create = vi.fn()
const enqueueSnackbar = vi.fn()
const useMentionCandidates = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCreateIncidentComment: () => ({ mutateAsync: create }),
  useMentionCandidates: (centerId: number | null, search: string, enabled: boolean) =>
    useMentionCandidates(centerId, search, enabled),
}))

const t = es.incidents.comments

async function write(text: string) {
  const box = await screen.findByRole('textbox', { name: startsWith(t.label) })
  await userEvent.click(box)
  await userEvent.type(box, text)

  return box
}

describe('CommentBox', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useMentionCandidates.mockReturnValue({ data: [{ id: 7, name: 'Luis Gil' }], isPending: false, isFetching: false })
    create.mockResolvedValue(makeIncident())
  })

  it('publica el comentario con sus adjuntos y deja la caja vacía', async () => {
    render(<CommentBox incident={makeIncident()} />)
    const box = await write('Voy para allá')
    const file = new File(['x'], 'foto.png', { type: 'image/png' })
    await userEvent.upload(screen.getByLabelText(es.incidents.attachments.choose, { selector: 'input' }), file)

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    await waitFor(() => expect(create).toHaveBeenCalledWith({ body: '<p>Voy para allá</p>', attachments: [file] }))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.added, { variant: 'success' })
    await waitFor(() => expect(box).not.toHaveTextContent('Voy para allá'))
    expect(screen.queryByText(/^foto\.png/)).not.toBeInTheDocument()
  })

  it('las menciones buscan entre las personas del centro de la incidencia', async () => {
    render(<CommentBox incident={makeIncident()} />)

    await write('@lu')

    await waitFor(() => expect(useMentionCandidates).toHaveBeenLastCalledWith(4, 'lu', true))
  })

  it('vacío no se envía', async () => {
    render(<CommentBox incident={makeIncident()} />)
    const box = await screen.findByRole('textbox', { name: startsWith(t.label) })

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(create).not.toHaveBeenCalled()
    await waitFor(() => expect(box).toHaveAttribute('aria-invalid', 'true'))
  })

  it('una mención no válida se pinta en el editor; un INVALID_TRANSITION se avisa', async () => {
    create.mockRejectedValueOnce(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', { body: ['No puedes mencionar a este usuario'] })
    )
    create.mockRejectedValueOnce(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia está resuelta.'))
    render(<CommentBox incident={makeIncident()} />)
    await write('Hola')

    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(await screen.findByText('No puedes mencionar a este usuario')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    await waitFor(() =>
      expect(enqueueSnackbar).toHaveBeenCalledWith('La incidencia está resuelta.', { variant: 'error' })
    )
  })
})
```

Crear `web/src/features/incidents/dialogs/EditCommentDialog.test.tsx`:

```tsx
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeIncident, makeIncidentEntry } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { EditCommentDialog } from './EditCommentDialog'

const updateComment = vi.fn()
const enqueueSnackbar = vi.fn()
const onClose = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('../api', () => ({
  useUpdateIncidentComment: () => ({ mutateAsync: updateComment }),
  useMentionCandidates: () => ({ data: [], isPending: false, isFetching: false }),
}))

const t = es.incidents

describe('EditCommentDialog', () => {
  beforeEach(() => vi.clearAllMocks())

  it('parte del texto guardado y guarda el cambio', async () => {
    updateComment.mockResolvedValue(makeIncident())
    render(<EditCommentDialog incidentId={12} centerId={4} entry={makeIncidentEntry()} onClose={onClose} />)
    const body = await screen.findByRole('textbox', { name: startsWith(t.comments.label) })
    expect(body).toHaveTextContent('Voy para allá.')

    await waitFor(() => expect(body).toHaveFocus())
    await userEvent.type(body, ' Ya estoy')
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    await waitFor(() =>
      expect(updateComment).toHaveBeenCalledWith({ commentId: 40, body: '<p>Voy para allá. Ya estoy</p>' })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.comments.updated, { variant: 'success' })
    expect(onClose).toHaveBeenCalled()
  })

  it('Escape con la lista de menciones abierta no cierra el diálogo', async () => {
    render(<EditCommentDialog incidentId={12} centerId={4} entry={makeIncidentEntry()} onClose={onClose} />)
    const body = await screen.findByRole('textbox', { name: startsWith(t.comments.label) })
    await userEvent.click(body)
    await userEvent.type(body, ' @lu')
    expect(await screen.findByText(t.editor.noMatches)).toBeInTheDocument()

    await userEvent.keyboard('{Escape}')

    await waitFor(() => expect(screen.queryByText(t.editor.noMatches)).not.toBeInTheDocument())
    expect(onClose).not.toHaveBeenCalled()
    expect(screen.getByRole('dialog', { name: t.comments.editTitle })).toBeInTheDocument()
  })

  it('fuera de los 15 minutos avisa con el motivo de la API y cierra el diálogo', async () => {
    updateComment.mockRejectedValue(
      new ApiError(
        403,
        'FORBIDDEN',
        'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.'
      )
    )
    render(<EditCommentDialog incidentId={12} centerId={4} entry={makeIncidentEntry()} onClose={onClose} />)
    await screen.findByRole('textbox', { name: startsWith(t.comments.label) })

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    await waitFor(() =>
      expect(enqueueSnackbar).toHaveBeenCalledWith(
        'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.',
        { variant: 'error' }
      )
    )
    expect(onClose).toHaveBeenCalled()
  })
})
```

- [ ] **Step 2: Ejecutarlas**

Run: `pnpm test src/features/incidents/IncidentAttachments.test.tsx src/features/incidents/IncidentTimeline.test.tsx src/features/incidents/CommentBox.test.tsx src/features/incidents/dialogs`
Expected: FAIL (no existen los componentes).

- [ ] **Step 3: Esquemas de comentario**

Añadir al final de `web/src/features/incidents/schemas.ts`:

```ts
export const commentSchema = z.object({ body: richTextField(), attachments: attachmentsField() })
export type CommentValues = z.infer<typeof commentSchema>
export const COMMENT_FIELDS = ['body', 'attachments'] as const

export const editCommentSchema = z.object({ body: richTextField() })
export type EditCommentValues = z.infer<typeof editCommentSchema>
export const EDIT_COMMENT_FIELDS = ['body'] as const
```

- [ ] **Step 4: Adjuntos**

Crear `web/src/features/incidents/AttachmentList.tsx`:

```tsx
'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import InsertDriveFileOutlined from '@mui/icons-material/InsertDriveFileOutlined'
import { Box, Button, Card, CardActionArea, CircularProgress, Grid, IconButton, Stack, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { useFileUrl, useSignedFileUrl } from '@/features/files/api'
import { openUrl } from '@/features/files/openUrl'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { StoredFile } from '@/lib/api/types'
import { formatBytes } from '@/lib/format'

import { useDeleteIncidentAttachment } from './api'

const t = es.incidents.attachments

const isImage = (file: StoredFile) => file.mime.startsWith('image/')

/** Miniatura con la URL firmada (se renueva antes de caducar); al pulsarla se abre esa misma URL. */
function ImageThumb({ file }: { file: StoredFile }) {
  const url = useSignedFileUrl(file.id)

  return (
    <CardActionArea
      aria-label={t.openAria(file.original_name)}
      disabled={!url.data}
      onClick={() => {
        if (url.data) openUrl(url.data)
      }}
    >
      {url.data ? (
        <Box
          component="img"
          src={url.data}
          alt={file.original_name}
          sx={{ width: '100%', height: 120, objectFit: 'cover', display: 'block' }}
        />
      ) : (
        <Box sx={{ height: 120, display: 'grid', placeItems: 'center' }}>
          {url.isError ? (
            <Typography variant="caption" color="error">
              {t.loadError}
            </Typography>
          ) : (
            <CircularProgress size={24} aria-label={es.common.loading} />
          )}
        </Box>
      )}
    </CardActionArea>
  )
}

/** Documento (PDF, Word…): icono y nombre; al pulsarlo se pide su URL firmada y se abre. */
function DocumentTile({ file }: { file: StoredFile }) {
  const { enqueueSnackbar } = useSnackbar()
  const fileUrl = useFileUrl()

  const open = async () => {
    try {
      const url = await fileUrl.mutateAsync(file.id)

      // Tras un `await`, Safari o un bloqueador estricto pueden impedir la pestaña nueva: el aviso deja abrirla con un
      // clic directo (como `FileList`).
      openUrl(url)
      enqueueSnackbar(es.files.ready(file.original_name), {
        variant: 'info',
        action: () => (
          <Button color="inherit" size="small" component="a" href={url} target="_blank" rel="noopener noreferrer">
            {es.files.open}
          </Button>
        ),
      })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  return (
    <CardActionArea
      aria-label={t.openAria(file.original_name)}
      disabled={fileUrl.isPending}
      onClick={() => void open()}
      sx={{ height: 120, display: 'grid', placeItems: 'center', p: 1 }}
    >
      <Stack alignItems="center" spacing={0.5}>
        <InsertDriveFileOutlined color="action" />
        <Typography variant="caption" color="text.secondary">
          {formatBytes(file.size)}
        </Typography>
      </Stack>
    </CardActionArea>
  )
}

type Props = {
  incidentId: number
  files: StoredFile[]
  /** Regla de editar la incidencia (`abilities.update`) o el comentario (`can_edit`) del que cuelgan. */
  canDelete: boolean
}

/** Adjuntos de una incidencia o de un comentario (spec §6.4): imágenes con miniatura, el resto con icono y nombre. */
export function AttachmentList({ incidentId, files, canDelete }: Props) {
  const { enqueueSnackbar } = useSnackbar()
  const remove = useDeleteIncidentAttachment(incidentId)
  const [toDelete, setToDelete] = useState<StoredFile | null>(null)

  const confirmDelete = async () => {
    if (!toDelete) return

    try {
      await remove.mutateAsync(toDelete.id)
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    } finally {
      setToDelete(null)
    }
  }

  if (files.length === 0) return null

  return (
    <>
      <Grid container spacing={1.5} component="ul" sx={{ listStyle: 'none', p: 0, m: 0 }}>
        {files.map(file => (
          <Grid key={file.id} component="li" size={{ xs: 6, sm: 4, md: 3 }}>
            <Card variant="outlined">
              {isImage(file) ? <ImageThumb file={file} /> : <DocumentTile file={file} />}
              <Stack direction="row" alignItems="center" spacing={0.5} sx={{ px: 1, py: 0.5 }}>
                <Typography variant="caption" sx={{ flex: 1, minWidth: 0, wordBreak: 'break-all' }}>
                  {file.original_name}
                </Typography>
                {canDelete && (
                  <IconButton
                    size="small"
                    aria-label={t.deleteAria(file.original_name)}
                    onClick={() => setToDelete(file)}
                  >
                    <DeleteOutline fontSize="small" />
                  </IconButton>
                )}
              </Stack>
            </Card>
          </Grid>
        ))}
      </Grid>
      <ConfirmDialog
        open={toDelete !== null}
        title={t.deleteTitle}
        message={toDelete ? t.deleteConfirm(toDelete.original_name) : ''}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void confirmDelete()}
        onClose={() => setToDelete(null)}
      />
    </>
  )
}
```

Crear `web/src/features/incidents/IncidentAttachments.tsx`:

```tsx
'use client'

import AttachFileOutlined from '@mui/icons-material/AttachFileOutlined'
import { Box, Button, Card, CardContent, LinearProgress, Stack, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useRef } from 'react'

import { ACCEPT_ATTRIBUTE, checkFile } from '@/features/files/rules'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Incident } from '@/lib/api/types'

import { useAddIncidentAttachments } from './api'
import { AttachmentList } from './AttachmentList'
import { MAX_ATTACHMENTS } from './labels'
import { remapAttachmentErrors } from './schemas'

const t = es.incidents.attachments

/** Adjuntos de la incidencia (spec §6.4). Con `abilities.update`, «Añadir adjuntos» (hasta 10 en total) y borrar. */
export function IncidentAttachments({ incident }: { incident: Incident }) {
  const { enqueueSnackbar } = useSnackbar()
  const add = useAddIncidentAttachments(incident.id)
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)
  const canEdit = incident.abilities.update
  const room = MAX_ATTACHMENTS - incident.attachments.length

  const upload = async (selected: File[]) => {
    const accepted = selected.filter(file => {
      const problem = checkFile(file)

      if (problem)
        enqueueSnackbar(problem === 'type' ? es.files.invalidType(file.name) : es.files.tooLarge(file.name), {
          variant: 'error',
        })

      return problem === null
    })

    if (accepted.length === 0) return
    if (accepted.length > room) {
      enqueueSnackbar(t.room(room), { variant: 'warning' })
      return
    }

    try {
      await add.mutateAsync(accepted)
      enqueueSnackbar(t.added(accepted.length), { variant: 'success' })
    } catch (error) {
      const apiError = remapAttachmentErrors(toApiError(error), accepted)
      enqueueSnackbar(apiError.fieldErrors.attachments?.join(' ') ?? apiError.message, { variant: 'error' })
    }
  }

  return (
    <Card component="section" aria-labelledby="incident-attachments-title">
      <CardContent>
        <Stack spacing={2}>
          <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={2}>
            <Typography id="incident-attachments-title" variant="h3" component="h2">
              {t.title}
            </Typography>
            {canEdit && (
              <Box>
                <Button
                  variant="outlined"
                  size="small"
                  startIcon={<AttachFileOutlined />}
                  disabled={room <= 0 || add.isPending}
                  onClick={() => inputRef.current?.click()}
                >
                  {t.add}
                </Button>
                <input
                  ref={inputRef}
                  hidden
                  type="file"
                  multiple
                  accept={ACCEPT_ATTRIBUTE}
                  aria-label={t.add}
                  onChange={event => {
                    const selected = Array.from(event.target.files ?? [])
                    event.target.value = ''
                    void upload(selected)
                  }}
                />
              </Box>
            )}
          </Stack>
          {canEdit && room <= 0 && (
            <Typography variant="body2" color="text.secondary">
              {t.full(MAX_ATTACHMENTS)}
            </Typography>
          )}
          {add.isPending && <LinearProgress aria-label={t.adding} />}
          {incident.attachments.length === 0 ? (
            <Typography color="text.secondary">{t.empty}</Typography>
          ) : (
            <AttachmentList incidentId={incident.id} files={incident.attachments} canDelete={canEdit} />
          )}
        </Stack>
      </CardContent>
    </Card>
  )
}
```

- [ ] **Step 5: Editar un comentario, línea de tiempo y caja de comentario**

Crear `web/src/features/incidents/dialogs/stale.ts`:

```ts
import { toApiError } from '@/lib/api/errors'

/**
 * La incidencia o el comentario cambiaron entre medias: 422 `INVALID_TRANSITION` (la resolvieron) o 403 `FORBIDDEN`
 * (pasaron los 15 minutos). El diálogo ya no tiene sentido.
 */
export function isStaleError(error: unknown): boolean {
  const apiError = toApiError(error)

  return apiError.code === 'INVALID_TRANSITION' || (apiError.status === 403 && apiError.code === 'FORBIDDEN')
}

/**
 * Envuelve la petición de un diálogo: si responde que el estado cambió, cierra el diálogo y deja que `useActionRunner`
 * avise con el mensaje de la API (la mutación ya vuelve a pedir la ficha).
 */
export function closingWhenStale(request: () => Promise<unknown>, onClose: () => void): () => Promise<unknown> {
  return async () => {
    try {
      return await request()
    } catch (error) {
      if (isStaleError(error)) onClose()
      throw error
    }
  }
}
```

Crear `web/src/features/incidents/dialogs/EditCommentDialog.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Controller, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { ActionDialog } from '@/features/shipments/dialogs/ActionDialog'
import { useActionRunner } from '@/features/shipments/dialogs/useActionRunner'
import { es } from '@/i18n/es'
import type { IncidentTimelineEntry } from '@/lib/api/types'

import { useUpdateIncidentComment } from '../api'
import { RichTextEditor } from '../editor/RichTextEditor'
import { EDIT_COMMENT_FIELDS, editCommentSchema, type EditCommentValues } from '../schemas'

import { closingWhenStale } from './stale'

const t = es.incidents.comments

type Props = { incidentId: number; centerId: number; entry: IncidentTimelineEntry; onClose: () => void }

/**
 * Editar un comentario (autor en sus 15 minutos o `incidents.update`). Fuera de plazo la API responde 403 `FORBIDDEN`
 * con el motivo (o 422 `INVALID_TRANSITION` si la resolvieron): el diálogo se cierra, se avisa con ese mensaje y la
 * ficha se vuelve a pedir (sin «Editar»).
 */
export function EditCommentDialog({ incidentId, centerId, entry, onClose }: Props) {
  const form = useForm<EditCommentValues>({
    shouldFocusError: false,
    resolver: zodResolver(editCommentSchema),
    defaultValues: { body: entry.body ?? '' },
  })
  const update = useUpdateIncidentComment(incidentId)
  const run = useActionRunner()
  const { fieldsRef, focusFirstError } = useStepFocus()

  const onSubmit = form.handleSubmit(
    values =>
      run(
        closingWhenStale(() => update.mutateAsync({ commentId: entry.id, body: values.body }), onClose),
        {
          success: t.updated,
          setError: form.setError,
          fields: EDIT_COMMENT_FIELDS,
          onDone: onClose,
          onFieldErrors: focusFirstError,
        }
      ),
    focusFirstError
  )

  return (
    <ActionDialog
      title={t.editTitle}
      submitLabel={es.common.save}
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
      fieldsRef={fieldsRef}
    >
      <Controller
        control={form.control}
        name="body"
        render={({ field, fieldState }) => (
          <RichTextEditor
            label={t.label}
            required
            value={field.value}
            onChange={field.onChange}
            onBlur={field.onBlur}
            error={fieldState.error?.message}
            autoFocus
            mentionCenterId={centerId}
          />
        )}
      />
    </ActionDialog>
  )
}
```

Crear `web/src/features/incidents/IncidentTimeline.tsx`:

```tsx
'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import { Box, IconButton, Paper, Stack, Tooltip, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Incident, IncidentTimelineEntry } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'
import { formatRelative } from '@/lib/relativeTime'

import { useDeleteIncidentComment } from './api'
import { AttachmentList } from './AttachmentList'
import { EditCommentDialog } from './dialogs/EditCommentDialog'
import { RichTextView } from './editor/RichTextView'
import { statusLabel } from './labels'

const t = es.incidents.timeline

/** Hora relativa con la fecha completa al pasar el ratón (y para lectores de pantalla, en `dateTime`). */
function When({ iso }: { iso: string }) {
  return (
    <Tooltip title={formatDateTime(iso)}>
      <Typography component="time" dateTime={iso} variant="body2" color="text.secondary">
        {formatRelative(iso)}
      </Typography>
    </Tooltip>
  )
}

/** Texto de una entrada de estado: «Luis Gil la pasó a en curso», «… la resolvió», «… la reabrió». */
export function statusEntryText(entry: IncidentTimelineEntry): string {
  if (entry.type === 'resolved') return t.resolved(entry.author.name)
  if (entry.type === 'reopened') return t.reopened(entry.author.name)

  return t.statusChanged(entry.author.name, entry.status_to ? statusLabel(entry.status_to).toLowerCase() : '')
}

type CommentProps = {
  incidentId: number
  entry: IncidentTimelineEntry
  onEdit: (entry: IncidentTimelineEntry) => void
  onDelete: (entry: IncidentTimelineEntry) => void
}

function CommentEntry({ incidentId, entry, onEdit, onDelete }: CommentProps) {
  return (
    <Paper variant="outlined" sx={{ p: 2 }}>
      <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
        <Typography fontWeight={600}>{entry.author.name}</Typography>
        <When iso={entry.created_at} />
        {entry.edited_at && (
          <Typography variant="body2" color="text.secondary">
            {t.edited}
          </Typography>
        )}
        <Box sx={{ flex: 1 }} />
        {entry.can_edit && (
          <IconButton size="small" aria-label={t.editAria(entry.author.name)} onClick={() => onEdit(entry)}>
            <EditOutlined fontSize="small" />
          </IconButton>
        )}
        {entry.can_delete && (
          <IconButton size="small" aria-label={t.deleteAria(entry.author.name)} onClick={() => onDelete(entry)}>
            <DeleteOutline fontSize="small" />
          </IconButton>
        )}
      </Stack>
      {entry.body && <RichTextView html={entry.body} />}
      <AttachmentList incidentId={incidentId} files={entry.attachments} canDelete={entry.can_edit} />
    </Paper>
  )
}

function StatusEntry({ entry }: { entry: IncidentTimelineEntry }) {
  return (
    <Box sx={{ pl: 2, borderLeft: 3, borderColor: entry.type === 'resolved' ? 'success.main' : 'divider' }}>
      <Stack direction="row" spacing={1} alignItems="baseline" flexWrap="wrap" useFlexGap>
        <Typography variant="body2">{statusEntryText(entry)}</Typography>
        <When iso={entry.created_at} />
      </Stack>
      {/* Cada resolución guarda sus notas: al reabrir y volver a resolver no se pierden las anteriores. */}
      {entry.type === 'resolved' && entry.body && (
        <Box aria-label={t.notesOf(entry.author.name)} role="group">
          <RichTextView html={entry.body} />
        </Box>
      )}
    </Box>
  )
}

/**
 * Línea de tiempo (spec §6.4): comentarios y cambios de estado en orden de creación. Editar y borrar un comentario
 * dependen de `can_edit`/`can_delete` (la API ya aplica la ventana de 15 minutos y el estado).
 */
export function IncidentTimeline({ incident }: { incident: Incident }) {
  const { enqueueSnackbar } = useSnackbar()
  const remove = useDeleteIncidentComment(incident.id)
  const [editing, setEditing] = useState<IncidentTimelineEntry | null>(null)
  const [deleting, setDeleting] = useState<IncidentTimelineEntry | null>(null)

  const confirmDelete = async () => {
    if (!deleting) return

    try {
      await remove.mutateAsync(deleting.id)
      enqueueSnackbar(es.incidents.comments.deleted, { variant: 'success' })
    } catch (error) {
      // 403 FORBIDDEN con el motivo de los 15 minutos, o 422 INVALID_TRANSITION si se resolvió entre medias.
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    } finally {
      setDeleting(null)
    }
  }

  return (
    <Stack spacing={2}>
      {incident.timeline.length === 0 ? (
        <Typography color="text.secondary">{t.empty}</Typography>
      ) : (
        <Stack component="ol" aria-label={t.title} spacing={2} sx={{ listStyle: 'none', p: 0, m: 0 }}>
          {incident.timeline.map(entry => (
            <li key={entry.id}>
              {entry.type === 'comment' ? (
                <CommentEntry incidentId={incident.id} entry={entry} onEdit={setEditing} onDelete={setDeleting} />
              ) : (
                <StatusEntry entry={entry} />
              )}
            </li>
          ))}
        </Stack>
      )}
      {editing && (
        <EditCommentDialog
          key={editing.id}
          incidentId={incident.id}
          centerId={incident.center.id}
          entry={editing}
          onClose={() => setEditing(null)}
        />
      )}
      <ConfirmDialog
        open={deleting !== null}
        title={es.incidents.comments.deleteTitle}
        message={es.incidents.comments.deleteConfirm}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void confirmDelete()}
        onClose={() => setDeleting(null)}
      />
    </Stack>
  )
}
```

Crear `web/src/features/incidents/CommentBox.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Box, Button, Stack } from '@mui/material'
import { useSnackbar } from 'notistack'
import { Controller, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Incident } from '@/lib/api/types'

import { useCreateIncidentComment } from './api'
import { AttachmentPicker } from './AttachmentPicker'
import { RichTextEditor } from './editor/RichTextEditor'
import { applyIncidentErrors, COMMENT_FIELDS, commentSchema, type CommentValues } from './schemas'

const t = es.incidents.comments

/** Caja al final de la línea de tiempo (spec §6.4): editor con menciones del centro, adjuntos y «Comentar». */
export function CommentBox({ incident }: { incident: Incident }) {
  const { enqueueSnackbar } = useSnackbar()
  const create = useCreateIncidentComment(incident.id)
  const form = useForm<CommentValues>({
    shouldFocusError: false,
    resolver: zodResolver(commentSchema),
    defaultValues: { body: '', attachments: [] },
  })
  const { fieldsRef, focusFirstError } = useStepFocus()
  const busy = form.formState.isSubmitting

  const onSubmit = form.handleSubmit(async values => {
    try {
      await create.mutateAsync(values)
      form.reset()
      enqueueSnackbar(t.added, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'CANCELED') return
      // `INVALID_TRANSITION` (la resolvieron entre medias): aviso; la ficha se vuelve a pedir y la caja desaparece.
      if (applyIncidentErrors(apiError, form.setError, COMMENT_FIELDS, values.attachments)) focusFirstError()
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  }, focusFirstError)

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate aria-label={t.label}>
      <Stack ref={fieldsRef} spacing={2}>
        <Controller
          control={form.control}
          name="body"
          render={({ field, fieldState }) => (
            <RichTextEditor
              label={t.label}
              value={field.value}
              onChange={field.onChange}
              onBlur={field.onBlur}
              error={fieldState.error?.message}
              disabled={busy}
              mentionCenterId={incident.center.id}
            />
          )}
        />
        <Controller
          control={form.control}
          name="attachments"
          render={({ field, fieldState }) => (
            <AttachmentPicker
              files={field.value}
              onChange={field.onChange}
              error={fieldState.error?.message}
              disabled={busy}
            />
          )}
        />
      </Stack>
      <Box>
        <Button type="submit" variant="contained" disabled={busy}>
          {t.submit}
        </Button>
      </Box>
    </Stack>
  )
}
```

- [ ] **Step 6: Ejecutar las pruebas**

Run: `pnpm test src/features/incidents`
Expected: PASS (`IncidentAttachments` 6, `IncidentTimeline` 5, `CommentBox` 4, `EditCommentDialog` 3, y las anteriores).

- [ ] **Step 7: Comprobaciones**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

- [ ] **Step 8: Commit**

```bash
cd .. && git add web/src/features/incidents
git commit -m "$(cat <<'MSG'
feat(web): adjuntos, línea de tiempo y comentarios de incidencias

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 6: Ficha de la incidencia y diálogos de resolver, reabrir y borrar

**Files:**
- Modify: `web/src/features/incidents/schemas.ts` (esquema de resolución)
- Create: `web/src/features/incidents/dialogs/ResolveDialog.tsx`, `web/src/features/incidents/IncidentDetail.tsx`
- Create: `web/src/app/(app)/(main)/incidencias/[id]/page.tsx`
- Test: `web/src/features/incidents/dialogs/ResolveDialog.test.tsx`, `web/src/features/incidents/IncidentDetail.test.tsx`

**Interfaces:**
- Consumes: `useIncident`, `useIncidentTransition`, `useDeleteIncident`, `IncidentAction`, `STATUS_COLORS`, `statusLabel` (tarea 1), `RichTextEditor`, `RichTextView` (tarea 2), `IncidentAttachments`, `IncidentTimeline`, `CommentBox`, `closingWhenStale` (tarea 5), `richTextField` (tarea 4), `ActionDialog`, `useActionRunner`, `ConfirmDialog`, `StatusChip`, `LoadError`, `formatDate`, `formatDateTime`.
- Produces: `resolveSchema`, `ResolveValues`, `RESOLVE_FIELDS`; `ResolveDialog({incident, onClose})`; `IncidentDetail({id})`; página `/incidencias/[id]` (destino de la `url` de los avisos).

- [ ] **Step 1: Escribir las pruebas (fallan)**

Crear `web/src/features/incidents/dialogs/ResolveDialog.test.tsx`:

```tsx
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { ResolveDialog } from './ResolveDialog'

const transition = vi.fn()
const enqueueSnackbar = vi.fn()
const onClose = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('../api', () => ({
  useIncidentTransition: () => ({ mutateAsync: transition }),
  useMentionCandidates: () => ({ data: [], isPending: false, isFetching: false }),
}))

const t = es.incidents

describe('ResolveDialog', () => {
  beforeEach(() => vi.clearAllMocks())

  it('exige notas y resuelve con ellas', async () => {
    transition.mockResolvedValue(makeIncident({ status: 'resolved' }))
    render(<ResolveDialog incident={makeIncident()} onClose={onClose} />)
    const dialog = screen.getByRole('dialog', { name: t.resolveTitle })
    const notes = await within(dialog).findByRole('textbox', { name: startsWith(t.resolutionNotes) })

    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.resolve }))
    expect(transition).not.toHaveBeenCalled()
    await waitFor(() => expect(notes).toHaveAttribute('aria-invalid', 'true'))
    await waitFor(() => expect(notes).toHaveFocus())

    await userEvent.click(notes)
    await userEvent.type(notes, 'Cambiado el termostato')
    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.resolve }))

    await waitFor(() =>
      expect(transition).toHaveBeenCalledWith({
        action: 'resolve',
        body: { resolution_notes: '<p>Cambiado el termostato</p>' },
      })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.resolve, { variant: 'success' })
    expect(onClose).toHaveBeenCalled()
  })

  it('las notas no ofrecen menciones', async () => {
    render(<ResolveDialog incident={makeIncident()} onClose={onClose} />)
    const notes = await screen.findByRole('textbox', { name: startsWith(t.resolutionNotes) })

    await userEvent.click(notes)
    await userEvent.type(notes, '@')

    expect(screen.queryByText(t.editor.chooseCenterFirst)).not.toBeInTheDocument()
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
  })

  it('al abrirse el cursor está en las notas', async () => {
    render(<ResolveDialog incident={makeIncident()} onClose={onClose} />)
    const notes = await screen.findByRole('textbox', { name: startsWith(t.resolutionNotes) })

    await waitFor(() => expect(notes).toHaveFocus())
  })

  it('un INVALID_TRANSITION avisa con el mensaje y cierra el diálogo', async () => {
    transition.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia ya está resuelta.'))
    render(<ResolveDialog incident={makeIncident()} onClose={onClose} />)
    const notes = await screen.findByRole('textbox', { name: startsWith(t.resolutionNotes) })
    await userEvent.click(notes)
    await userEvent.type(notes, 'Hecho')

    await userEvent.click(screen.getByRole('button', { name: t.actions.resolve }))

    await waitFor(() =>
      expect(enqueueSnackbar).toHaveBeenCalledWith('La incidencia ya está resuelta.', { variant: 'error' })
    )
    expect(onClose).toHaveBeenCalled()
  })
})
```

Crear `web/src/features/incidents/IncidentDetail.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { Incident } from '@/lib/api/types'
import { makeIncident, NO_INCIDENT_ABILITIES } from '@/test/fixtures'

import { IncidentDetail } from './IncidentDetail'

const transition = vi.fn()
const remove = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let incident: Incident = makeIncident()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useIncident: () => ({ data: incident, isPending: false, error: null, refetch: vi.fn() }),
  useIncidentTransition: () => ({ mutateAsync: transition, isPending: false }),
  useDeleteIncident: () => ({ mutateAsync: remove, isPending: false }),
}))
vi.mock('./dialogs/ResolveDialog', () => ({ ResolveDialog: () => <div>dialog:resolve</div> }))
vi.mock('./IncidentAttachments', () => ({ IncidentAttachments: () => <div>adjuntos</div> }))
vi.mock('./IncidentTimeline', () => ({ IncidentTimeline: () => <div>línea de tiempo</div> }))
vi.mock('./CommentBox', () => ({ CommentBox: () => <div>caja de comentario</div> }))

const t = es.incidents

describe('IncidentDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    incident = makeIncident()
  })

  it('cabecera: código, estado, título, centro enlazado, fecha y autor; botones de una abierta', async () => {
    render(<IncidentDetail id={12} />)

    expect(screen.getByRole('heading', { level: 1, name: 'INC-2026-0003' })).toBeInTheDocument()
    expect(screen.getByText(t.statuses.open)).toBeInTheDocument()
    expect(screen.getByText('Nevera de la planta 2 sin frío')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Residencia Los Olivos' })).toHaveAttribute('href', '/centros/4')
    expect(screen.getByText(/12\/10\/2026 · Creada por Ana Ruiz/)).toBeInTheDocument()
    expect(await screen.findByText('anoche')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.start })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.resolve })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.actions.reopen })).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/incidencias/12/editar')
    expect(screen.getByRole('button', { name: es.common.delete })).toBeInTheDocument()
    expect(screen.getByText('caja de comentario')).toBeInTheDocument()
  })

  it('sin abilities no hay botones ni caja de comentario; un centro no visible no se enlaza', () => {
    incident = makeIncident({
      abilities: NO_INCIDENT_ABILITIES,
      center: { id: 4, name: 'Residencia Los Olivos', visible: false },
    })
    render(<IncidentDetail id={12} />)

    for (const name of [t.actions.start, t.actions.resolve, t.actions.reopen, es.common.delete])
      expect(screen.queryByRole('button', { name })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Residencia Los Olivos' })).not.toBeInTheDocument()
    expect(screen.getByText(/Residencia Los Olivos/)).toBeInTheDocument()
    expect(screen.queryByText('caja de comentario')).not.toBeInTheDocument()
  })

  it('resuelta: recuadro con las notas, quién y cuándo, «Reabrir» y aviso de que no admite comentarios', async () => {
    incident = makeIncident({
      status: 'resolved',
      resolution_notes: '<p>Cambiado el termostato.</p>',
      resolved_at: '2026-10-12T12:00:00+00:00',
      resolved_by: { id: 7, name: 'Luis Gil' },
      abilities: { ...NO_INCIDENT_ABILITIES, reopen: true },
    })
    render(<IncidentDetail id={12} />)

    const box = screen.getByRole('region', { name: t.resolution.title })
    expect(await within(box).findByText('Cambiado el termostato.')).toBeInTheDocument()
    expect(box).toHaveTextContent(t.resolution.meta('Luis Gil', '12/10/2026, 14:00'))
    expect(screen.getByText(t.comments.closed)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.actions.reopen }))
    const dialog = screen.getByRole('dialog', { name: t.reopenTitle })
    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.reopen }))

    expect(transition).toHaveBeenCalledWith({ action: 'reopen' })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.reopen, { variant: 'success' })
  })

  it('pasar a en curso; un INVALID_TRANSITION muestra el mensaje de la API', async () => {
    transition.mockResolvedValueOnce(makeIncident({ status: 'in_progress' }))
    transition.mockRejectedValueOnce(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia ya está en curso.'))
    render(<IncidentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.start }))
    expect(transition).toHaveBeenCalledWith({ action: 'start' })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.start, { variant: 'success' })

    await userEvent.click(screen.getByRole('button', { name: t.actions.start }))
    expect(enqueueSnackbar).toHaveBeenLastCalledWith('La incidencia ya está en curso.', { variant: 'error' })
  })

  it('«Resolver» abre su diálogo', async () => {
    render(<IncidentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.resolve }))

    expect(screen.getByText('dialog:resolve')).toBeInTheDocument()
  })

  it('borrar avisa de que no se puede deshacer y vuelve al listado', async () => {
    render(<IncidentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    const dialog = screen.getByRole('dialog', { name: t.deleteTitle })
    expect(dialog).toHaveTextContent(t.deleteConfirm('INC-2026-0003'))
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    expect(remove).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/incidencias')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted('INC-2026-0003'), { variant: 'success' })
  })
})
```

- [ ] **Step 2: Ejecutarlas**

Run: `pnpm test src/features/incidents/dialogs/ResolveDialog.test.tsx src/features/incidents/IncidentDetail.test.tsx`
Expected: FAIL (`Failed to resolve import "./ResolveDialog"`, `"./IncidentDetail"`).

- [ ] **Step 3: Esquema y diálogo «Resolver»**

Añadir al final de `web/src/features/incidents/schemas.ts`:

```ts
export const resolveSchema = z.object({ resolution_notes: richTextField() })
export type ResolveValues = z.infer<typeof resolveSchema>
export const RESOLVE_FIELDS = ['resolution_notes'] as const
```

Crear `web/src/features/incidents/dialogs/ResolveDialog.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Controller, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { ActionDialog } from '@/features/shipments/dialogs/ActionDialog'
import { useActionRunner } from '@/features/shipments/dialogs/useActionRunner'
import { es } from '@/i18n/es'
import type { Incident } from '@/lib/api/types'

import { useIncidentTransition } from '../api'
import { RichTextEditor } from '../editor/RichTextEditor'
import { RESOLVE_FIELDS, resolveSchema, type ResolveValues } from '../schemas'

import { closingWhenStale } from './stale'

const t = es.incidents

/**
 * «Resolver» con notas obligatorias (spec §6.4). Un 422 en `resolution_notes` se pinta en el editor. Un
 * `INVALID_TRANSITION` (otro la resolvió entre medias) cierra el diálogo, se avisa con el mensaje de la API y la ficha
 * se vuelve a pedir (`useIncidentTransition`).
 */
export function ResolveDialog({ incident, onClose }: { incident: Incident; onClose: () => void }) {
  const form = useForm<ResolveValues>({
    shouldFocusError: false,
    resolver: zodResolver(resolveSchema),
    defaultValues: { resolution_notes: '' },
  })
  const transition = useIncidentTransition(incident.id)
  const run = useActionRunner()
  const { fieldsRef, focusFirstError } = useStepFocus()

  const onSubmit = form.handleSubmit(
    values =>
      run(
        closingWhenStale(() => transition.mutateAsync({ action: 'resolve', body: values }), onClose),
        {
          success: t.done.resolve,
          setError: form.setError,
          fields: RESOLVE_FIELDS,
          onDone: onClose,
          onFieldErrors: focusFirstError,
        }
      ),
    focusFirstError
  )

  return (
    <ActionDialog
      title={t.resolveTitle}
      submitLabel={t.actions.resolve}
      color="success"
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
      fieldsRef={fieldsRef}
    >
      <Controller
        control={form.control}
        name="resolution_notes"
        render={({ field, fieldState }) => (
          <RichTextEditor
            label={t.resolutionNotes}
            required
            value={field.value}
            onChange={field.onChange}
            onBlur={field.onBlur}
            error={fieldState.error?.message}
            autoFocus
          />
        )}
      />
    </ActionDialog>
  )
}
```

- [ ] **Step 4: Ficha y página**

Crear `web/src/features/incidents/IncidentDetail.tsx`:

```tsx
'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import { Button, Card, CardContent, CircularProgress, Link as MuiLink, Stack, Typography } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { formatDate, formatDateTime } from '@/lib/format'

import { useDeleteIncident, useIncident, useIncidentTransition, type IncidentAction } from './api'
import { CommentBox } from './CommentBox'
import { ResolveDialog } from './dialogs/ResolveDialog'
import { RichTextView } from './editor/RichTextView'
import { IncidentAttachments } from './IncidentAttachments'
import { IncidentTimeline } from './IncidentTimeline'
import { STATUS_COLORS, statusLabel } from './labels'

const t = es.incidents

type OpenDialog = 'resolve' | 'reopen' | 'delete' | null

/** Ficha de la incidencia (spec §6.4). Los botones salen solo de `abilities`. */
export function IncidentDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const [deleted, setDeleted] = useState(false)
  const { data: incident, isPending, error, refetch } = useIncident(id, !deleted)
  const transition = useIncidentTransition(id)
  const remove = useDeleteIncident(id)
  const [dialog, setDialog] = useState<OpenDialog>(null)

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  if (error || !incident) return <LoadError error={error} onRetry={refetch} />

  const can = incident.abilities
  const close = () => setDialog(null)

  /** En curso y reabrir no piden datos. Un 422 `INVALID_TRANSITION` se avisa; la ficha se vuelve a pedir sola. */
  const runTransition = async (action: Exclude<IncidentAction, 'resolve'>) => {
    try {
      await transition.mutateAsync({ action })
      enqueueSnackbar(t.done[action], { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      close()
    }
  }

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/incidencias')
      enqueueSnackbar(t.deleted(incident.code), { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      close()
    }
  }

  const center = incident.center.visible ? (
    <MuiLink component={Link} href={`/centros/${incident.center.id}`}>
      {incident.center.name}
    </MuiLink>
  ) : (
    incident.center.name
  )

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', md: 'row' }}
        justifyContent="space-between"
        alignItems={{ md: 'flex-start' }}
        spacing={2}
      >
        <Stack spacing={0.5}>
          <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
            <Typography variant="h1">{incident.code}</Typography>
            <StatusChip label={statusLabel(incident.status)} color={STATUS_COLORS[incident.status]} />
          </Stack>
          <Typography variant="h2" component="p">
            {incident.title}
          </Typography>
          <Typography variant="body2" color="text.secondary">
            {center}
            {` · ${formatDate(incident.incident_date)} · ${t.createdBy(incident.created_by.name)}`}
          </Typography>
        </Stack>
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          {can.start && (
            <Button variant="contained" disabled={transition.isPending} onClick={() => void runTransition('start')}>
              {t.actions.start}
            </Button>
          )}
          {can.resolve && (
            <Button variant="contained" color="success" onClick={() => setDialog('resolve')}>
              {t.actions.resolve}
            </Button>
          )}
          {can.reopen && (
            <Button variant="outlined" color="warning" onClick={() => setDialog('reopen')}>
              {t.actions.reopen}
            </Button>
          )}
          {can.update && (
            <Button component={Link} href={`/incidencias/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {can.delete && (
            <Button variant="outlined" color="error" startIcon={<DeleteOutline />} onClick={() => setDialog('delete')}>
              {es.common.delete}
            </Button>
          )}
        </Stack>
      </Stack>
      {incident.status === 'resolved' && incident.resolution_notes && (
        <Card
          component="section"
          aria-labelledby="incident-resolution-title"
          sx={{ borderLeft: 4, borderColor: 'success.main' }}
        >
          <CardContent>
            <Typography id="incident-resolution-title" variant="h3" component="h2" mb={1}>
              {t.resolution.title}
            </Typography>
            <RichTextView html={incident.resolution_notes} />
            <Typography variant="body2" color="text.secondary" mt={1}>
              {t.resolution.meta(incident.resolved_by?.name ?? es.common.empty, formatDateTime(incident.resolved_at))}
            </Typography>
          </CardContent>
        </Card>
      )}
      <Card component="section" aria-labelledby="incident-description-title">
        <CardContent>
          <Typography id="incident-description-title" variant="h3" component="h2" mb={1}>
            {t.description}
          </Typography>
          <RichTextView html={incident.description} />
        </CardContent>
      </Card>
      <IncidentAttachments incident={incident} />
      <Card component="section" aria-labelledby="incident-timeline-title">
        <CardContent>
          <Stack spacing={2}>
            <Typography id="incident-timeline-title" variant="h3" component="h2">
              {t.timeline.title}
            </Typography>
            <IncidentTimeline incident={incident} />
            {can.comment ? (
              <CommentBox key={incident.id} incident={incident} />
            ) : (
              incident.status === 'resolved' && (
                <Typography variant="body2" color="text.secondary">
                  {t.comments.closed}
                </Typography>
              )
            )}
          </Stack>
        </CardContent>
      </Card>
      {dialog === 'resolve' && <ResolveDialog incident={incident} onClose={close} />}
      <ConfirmDialog
        open={dialog === 'reopen'}
        title={t.reopenTitle}
        message={t.reopenConfirm(incident.code)}
        confirmLabel={t.actions.reopen}
        color="warning"
        loading={transition.isPending}
        onConfirm={() => void runTransition('reopen')}
        onClose={close}
      />
      <ConfirmDialog
        open={dialog === 'delete'}
        title={t.deleteTitle}
        message={t.deleteConfirm(incident.code)}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void onDelete()}
        onClose={close}
      />
    </Stack>
  )
}
```

Crear `web/src/app/(app)/(main)/incidencias/[id]/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { IncidentDetail } from '@/features/incidents/IncidentDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.incidents.detailTitle }

export default async function IncidentPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('incidents.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <IncidentDetail id={id} />
}
```

- [ ] **Step 5: Ejecutar las pruebas**

Run: `pnpm test src/features/incidents`
Expected: PASS (`ResolveDialog` 4, `IncidentDetail` 6, y las anteriores).

- [ ] **Step 6: Comprobaciones**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

- [ ] **Step 7: Commit**

```bash
cd .. && git add web/src/features/incidents "web/src/app/(app)/(main)/incidencias"
git commit -m "$(cat <<'MSG'
feat(web): ficha de incidencia con resolver, reabrir y borrar

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 7: Pestaña «Incidencias» del centro e interruptor «Incidencias» en el perfil

**Files:**
- Modify: `web/src/features/centers/CenterDetail.tsx`, `web/src/features/centers/CenterDetail.test.tsx`
- Modify: `web/src/lib/api/types.ts` (`NotificationPreferences`, `NotificationPreferencesPayload`)
- Modify: `web/src/features/notifications/preferences.ts`, `preferences.test.ts`, `NotificationPreferencesCard.tsx`, `NotificationPreferencesCard.test.tsx`

**Interfaces:**
- Consumes: `IncidentsTable({centerId})` (tarea 3), `es.centers.tabs.incidents`, `es.notifications.email.incidents` (tarea 1), `useNotificationPreferences`, `useUpdateNotificationPreferences` (6A).
- Produces: `NotificationPreferences = {shipments: boolean; billing: boolean | null; incidents: boolean | null}`, `NotificationPreferencesPayload = {shipments: boolean; billing?: boolean; incidents?: boolean}`, `PreferenceGroup = 'shipments' | 'billing' | 'incidents'`, `toPreferencesPayload(current, group, value)` (sin los grupos `null`).

- [ ] **Step 1: Pruebas de la pestaña (fallan)**

En `web/src/features/centers/CenterDetail.test.tsx`, justo antes de `vi.mock('@/features/shipments/ShipmentsTable', …)`, añadir:

```tsx
vi.mock('@/features/incidents/IncidentsTable', () => ({
  IncidentsTable: ({ centerId }: { centerId?: number }) => <div>{`incidents:${centerId}`}</div>,
}))
```

y, antes de la prueba `'si tiene albaranes sin cerrar, el borrado …'`:

```tsx
  it('la pestaña «Incidencias» solo aparece con incidents.view y lista las del centro', async () => {
    const { unmount } = render(<CenterDetail id={5} />)
    expect(screen.queryByRole('tab', { name: t.tabs.incidents })).not.toBeInTheDocument()
    unmount()

    account = makeAccount({ permissions: ['centers.view', 'incidents.view'] })
    render(<CenterDetail id={5} />)
    await userEvent.click(screen.getByRole('tab', { name: t.tabs.incidents }))

    expect(screen.getByText('incidents:5')).toBeInTheDocument()
  })
```

Run: `pnpm test src/features/centers/CenterDetail.test.tsx`
Expected: FAIL (no hay pestaña «Incidencias»).

- [ ] **Step 2: Pestaña en la ficha del centro**

En `web/src/features/centers/CenterDetail.tsx`:
- importar `import { IncidentsTable } from '@/features/incidents/IncidentsTable'` tras la importación de `FileList`;
- `type CenterTab = 'summary' | 'pharmacies' | 'technicians' | 'shipments' | 'incidents' | 'documents'`;
- tras el `Tab` de albaranes:

```tsx
        {can('incidents.view') && (
          <Tab value="incidents" label={t.tabs.incidents} {...tabProps('center', 'incidents')} />
        )}
```

- tras el `TabPanel` de albaranes:

```tsx
      {can('incidents.view') && (
        <TabPanel idPrefix="center" value="incidents" current={tab}>
          <IncidentsTable centerId={id} />
        </TabPanel>
      )}
```

Run: `pnpm test src/features/centers/CenterDetail.test.tsx`
Expected: PASS. («Nueva incidencia» de la pestaña lleva a `/incidencias/nueva?center_id={id}`; lo prueba `IncidentsTable.test.tsx` de la tarea 3.)

- [ ] **Step 3: Tipos de las preferencias**

En `web/src/lib/api/types.ts`, sustituir los tipos `NotificationPreferences` y `NotificationPreferencesPayload` (con sus comentarios) por:

```ts
/**
 * Grupos de email (spec 6A §2 y 6B §5). `billing` es `null` si quien consulta no es Titular e `incidents` es `null` si no
 * tiene `incidents.view` (no aplica).
 */
export type NotificationPreferences = { shipments: boolean; billing: boolean | null; incidents: boolean | null }

/** Cuerpo de `PUT /me/notification-preferences`: `billing` e `incidents` solo se envían si la API los ofrece. */
export type NotificationPreferencesPayload = { shipments: boolean; billing?: boolean; incidents?: boolean }
```

- [ ] **Step 4: Pruebas de las preferencias (fallan)**

Sustituir `web/src/features/notifications/preferences.test.ts` por:

```ts
import { toPreferencesPayload } from './preferences'

describe('toPreferencesPayload', () => {
  it('un Titular envía los tres grupos con el cambio aplicado', () => {
    expect(toPreferencesPayload({ shipments: true, billing: true, incidents: true }, 'billing', false)).toStrictEqual({
      shipments: true,
      billing: false,
      incidents: true,
    })
  })

  it('quien no es Titular (billing null) no envía billing', () => {
    expect(toPreferencesPayload({ shipments: true, billing: null, incidents: true }, 'shipments', false)).toStrictEqual(
      { shipments: false, incidents: true }
    )
  })

  it('cambia «Incidencias»', () => {
    expect(toPreferencesPayload({ shipments: true, billing: null, incidents: true }, 'incidents', false)).toStrictEqual(
      { shipments: true, incidents: false }
    )
  })

  it('sin incidents.view (incidents null) no envía incidents', () => {
    expect(toPreferencesPayload({ shipments: true, billing: null, incidents: null }, 'shipments', false)).toStrictEqual(
      { shipments: false }
    )
  })
})
```

En `web/src/features/notifications/NotificationPreferencesCard.test.tsx`:
- `loaded({ shipments: true, billing: true })` → `loaded({ shipments: true, billing: true, incidents: null })` (las dos apariciones: `beforeEach` y «si falla un refresco…»);
- `loaded({ shipments: true, billing: null })` → `loaded({ shipments: true, billing: null, incidents: null })`;
- `mutateAsync.mockResolvedValue({ shipments: true, billing: false })` → `mutateAsync.mockResolvedValue({ shipments: true, billing: false, incidents: null })`;
- antes de la prueba `'si no se pueden cargar, muestra el error con «Reintentar»'`, añadir:

```tsx
  it('con incidents distinto de null muestra «Incidencias» y su cambio lo envía', async () => {
    preferences = loaded({ shipments: true, billing: null, incidents: true })
    render(<NotificationPreferencesCard />)

    const incidents = screen.getByRole('switch', { name: t.incidents })
    expect(incidents).toBeChecked()
    await userEvent.click(incidents)

    expect(mutateAsync.mock.calls[0]?.[0]).toStrictEqual({ shipments: true, incidents: false })
  })

  it('con incidents null (sin incidents.view) no muestra «Incidencias»', () => {
    render(<NotificationPreferencesCard />)

    expect(screen.queryByRole('switch', { name: t.incidents })).not.toBeInTheDocument()
  })
```

Run: `pnpm test src/features/notifications`
Expected: FAIL (`toPreferencesPayload` no conoce `incidents`; no hay interruptor «Incidencias»).

- [ ] **Step 5: Preferencias**

Sustituir `web/src/features/notifications/preferences.ts` por:

```ts
import type { NotificationPreferences, NotificationPreferencesPayload } from '@/lib/api/types'

export type PreferenceGroup = 'shipments' | 'billing' | 'incidents'

/**
 * Cuerpo completo de `PUT /me/notification-preferences` con un grupo cambiado. Los grupos que la API envía como `null`
 * (`billing` sin ser Titular, `incidents` sin `incidents.view`) no se envían: la API los ignoraría y `null` no es un
 * booleano válido.
 */
export function toPreferencesPayload(
  current: NotificationPreferences,
  group: PreferenceGroup,
  value: boolean
): NotificationPreferencesPayload {
  const pick = (name: PreferenceGroup) => (group === name ? value : current[name])
  const payload: NotificationPreferencesPayload = { shipments: group === 'shipments' ? value : current.shipments }
  const billing = pick('billing')
  const incidents = pick('incidents')

  if (billing !== null) payload.billing = billing
  if (incidents !== null) payload.incidents = incidents

  return payload
}
```

En `web/src/features/notifications/NotificationPreferencesCard.tsx`, cambiar en el comentario de la función `(spec §5)` por `(spec 6A §5 y 6B §6.5)` y, justo antes de `</FormGroup>`, tras el bloque de «Facturación», añadir:

```tsx
        {/* `incidents: null`: no tiene `incidents.view` (la API decide, como con `billing`). */}
        {shown.incidents !== null && (
          <FormControlLabel
            label={t.incidents}
            control={
              <Switch
                checked={shown.incidents}
                slotProps={{ input: { 'aria-disabled': update.isPending } }}
                onChange={(_, checked) => void change(saved, 'incidents', checked)}
              />
            }
          />
        )}
```

- [ ] **Step 6: Ejecutar las pruebas**

Run: `pnpm test src/features/notifications src/features/centers`
Expected: PASS.

- [ ] **Step 7: Comprobaciones**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

- [ ] **Step 8: Commit**

```bash
cd .. && git add web/src/lib/api/types.ts web/src/features/centers web/src/features/notifications
git commit -m "$(cat <<'MSG'
feat(web): pestaña de incidencias del centro y aviso por email de incidencias

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 8: CLAUDE.md, comprobaciones completas y prueba en el navegador

**Files:**
- Modify: `CLAUDE.md` (raíz)
- Modify: `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`

**Interfaces:**
- Consumes: todo lo anterior y la API de 6B-1 terminada.
- Produces: reglas de la web de incidencias documentadas.

- [ ] **Step 1: Actualizar `CLAUDE.md`**

En «Reglas de la web», en la línea «Pruebas: datos de ejemplo en `src/test/fixtures.ts` (…)», añadir `makeIncident`, `makeIncidentEntry`, `makeIncidentListItem` y `makeAttachment` a la lista entre paréntesis (tras `makeUser`). Y añadir al final de «Reglas de la web»:

```markdown
- Incidencias (`src/features/incidents/`): los botones de la ficha salen solo de `abilities` y los de cada comentario de `can_edit`/`can_delete`; los adjuntos de un comentario se borran con su `can_edit`. Toda acción que devuelve la ficha la guarda en caché e invalida los listados; si falla (422 `INVALID_TRANSITION`, 403 `FORBIDDEN` de los 15 minutos) se avisa con el mensaje de la API y la ficha se vuelve a pedir. Borrar una incidencia invalida también la campana (la API borra sus avisos). Alta, comentario y «Añadir adjuntos» van en multipart con `attachments[]`; los 422 `attachments.N` se llevan a `attachments` con el nombre del archivo (`applyIncidentErrors`). «Nueva incidencia» (botón y página, 404) exige `incidents.create` y `centers.view` (el centro sale de `useCenterChoices`); un `?center_id=` fuera de esos 100 se pide con `useCenter` y se añade. La edición no refresca al volver a la pestaña (`refetchOnWindowFocus: false`) y un refresco fallido no desmonta el formulario. La edición exige solo `incidents.view` en la página (quien la creó también edita) y decide `abilities.update`.
- Editor (`features/incidents/editor/`): Tiptap 3 con `richTextExtensions()`, que solo admite lo que conserva el saneado de la API (p, br, strong, em, listas, enlaces http(s)/mailto y la marca de mención); `extensions.test.ts` fija el esquema. `RichTextEditor` crea el editor una vez (extensiones y contenido inicial en `useState`, `editorProps` en `useMemo`) y solo recarga `value` si no tiene el foco: si no, Tiptap redibuja y se pierden teclas. Emite `''` sin texto. Menciones: `mentionCenterId` (`null` = «Elige primero un centro»; sin la prop, sin menciones), candidatos por `useMentionCandidates` con debounce (nunca la lista de otro centro), teclado y `aria-activedescendant` en el propio editor; Escape con la lista abierta no llega al diálogo. Enlaces solo `http(s)`/`mailto` también en `isAllowedUri`. Los diálogos de resolver y editar comentario se cierran ante un 422 `INVALID_TRANSITION` o un 403 `FORBIDDEN` (`closingWhenStale`). El HTML guardado se muestra siempre con `RichTextView`, nunca con `dangerouslySetInnerHTML`. En Vitest, Tiptap funciona de verdad gracias a la geometría de relleno de `vitest.setup.ts`; user-event no mueve el cursor en un `contenteditable` (`{End}`, flechas fuera de la lista de menciones): usar `Ctrl+A`. El HTML de la API llega con entidades (`&#64;`, `&#34;`, `&#43;`…): comparar texto visible, no HTML en crudo.
```

Sustituir la línea de «Avisos por email» de «Reglas de la web» (la que empieza por «- «Avisos por email» del perfil (`NotificationPreferencesCard`)») por:

```markdown
- «Avisos por email» del perfil (`NotificationPreferencesCard`): se guarda al cambiar; «Facturación» solo si la API envía `billing` distinto de `null` e «Incidencias» solo si envía `incidents` distinto de `null` (no se deducen de los roles ni de los permisos de la sesión), y entonces `toPreferencesPayload` los lleva en el cuerpo; si son `null`, no. Los interruptores se desactivan mientras se guarda.
```

- [ ] **Step 2: Backlog**

Añadir al final de `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`:

```markdown

## Tras el hito 6B (web)
- Selector de centro del alta de incidencias limitado a los 100 primeros de `GET /centers` (el de `?center_id=` se añade aparte): búsqueda en servidor si algún cliente tiene más.
- `RichTextView` monta un editor de Tiptap por cada texto: si la línea de tiempo de una incidencia se hace larga, pintar el HTML guardado con un render estático (mismo esquema, sin editor).
```

- [ ] **Step 3: Comprobaciones completas**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build`
Expected: todo en verde; `pnpm build` lista `/incidencias`, `/incidencias/[id]`, `/incidencias/[id]/editar` y `/incidencias/nueva`. Después, `pnpm audit --prod` → `No known vulnerabilities found`.

- [ ] **Step 4: Commit**

```bash
cd .. && git add CLAUDE.md docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md
git commit -m "$(cat <<'MSG'
docs: reglas de la web de incidencias del hito 6B en CLAUDE.md

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

Si `pnpm format` cambió archivos de tareas anteriores, añadirlos antes en un commit `style(web): formato de Prettier` con el mismo trailer.

- [ ] **Step 5: Prueba en el navegador (spec §7 «Navegador») — la hace el controlador**

Requisitos: API de 6B-1 en `http://localhost:8001` (`php artisan serve --port=8001`), `php artisan queue:work` en otra terminal (sin él no salen avisos ni emails), `MAIL_MAILER` apuntando a Mailtrap y la web con `pnpm dev`. **No ejecutar ningún comando destructivo contra `gesfar`**: comprobar con `php artisan about` (o `.env`) que `DB_DATABASE=gesfar` es la de desarrollo y limitarse a altas por la interfaz. Si hace falta un cliente de prueba, `php artisan db:seed --class=LocalDemoSeeder` (solo añade). En el cliente de prueba deben existir: una técnica (rol Técnico) asignada al centro A, otra técnica asignada solo al centro B y un farmacéutico que vea el centro A.

1. **Caso de éxito (§1):**
   - Entrar como la técnica del centro A → menú «Incidencias» → «Nueva incidencia». Elegir el centro A, comprobar la fecha de hoy y la ayuda «No incluyas nombres de pacientes»; escribir la descripción con negrita, una lista y un enlace; escribir `@` y el nombre del farmacéutico: aparece la lista junto al cursor, se elige con flechas e Intro y queda la mención resaltada. Adjuntar una foto JPG. «Crear incidencia» → ficha con el código `INC-{año}-{0000}`, la descripción con su formato y la miniatura de la foto (se abre en otra pestaña al pulsarla).
   - Entrar como el farmacéutico: la campana muestra «Te han mencionado en una incidencia» (y no además «Nueva incidencia»); en Mailtrap llega el email con el botón «Ver incidencia» que abre `/incidencias/{id}`. Comentar con otra mención, editar el comentario (aparece «(editado)»), «Pasar a en curso» (entrada «… la pasó a en curso») y «Resolver» con notas: recuadro «Resolución» con las notas, quién y cuándo; la caja de comentario desaparece.
   - Volver como la técnica: la campana tiene «Nuevo comentario…», «Incidencia en curso» e «Incidencia resuelta»; Mailtrap tiene el email de resuelta. En el perfil, «Avisos por email» muestra «Incidencias»; desactivarlo, reabrir la incidencia como el farmacéutico y comprobar que la campana avisa pero no llega email.
2. **Otra técnica sin ese centro no la ve:** con la técnica del centro B, `/incidencias` no lista la incidencia, `/incidencias/{id}` muestra el 404 de la API («Reintentar») y la pestaña «Incidencias» de su centro no la incluye.
3. **La descripción va cifrada en la base:** solo lectura, en `gesfar`: `SELECT description FROM incidents ORDER BY id DESC LIMIT 1;` devuelve un texto `eyJpdiI6…` (cifrado de Laravel), no el HTML.
4. **Detalles de la interfaz:** el diálogo de editar comentario muestra la lista de menciones por encima del diálogo y Escape con la lista abierta no cierra el diálogo; con un lector de pantalla (VoiceOver), las flechas anuncian el candidato resaltado; el borrado de la incidencia avisa de que no se puede deshacer, vuelve al listado y el contador de la campana se actualiza; «Nueva incidencia» desde la pestaña del centro llega con el centro elegido; con la consola del navegador abierta no hay errores de hidratación ni avisos de MUI («out-of-range value»).

---

## Cobertura de §6 y §7 (web)

| Spec | Tarea y prueba |
|---|---|
| §6.1 Listado: entrada de menú con `incidents.view`, columnas, chips, filtros (estado, centro, farmacia, «Creadas por mí», fechas), búsqueda, «Nueva incidencia» | Tarea 3 (`IncidentsTable.test.tsx`, `nav.test.ts`); la búsqueda con debounce es la de `useServerList` (ya probada) |
| §6.2 Alta y edición: `?center_id=`, fecha no futura, ayuda del título, adjuntos solo en el alta, 422, `useStepFocus`, `useUnsavedChangesGuard` | Tarea 4 (`schemas.test.ts`, `IncidentForm.test.tsx`, `IncidentViews.test.tsx`) |
| §6.3 Editor: barra, enlace, menciones con el centro y debounce, «Elige primero un centro», nombre accesible, `aria-invalid`, solo lectura sin `dangerouslySetInnerHTML` | Tarea 2 (`RichTextEditor.test.tsx`, `RichTextView.test.tsx`, `extensions.test.ts`) |
| §6.4 Ficha: cabecera con `abilities`, centro enlazado si `visible`, descripción, adjuntos (miniaturas, añadir, borrar), recuadro de resolución | Tareas 5 (`IncidentAttachments.test.tsx`) y 6 (`IncidentDetail.test.tsx`) |
| §6.4 Línea de tiempo y comentarios (crear con adjuntos, editar y borrar según `can_edit`/`can_delete`, entradas de estado) | Tarea 5 (`IncidentTimeline.test.tsx`, `CommentBox.test.tsx`, `EditCommentDialog.test.tsx`) |
| §6.4 Diálogos: resolver con notas, reabrir, borrar; `INVALID_TRANSITION` → mensaje y volver a pedir la ficha | Tareas 1 (`api.test.tsx`) y 6 (`ResolveDialog.test.tsx`, `IncidentDetail.test.tsx`) |
| §6.5 Pestaña del centro e interruptor «Incidencias» | Tarea 7 (`CenterDetail.test.tsx`, `preferences.test.ts`, `NotificationPreferencesCard.test.tsx`) y tarea 3 (alta con el centro) |
| §7 Navegador | Tarea 8, paso 4 |

## Autorrevisión

1. **Cobertura de la especificación:** §6.1 → tarea 3; §6.2 → tarea 4; §6.3 → tarea 2; §6.4 → tareas 5 y 6; §6.5 → tareas 3 y 7; §7 web → tabla anterior; §7 navegador → tarea 8. §8 «6B-2» (editor; listado y menú; alta y edición; ficha, línea de tiempo y diálogos; pestaña del centro y preferencia) → tareas 2–7.
2. **Marcadores:** ningún «TBD», «TODO» ni «como en la tarea N»; todo paso de código lleva el código completo. Todo el código de este plan se escribió y se ejecutó (lint, format, typecheck, las 804 pruebas de la web y `pnpm build`) sobre una copia de `web/` antes de escribir el plan (y otra vez tras las correcciones de la revisión).
3. **Coherencia de nombres y firmas:** `useMentionCandidates(centerId, search, enabled)` igual en `api.ts`, `RichTextEditor` y las pruebas; `closingWhenStale` en `ResolveDialog` y `EditCommentDialog`; `useIncident(id, enabled, options)` en la ficha y la edición; `IncidentFormValues` y `emptyIncidentForm(centerId, today)` iguales en tarea 4; `applyIncidentErrors(error, setError, fields, files)` en `IncidentForm` y `CommentBox`; `remapAttachmentErrors` en `IncidentAttachments`; `AttachmentList({incidentId, files, canDelete})` en `IncidentAttachments` y `IncidentTimeline`; `IncidentsTable({centerId})` en la tarea 3 y la ficha del centro; `toPreferencesPayload(current, group, value)` con `PreferenceGroup` de tres valores.
4. **Review Focus:** las cinco líneas tienen prueba en su tarea (2; 2; 4 y 5; 1, 5 y 6; 4).
