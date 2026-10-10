# Hito 5B: Plan de implementación de los albaranes en la web

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que el cliente registre y siga desde la web de Gesfar los albaranes de reparto de sus farmacias a sus centros:
- listado `/albaranes` con filtros, rango de fechas y papelera (restaurar y eliminar definitivamente), y pestaña «Albaranes» en las fichas de farmacia y centro;
- alta y edición en una página por secciones, con líneas libres, «Guardar borrador», «Guardar y publicar» y «Guardar cambios»;
- ficha con acciones según `abilities`, línea de tiempo, pestañas (Resumen, Líneas, Temperaturas, Fotos, Entrega, Historial), diálogos de cada transición con firma táctil y PDF;
- el 409 `RESOURCE_IN_USE` de la API al borrar un centro, una farmacia o un usuario (o desactivarlo) se muestra en la ficha.

**Arquitectura:**
- Una feature `src/features/shipments/` con `labels.ts` (estados, tipos, colores), `api.ts` (TanStack Query con `useApi()` y `shipmentKeys`), `schemas/` (formulario, errores de la API y diálogos, con sus conversiones al cuerpo de la petición), componentes del listado, del formulario, de la ficha y `dialogs/`.
- El formulario es un único `useForm` con `FormProvider`; las secciones leen el formulario con `useFormContext` y las líneas con `useFieldArray`. Las filas vacías se descartan al enviar y `toShipmentPayload` devuelve `itemRows` (fila del formulario de cada línea enviada) para pintar los 422 `items.N.campo` en la fila correcta.
- La ficha decide los botones solo con `abilities` (la API ya combina permiso, estado y papelera). Cada diálogo es un componente que se monta al abrirse (formulario limpio cada vez) y llama a `useShipmentTransition(id)`, que guarda la respuesta en la caché de la ficha e invalida los listados.
- Las fechas y horas se editan con `<input type="datetime-local">` en la hora local del navegador (`src/lib/dateTime.ts`) y se envían en ISO UTC; se muestran con `formatDateTime`/`formatDate` de `src/lib/format.ts` (Europe/Madrid), como el resto de la web.

**Stack técnico:** Next.js 16 (App Router), React 19, MUI 7 y MUI X DataGrid 8, TanStack Query 5, NextAuth 4, React Hook Form 7.89 con `@hookform/resolvers` 5, Zod 4, `signature_pad` 5, Vitest y Testing Library, pnpm.

**Especificación:** `docs/superpowers/specs/2026-10-09-gesfar-hito5-albaranes-design.md` (§4 es la web; la parte web de §5 y §6 «5B»; §2 y §3 son las reglas y la API que se consumen). Contrato JSON común con el plan 5A: `hito5-api-contract.md` (copiado abajo en «Contrato de la API consumido»). La API (plan 5A) se implementa antes que este plan; si algo difiere al ejecutar, manda 5A y se ajustan los tipos y las pruebas de la tarea afectada. Las tareas 1–12 se prueban con la API simulada en Vitest; la tarea 13 necesita la API de 5A terminada.

## Restricciones globales (Global Constraints)

- Se mantienen las reglas de CLAUDE.md para la web:
  - TS estricto, sin `any` ni `@ts-ignore`; `import type` para los tipos (`@typescript-eslint/consistent-type-imports`);
  - todos los textos en `src/i18n/es.ts`, también las etiquetas de estado («Borrador», «Pendiente», «En ruta», «Entregado», «Fallido», «Cancelado», «Devuelto») y tipo («Residencia», «Clínica»);
  - TanStack Query con `useApi()` y claves de query por feature (`shipmentKeys`);
  - formularios con RHF y Zod, con `Controller` para `select`, `Switch`, casillas y la firma; helpers de `src/lib/forms/fields.ts` (`requiredString`, `optionalString`, `emptyToNull`, `toNumberOrNull`, `fieldError`); nunca `z.string().email()`;
  - los 422 se pintan en su campo (`applyFieldErrors`, y en las líneas `items.N.campo`); si no corresponden a ningún campo, aviso con notistack;
  - sin `watch()` de `useForm` (usar `useWatch`) y sin `setState` síncrono dentro de un `useEffect`;
  - `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build` en verde al final de cada tarea.
- Todas las páginas nuevas van en `src/app/(app)/(main)/albaranes`, llaman a `requireTenantPermission(permiso)` y leen los ids con `parseId()`. Las páginas de servidor **nunca** pasan `component={Link}` a un componente de MUI: delegan en componentes `'use client'`.
- Listados: `useServerList` + `DataTable`; columna principal con `LinkCell` (sin enlace en la papelera: desde ahí solo se restaura o se elimina); filtros con `FilterSelect`; errores con `LoadError`. Ordenables solo `code`, `scheduled_at`, `status` y `created_at` (spec §3.3), `-created_at` por defecto.
- Tipos que se pueden elegir: solo `residencia` y `clinica`. `domicilio` solo existe para pintar su etiqueta si llegara (spec §1).
- Botones de la ficha solo según `abilities` de la API; los de la página (menú, listado, alta) según los permisos de la sesión (`usePermissions().can`).
- Documentos y fotos: la imagen se pide siempre con `GET /files/{id}/url` (URL firmada de 5 minutos) y se abre con `openUrl()`. El PDF con el token: `blob` con `useApi()` y `saveBlob()`.
- Componente propio con error (`SignaturePad`): `aria-invalid` en el control (lo usa `useStepFocus` y lo exige CLAUDE.md).
- Commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Todos los comandos se ejecutan desde `web/` salvo los de git, que se lanzan desde la raíz del repositorio (`cd ..`).

## Review Focus (puntos de atención en la revisión)

1. **Un 422 en una línea cuando hay filas vacías delante.** Con la fila 1 vacía (se descarta) y la fila 2 rellena, la API responde `items.0.name`: el error debe salir en la «Línea 2», no en la 1 ni como aviso genérico. Lo prueban la tarea 3 (`errors.test.ts`) y la tarea 7 (`ShipmentForm.test.tsx`).
2. **Guardar un albarán sin tocar la fecha no la mueve.** Una `scheduled_at` con segundos (`08:00:30`) o un navegador en otra zona horaria no deben cambiar la fecha guardada si el usuario no la toca: el cuerpo reenvía el ISO original. Lo prueban la tarea 1 (`dateTime.test.ts`, ida y vuelta) y la tarea 3 (`form.test.ts`).
3. **Cambiar de farmacia en el formulario.** El centro y el conductor elegidos para la farmacia anterior se vacían y se piden los de la nueva; si no, la API respondería 422 en `center_id`/`driver_id`. Lo prueba la tarea 6 (`ShipmentFormFields.test.tsx`).
4. **Temperaturas escritas a mano.** «4,5» (coma), «-18» o «-2,25» se aceptan y se envían como número; «100», «-31» o «abc» dan error en el campo sin llamar a la API; solo se piden las neveras que lleva el albarán. Lo prueban la tarea 4 (`actions.test.ts`) y la tarea 10 (`dialogs.test.tsx`).
5. **Un conductor con rol restringido abre `/albaranes`.** Sin `centers.view` ni `users.view` el listado no pide `GET /centers` ni `GET /users` (darían 403 y un aviso de error): esos filtros no aparecen. Lo prueba la tarea 5 (`ShipmentsTable.test.tsx`).

## Contrato de la API consumido

Copia del contrato común (`hito5-api-contract.md`) con lo que este plan añade de otros endpoints ya existentes. Fechas ISO 8601 en UTC; `expiry_date` en `YYYY-MM-DD`; temperaturas como número.

| Recurso | Petición | Respuesta que se asume |
|---|---|---|
| Listado | `GET /shipments?page&per_page&search&sort&filter[status]&filter[type]&filter[pharmacy_id]&filter[center_id]&filter[driver_id]&filter[date_from]&filter[date_to]&filter[trashed]=only` (`search` por código; `sort` en `code\|scheduled_at\|status\|created_at`, `-` para desc; fechas `YYYY-MM-DD`) | `Paginated<ShipmentListItem>`: `{id, uuid, code, type, status, scheduled_at, pharmacy {id, name}, center {id, name} \| null, driver {id, name} \| null, items_count, created_at, deleted_at}`. `filter[trashed]=only` sin `shipments.delete` → 403 |
| Ficha | `GET /shipments/{id}` (y respuesta de `POST`, `PUT`, cada acción, `temperature-logs`, `photos` y `restore`) | `{data: Shipment}` como en el contrato: `center {id, name, address, city}`, `driver {id, name, email?}`, tiempos, carga, `items` (por `position`), `temperature_logs` (por `recorded_at`), `temperature_ranges {room {min,max}, cold_chain {min,max}}`, `signature {signer_name, signer_id_document, signed_at, file_id} \| null`, `photos [{id, file_id, original_name, created_at, uploaded_by}]`, `status_history [{id, from_status, to_status, reason, changed_at, changed_by}]` (asc), `abilities {update, delete, publish, depart, deliver, fail, return, cancel, add_temperature, add_photo, download_pdf}`, `created_by`, `created_at`, `updated_at`, `deleted_at`. La web no enlaza a la ficha de un albarán de la papelera |
| Alta / edición | `POST /shipments`, `PUT /shipments/{id}` con el cuerpo completo del contrato (`items[]` con `id` opcional; `publish`) | 201/200 `{data: Shipment}`; 422 `VALIDATION_FAILED` (`center_id`, `driver_id`, `items.0.name`…); 422 `INVALID_TRANSITION` si ya no se puede editar |
| Candidatos a conductor | `GET /shipments/driver-candidates?pharmacy_id=` | `{data: [{id, name}]}` sin paginar, por nombre |
| Acciones | `POST /shipments/{id}/{publish\|depart\|fail\|return\|cancel}` (JSON) y `/deliver` (multipart: `occurred_at?`, `signer_name`, `signer_id_document?`, `signature` data URI PNG, `room_temp?`, `cold_chain_temp?`, `photo?`) | `{data: Shipment}`; 422 por campo; 422 `INVALID_TRANSITION` |
| Temperatura | `POST /shipments/{id}/temperature-logs` con `{cooler_type, temp_celsius, recorded_at?, notes?}` | `{data: Shipment}`; 422 si la nevera no va en el albarán o el estado es final |
| Foto | `POST /shipments/{id}/photos` (multipart, `photo`) | `{data: Shipment}`; 422 en `photo` (tipo, tamaño, máximo 20) |
| Papelera | `DELETE /shipments/{id}` → 204 (409 `RESOURCE_IN_USE` si está pendiente o en ruta); `POST /shipments/{id}/restore` → `{data: Shipment}`; `DELETE /shipments/{id}/force` → 204 | |
| PDF | `GET /shipments/{id}/pdf` | `application/pdf` con `Content-Disposition: attachment; filename="Albaran_{code}.pdf"` (CORS ya expone la cabecera) |
| Archivos | `GET /files/{id}/url` (existente) | `{data: {url, expires_at}}` (URL firmada de 5 minutos) |
| Centros de una farmacia (existente) | `GET /centers?filter[pharmacy]={id}&per_page=100&sort=nombre_centro` (exige `centers.view`) | `Paginated<CenterListItem>` con los centros visibles que atiende la farmacia |
| Usuarios para el filtro (existente) | `GET /users?per_page=100&sort=name` (exige `users.view`) | `Paginated<TenantUser>` |
| Borrados en uso (5A) | `DELETE /centers/{id}`, `DELETE /pharmacies/{id}`, `DELETE /users/{id}`, `POST /users/{id}/deactivate` | 409 `RESOURCE_IN_USE` con `message` en español («Este centro tiene N albaranes sin cerrar.», «Esta farmacia tiene N albaranes sin cerrar.», «Es el conductor de N albaranes pendientes o en ruta. Reasígnalos antes.»). La web muestra el `message` tal cual |

**Supuestos de este plan donde el contrato no llega** (si 5A dice otra cosa, manda 5A):
- Longitudes máximas que el contrato no fija: `container_serials` 255, `other_products` 500, `room_cooler_serial` y `cold_chain_cooler_serial` 100, `notes` del albarán 2000, `notes` de la línea 500, `signer_name` 255, `signer_id_document` 50, `notes` de la temperatura 500. La API vuelve a validar y su 422 se pinta en el campo.
- No hay un endpoint de «conductores» para el filtro del listado: se usa `GET /users` (con `users.view`). Sin ese permiso no hay filtro de conductor.
- El selector de centro del formulario usa `GET /centers?filter[pharmacy]=` (con `centers.view`). Quien crea albaranes sin `centers.view` ve el aviso «No se han podido cargar los centros.».
- `abilities.publish` puede llegar `true` en un borrador sin conductor; la web no llama a la API y avisa de que falta el conductor.

## Mapa de archivos

| Tarea | Crear | Modificar |
|---|---|---|
| 1 | `features/shipments/labels.ts`, `lib/dateTime.ts` | `package.json`, `pnpm-lock.yaml`, `lib/api/types.ts`, `i18n/es.ts`, `test/fixtures.ts` |
| 2 | `features/shipments/api.ts` | `features/files/api.ts` (`fileKeys.url`, `useSignedFileUrl`) |
| 3 | `features/shipments/schemas/form.ts`, `features/shipments/schemas/errors.ts` | — |
| 4 | `features/shipments/schemas/actions.ts` | — |
| 5 | `features/shipments/{columns.tsx,ShipmentsTable.tsx,ForceDeleteDialog.tsx}`, página `albaranes` | `components/data/DataTable.tsx`, `features/navigation/nav.ts`, `features/pharmacies/PharmacyDetail.tsx`, `features/centers/CenterDetail.tsx` |
| 6 | `features/shipments/{ShipmentFormFields.tsx,ShipmentItemsEditor.tsx}` | — |
| 7 | `features/shipments/{ShipmentForm.tsx,ShipmentEditView.tsx}`, páginas `albaranes/nuevo` y `albaranes/[id]/editar` | — |
| 8 | `features/shipments/SignaturePad.tsx` | — |
| 9 | `features/shipments/{ShipmentSummary.tsx,ShipmentItemsTable.tsx,ShipmentTemperatures.tsx,ShipmentPhotos.tsx,ShipmentDelivery.tsx,ShipmentHistory.tsx,summary.ts}` | — |
| 10 | `features/shipments/dialogs/{ActionDialog.tsx,useActionRunner.ts,MomentAndTemperatures.tsx,DepartDialog.tsx,DeliverDialog.tsx,ReasonDialog.tsx,ReturnDialog.tsx,TemperatureDialog.tsx}` | — |
| 11 | `features/shipments/{timeline.ts,ShipmentTimeline.tsx,ShipmentDetail.tsx}`, página `albaranes/[id]` | — |
| 12 | `features/users/api.test.tsx` | `features/centers/CenterDetail.tsx`, `features/users/{UserDetail.tsx,api.ts}`, `features/pharmacies/PharmacyDetail.tsx` (comentario) |
| 13 | — | `CLAUDE.md`, `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md` |

(Todas las rutas de código son relativas a `web/src/`.)

---

### Tarea 1: Dependencia de la firma, tipos, etiquetas, textos, fechas locales y datos de prueba

**Archivos:**
- Crear:
  - `web/src/features/shipments/labels.ts`
  - `web/src/lib/dateTime.ts`
- Modificar:
  - `web/package.json` y `web/pnpm-lock.yaml` (`signature_pad`)
  - `web/src/lib/api/types.ts` (tipos de albaranes)
  - `web/src/i18n/es.ts` (`nav.shipments`, `pharmacies.tabs.shipments`, `centers.tabs.shipments`, `shipments`)
  - `web/src/test/fixtures.ts` (`makeShipment`, `makeShipmentListItem`, `NO_SHIPMENT_ABILITIES`)
- Test:
  - `web/src/features/shipments/labels.test.ts`
  - `web/src/lib/dateTime.test.ts`

**Interfaces:**
- Consume: `ChipColor` (`components/data/StatusChip.tsx`), `FilterOption` (`components/data/FilterSelect.tsx`).
- Produce:
  - Tipos en `@/lib/api/types`: `ShipmentType`, `ShipmentStatus`, `CoolerType`, `NamedRef`, `ShipmentListItem`, `ShipmentItem`, `ShipmentTemperatureLog`, `TemperatureRange`, `ShipmentSignature`, `ShipmentPhoto`, `ShipmentStatusChange`, `ShipmentAbility`, `ShipmentAbilities`, `Shipment`, `ShipmentItemPayload`, `ShipmentPayload`.
  - `labels.ts`: `SHIPMENT_STATUSES`, `FINAL_STATUSES`, `SELECTABLE_TYPES`, `type SelectableShipmentType = 'residencia' | 'clinica'`, `STATUS_COLORS`, `statusLabel(status)`, `typeLabel(type)`, `coolerLabel(cooler)`, `STATUS_OPTIONS`, `TYPE_OPTIONS`, `isFinal(status)`.
  - `lib/dateTime.ts`: `toDateTimeLocal(iso: string | null | undefined): string`, `fromDateTimeLocal(value: string): string | null`.
  - `es.shipments` (todos los textos del módulo), `es.nav.shipments`, `es.pharmacies.tabs.shipments`, `es.centers.tabs.shipments`.
  - `makeShipment(overrides?)`, `makeShipmentListItem(overrides?)`, `NO_SHIPMENT_ABILITIES` en `@/test/fixtures`.

- [ ] **Paso 1: Instalar la librería de firma**

```bash
pnpm add signature_pad@^5.1.4
```

`signature_pad` 5 trae sus tipos (`dist/types/signature_pad.d.ts`) y exporta la clase por defecto. No hace falta `@types/signature_pad`.

- [ ] **Paso 2: Escribir las pruebas que fallan**

`web/src/lib/dateTime.test.ts`:

```ts
import { fromDateTimeLocal, toDateTimeLocal } from './dateTime'

describe('fechas de los campos datetime-local', () => {
  it('convierte la hora local del campo a ISO en UTC', () => {
    expect(fromDateTimeLocal('2026-10-10T08:30')).toBe(new Date(2026, 9, 10, 8, 30).toISOString())
    expect(fromDateTimeLocal('2026-10-10T08:30:15')).toBe(new Date(2026, 9, 10, 8, 30, 15).toISOString())
  })

  it('ida y vuelta sin mover la hora, también el día del cambio de hora', () => {
    for (const value of ['2026-10-10T08:30', '2026-03-29T03:15', '2026-10-25T02:45', '2026-12-31T23:59']) {
      expect(toDateTimeLocal(fromDateTimeLocal(value))).toBe(value)
    }
  })

  it('un ISO de la API se pinta en la hora local y vuelve al mismo instante', () => {
    const iso = '2026-10-10T06:00:00+00:00'

    expect(toDateTimeLocal(iso)).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/)
    expect(new Date(fromDateTimeLocal(toDateTimeLocal(iso)) ?? '').getTime()).toBe(new Date(iso).getTime())
  })

  it('vacío o inválido', () => {
    expect(fromDateTimeLocal('')).toBeNull()
    expect(fromDateTimeLocal('mañana')).toBeNull()
    expect(fromDateTimeLocal('2026-02-31T10:00')).toBeNull()
    expect(toDateTimeLocal(null)).toBe('')
    expect(toDateTimeLocal(undefined)).toBe('')
    expect(toDateTimeLocal('no es una fecha')).toBe('')
  })
})
```

`web/src/features/shipments/labels.test.ts`:

```ts
import { es } from '@/i18n/es'

import {
  FINAL_STATUSES,
  isFinal,
  SHIPMENT_STATUSES,
  STATUS_COLORS,
  STATUS_OPTIONS,
  statusLabel,
  TYPE_OPTIONS,
  typeLabel,
} from './labels'

describe('etiquetas de los albaranes', () => {
  it('cada estado tiene etiqueta en español y color', () => {
    for (const status of SHIPMENT_STATUSES) {
      expect(statusLabel(status)).toBe(es.shipments.statuses[status])
      expect(STATUS_COLORS[status]).toBeDefined()
    }
    expect(STATUS_OPTIONS.map(option => option.label)).toEqual([
      'Borrador',
      'Pendiente',
      'En ruta',
      'Entregado',
      'Fallido',
      'Cancelado',
      'Devuelto',
    ])
  })

  it('solo se ofrecen Residencia y Clínica: domicilio queda fuera del hito', () => {
    expect(TYPE_OPTIONS).toEqual([
      { value: 'residencia', label: 'Residencia' },
      { value: 'clinica', label: 'Clínica' },
    ])
    expect(typeLabel('domicilio')).toBe('Domicilio')
  })

  it('distingue los estados finales', () => {
    expect(FINAL_STATUSES).toEqual(['delivered', 'failed', 'cancelled', 'returned'])
    expect(isFinal('delivered')).toBe(true)
    expect(isFinal('in_transit')).toBe(false)
    expect(isFinal('draft')).toBe(false)
  })
})
```

- [ ] **Paso 3: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/lib/dateTime.test.ts src/features/shipments`
Resultado esperado: FAIL («Failed to resolve import "./dateTime"» y «"./labels"»).

- [ ] **Paso 4: Tipos**

Añadir al final de `web/src/lib/api/types.ts`:

```ts
export type ShipmentType = 'residencia' | 'clinica' | 'domicilio'

export type ShipmentStatus = 'draft' | 'pending' | 'in_transit' | 'delivered' | 'failed' | 'cancelled' | 'returned'

export type CoolerType = 'room' | 'cold_chain'

/** Referencia a otro registro en las respuestas de albaranes (`name` de un usuario = nombre y apellidos). */
export type NamedRef = { id: number; name: string }

export type ShipmentListItem = {
  id: number
  uuid: string
  code: string
  type: ShipmentType
  status: ShipmentStatus
  scheduled_at: string | null
  pharmacy: NamedRef
  /** `null` solo en `domicilio`, que la API aún no admite. */
  center: NamedRef | null
  driver: NamedRef | null
  items_count: number
  created_at: string
  deleted_at: string | null
}

export type ShipmentItem = {
  id: number
  position: number
  name: string
  national_code: string | null
  quantity: number
  batch: string | null
  /** `YYYY-MM-DD`. */
  expiry_date: string | null
  requires_cold_chain: boolean
  is_returned: boolean
  return_reason: string | null
  notes: string | null
}

export type ShipmentTemperatureLog = {
  id: number
  cooler_type: CoolerType
  temp_celsius: number
  recorded_at: string
  /** Calculado por la API al guardar con el rango de entonces. */
  is_out_of_range: boolean
  source: 'manual' | 'sensor'
  recorded_by: NamedRef | null
  notes: string | null
}

export type TemperatureRange = { min: number; max: number }

export type ShipmentSignature = {
  signer_name: string
  signer_id_document: string | null
  signed_at: string
  /** La imagen se pide con `GET /files/{file_id}/url`. */
  file_id: number
}

export type ShipmentPhoto = {
  id: number
  file_id: number
  original_name: string
  created_at: string
  uploaded_by: NamedRef | null
}

export type ShipmentStatusChange = {
  id: number
  /** `null` en la creación. */
  from_status: ShipmentStatus | null
  to_status: ShipmentStatus
  reason: string | null
  changed_at: string
  changed_by: NamedRef | null
}

export type ShipmentAbility =
  | 'update'
  | 'delete'
  | 'publish'
  | 'depart'
  | 'deliver'
  | 'fail'
  | 'return'
  | 'cancel'
  | 'add_temperature'
  | 'add_photo'
  | 'download_pdf'

/** Lo que puede hacer quien consulta: permiso + estado + no borrado (contrato 5A). */
export type ShipmentAbilities = Record<ShipmentAbility, boolean>

export type Shipment = {
  id: number
  uuid: string
  code: string
  type: ShipmentType
  status: ShipmentStatus
  pharmacy: NamedRef
  center: (NamedRef & { address: string | null; city: string | null }) | null
  /** `email` solo llega si quien consulta tiene `users.view`. */
  driver: (NamedRef & { email?: string | null }) | null
  scheduled_at: string | null
  departed_at: string | null
  arrived_at: string | null
  completed_at: string | null
  num_packages: number
  num_containers: number
  container_serials: string | null
  has_food_box: boolean
  has_diapers: boolean
  other_products: string | null
  documentation_included: boolean
  has_room_cooler: boolean
  room_cooler_serial: string | null
  has_cold_chain_cooler: boolean
  cold_chain_cooler_serial: string | null
  notes: string | null
  items: ShipmentItem[]
  temperature_logs: ShipmentTemperatureLog[]
  temperature_ranges: Record<CoolerType, TemperatureRange>
  signature: ShipmentSignature | null
  photos: ShipmentPhoto[]
  status_history: ShipmentStatusChange[]
  abilities: ShipmentAbilities
  created_by: NamedRef | null
  created_at: string
  updated_at: string
  deleted_at: string | null
}

export type ShipmentItemPayload = {
  /** Con `id` se actualiza la línea; sin él se crea. Las que no se envían se borran. */
  id?: number
  name: string
  national_code: string | null
  quantity: number
  batch: string | null
  expiry_date: string | null
  requires_cold_chain: boolean
  notes: string | null
}

/** Cuerpo completo de `POST /shipments` y `PUT /shipments/{id}` (no hay actualización parcial). */
export type ShipmentPayload = {
  type: 'residencia' | 'clinica'
  pharmacy_id: number
  center_id: number
  driver_id: number | null
  scheduled_at: string | null
  num_packages: number
  num_containers: number
  container_serials: string | null
  has_food_box: boolean
  has_diapers: boolean
  other_products: string | null
  documentation_included: boolean
  has_room_cooler: boolean
  room_cooler_serial: string | null
  has_cold_chain_cooler: boolean
  cold_chain_cooler_serial: string | null
  notes: string | null
  items: ShipmentItemPayload[]
  publish: boolean
}
```

- [ ] **Paso 5: Fechas locales**

`web/src/lib/dateTime.ts`:

```ts
const pad = (value: number) => String(value).padStart(2, '0')

const LOCAL_PATTERN = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/

/**
 * ISO de la API → valor de `<input type="datetime-local">` (`YYYY-MM-DDTHH:mm`) en la hora local del navegador.
 * `''` si no hay fecha o no es válida. Los segundos se pierden: quien reenvía el valor sin tocarlo debe reenviar el
 * ISO original (ver `toShipmentPayload`).
 */
export function toDateTimeLocal(iso: string | null | undefined): string {
  if (!iso) return ''

  const date = new Date(iso)

  if (Number.isNaN(date.getTime())) return ''

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/** Valor de `datetime-local` (hora local del navegador) → ISO en UTC para la API; `null` si está vacío o no es válido. */
export function fromDateTimeLocal(value: string): string | null {
  const match = LOCAL_PATTERN.exec(value.trim())

  if (!match) return null

  const [, year, month, day, hour, minute, second] = match
  const date = new Date(
    Number(year),
    Number(month) - 1,
    Number(day),
    Number(hour),
    Number(minute),
    Number(second ?? 0)
  )

  // `new Date` corrige los desbordes (31 de febrero → 3 de marzo): se rechazan.
  if (date.getMonth() !== Number(month) - 1 || date.getDate() !== Number(day)) return null

  return date.toISOString()
}
```

- [ ] **Paso 6: Textos**

En `web/src/i18n/es.ts`:

1. En `nav`, tras `centers: 'Centros',`, añadir `shipments: 'Albaranes',`.
2. En `pharmacies.tabs`, sustituir `tabs: { summary: 'Resumen', users: 'Usuarios', centers: 'Centros', documents: 'Documentos' },` por:

```ts
    tabs: {
      summary: 'Resumen',
      users: 'Usuarios',
      centers: 'Centros',
      shipments: 'Albaranes',
      documents: 'Documentos',
    },
```

3. En `centers.tabs`, sustituir `tabs: { summary: 'Resumen', pharmacies: 'Farmacias', technicians: 'Técnicos', documents: 'Documentos' },` por:

```ts
    tabs: {
      summary: 'Resumen',
      pharmacies: 'Farmacias',
      technicians: 'Técnicos',
      shipments: 'Albaranes',
      documents: 'Documentos',
    },
```

4. Añadir la sección `shipments` al final del objeto, tras `centerInvitations` (antes de `} as const`):

```ts
  shipments: {
    title: 'Albaranes',
    detailTitle: 'Albarán',
    new: 'Nuevo albarán',
    edit: 'Editar albarán',
    editTitle: (code: string) => `Editar ${code}`,
    statuses: {
      draft: 'Borrador',
      pending: 'Pendiente',
      in_transit: 'En ruta',
      delivered: 'Entregado',
      failed: 'Fallido',
      cancelled: 'Cancelado',
      returned: 'Devuelto',
    },
    types: { residencia: 'Residencia', clinica: 'Clínica', domicilio: 'Domicilio' },
    coolers: { room: 'Nevera ambiente', cold_chain: 'Nevera de cadena de frío' },
    columns: {
      code: 'Código',
      type: 'Tipo',
      center: 'Centro',
      pharmacy: 'Farmacia',
      driver: 'Conductor',
      scheduledAt: 'Programado',
      items: 'Líneas',
    },
    filters: {
      type: 'Tipo',
      pharmacy: 'Farmacia',
      center: 'Centro',
      driver: 'Conductor',
      dateFrom: 'Desde',
      dateTo: 'Hasta',
    },
    noDriver: 'Sin asignar',
    noCenter: 'Sin centro',
    showTrashed: 'Ver eliminados',
    restore: 'Restaurar',
    restoreAria: (code: string) => `Restaurar ${code}`,
    restored: (code: string) => `${code} vuelve a estar en la lista de albaranes.`,
    forceDelete: 'Eliminar definitivamente',
    forceDeleteAria: (code: string) => `Eliminar definitivamente ${code}`,
    forceDeleteConfirm: (code: string) =>
      `Se borrarán ${code}, su firma y sus fotos, y no se podrá recuperar. Escribe el código del albarán para confirmarlo.`,
    forceDeleteCode: 'Código del albarán',
    forceDeleted: (code: string) => `${code} eliminado definitivamente.`,
    sections: {
      destination: 'Destino',
      schedule: 'Programación',
      load: 'Carga',
      items: 'Líneas',
      notes: 'Notas',
    },
    fields: {
      type: 'Tipo',
      pharmacy_id: 'Farmacia',
      center_id: 'Centro',
      driver_id: 'Conductor',
      scheduled_at: 'Fecha y hora programada',
      num_packages: 'Bultos',
      num_containers: 'Contenedores',
      container_serials: 'Números de serie de los contenedores',
      has_food_box: 'Caja de alimentación',
      has_diapers: 'Pañales',
      other_products: 'Otros productos',
      documentation_included: 'Documentación incluida',
      has_room_cooler: 'Nevera ambiente',
      room_cooler_serial: 'Número de serie de la nevera ambiente',
      has_cold_chain_cooler: 'Nevera de cadena de frío',
      cold_chain_cooler_serial: 'Número de serie de la nevera de cadena de frío',
      notes: 'Observaciones',
    },
    item: {
      name: 'Medicamento o producto',
      national_code: 'Código nacional',
      quantity: 'Cantidad',
      batch: 'Lote',
      expiry_date: 'Caducidad',
      requires_cold_chain: 'Cadena de frío',
      notes: 'Notas de la línea',
    },
    addItem: 'Añadir línea',
    removeItemAria: (n: number) => `Quitar la línea ${n}`,
    itemTitle: (n: number) => `Línea ${n}`,
    itemsHelp: 'Las líneas que dejes sin rellenar no se guardan.',
    noItems: 'Este albarán no tiene líneas.',
    chooseCenterFirst: 'Elige antes la farmacia.',
    noCenters: 'Esta farmacia no atiende ningún centro que puedas ver.',
    centersError: 'No se han podido cargar los centros.',
    noCandidates: 'Ningún usuario activo con permiso para entregar ve esta farmacia.',
    candidatesError: 'No se han podido cargar los conductores.',
    driverRequiredToPublish: 'Elige un conductor para publicar el albarán.',
    driverRequiredPending: 'Un albarán pendiente debe tener conductor.',
    saveDraft: 'Guardar borrador',
    saveAndPublish: 'Guardar y publicar',
    saveChanges: 'Guardar cambios',
    savedDraft: 'Albarán guardado como borrador.',
    savedPublished: 'Albarán guardado y publicado.',
    savedChanges: 'Cambios guardados.',
    unsavedConfirm: 'Hay cambios sin guardar. ¿Salir de todos modos?',
    notEditable: 'Este albarán ya no se puede editar en su estado actual.',
    backToDetail: 'Volver al albarán',
    validation: {
      dateTime: 'Introduce una fecha y hora válidas.',
      future: 'La fecha y hora no pueden ser futuras.',
      quantity: 'Introduce una cantidad entera entre 1 y 99999.',
      maxItems: 'Un albarán admite como máximo 200 líneas.',
      temperature: 'Introduce una temperatura entre -30 y 60 °C, con 2 decimales como máximo.',
      temperatureRequired: 'Indica la temperatura de esta nevera.',
      cooler: 'Elige una nevera que lleve el albarán.',
      signatureRequired: 'Falta la firma de quien recibe.',
      photoType: 'La foto debe ser una imagen JPG, PNG o WEBP.',
      photoSize: 'La foto supera los 10 MB.',
    },
    actions: {
      publish: 'Publicar',
      depart: 'Registrar salida',
      deliver: 'Entregar',
      fail: 'Marcar fallida',
      return: 'Devolución',
      cancel: 'Cancelar albarán',
      pdf: 'PDF',
    },
    done: {
      publish: 'Albarán publicado.',
      depart: 'Salida registrada.',
      deliver: 'Entrega registrada.',
      fail: 'Entrega marcada como fallida.',
      return: 'Devolución registrada.',
      cancel: 'Albarán cancelado.',
    },
    publishTitle: 'Publicar albarán',
    publishConfirm: (code: string, driver: string) =>
      `${code} pasará a «Pendiente» y se avisará por email a ${driver}. ¿Continuar?`,
    publishNeedsDriver: 'Este albarán no tiene conductor. Edítalo y asigna uno antes de publicarlo.',
    deleteTitle: 'Eliminar albarán',
    deleteConfirm: (code: string) =>
      `Se enviará ${code} a la papelera. Quien tenga permiso podrá restaurarlo desde «Ver eliminados». ¿Continuar?`,
    deleted: 'Albarán enviado a la papelera.',
    pdfError: 'No se ha podido descargar el PDF. Inténtalo de nuevo.',
    route: (pharmacy: string, center: string) => `${pharmacy} → ${center}`,
    headerMeta: (driver: string, scheduled: string) => `Conductor: ${driver} · Programado: ${scheduled}`,
    tabs: {
      summary: 'Resumen',
      items: 'Líneas',
      temperatures: 'Temperaturas',
      photos: 'Fotos',
      delivery: 'Entrega',
      history: 'Historial',
    },
    timeline: {
      label: 'Hitos del albarán',
      created: 'Creado',
      published: 'Publicado',
      inTransit: 'En ruta',
      delivered: 'Entregado',
      failed: 'Fallido',
      returned: 'Devuelto',
      cancelled: 'Cancelado',
    },
    summary: {
      destination: 'Destino y origen',
      center: 'Centro',
      address: 'Dirección',
      pharmacy: 'Farmacia',
      driver: 'Conductor',
      driverEmail: 'Email del conductor',
      times: 'Tiempos',
      scheduledAt: 'Programado',
      departedAt: 'Salida',
      arrivedAt: 'Llegada',
      completedAt: 'Cierre',
      createdBy: 'Creado por',
      load: 'Carga y neveras',
      withSerial: (serial: string) => `Sí · n.º ${serial}`,
      notes: 'Observaciones',
      reason: 'Motivo',
    },
    itemsTable: {
      position: 'N.º',
      status: 'Estado',
      returned: 'Devuelta',
      returnedWithReason: (reason: string) => `Devuelta: ${reason}`,
    },
    temperatures: {
      empty: 'Todavía no hay lecturas de temperatura.',
      add: 'Añadir lectura',
      addTitle: 'Nueva lectura de temperatura',
      added: 'Lectura guardada.',
      noCoolers: 'Este albarán no lleva neveras.',
      ranges: (room: string, coldChain: string) => `Rangos: ambiente ${room} · cadena de frío ${coldChain}.`,
      range: (min: string, max: string) => `${min}–${max} °C`,
      value: (celsius: string) => `${celsius} °C`,
      outOfRange: 'Fuera de rango',
      columns: {
        cooler: 'Nevera',
        temperature: 'Temperatura',
        recordedAt: 'Fecha',
        recordedBy: 'Registrada por',
        notes: 'Notas',
      },
      fields: {
        cooler_type: 'Nevera',
        temp_celsius: 'Temperatura (°C)',
        recorded_at: 'Fecha y hora de la lectura',
        notes: 'Notas',
      },
      unknownUser: 'Usuario eliminado',
    },
    photos: {
      empty: 'Todavía no hay fotos.',
      upload: 'Subir foto',
      uploading: 'Subiendo foto',
      uploaded: 'Foto subida.',
      max: 'Este albarán ya tiene 20 fotos, el máximo.',
      openAria: (name: string) => `Abrir ${name}`,
      meta: (date: string, by: string) => `${date} · ${by}`,
      unknownUploader: 'un usuario eliminado',
      loadError: 'No se ha podido cargar la foto.',
    },
    delivery: {
      signature: 'Firma de quien recibe',
      signatureAlt: (name: string) => `Firma de ${name}`,
      signerName: 'Recibe',
      signerId: 'DNI',
      signedAt: 'Fecha de la firma',
    },
    history: {
      empty: 'Sin cambios de estado.',
      columns: { date: 'Fecha', change: 'Cambio', by: 'Usuario', reason: 'Motivo' },
      created: (to: string) => `Creado como «${to}»`,
      change: (from: string, to: string) => `${from} → ${to}`,
      unknownUser: 'Usuario eliminado',
    },
    dialogs: {
      occurredAt: 'Fecha y hora',
      occurredAtHelp: 'Déjala vacía si ha sido ahora.',
      roomTemp: 'Temperatura de la nevera ambiente (°C)',
      coldChainTemp: 'Temperatura de la nevera de cadena de frío (°C)',
      departTitle: 'Registrar salida',
      deliverTitle: 'Registrar entrega',
      signerName: 'Nombre de quien recibe',
      signerId: 'DNI de quien recibe',
      signature: 'Firma',
      clearSignature: 'Borrar firma',
      signatureHelp: 'Firma con el dedo o con el ratón dentro del recuadro.',
      photo: 'Foto de la entrega (opcional)',
      choosePhoto: 'Añadir foto',
      removePhoto: 'Quitar foto',
      failTitle: 'Marcar entrega fallida',
      returnTitle: 'Registrar devolución',
      cancelTitle: 'Cancelar albarán',
      reason: 'Motivo',
      reasonOptional: 'Motivo (opcional)',
      returnedItems: 'Líneas devueltas',
      returnedItemsHelp: 'Marca las líneas que vuelven a la farmacia.',
      back: 'Volver',
    },
  },
```

- [ ] **Paso 7: Etiquetas**

`web/src/features/shipments/labels.ts`:

```ts
import type { FilterOption } from '@/components/data/FilterSelect'
import type { ChipColor } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { CoolerType, ShipmentStatus, ShipmentType } from '@/lib/api/types'

const t = es.shipments

export const SHIPMENT_STATUSES: readonly ShipmentStatus[] = [
  'draft',
  'pending',
  'in_transit',
  'delivered',
  'failed',
  'cancelled',
  'returned',
]

export const FINAL_STATUSES: readonly ShipmentStatus[] = ['delivered', 'failed', 'cancelled', 'returned']

/** Tipos que se pueden elegir: `domicilio` existe en la base de datos, pero queda fuera del hito 5 (spec §1). */
export const SELECTABLE_TYPES = ['residencia', 'clinica'] as const
export type SelectableShipmentType = (typeof SELECTABLE_TYPES)[number]

export const STATUS_COLORS: Record<ShipmentStatus, ChipColor> = {
  draft: 'default',
  pending: 'warning',
  in_transit: 'info',
  delivered: 'success',
  failed: 'error',
  cancelled: 'default',
  returned: 'error',
}

export const statusLabel = (status: ShipmentStatus): string => t.statuses[status]

export const typeLabel = (type: ShipmentType): string => t.types[type]

export const coolerLabel = (cooler: CoolerType): string => t.coolers[cooler]

export const STATUS_OPTIONS: FilterOption<ShipmentStatus>[] = SHIPMENT_STATUSES.map(value => ({
  value,
  label: statusLabel(value),
}))

export const TYPE_OPTIONS: FilterOption<SelectableShipmentType>[] = SELECTABLE_TYPES.map(value => ({
  value,
  label: typeLabel(value),
}))

export function isFinal(status: ShipmentStatus): boolean {
  return FINAL_STATUSES.includes(status)
}
```

- [ ] **Paso 8: Datos de prueba**

En `web/src/test/fixtures.ts`, añadir `Shipment`, `ShipmentAbilities` y `ShipmentListItem` al `import type` de `@/lib/api/types` (manteniendo el orden alfabético) y, al final del archivo:

```ts
export const NO_SHIPMENT_ABILITIES: ShipmentAbilities = {
  update: false,
  delete: false,
  publish: false,
  depart: false,
  deliver: false,
  fail: false,
  return: false,
  cancel: false,
  add_temperature: false,
  add_photo: false,
  download_pdf: false,
}

/** Un borrador con una línea, nevera ambiente y conductor, como lo devuelve `GET /shipments/{id}`. */
export function makeShipment(overrides: Partial<Shipment> = {}): Shipment {
  return {
    id: 12,
    uuid: '0b6d3c1e-2f7a-4c55-9a51-3c4b8a1d2e70',
    code: 'ALB-2026-0007',
    type: 'residencia',
    status: 'draft',
    pharmacy: { id: 10, name: 'Farmacia Centro' },
    center: { id: 5, name: 'Residencia Los Olivos', address: 'Calle Mayor 10', city: 'Valencia' },
    driver: { id: 7, name: 'Ana Ruiz', email: 'ana@farmacia.com' },
    scheduled_at: '2026-10-10T08:00:00+00:00',
    departed_at: null,
    arrived_at: null,
    completed_at: null,
    num_packages: 2,
    num_containers: 1,
    container_serials: 'C-1',
    has_food_box: false,
    has_diapers: true,
    other_products: null,
    documentation_included: true,
    has_room_cooler: true,
    room_cooler_serial: 'R-9',
    has_cold_chain_cooler: false,
    cold_chain_cooler_serial: null,
    notes: null,
    items: [
      {
        id: 5,
        position: 0,
        name: 'Omeprazol 20 mg',
        national_code: '123456',
        quantity: 2,
        batch: 'L1',
        expiry_date: '2027-01-31',
        requires_cold_chain: false,
        is_returned: false,
        return_reason: null,
        notes: null,
      },
    ],
    temperature_logs: [],
    temperature_ranges: { room: { min: 15, max: 25 }, cold_chain: { min: 2, max: 8 } },
    signature: null,
    photos: [],
    status_history: [
      {
        id: 1,
        from_status: null,
        to_status: 'draft',
        reason: null,
        changed_at: '2026-10-09T09:00:00+00:00',
        changed_by: { id: 1, name: 'Ana López' },
      },
    ],
    abilities: {
      ...NO_SHIPMENT_ABILITIES,
      update: true,
      delete: true,
      publish: true,
      cancel: true,
      add_temperature: true,
      add_photo: true,
      download_pdf: true,
    },
    created_by: { id: 1, name: 'Ana López' },
    created_at: '2026-10-09T09:00:00+00:00',
    updated_at: '2026-10-09T09:00:00+00:00',
    deleted_at: null,
    ...overrides,
  }
}

export function makeShipmentListItem(overrides: Partial<ShipmentListItem> = {}): ShipmentListItem {
  return {
    id: 12,
    uuid: '0b6d3c1e-2f7a-4c55-9a51-3c4b8a1d2e70',
    code: 'ALB-2026-0007',
    type: 'residencia',
    status: 'pending',
    scheduled_at: '2026-10-10T08:00:00+00:00',
    pharmacy: { id: 10, name: 'Farmacia Centro' },
    center: { id: 5, name: 'Residencia Los Olivos' },
    driver: { id: 7, name: 'Ana Ruiz' },
    items_count: 3,
    created_at: '2026-10-09T09:00:00+00:00',
    deleted_at: null,
    ...overrides,
  }
}
```

- [ ] **Paso 9: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/lib/dateTime.test.ts src/features/shipments && pnpm typecheck`
Resultado esperado: PASS y sin errores de tipos.

- [ ] **Paso 10: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): tipos, etiquetas y textos de los albaranes; fechas locales y firma

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: API de albaranes y URL firmada de las imágenes

**Archivos:**
- Crear:
  - `web/src/features/shipments/api.ts`
- Modificar:
  - `web/src/features/files/api.ts` (`fileKeys.url`, `useSignedFileUrl`)
- Test:
  - `web/src/features/shipments/api.test.tsx`
  - `web/src/features/files/api.test.tsx`

**Interfaces:**
- Consume: `useApi()`, `toListQuery`, `ListParams`, `filenameFrom` (`features/files/download.ts`), `centerKeys` y `type CenterChoice` (`features/centers/api.ts`), `userKeys` (`features/users/api.ts`), `fullName` (`lib/format.ts`), tipos de la tarea 1.
- Produce:
  - `type ShipmentFilters = { status: string; type: string; pharmacy_id: string; center_id: string; driver_id: string; date_from: string; date_to: string; trashed: '' | 'only' }`, `EMPTY_SHIPMENT_FILTERS`, `type ShipmentListParams = ListParams<ShipmentFilters>`.
  - `type ShipmentAction = 'publish' | 'depart' | 'deliver' | 'fail' | 'return' | 'cancel'`, `type TransitionBody = Record<string, unknown> | FormData`, `type TemperatureBody = { cooler_type: CoolerType; temp_celsius: number; recorded_at?: string; notes?: string }`.
  - `shipmentKeys = { all, lists, list(params), detail(id), driverCandidates(pharmacyId) }`.
  - Consultas: `useShipments(params)`, `useShipment(id, enabled?)`, `useDriverCandidates(pharmacyId: number | null) → NamedRef[]`, `usePharmacyCenterChoices(pharmacyId: number | null) → CenterChoice[]`, `useDriverChoices(enabled) → NamedRef[]`.
  - Mutaciones (`mutateAsync`; las que devuelven la ficha la guardan en `shipmentKeys.detail(id)` e invalidan `shipmentKeys.lists`): `useCreateShipment()(payload) → Shipment`, `useUpdateShipment(id)(payload) → Shipment`, `useShipmentTransition(id)({action, body?}) → Shipment` (si falla, vuelve a pedir la ficha), `useAddTemperature(id)(body) → Shipment`, `useUploadShipmentPhoto(id)(file) → Shipment`, `useDeleteShipment(id)() → void`, `useRestoreShipment()({id}) → Shipment`, `useForceDeleteShipment()({id}) → void`, `useDownloadShipmentPdf(id)(code) → {blob, filename}`.
  - `fileKeys.url(id)`, `SIGNED_URL_STALE_MS = 240_000`, `useSignedFileUrl(id: number | null) → string` en `features/files/api.ts`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/api.test.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeShipment } from '@/test/fixtures'

import {
  EMPTY_SHIPMENT_FILTERS,
  shipmentKeys,
  useCreateShipment,
  useDeleteShipment,
  useDownloadShipmentPdf,
  useDriverCandidates,
  useDriverChoices,
  useForceDeleteShipment,
  usePharmacyCenterChoices,
  useShipments,
  useShipmentTransition,
  useUploadShipmentPhoto,
} from './api'

const get = vi.fn()
const post = vi.fn()
const put = vi.fn()
const del = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, post, put, delete: del }) }))

const page = <T,>(data: T[]) => ({ data, meta: { current_page: 1, per_page: 100, total: data.length, last_page: 1 } })

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('API de albaranes', () => {
  beforeEach(() => vi.clearAllMocks())

  it('el listado envía búsqueda, orden, filtros y rango de fechas', async () => {
    get.mockResolvedValue({ data: page([]) })
    const { wrapper } = setup()

    const { result } = renderHook(
      () =>
        useShipments({
          page: 1,
          perPage: 25,
          search: 'ALB-2026',
          sort: '-scheduled_at',
          filters: { ...EMPTY_SHIPMENT_FILTERS, status: 'pending', pharmacy_id: '10', date_from: '2026-10-01' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledWith('/shipments', {
      params: {
        page: 1,
        per_page: 25,
        search: 'ALB-2026',
        sort: '-scheduled_at',
        'filter[status]': 'pending',
        'filter[type]': undefined,
        'filter[pharmacy_id]': '10',
        'filter[center_id]': undefined,
        'filter[driver_id]': undefined,
        'filter[date_from]': '2026-10-01',
        'filter[date_to]': undefined,
        'filter[trashed]': undefined,
      },
    })
  })

  it('sin farmacia no pide candidatos ni centros; con farmacia los pide para ella', async () => {
    get.mockImplementation((url: string) =>
      Promise.resolve(
        url === '/centers'
          ? { data: page([{ id: 5, nombre_centro: 'Residencia Los Olivos' }]) }
          : { data: { data: [{ id: 7, name: 'Ana Ruiz' }] } }
      )
    )
    const { wrapper } = setup()

    const { rerender, result } = renderHook(
      ({ pharmacyId }: { pharmacyId: number | null }) => ({
        drivers: useDriverCandidates(pharmacyId),
        centers: usePharmacyCenterChoices(pharmacyId),
      }),
      { wrapper, initialProps: { pharmacyId: null as number | null } }
    )
    expect(get).not.toHaveBeenCalled()

    rerender({ pharmacyId: 10 })
    await waitFor(() => expect(result.current.drivers.isSuccess && result.current.centers.isSuccess).toBe(true))

    expect(get).toHaveBeenCalledWith('/shipments/driver-candidates', { params: { pharmacy_id: 10 } })
    expect(get).toHaveBeenCalledWith('/centers', {
      params: { per_page: 100, sort: 'nombre_centro', 'filter[pharmacy]': 10 },
    })
    expect(result.current.drivers.data).toEqual([{ id: 7, name: 'Ana Ruiz' }])
    expect(result.current.centers.data).toEqual([{ id: 5, nombre_centro: 'Residencia Los Olivos' }])
  })

  it('el filtro de conductor lista usuarios con nombre completo solo si se habilita', async () => {
    get.mockResolvedValue({ data: page([{ id: 7, name: 'Ana', last_name: 'Ruiz' }]) })
    const { wrapper } = setup()

    const { result, rerender } = renderHook(({ enabled }: { enabled: boolean }) => useDriverChoices(enabled), {
      wrapper,
      initialProps: { enabled: false },
    })
    expect(get).not.toHaveBeenCalled()

    rerender({ enabled: true })
    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledWith('/users', { params: { per_page: 100, sort: 'name' } })
    expect(result.current.data).toEqual([{ id: 7, name: 'Ana Ruiz' }])
  })

  it('crear guarda la ficha en caché y marca los listados como desfasados', async () => {
    const shipment = makeShipment()
    post.mockResolvedValue({ data: { data: shipment } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useCreateShipment(), { wrapper })
    const payload = { publish: false } as Parameters<typeof result.current.mutateAsync>[0]
    await act(() => result.current.mutateAsync(payload))

    expect(post).toHaveBeenCalledWith('/shipments', payload)
    expect(client.getQueryData(shipmentKeys.detail(12))).toEqual(shipment)
    expect(invalidate).toHaveBeenCalledWith({ queryKey: shipmentKeys.lists })
  })

  it('las acciones van a /shipments/{id}/{acción}; la entrega en multipart con más tiempo', async () => {
    post.mockResolvedValue({ data: { data: makeShipment({ status: 'pending' }) } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useShipmentTransition(12), { wrapper })
    await act(() => result.current.mutateAsync({ action: 'publish' }))
    expect(post).toHaveBeenLastCalledWith('/shipments/12/publish', {}, undefined)

    const body = new FormData()
    body.append('signer_name', 'Marta')
    await act(() => result.current.mutateAsync({ action: 'deliver', body }))
    expect(post).toHaveBeenLastCalledWith('/shipments/12/deliver', body, { timeout: 120_000 })
  })

  it('si una acción falla vuelve a pedir la ficha (el estado puede haber cambiado)', async () => {
    post.mockRejectedValue(new Error('422'))
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useShipmentTransition(12), { wrapper })
    await act(() => result.current.mutateAsync({ action: 'depart', body: { room_temp: 20 } }).catch(() => undefined))

    expect(invalidate).toHaveBeenCalledWith({ queryKey: shipmentKeys.detail(12) })
  })

  it('sube una foto en el campo photo', async () => {
    post.mockResolvedValue({ data: { data: makeShipment() } })
    const { wrapper } = setup()
    const file = new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })

    const { result } = renderHook(() => useUploadShipmentPhoto(12), { wrapper })
    await act(() => result.current.mutateAsync(file))

    const [url, body, config] = post.mock.calls[0] as [string, FormData, { timeout: number }]
    expect(url).toBe('/shipments/12/photos')
    expect(body.get('photo')).toBe(file)
    expect(config).toEqual({ timeout: 120_000 })
  })

  it('borrar invalida los listados; el borrado definitivo además olvida la ficha', async () => {
    del.mockResolvedValue({})
    const { client, wrapper } = setup()
    client.setQueryData(shipmentKeys.detail(12), makeShipment())
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result: remove } = renderHook(() => useDeleteShipment(12), { wrapper })
    await act(() => remove.current.mutateAsync())
    expect(del).toHaveBeenLastCalledWith('/shipments/12')
    expect(invalidate).toHaveBeenCalledWith({ queryKey: shipmentKeys.lists })

    const { result: purge } = renderHook(() => useForceDeleteShipment(), { wrapper })
    await act(() => purge.current.mutateAsync({ id: 12 }))
    expect(del).toHaveBeenLastCalledWith('/shipments/12/force')
    expect(client.getQueryData(shipmentKeys.detail(12))).toBeUndefined()
  })

  it('el PDF llega como blob con el nombre de la cabecera o Albaran_{código}.pdf', async () => {
    const blob = new Blob(['%PDF'])
    get
      .mockResolvedValueOnce({
        data: blob,
        headers: { 'content-disposition': 'attachment; filename="Albaran_ALB-2026-0007.pdf"' },
      })
      .mockResolvedValueOnce({ data: blob, headers: {} })
    const { wrapper } = setup()

    const { result } = renderHook(() => useDownloadShipmentPdf(12), { wrapper })

    await expect(result.current.mutateAsync('ALB-2026-0007')).resolves.toEqual({
      blob,
      filename: 'Albaran_ALB-2026-0007.pdf',
    })
    expect(get).toHaveBeenCalledWith('/shipments/12/pdf', { responseType: 'blob', timeout: 60_000 })
    await expect(result.current.mutateAsync('ALB-2026-0008')).resolves.toEqual({
      blob,
      filename: 'Albaran_ALB-2026-0008.pdf',
    })
  })
})
```

`web/src/features/files/api.test.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { SIGNED_URL_STALE_MS, useSignedFileUrl } from './api'

const get = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get }) }))

let client: QueryClient

function wrapper({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={client}>{children}</QueryClientProvider>
}

describe('useSignedFileUrl', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  })

  it('pide la URL firmada del archivo', async () => {
    get.mockResolvedValue({ data: { data: { url: 'https://files.test/40?signature=x', expires_at: '…' } } })

    const { result } = renderHook(() => useSignedFileUrl(40), { wrapper })

    await waitFor(() => expect(result.current.data).toBe('https://files.test/40?signature=x'))
    expect(get).toHaveBeenCalledWith('/files/40/url')
  })

  it('sin archivo no pide nada', () => {
    renderHook(() => useSignedFileUrl(null), { wrapper })

    expect(get).not.toHaveBeenCalled()
  })

  it('renueva la URL antes de que caduque (5 minutos)', () => {
    expect(SIGNED_URL_STALE_MS).toBeLessThan(5 * 60_000)
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/api.test.tsx src/features/files/api.test.tsx`
Resultado esperado: FAIL («Failed to resolve import "./api"» en albaranes y «useSignedFileUrl is not a function» en archivos).

- [ ] **Paso 3: Implementar**

En `web/src/features/files/api.ts`, ampliar `fileKeys` y añadir el hook al final:

```ts
export const fileKeys = {
  all: ['files'] as const,
  list: (endpoint: string) => ['files', endpoint] as const,
  url: (id: number) => ['files', 'url', id] as const,
}
```

```ts
/** La URL firmada caduca a los 5 minutos: se da por vieja a los 4 y se renueva mientras se muestra. */
export const SIGNED_URL_STALE_MS = 4 * 60_000

/** URL firmada de un archivo para pintarlo (`<img src>`): fotos y firma de los albaranes. */
export function useSignedFileUrl(id: number | null) {
  const api = useApi()

  return useQuery({
    queryKey: fileKeys.url(id ?? 0),
    queryFn: async () =>
      (await api.get<{ data: { url: string; expires_at: string } }>(`/files/${id}/url`)).data.data.url,
    enabled: id !== null,
    staleTime: SIGNED_URL_STALE_MS,
    gcTime: SIGNED_URL_STALE_MS,
    refetchInterval: SIGNED_URL_STALE_MS,
  })
}
```

`web/src/features/shipments/api.ts`:

```ts
'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { centerKeys, type CenterChoice } from '@/features/centers/api'
import { filenameFrom } from '@/features/files/download'
import { userKeys } from '@/features/users/api'
import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  CenterListItem,
  CoolerType,
  NamedRef,
  Paginated,
  Shipment,
  ShipmentListItem,
  ShipmentPayload,
  TenantUser,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'
import { fullName } from '@/lib/format'

export type ShipmentFilters = {
  status: string
  type: string
  pharmacy_id: string
  center_id: string
  driver_id: string
  date_from: string
  date_to: string
  trashed: '' | 'only'
}
export type ShipmentListParams = ListParams<ShipmentFilters>
export type ShipmentAction = 'publish' | 'depart' | 'deliver' | 'fail' | 'return' | 'cancel'
export type TransitionBody = Record<string, unknown> | FormData
export type TemperatureBody = { cooler_type: CoolerType; temp_celsius: number; recorded_at?: string; notes?: string }

export const EMPTY_SHIPMENT_FILTERS: ShipmentFilters = {
  status: '',
  type: '',
  pharmacy_id: '',
  center_id: '',
  driver_id: '',
  date_from: '',
  date_to: '',
  trashed: '',
}

/** Firma y fotos de hasta 10 MB: más que el timeout general de 20 s. */
const UPLOAD_TIMEOUT_MS = 120_000

export const shipmentKeys = {
  all: ['shipments'] as const,
  lists: ['shipments', 'list'] as const,
  list: (params: ShipmentListParams) => [...shipmentKeys.lists, params] as const,
  detail: (id: number) => ['shipments', 'detail', id] as const,
  driverCandidates: (pharmacyId: number) => ['shipments', 'driver-candidates', pharmacyId] as const,
}

/** Listado general y pestañas «Albaranes» de farmacia y centro (con el filtro fijo en `params`). */
export function useShipments(params: ShipmentListParams) {
  const api = useApi()

  return useQuery({
    queryKey: shipmentKeys.list(params),
    queryFn: async () =>
      (await api.get<Paginated<ShipmentListItem>>('/shipments', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/** `enabled` se desactiva al borrar la ficha para que no se vuelva a pedir un albarán que ya no se ve. */
export function useShipment(id: number, enabled = true) {
  const api = useApi()

  return useQuery({
    queryKey: shipmentKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Shipment }>(`/shipments/${id}`)).data.data,
    enabled,
  })
}

/** Conductores asignables para la farmacia (spec §2). Sin farmacia no se pide nada. */
export function useDriverCandidates(pharmacyId: number | null) {
  const api = useApi()

  return useQuery({
    queryKey: shipmentKeys.driverCandidates(pharmacyId ?? 0),
    queryFn: async () =>
      (await api.get<{ data: NamedRef[] }>('/shipments/driver-candidates', { params: { pharmacy_id: pharmacyId } }))
        .data.data,
    enabled: pharmacyId !== null,
  })
}

/**
 * Centros visibles que atiende la farmacia (selector «Centro» del formulario): los 100 primeros por nombre. Cuelga de
 * `centerKeys.lists` para que los cambios de centros la refresquen.
 */
export function usePharmacyCenterChoices(pharmacyId: number | null) {
  const api = useApi()

  return useQuery({
    queryKey: [...centerKeys.lists, 'pharmacy-choices', pharmacyId ?? 0] as const,
    queryFn: async (): Promise<CenterChoice[]> =>
      (
        await api.get<Paginated<CenterListItem>>('/centers', {
          params: { per_page: 100, sort: 'nombre_centro', 'filter[pharmacy]': pharmacyId },
        })
      ).data.data.map(center => ({ id: center.id, nombre_centro: center.nombre_centro })),
    enabled: pharmacyId !== null,
  })
}

/** Usuarios para el filtro «Conductor» del listado (exige `users.view`): los 100 primeros por nombre. */
export function useDriverChoices(enabled: boolean) {
  const api = useApi()

  return useQuery({
    queryKey: [...userKeys.lists, 'driver-choices'] as const,
    queryFn: async (): Promise<NamedRef[]> =>
      (
        await api.get<Paginated<TenantUser>>('/users', { params: { per_page: 100, sort: 'name' } })
      ).data.data.map(user => ({ id: user.id, name: fullName(user) })),
    enabled,
  })
}

/** Guarda en caché la ficha que devuelve la API y marca los listados (y las pestañas) como desfasados. */
function useShipmentMutation<V>(request: (variables: V) => Promise<Shipment>, onError?: () => void) {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: request,
    onSuccess: shipment => {
      queryClient.setQueryData(shipmentKeys.detail(shipment.id), shipment)
      void queryClient.invalidateQueries({ queryKey: shipmentKeys.lists })
    },
    onError,
  })
}

export function useCreateShipment() {
  const api = useApi()

  return useShipmentMutation(
    async (payload: ShipmentPayload) => (await api.post<{ data: Shipment }>('/shipments', payload)).data.data
  )
}

export function useUpdateShipment(id: number) {
  const api = useApi()

  return useShipmentMutation(
    async (payload: ShipmentPayload) => (await api.put<{ data: Shipment }>(`/shipments/${id}`, payload)).data.data
  )
}

/**
 * Publicar, salida, entrega, fallida, devolución o cancelar. Si falla (otro usuario cambió el estado, 422
 * `INVALID_TRANSITION`) se vuelve a pedir la ficha para que los botones (`abilities`) se pongan al día.
 */
export function useShipmentTransition(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useShipmentMutation(
    async ({ action, body }: { action: ShipmentAction; body?: TransitionBody }) =>
      (
        await api.post<{ data: Shipment }>(
          `/shipments/${id}/${action}`,
          body ?? {},
          body instanceof FormData ? { timeout: UPLOAD_TIMEOUT_MS } : undefined
        )
      ).data.data,
    () => void queryClient.invalidateQueries({ queryKey: shipmentKeys.detail(id) })
  )
}

export function useAddTemperature(id: number) {
  const api = useApi()

  return useShipmentMutation(
    async (body: TemperatureBody) =>
      (await api.post<{ data: Shipment }>(`/shipments/${id}/temperature-logs`, body)).data.data
  )
}

export function useUploadShipmentPhoto(id: number) {
  const api = useApi()

  return useShipmentMutation(async (file: File) => {
    const body = new FormData()
    body.append('photo', file)

    return (await api.post<{ data: Shipment }>(`/shipments/${id}/photos`, body, { timeout: UPLOAD_TIMEOUT_MS })).data
      .data
  })
}

/** Papelera (204). No se elimina la query de la ficha: seguiría montada y volvería a pedir un albarán que ya no se ve. */
export function useDeleteShipment(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/shipments/${id}`)
    },
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: shipmentKeys.lists }),
  })
}

export function useRestoreShipment() {
  const api = useApi()

  return useShipmentMutation(
    async ({ id }: { id: number }) => (await api.post<{ data: Shipment }>(`/shipments/${id}/restore`)).data.data
  )
}

export function useForceDeleteShipment() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async ({ id }: { id: number }) => {
      await api.delete(`/shipments/${id}/force`)
    },
    onSuccess: (_data, { id }) => {
      queryClient.removeQueries({ queryKey: shipmentKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: shipmentKeys.lists })
    },
  })
}

/** El PDF se pide con el token de la sesión (no hay URL firmada): llega como blob. */
export function useDownloadShipmentPdf(id: number) {
  const api = useApi()

  return useMutation({
    mutationFn: async (code: string) => {
      const response = await api.get<Blob>(`/shipments/${id}/pdf`, { responseType: 'blob', timeout: 60_000 })

      return {
        blob: response.data,
        filename: filenameFrom(response.headers['content-disposition'], `Albaran_${code}.pdf`),
      }
    },
  })
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments src/features/files && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): API de albaranes y URL firmada de las imágenes

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: Esquema del formulario, cuerpo de la petición y errores de la API

**Archivos:**
- Crear:
  - `web/src/features/shipments/schemas/form.ts`
  - `web/src/features/shipments/schemas/errors.ts`
- Test:
  - `web/src/features/shipments/schemas/form.test.ts`
  - `web/src/features/shipments/schemas/errors.test.ts`

**Interfaces:**
- Consume: `SELECTABLE_TYPES` (`labels.ts`), `toDateTimeLocal`/`fromDateTimeLocal` (`lib/dateTime.ts`), `optionalString`, `emptyToNull` (`lib/forms/fields.ts`), `applyFieldErrors`, `ApiError`, tipos `Shipment`, `ShipmentPayload`, `ShipmentItemPayload`.
- Produce:
  - `shipmentFormSchema`, `type ShipmentFormValues`, `type ShipmentItemValues` (la línea lleva `item_id: number | null`, no `id`: `useFieldArray` usa `id` como clave propia).
  - `MAX_ITEMS = 200`, `LIMITS`, `emptyItem()`, `isEmptyItem(item)`, `emptyShipmentForm(pharmacyId: number | null)`, `shipmentToForm(shipment)`.
  - `toShipmentPayload(values, { publish, original? }) → { payload: ShipmentPayload; itemRows: number[] }` (`itemRows[N]` = fila del formulario de la línea `N` del cuerpo).
  - `SHIPMENT_FIELDS`, `applyShipmentErrors(error, setError, itemRows) → boolean` (`true` solo si todos los errores se han pintado en un campo).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/schemas/form.test.ts`:

```ts
import { es } from '@/i18n/es'
import { makeShipment } from '@/test/fixtures'

import {
  emptyItem,
  emptyShipmentForm,
  isEmptyItem,
  shipmentFormSchema,
  shipmentToForm,
  toShipmentPayload,
  type ShipmentFormValues,
} from './form'

const v = es.shipments.validation

const filled = (overrides: Partial<ShipmentFormValues> = {}): ShipmentFormValues => ({
  ...emptyShipmentForm(10),
  center_id: '5',
  ...overrides,
})

const issues = (values: ShipmentFormValues) => {
  const result = shipmentFormSchema.safeParse(values)

  return result.success ? {} : Object.fromEntries(result.error.issues.map(issue => [issue.path.join('.'), issue.message]))
}

describe('formulario del albarán', () => {
  it('el alta empieza con la farmacia elegida (si solo hay una) y una fila vacía', () => {
    expect(emptyShipmentForm(10)).toMatchObject({ type: 'residencia', pharmacy_id: '10', center_id: '', driver_id: '' })
    expect(emptyShipmentForm(10).items).toEqual([emptyItem()])
    expect(emptyShipmentForm(null).pharmacy_id).toBe('')
  })

  it('farmacia y centro son obligatorios', () => {
    expect(issues(emptyShipmentForm(null))).toMatchObject({
      pharmacy_id: es.validation.required,
      center_id: es.validation.required,
    })
  })

  it('una fila con cantidad 1 y nada más cuenta como vacía; con otro dato pide el nombre', () => {
    expect(isEmptyItem(emptyItem())).toBe(true)
    expect(isEmptyItem({ ...emptyItem(), quantity: '' })).toBe(true)
    expect(isEmptyItem({ ...emptyItem(), quantity: '3' })).toBe(false)
    expect(isEmptyItem({ ...emptyItem(), requires_cold_chain: true })).toBe(false)

    expect(issues(filled({ items: [emptyItem(), { ...emptyItem(), batch: 'L1' }] }))).toEqual({
      'items.1.name': es.validation.required,
    })
  })

  it('la cantidad es un entero de 1 a 99999', () => {
    const withQuantity = (quantity: string) => filled({ items: [{ ...emptyItem(), name: 'Omeprazol', quantity }] })

    expect(issues(withQuantity('0'))).toEqual({ 'items.0.quantity': v.quantity })
    expect(issues(withQuantity('1,5'))).toEqual({ 'items.0.quantity': v.quantity })
    expect(issues(withQuantity('100000'))).toEqual({ 'items.0.quantity': v.quantity })
    expect(issues(withQuantity('99999'))).toEqual({})
  })

  it('los contadores son enteros de 0 a 999 y vacíos valen 0', () => {
    expect(issues(filled({ num_packages: '1000' }))).toEqual({ num_packages: es.validation.between(0, 999) })
    expect(toShipmentPayload(filled({ num_packages: '', num_containers: '4' }), { publish: false }).payload).toMatchObject(
      { num_packages: 0, num_containers: 4 }
    )
  })

  it('el número de serie de una nevera desmarcada no se valida y viaja como null', () => {
    const values = filled({ has_room_cooler: false, room_cooler_serial: 'x'.repeat(300) })

    expect(issues(values)).toEqual({})
    expect(toShipmentPayload(values, { publish: false }).payload.room_cooler_serial).toBeNull()
    expect(issues(filled({ has_room_cooler: true, room_cooler_serial: 'x'.repeat(101) }))).toEqual({
      room_cooler_serial: es.validation.max(100),
    })
  })

  it('descarta las filas vacías y devuelve la fila del formulario de cada línea enviada', () => {
    const values = filled({
      items: [emptyItem(), { ...emptyItem(), name: ' Omeprazol ', quantity: '2' }, emptyItem(), { ...emptyItem(), name: 'Insulina', requires_cold_chain: true }],
    })

    const { payload, itemRows } = toShipmentPayload(values, { publish: true })

    expect(payload.items).toEqual([
      { name: 'Omeprazol', national_code: null, quantity: 2, batch: null, expiry_date: null, requires_cold_chain: false, notes: null },
      { name: 'Insulina', national_code: null, quantity: 1, batch: null, expiry_date: null, requires_cold_chain: true, notes: null },
    ])
    expect(itemRows).toEqual([1, 3])
    expect(payload).toMatchObject({ type: 'residencia', pharmacy_id: 10, center_id: 5, driver_id: null, publish: true })
  })

  it('la edición conserva el id de cada línea y el ISO original si la fecha no se toca', () => {
    const shipment = makeShipment({ scheduled_at: '2026-10-10T08:00:30+00:00' })
    const values = shipmentToForm(shipment)

    expect(values).toMatchObject({ pharmacy_id: '10', center_id: '5', driver_id: '7', room_cooler_serial: 'R-9' })
    expect(values.items[0]).toMatchObject({ item_id: 5, name: 'Omeprazol 20 mg', quantity: '2', expiry_date: '2027-01-31' })

    const { payload } = toShipmentPayload(values, { publish: false, original: shipment })
    expect(payload.scheduled_at).toBe('2026-10-10T08:00:30+00:00')
    expect(payload.items[0]).toMatchObject({ id: 5, name: 'Omeprazol 20 mg', quantity: 2 })
  })

  it('una fecha cambiada se envía en ISO UTC desde la hora local; vacía, null', () => {
    const shipment = makeShipment()
    const changed = { ...shipmentToForm(shipment), scheduled_at: '2026-10-11T09:15' }

    expect(toShipmentPayload(changed, { publish: false, original: shipment }).payload.scheduled_at).toBe(
      new Date(2026, 9, 11, 9, 15).toISOString()
    )
    expect(
      toShipmentPayload({ ...changed, scheduled_at: '' }, { publish: false, original: shipment }).payload.scheduled_at
    ).toBeNull()
    expect(issues(filled({ scheduled_at: '2026-02-31T10:00' }))).toEqual({ scheduled_at: v.dateTime })
  })

  it('un albarán sin líneas se edita con la lista vacía', () => {
    expect(shipmentToForm(makeShipment({ items: [] })).items).toEqual([])
  })
})
```

`web/src/features/shipments/schemas/errors.test.ts`:

```ts
import { ApiError } from '@/lib/api/errors'

import { applyShipmentErrors } from './errors'

const validation = (errors: Record<string, string[]>) => new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', errors)

describe('applyShipmentErrors', () => {
  it('pinta los campos del albarán', () => {
    const setError = vi.fn()

    const painted = applyShipmentErrors(validation({ center_id: ['La farmacia no atiende este centro.'] }), setError, [])

    expect(painted).toBe(true)
    expect(setError).toHaveBeenCalledWith('center_id', { type: 'server', message: 'La farmacia no atiende este centro.' })
  })

  it('lleva items.N al número de fila del formulario (las filas vacías no se enviaron)', () => {
    const setError = vi.fn()

    const painted = applyShipmentErrors(
      validation({ 'items.0.name': ['El nombre es obligatorio.'], 'items.1.quantity': ['Cantidad no válida.'] }),
      setError,
      [1, 3]
    )

    expect(painted).toBe(true)
    expect(setError).toHaveBeenCalledWith('items.1.name', { type: 'server', message: 'El nombre es obligatorio.' })
    expect(setError).toHaveBeenCalledWith('items.3.quantity', { type: 'server', message: 'Cantidad no válida.' })
  })

  it('si algún error no tiene campo (o no hay errores por campo) pide el aviso general', () => {
    const setError = vi.fn()

    expect(applyShipmentErrors(validation({ items: ['Máximo 200 líneas.'], center_id: ['x'] }), setError, [])).toBe(false)
    expect(applyShipmentErrors(validation({ 'items.5.name': ['x'] }), setError, [0])).toBe(false)
    expect(applyShipmentErrors(new ApiError(422, 'INVALID_TRANSITION', 'Ya no se puede editar.'), setError, [])).toBe(
      false
    )
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/schemas`
Resultado esperado: FAIL («Failed to resolve import "./form"» y «"./errors"»).

- [ ] **Paso 3: Implementar**

`web/src/features/shipments/schemas/form.ts`:

```ts
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { Shipment, ShipmentItemPayload, ShipmentPayload } from '@/lib/api/types'
import { fromDateTimeLocal, toDateTimeLocal } from '@/lib/dateTime'
import { emptyToNull, optionalString } from '@/lib/forms/fields'

import { SELECTABLE_TYPES } from '../labels'

const v = es.shipments.validation

export const MAX_ITEMS = 200

/** Longitudes de texto. Las que el contrato no fija son supuestos del plan: la API vuelve a validar. */
export const LIMITS = {
  serials: 255,
  otherProducts: 500,
  coolerSerial: 100,
  notes: 2000,
  itemName: 255,
  nationalCode: 20,
  batch: 100,
  itemNotes: 500,
} as const

/** Contador entero de 0 a 999 escrito en un campo de texto; vacío vale 0. */
const counter = z
  .string()
  .trim()
  .regex(/^\d{0,3}$/, es.validation.between(0, 999))

const itemSchema = z.object({
  /** Id de la línea guardada (`null` si es nueva). No se llama `id`: `useFieldArray` usa esa clave para sus filas. */
  item_id: z.number().nullable(),
  name: z.string(),
  national_code: optionalString(LIMITS.nationalCode),
  quantity: z.string(),
  batch: optionalString(LIMITS.batch),
  /** `YYYY-MM-DD` de `<input type="date">`, o vacío. */
  expiry_date: z.string(),
  requires_cold_chain: z.boolean(),
  notes: optionalString(LIMITS.itemNotes),
})

export type ShipmentItemValues = z.infer<typeof itemSchema>

export function emptyItem(): ShipmentItemValues {
  return {
    item_id: null,
    name: '',
    national_code: '',
    quantity: '1',
    batch: '',
    expiry_date: '',
    requires_cold_chain: false,
    notes: '',
  }
}

/** Fila sin rellenar (la cantidad 1 que trae por defecto no cuenta): no se valida ni se envía (spec §4). */
export function isEmptyItem(item: ShipmentItemValues): boolean {
  return (
    item.name.trim() === '' &&
    item.national_code.trim() === '' &&
    item.batch.trim() === '' &&
    item.expiry_date === '' &&
    item.notes.trim() === '' &&
    !item.requires_cold_chain &&
    ['', '1'].includes(item.quantity.trim())
  )
}

export const shipmentFormSchema = z
  .object({
    type: z.enum(SELECTABLE_TYPES),
    pharmacy_id: z.string().min(1, es.validation.required),
    center_id: z.string().min(1, es.validation.required),
    /** `''` = sin conductor. Obligatorio para publicar y en pendiente: lo comprueba `ShipmentForm` al enviar. */
    driver_id: z.string(),
    /** Valor de `<input type="datetime-local">` en la hora local del navegador, o vacío. */
    scheduled_at: z.string().refine(value => value === '' || fromDateTimeLocal(value) !== null, v.dateTime),
    num_packages: counter,
    num_containers: counter,
    container_serials: optionalString(LIMITS.serials),
    has_food_box: z.boolean(),
    has_diapers: z.boolean(),
    other_products: optionalString(LIMITS.otherProducts),
    documentation_included: z.boolean(),
    has_room_cooler: z.boolean(),
    room_cooler_serial: z.string(),
    has_cold_chain_cooler: z.boolean(),
    cold_chain_cooler_serial: z.string(),
    notes: optionalString(LIMITS.notes),
    items: z.array(itemSchema),
  })
  .superRefine((values, ctx) => {
    // El número de serie de una nevera desmarcada está oculto: no se valida y viaja como null.
    const serials = [
      [values.has_room_cooler, values.room_cooler_serial, 'room_cooler_serial'],
      [values.has_cold_chain_cooler, values.cold_chain_cooler_serial, 'cold_chain_cooler_serial'],
    ] as const

    for (const [carried, serial, path] of serials) {
      if (carried && serial.trim().length > LIMITS.coolerSerial)
        ctx.addIssue({ code: 'custom', path: [path], message: es.validation.max(LIMITS.coolerSerial) })
    }

    let filled = 0

    values.items.forEach((item, index) => {
      if (isEmptyItem(item)) return

      filled += 1
      const name = item.name.trim()

      if (name === '') ctx.addIssue({ code: 'custom', path: ['items', index, 'name'], message: es.validation.required })
      else if (name.length > LIMITS.itemName)
        ctx.addIssue({ code: 'custom', path: ['items', index, 'name'], message: es.validation.max(LIMITS.itemName) })

      const quantity = item.quantity.trim()
      if (!/^\d{1,5}$/.test(quantity) || Number(quantity) < 1)
        ctx.addIssue({ code: 'custom', path: ['items', index, 'quantity'], message: v.quantity })
    })

    if (filled > MAX_ITEMS) ctx.addIssue({ code: 'custom', path: ['items'], message: v.maxItems })
  })

export type ShipmentFormValues = z.infer<typeof shipmentFormSchema>

export function emptyShipmentForm(pharmacyId: number | null): ShipmentFormValues {
  return {
    type: 'residencia',
    pharmacy_id: pharmacyId === null ? '' : String(pharmacyId),
    center_id: '',
    driver_id: '',
    scheduled_at: '',
    num_packages: '0',
    num_containers: '0',
    container_serials: '',
    has_food_box: false,
    has_diapers: false,
    other_products: '',
    documentation_included: false,
    has_room_cooler: false,
    room_cooler_serial: '',
    has_cold_chain_cooler: false,
    cold_chain_cooler_serial: '',
    notes: '',
    items: [emptyItem()],
  }
}

export function shipmentToForm(shipment: Shipment): ShipmentFormValues {
  return {
    type: shipment.type === 'clinica' ? 'clinica' : 'residencia',
    pharmacy_id: String(shipment.pharmacy.id),
    center_id: shipment.center ? String(shipment.center.id) : '',
    driver_id: shipment.driver ? String(shipment.driver.id) : '',
    scheduled_at: toDateTimeLocal(shipment.scheduled_at),
    num_packages: String(shipment.num_packages),
    num_containers: String(shipment.num_containers),
    container_serials: shipment.container_serials ?? '',
    has_food_box: shipment.has_food_box,
    has_diapers: shipment.has_diapers,
    other_products: shipment.other_products ?? '',
    documentation_included: shipment.documentation_included,
    has_room_cooler: shipment.has_room_cooler,
    room_cooler_serial: shipment.room_cooler_serial ?? '',
    has_cold_chain_cooler: shipment.has_cold_chain_cooler,
    cold_chain_cooler_serial: shipment.cold_chain_cooler_serial ?? '',
    notes: shipment.notes ?? '',
    items: shipment.items.map(item => ({
      item_id: item.id,
      name: item.name,
      national_code: item.national_code ?? '',
      quantity: String(item.quantity),
      batch: item.batch ?? '',
      expiry_date: item.expiry_date ?? '',
      requires_cold_chain: item.requires_cold_chain,
      notes: item.notes ?? '',
    })),
  }
}

const count = (value: string) => (value.trim() === '' ? 0 : Number(value.trim()))

/**
 * Sin tocar el campo se reenvía el ISO guardado: `datetime-local` pierde los segundos y el navegador puede estar en
 * otra zona horaria; así una edición que no cambia la fecha no la mueve.
 */
function scheduledAt(value: string, original: string | null): string | null {
  if (value === '') return null
  if (original !== null && value === toDateTimeLocal(original)) return original

  return fromDateTimeLocal(value)
}

export function toShipmentPayload(
  values: ShipmentFormValues,
  { publish, original = null }: { publish: boolean; original?: Shipment | null }
): { payload: ShipmentPayload; itemRows: number[] } {
  const items: ShipmentItemPayload[] = []
  const itemRows: number[] = []

  values.items.forEach((item, index) => {
    if (isEmptyItem(item)) return

    itemRows.push(index)
    items.push({
      ...(item.item_id !== null ? { id: item.item_id } : {}),
      name: item.name.trim(),
      national_code: emptyToNull(item.national_code),
      quantity: Number(item.quantity.trim()),
      batch: emptyToNull(item.batch),
      expiry_date: item.expiry_date === '' ? null : item.expiry_date,
      requires_cold_chain: item.requires_cold_chain,
      notes: emptyToNull(item.notes),
    })
  })

  return {
    payload: {
      type: values.type,
      pharmacy_id: Number(values.pharmacy_id),
      center_id: Number(values.center_id),
      driver_id: values.driver_id === '' ? null : Number(values.driver_id),
      scheduled_at: scheduledAt(values.scheduled_at, original?.scheduled_at ?? null),
      num_packages: count(values.num_packages),
      num_containers: count(values.num_containers),
      container_serials: emptyToNull(values.container_serials),
      has_food_box: values.has_food_box,
      has_diapers: values.has_diapers,
      other_products: emptyToNull(values.other_products),
      documentation_included: values.documentation_included,
      has_room_cooler: values.has_room_cooler,
      room_cooler_serial: values.has_room_cooler ? emptyToNull(values.room_cooler_serial) : null,
      has_cold_chain_cooler: values.has_cold_chain_cooler,
      cold_chain_cooler_serial: values.has_cold_chain_cooler ? emptyToNull(values.cold_chain_cooler_serial) : null,
      notes: emptyToNull(values.notes),
      items,
      publish,
    },
    itemRows,
  }
}
```

`web/src/features/shipments/schemas/errors.ts`:

```ts
import type { Path, UseFormSetError } from 'react-hook-form'

import type { ApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

import type { ShipmentFormValues } from './form'

export const SHIPMENT_FIELDS: readonly Path<ShipmentFormValues>[] = [
  'type',
  'pharmacy_id',
  'center_id',
  'driver_id',
  'scheduled_at',
  'num_packages',
  'num_containers',
  'container_serials',
  'other_products',
  'room_cooler_serial',
  'cold_chain_cooler_serial',
  'notes',
]

const ITEM_FIELDS: readonly string[] = ['name', 'national_code', 'quantity', 'batch', 'expiry_date', 'notes']

const ITEM_KEY = /^items\.(\d+)\.([a-z_]+)$/

/**
 * Pinta los 422 del alta o la edición. Los campos del albarán van con `applyFieldErrors`; las claves de línea
 * (`items.N.campo`) cuentan las líneas enviadas, y `itemRows[N]` es su fila en el formulario (las vacías no se envían).
 * Devuelve `true` solo si todos los errores se han pintado en un campo; si no, quien llama avisa con el mensaje general.
 */
export function applyShipmentErrors(
  error: ApiError,
  setError: UseFormSetError<ShipmentFormValues>,
  itemRows: readonly number[]
): boolean {
  const keys = Object.keys(error.fieldErrors)

  if (keys.length === 0) return false

  applyFieldErrors(error, setError, SHIPMENT_FIELDS)
  let allPainted = true

  for (const key of keys) {
    if ((SHIPMENT_FIELDS as readonly string[]).includes(key)) continue

    const match = ITEM_KEY.exec(key)
    const row = match ? itemRows[Number(match[1])] : undefined
    const field = match?.[2]
    const message = error.fieldErrors[key]?.[0]

    if (row === undefined || field === undefined || !ITEM_FIELDS.includes(field) || !message) {
      allPainted = false
      continue
    }

    setError(`items.${row}.${field}` as Path<ShipmentFormValues>, { type: 'server', message })
  }

  return allPainted
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments/schemas && pnpm typecheck`
Resultado esperado: PASS.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): esquema del formulario de albaranes, cuerpo de la petición y errores por línea

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Esquemas de los diálogos (salida, entrega, motivos, devolución, temperatura y fotos)

**Archivos:**
- Crear:
  - `web/src/features/shipments/schemas/actions.ts`
- Test:
  - `web/src/features/shipments/schemas/actions.test.ts`

**Interfaces:**
- Consume: `fromDateTimeLocal` (`lib/dateTime.ts`), `requiredString`, `optionalString`, `emptyToNull`, `toNumberOrNull` (`lib/forms/fields.ts`), `MAX_FILE_BYTES` (`features/files/rules.ts`), `type TemperatureBody` (`api.ts`), tipos `CoolerType`, `Shipment`.
- Produce:
  - `type Coolers = Record<CoolerType, boolean>`, `coolersOf(shipment) → Coolers`, `carriedCoolers(coolers) → CoolerType[]`.
  - `TEMPERATURE_MIN = -30`, `TEMPERATURE_MAX = 60`, `parseTemperature(value) → number | null`, `occurredAtIssue(value, now?) → string | null`.
  - `PHOTO_TYPES`, `MAX_PHOTOS = 20`, `photoProblem(file) → string | null`.
  - `type TemperatureFieldValues = { occurred_at: string; room_temp: string; cold_chain_temp: string }`.
  - `departSchema(coolers)`, `type DepartValues`, `EMPTY_DEPART`, `DEPART_FIELDS`, `toDepartBody(values, coolers)`.
  - `deliverSchema(coolers)`, `type DeliverValues` (con `signature: string` y `photo: File | null`), `EMPTY_DELIVER`, `DELIVER_FIELDS`, `toDeliverFormData(values, coolers) → FormData`.
  - `reasonSchema(required: boolean)`, `type ReasonValues`, `REASON_FIELDS`, `toReasonBody(values) → { reason?: string }`.
  - `returnSchema`, `type ReturnValues`, `RETURN_FIELDS`, `toReturnBody(values) → { reason: string; returned_item_ids?: number[] }`.
  - `temperatureSchema(coolers)`, `type TemperatureValues`, `TEMPERATURE_FIELDS`, `emptyTemperature(coolers)`, `toTemperatureBody(values) → TemperatureBody`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/schemas/actions.test.ts`:

```ts
import { es } from '@/i18n/es'
import { makeShipment } from '@/test/fixtures'

import {
  carriedCoolers,
  coolersOf,
  deliverSchema,
  departSchema,
  EMPTY_DELIVER,
  EMPTY_DEPART,
  emptyTemperature,
  occurredAtIssue,
  parseTemperature,
  photoProblem,
  reasonSchema,
  returnSchema,
  temperatureSchema,
  toDeliverFormData,
  toDepartBody,
  toReasonBody,
  toReturnBody,
  toTemperatureBody,
} from './actions'

const v = es.shipments.validation
const ROOM_ONLY = { room: true, cold_chain: false }
const BOTH = { room: true, cold_chain: true }

const issuesOf = (result: { success: boolean; error?: { issues: { path: PropertyKey[]; message: string }[] } }) =>
  result.success ? {} : Object.fromEntries((result.error?.issues ?? []).map(i => [i.path.join('.'), i.message]))

describe('temperaturas escritas a mano', () => {
  it('acepta coma o punto, signo y hasta 2 decimales entre -30 y 60', () => {
    expect(parseTemperature('4,5')).toBe(4.5)
    expect(parseTemperature(' -18 ')).toBe(-18)
    expect(parseTemperature('-2,25')).toBe(-2.25)
    expect(parseTemperature('60')).toBe(60)
    expect(parseTemperature('-30')).toBe(-30)
  })

  it('rechaza lo que no es una temperatura válida', () => {
    for (const value of ['', 'abc', '100', '-31', '60.01', '4,555', '--4']) expect(parseTemperature(value)).toBeNull()
  })
})

describe('neveras del albarán', () => {
  it('salen de la ficha', () => {
    const coolers = coolersOf(makeShipment({ has_room_cooler: true, has_cold_chain_cooler: false }))

    expect(coolers).toEqual(ROOM_ONLY)
    expect(carriedCoolers(coolers)).toEqual(['room'])
    expect(carriedCoolers(BOTH)).toEqual(['room', 'cold_chain'])
  })
})

describe('fecha y hora de lo ocurrido', () => {
  it('vacía vale (ahora); no puede ser futura salvo un margen de 5 minutos', () => {
    const now = new Date(2026, 9, 10, 12, 0).getTime()

    expect(occurredAtIssue('', now)).toBeNull()
    expect(occurredAtIssue('2026-10-10T12:04', now)).toBeNull()
    expect(occurredAtIssue('2026-10-10T12:06', now)).toBe(v.future)
    expect(occurredAtIssue('2026-10-10T09:00', now)).toBeNull()
    expect(occurredAtIssue('ayer', now)).toBe(v.dateTime)
  })
})

describe('salida', () => {
  it('pide solo la temperatura de las neveras que lleva', () => {
    expect(issuesOf(departSchema(ROOM_ONLY).safeParse(EMPTY_DEPART))).toEqual({ room_temp: v.temperatureRequired })
    expect(issuesOf(departSchema(BOTH).safeParse({ ...EMPTY_DEPART, room_temp: '20', cold_chain_temp: '100' }))).toEqual(
      { cold_chain_temp: v.temperature }
    )
    expect(departSchema({ room: false, cold_chain: false }).safeParse(EMPTY_DEPART).success).toBe(true)
  })

  it('envía las temperaturas como número y la hora solo si se indica', () => {
    expect(toDepartBody({ ...EMPTY_DEPART, room_temp: '27,5', cold_chain_temp: '3' }, ROOM_ONLY)).toEqual({
      room_temp: 27.5,
    })
    expect(toDepartBody({ occurred_at: '2026-10-10T08:30', room_temp: '20', cold_chain_temp: '4' }, BOTH)).toEqual({
      occurred_at: new Date(2026, 9, 10, 8, 30).toISOString(),
      room_temp: 20,
      cold_chain_temp: 4,
    })
  })
})

describe('entrega', () => {
  const signature = 'data:image/png;base64,iVBORw0KGgo='

  it('exige nombre, firma y las temperaturas de las neveras', () => {
    expect(issuesOf(deliverSchema(ROOM_ONLY).safeParse(EMPTY_DELIVER))).toEqual({
      signer_name: es.validation.required,
      signature: v.signatureRequired,
      room_temp: v.temperatureRequired,
    })
  })

  it('la foto opcional debe ser JPG, PNG o WEBP de 10 MB como máximo', () => {
    const base = { ...EMPTY_DELIVER, signer_name: 'Marta', signature, room_temp: '20' }
    const gif = new File(['x'], 'foto.gif', { type: 'image/gif' })

    expect(issuesOf(deliverSchema(ROOM_ONLY).safeParse({ ...base, photo: gif }))).toEqual({ photo: v.photoType })
    expect(photoProblem(new File(['x'], 'foto.webp', { type: 'image/webp' }))).toBeNull()
    expect(photoProblem({ type: 'image/jpeg', size: 10 * 1024 * 1024 + 1 } as File)).toBe(v.photoSize)
  })

  it('va en multipart con la firma como data URI y la foto como archivo', () => {
    const photo = new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })
    const body = toDeliverFormData(
      { ...EMPTY_DELIVER, signer_name: ' Marta Gil ', signer_id_document: '', signature, room_temp: '21,5', photo },
      ROOM_ONLY
    )

    expect(Object.fromEntries(body.entries())).toEqual({
      signer_name: 'Marta Gil',
      signature,
      room_temp: '21.5',
      photo,
    })
  })
})

describe('motivos', () => {
  it('la fallida exige motivo; la cancelación no', () => {
    expect(issuesOf(reasonSchema(true).safeParse({ reason: ' ' }))).toEqual({ reason: es.validation.required })
    expect(reasonSchema(false).safeParse({ reason: '' }).success).toBe(true)
    expect(issuesOf(reasonSchema(false).safeParse({ reason: 'x'.repeat(501) }))).toEqual({
      reason: es.validation.max(500),
    })
    expect(toReasonBody({ reason: '  ' })).toEqual({})
    expect(toReasonBody({ reason: ' Cerrado ' })).toEqual({ reason: 'Cerrado' })
  })

  it('la devolución lleva motivo y, si se marcan, las líneas devueltas', () => {
    expect(issuesOf(returnSchema.safeParse({ reason: '', returned_item_ids: [] }))).toEqual({
      reason: es.validation.required,
    })
    expect(toReturnBody({ reason: 'Rotura', returned_item_ids: [] })).toEqual({ reason: 'Rotura' })
    expect(toReturnBody({ reason: 'Rotura', returned_item_ids: [5, 6] })).toEqual({
      reason: 'Rotura',
      returned_item_ids: [5, 6],
    })
  })
})

describe('lectura de temperatura', () => {
  it('con una sola nevera la elige; solo admite neveras que lleva', () => {
    expect(emptyTemperature(ROOM_ONLY).cooler_type).toBe('room')
    expect(emptyTemperature(BOTH).cooler_type).toBe('')
    expect(
      issuesOf(temperatureSchema(ROOM_ONLY).safeParse({ ...emptyTemperature(ROOM_ONLY), cooler_type: 'cold_chain', temp_celsius: '5' }))
    ).toEqual({ cooler_type: v.cooler })
  })

  it('envía la lectura como número y omite lo vacío', () => {
    expect(toTemperatureBody({ cooler_type: 'room', temp_celsius: '27,5', recorded_at: '', notes: '' })).toEqual({
      cooler_type: 'room',
      temp_celsius: 27.5,
    })
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/schemas/actions.test.ts`
Resultado esperado: FAIL («Failed to resolve import "./actions"»).

- [ ] **Paso 3: Implementar**

`web/src/features/shipments/schemas/actions.ts`:

```ts
import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { MAX_FILE_BYTES } from '@/features/files/rules'
import { es } from '@/i18n/es'
import type { CoolerType, Shipment } from '@/lib/api/types'
import { fromDateTimeLocal } from '@/lib/dateTime'
import { emptyToNull, optionalString, requiredString, toNumberOrNull } from '@/lib/forms/fields'

import type { TemperatureBody } from '../api'

const v = es.shipments.validation

// --- Neveras y temperaturas ---------------------------------------------------------------------------------------

export type Coolers = Record<CoolerType, boolean>

export function coolersOf(shipment: Pick<Shipment, 'has_room_cooler' | 'has_cold_chain_cooler'>): Coolers {
  return { room: shipment.has_room_cooler, cold_chain: shipment.has_cold_chain_cooler }
}

export function carriedCoolers(coolers: Coolers): CoolerType[] {
  return (['room', 'cold_chain'] as const).filter(cooler => coolers[cooler])
}

/** Límites de `temp_celsius` en la API (spec §3.3). El rango «correcto» de cada nevera lo decide la API. */
export const TEMPERATURE_MIN = -30
export const TEMPERATURE_MAX = 60

/** Temperatura escrita a mano: signo opcional, coma o punto y hasta 2 decimales, entre -30 y 60 °C. */
export function parseTemperature(value: string): number | null {
  const trimmed = value.trim()

  if (!/^-?\d{1,2}([.,]\d{1,2})?$/.test(trimmed)) return null

  const celsius = toNumberOrNull(trimmed)

  return celsius !== null && celsius >= TEMPERATURE_MIN && celsius <= TEMPERATURE_MAX ? celsius : null
}

/** La API admite 5 minutos de adelanto (relojes desajustados). */
const FUTURE_MARGIN_MS = 5 * 60_000

/** Error de una fecha y hora opcional de lo ocurrido (`occurred_at`, `recorded_at`), o `null`. */
export function occurredAtIssue(value: string, now: number = Date.now()): string | null {
  if (value === '') return null

  const iso = fromDateTimeLocal(value)

  if (iso === null) return v.dateTime
  if (new Date(iso).getTime() > now + FUTURE_MARGIN_MS) return v.future

  return null
}

export type TemperatureFieldValues = { occurred_at: string; room_temp: string; cold_chain_temp: string }

const FIELD_BY_COOLER = { room: 'room_temp', cold_chain: 'cold_chain_temp' } as const

/** Comprueba la fecha y las temperaturas de las neveras que lleva el albarán (salida y entrega). */
function checkMoment<T extends TemperatureFieldValues>(values: T, coolers: Coolers, ctx: z.RefinementCtx<T>) {
  const moment = occurredAtIssue(values.occurred_at)

  if (moment) ctx.addIssue({ code: 'custom', path: ['occurred_at'], message: moment })

  for (const cooler of carriedCoolers(coolers)) {
    const field = FIELD_BY_COOLER[cooler]
    const raw = values[field]

    if (raw.trim() === '') ctx.addIssue({ code: 'custom', path: [field], message: v.temperatureRequired })
    else if (parseTemperature(raw) === null) ctx.addIssue({ code: 'custom', path: [field], message: v.temperature })
  }
}

/** `occurred_at` (si se indica) y las temperaturas de las neveras que lleva, como número. */
function momentBody(values: TemperatureFieldValues, coolers: Coolers): Record<string, string | number> {
  const body: Record<string, string | number> = {}
  const occurredAt = fromDateTimeLocal(values.occurred_at)

  if (occurredAt) body.occurred_at = occurredAt

  for (const cooler of carriedCoolers(coolers)) {
    const celsius = parseTemperature(values[FIELD_BY_COOLER[cooler]])

    if (celsius !== null) body[FIELD_BY_COOLER[cooler]] = celsius
  }

  return body
}

// --- Fotos --------------------------------------------------------------------------------------------------------

export const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'] as const
export const PHOTO_ACCEPT = PHOTO_TYPES.join(',')
export const MAX_PHOTOS = 20

/** Comprobación previa de una foto (la API la repite con el contenido real). */
export function photoProblem(file: Pick<File, 'type' | 'size'>): string | null {
  if (!(PHOTO_TYPES as readonly string[]).includes(file.type)) return v.photoType
  if (file.size > MAX_FILE_BYTES) return v.photoSize

  return null
}

// --- Salida -------------------------------------------------------------------------------------------------------

export const departSchema = (coolers: Coolers) =>
  z
    .object({ occurred_at: z.string(), room_temp: z.string(), cold_chain_temp: z.string() })
    .superRefine((values, ctx) => checkMoment(values, coolers, ctx))

export type DepartValues = z.infer<ReturnType<typeof departSchema>>

export const EMPTY_DEPART: DepartValues = { occurred_at: '', room_temp: '', cold_chain_temp: '' }

export const DEPART_FIELDS: readonly Path<DepartValues>[] = ['occurred_at', 'room_temp', 'cold_chain_temp']

export function toDepartBody(values: DepartValues, coolers: Coolers): Record<string, string | number> {
  return momentBody(values, coolers)
}

// --- Entrega ------------------------------------------------------------------------------------------------------

export const deliverSchema = (coolers: Coolers) =>
  z
    .object({
      occurred_at: z.string(),
      signer_name: requiredString(255),
      signer_id_document: optionalString(50),
      /** Data URI PNG de `SignaturePad` (`''` si no hay firma). */
      signature: z.string().min(1, v.signatureRequired),
      room_temp: z.string(),
      cold_chain_temp: z.string(),
      photo: z.custom<File | null>(value => value === null || value instanceof File),
    })
    .superRefine((values, ctx) => {
      checkMoment(values, coolers, ctx)
      const problem = values.photo ? photoProblem(values.photo) : null
      if (problem) ctx.addIssue({ code: 'custom', path: ['photo'], message: problem })
    })

export type DeliverValues = z.infer<ReturnType<typeof deliverSchema>>

export const EMPTY_DELIVER: DeliverValues = {
  occurred_at: '',
  signer_name: '',
  signer_id_document: '',
  signature: '',
  room_temp: '',
  cold_chain_temp: '',
  photo: null,
}

export const DELIVER_FIELDS: readonly Path<DeliverValues>[] = [
  'occurred_at',
  'signer_name',
  'signer_id_document',
  'signature',
  'room_temp',
  'cold_chain_temp',
  'photo',
]

/** `POST /deliver` es multipart: la firma va como texto (data URI) y la foto como archivo. */
export function toDeliverFormData(values: DeliverValues, coolers: Coolers): FormData {
  const body = new FormData()

  // `occurred_at` y las temperaturas de las neveras que lleva (en multipart, como texto).
  for (const [key, value] of Object.entries(momentBody(values, coolers))) body.append(key, String(value))

  body.append('signer_name', values.signer_name.trim())
  const idDocument = emptyToNull(values.signer_id_document)
  if (idDocument) body.append('signer_id_document', idDocument)
  body.append('signature', values.signature)
  if (values.photo) body.append('photo', values.photo)

  return body
}

// --- Fallida, cancelación y devolución ----------------------------------------------------------------------------

/** Fallida (`required`) y cancelación (motivo opcional). Máximo 500 caracteres (spec §3.2). */
export const reasonSchema = (required: boolean) =>
  z.object({ reason: required ? requiredString(500) : optionalString(500) })

export type ReasonValues = z.infer<ReturnType<typeof reasonSchema>>

export const REASON_FIELDS: readonly Path<ReasonValues>[] = ['reason']

export function toReasonBody(values: ReasonValues): { reason?: string } {
  const reason = emptyToNull(values.reason)

  return reason ? { reason } : {}
}

export const returnSchema = z.object({ reason: requiredString(500), returned_item_ids: z.array(z.number()) })

export type ReturnValues = z.infer<typeof returnSchema>

export const RETURN_FIELDS: readonly Path<ReturnValues>[] = ['reason', 'returned_item_ids']

export function toReturnBody(values: ReturnValues): { reason: string; returned_item_ids?: number[] } {
  return values.returned_item_ids.length > 0
    ? { reason: values.reason.trim(), returned_item_ids: values.returned_item_ids }
    : { reason: values.reason.trim() }
}

// --- Lectura de temperatura ---------------------------------------------------------------------------------------

export const temperatureSchema = (coolers: Coolers) =>
  z
    .object({
      cooler_type: z.string(),
      temp_celsius: z.string(),
      recorded_at: z.string(),
      notes: optionalString(500),
    })
    .superRefine((values, ctx) => {
      if (!carriedCoolers(coolers).some(cooler => cooler === values.cooler_type))
        ctx.addIssue({ code: 'custom', path: ['cooler_type'], message: v.cooler })

      if (values.temp_celsius.trim() === '')
        ctx.addIssue({ code: 'custom', path: ['temp_celsius'], message: v.temperatureRequired })
      else if (parseTemperature(values.temp_celsius) === null)
        ctx.addIssue({ code: 'custom', path: ['temp_celsius'], message: v.temperature })

      const moment = occurredAtIssue(values.recorded_at)
      if (moment) ctx.addIssue({ code: 'custom', path: ['recorded_at'], message: moment })
    })

export type TemperatureValues = z.infer<ReturnType<typeof temperatureSchema>>

export const TEMPERATURE_FIELDS: readonly Path<TemperatureValues>[] = [
  'cooler_type',
  'temp_celsius',
  'recorded_at',
  'notes',
]

/** Con una sola nevera ya viene elegida. */
export function emptyTemperature(coolers: Coolers): TemperatureValues {
  const carried = carriedCoolers(coolers)

  return { cooler_type: carried.length === 1 ? carried[0] : '', temp_celsius: '', recorded_at: '', notes: '' }
}

/** Se llama con valores ya validados por `temperatureSchema`. */
export function toTemperatureBody(values: TemperatureValues): TemperatureBody {
  const recordedAt = fromDateTimeLocal(values.recorded_at)
  const notes = emptyToNull(values.notes)

  return {
    cooler_type: values.cooler_type === 'cold_chain' ? 'cold_chain' : 'room',
    temp_celsius: parseTemperature(values.temp_celsius) ?? 0,
    ...(recordedAt ? { recorded_at: recordedAt } : {}),
    ...(notes ? { notes } : {}),
  }
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments/schemas && pnpm typecheck && pnpm lint`
Resultado esperado: PASS.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): esquemas de los diálogos de albaranes (temperaturas, firma, motivos y fotos)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Listado `/albaranes` con filtros, rango de fechas y papelera; menú y pestañas en farmacia y centro

**Archivos:**
- Crear:
  - `web/src/features/shipments/columns.tsx`
  - `web/src/features/shipments/ShipmentsTable.tsx`
  - `web/src/features/shipments/ForceDeleteDialog.tsx`
  - `web/src/app/(app)/(main)/albaranes/page.tsx`
- Modificar:
  - `web/src/components/data/DataTable.tsx` (la barra de filtros salta de línea)
  - `web/src/features/navigation/nav.ts` («Albaranes» tras «Centros»)
  - `web/src/features/pharmacies/PharmacyDetail.tsx` (pestaña «Albaranes»)
  - `web/src/features/centers/CenterDetail.tsx` (pestaña «Albaranes»)
- Test:
  - `web/src/features/shipments/ShipmentsTable.test.tsx`
  - `web/src/features/navigation/nav.test.ts` (ampliar)
  - `web/src/features/pharmacies/PharmacyDetail.test.tsx` (ampliar)
  - `web/src/features/centers/CenterDetail.test.tsx` (ampliar)

**Interfaces:**
- Consume: `useShipments`, `useRestoreShipment`, `useForceDeleteShipment`, `useDriverChoices`, `EMPTY_SHIPMENT_FILTERS`, `type ShipmentFilters` (tarea 2); `useCenterChoices(enabled)` (`features/centers/api.ts`); `STATUS_OPTIONS`, `TYPE_OPTIONS`, `STATUS_COLORS`, `statusLabel`, `typeLabel` (tarea 1); `DataTable`, `FilterSelect`, `useServerList`, `LinkCell`, `StatusChip`; `formatDateTime`.
- Produce:
  - `shipmentColumns({ trashed?, onRestore?, onForceDelete?, busy? }) → { columns: GridColDef<ShipmentListItem>[]; hiddenFields: string[] }`.
  - `type FixedShipmentFilter = { pharmacyId?: number; centerId?: number }`, `ShipmentsTable({ fixed?: FixedShipmentFilter })` (con `fixed`, pestaña sin título, alta ni papelera, y sin el filtro fijo).
  - `ForceDeleteDialog({ code, loading, onConfirm, onClose })`.
  - Página `/albaranes` (`shipments.view`); entrada `{ label: es.nav.shipments, href: '/albaranes', permission: 'shipments.view' }` en `tenantNav`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/ShipmentsTable.test.tsx`:

```tsx
import { fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeShipmentListItem } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import type { ShipmentListParams } from './api'
import { ShipmentsTable } from './ShipmentsTable'

const useShipments = vi.fn()
const useCenterChoices = vi.fn()
const useDriverChoices = vi.fn()
const restore = vi.fn()
const forceDelete = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', async importOriginal => ({
  EMPTY_SHIPMENT_FILTERS: (await importOriginal<typeof import('./api')>()).EMPTY_SHIPMENT_FILTERS,
  useShipments: (params: ShipmentListParams) => useShipments(params),
  useDriverChoices: (enabled: boolean) => useDriverChoices(enabled),
  useRestoreShipment: () => ({ mutateAsync: restore, isPending: false }),
  useForceDeleteShipment: () => ({ mutateAsync: forceDelete, isPending: false }),
}))
vi.mock('@/features/centers/api', () => ({ useCenterChoices: (enabled: boolean) => useCenterChoices(enabled) }))

const t = es.shipments
const lastParams = () => useShipments.mock.calls.at(-1)?.[0] as ShipmentListParams

describe('ShipmentsTable', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useShipments.mockReturnValue({
      data: { data: [makeShipmentListItem()], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
    useCenterChoices.mockReturnValue({ data: [{ id: 5, nombre_centro: 'Residencia Los Olivos' }] })
    useDriverChoices.mockReturnValue({ data: [{ id: 7, name: 'Ana Ruiz' }] })
    account = makeAccount({
      permissions: [
        'shipments.view',
        'shipments.create',
        'shipments.delete',
        'shipments.restore',
        'shipments.force_delete',
        'centers.view',
        'users.view',
      ],
    })
  })

  it('pinta cada albarán con enlace, estado, tipo, centro, farmacia, conductor y líneas', () => {
    render(<ShipmentsTable />)

    expect(screen.getByRole('heading', { level: 1, name: t.title })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'ALB-2026-0007' })).toHaveAttribute('href', '/albaranes/12')
    expect(screen.getByText('Pendiente')).toBeInTheDocument()
    expect(screen.getByText('Residencia')).toBeInTheDocument()
    expect(screen.getByText('Residencia Los Olivos')).toBeInTheDocument()
    expect(screen.getByText('Farmacia Centro')).toBeInTheDocument()
    expect(screen.getByText('Ana Ruiz')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.new })).toHaveAttribute('href', '/albaranes/nuevo')
    expect(lastParams()).toMatchObject({ sort: '-created_at', filters: { status: '', trashed: '' } })
  })

  it('un albarán sin conductor lo dice', () => {
    useShipments.mockReturnValue({
      data: {
        data: [makeShipmentListItem({ driver: null })],
        meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 },
      },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
    render(<ShipmentsTable />)

    expect(screen.getByText(t.noDriver)).toBeInTheDocument()
  })

  it('solo permite ordenar por las columnas que admite la API', () => {
    render(<ShipmentsTable />)

    const sortable = screen
      .getAllByRole('columnheader')
      .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
      .map(header => header.getAttribute('data-field'))

    expect(sortable).toEqual(['code', 'status', 'scheduled_at'])
  })

  it('filtra por estado, centro y conductor y vuelve a la primera página', async () => {
    render(<ShipmentsTable />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(es.common.status) }))
    await userEvent.click(screen.getByRole('option', { name: 'En ruta' }))
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.filters.center) }))
    await userEvent.click(screen.getByRole('option', { name: 'Residencia Los Olivos' }))
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.filters.driver) }))
    await userEvent.click(screen.getByRole('option', { name: 'Ana Ruiz' }))

    expect(lastParams()).toMatchObject({
      page: 1,
      filters: { status: 'in_transit', center_id: '5', driver_id: '7' },
    })
  })

  it('el rango de fechas va en YYYY-MM-DD y un «Desde» posterior al «Hasta» suelta el «Hasta»', () => {
    render(<ShipmentsTable />)

    fireEvent.change(screen.getByLabelText(t.filters.dateTo), { target: { value: '2026-10-05' } })
    expect(lastParams().filters).toMatchObject({ date_to: '2026-10-05' })

    fireEvent.change(screen.getByLabelText(t.filters.dateFrom), { target: { value: '2026-10-08' } })
    expect(lastParams().filters).toMatchObject({ date_from: '2026-10-08', date_to: '' })
  })

  it('un conductor sin centers.view ni users.view no ve esos filtros ni los pide', () => {
    account = makeAccount({ permissions: ['shipments.view', 'shipments.view_assigned_only', 'shipments.deliver'] })
    render(<ShipmentsTable />)

    expect(useCenterChoices).toHaveBeenLastCalledWith(false)
    expect(useDriverChoices).toHaveBeenLastCalledWith(false)
    expect(screen.queryByRole('combobox', { name: startsWith(t.filters.center) })).not.toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: startsWith(t.filters.driver) })).not.toBeInTheDocument()
    expect(screen.queryByRole('switch', { name: t.showTrashed })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: t.new })).not.toBeInTheDocument()
  })

  it('«Ver eliminados» pide la papelera, quita el enlace y restaura', async () => {
    restore.mockResolvedValue({})
    render(<ShipmentsTable />)

    await userEvent.click(screen.getByRole('switch', { name: t.showTrashed }))
    expect(lastParams()).toMatchObject({ page: 1, filters: { trashed: 'only' } })
    expect(screen.queryByRole('link', { name: 'ALB-2026-0007' })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.restoreAria('ALB-2026-0007') }))

    expect(restore).toHaveBeenCalledWith({ id: 12 })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.restored('ALB-2026-0007'), { variant: 'success' })
  })

  it('eliminar definitivamente exige escribir el código', async () => {
    forceDelete.mockResolvedValue(undefined)
    render(<ShipmentsTable />)

    await userEvent.click(screen.getByRole('switch', { name: t.showTrashed }))
    await userEvent.click(screen.getByRole('button', { name: t.forceDeleteAria('ALB-2026-0007') }))

    const dialog = screen.getByRole('dialog', { name: t.forceDelete })
    const confirm = within(dialog).getByRole('button', { name: t.forceDelete })
    expect(confirm).toBeDisabled()

    await userEvent.type(within(dialog).getByLabelText(t.forceDeleteCode), 'alb-2026-0007 ')
    await userEvent.click(confirm)

    expect(forceDelete).toHaveBeenCalledWith({ id: 12 })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.forceDeleted('ALB-2026-0007'), { variant: 'success' })
  })

  it('si la API rechaza restaurar muestra su mensaje', async () => {
    restore.mockRejectedValue(new ApiError(403, 'FORBIDDEN', 'No tienes permiso.'))
    render(<ShipmentsTable />)

    await userEvent.click(screen.getByRole('switch', { name: t.showTrashed }))
    await userEvent.click(screen.getByRole('button', { name: t.restoreAria('ALB-2026-0007') }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('No tienes permiso.', { variant: 'error' })
  })

  it('como pestaña de una farmacia fija el filtro, sin título, alta, papelera ni filtro de farmacia', () => {
    render(<ShipmentsTable fixed={{ pharmacyId: 10 }} />)

    expect(lastParams().filters).toMatchObject({ pharmacy_id: '10', center_id: '' })
    expect(screen.queryByRole('heading', { level: 1 })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: t.new })).not.toBeInTheDocument()
    expect(screen.queryByRole('switch', { name: t.showTrashed })).not.toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: startsWith(t.filters.pharmacy) })).not.toBeInTheDocument()
    expect(screen.getByRole('combobox', { name: startsWith(t.filters.center) })).toBeInTheDocument()
  })

  it('como pestaña de un centro fija el centro y no pide la lista de centros', () => {
    render(<ShipmentsTable fixed={{ centerId: 5 }} />)

    expect(lastParams().filters).toMatchObject({ center_id: '5', pharmacy_id: '' })
    expect(useCenterChoices).toHaveBeenLastCalledWith(false)
    expect(screen.getByRole('combobox', { name: startsWith(t.filters.pharmacy) })).toBeInTheDocument()
  })
})
```

En `web/src/features/navigation/nav.test.ts`, sustituir la primera prueba por:

```ts
  it('el menú de cliente enseña cada módulo solo con su permiso', () => {
    expect(filterNav(tenantNav, []).map(i => i.href)).toEqual(['/'])
    expect(
      filterNav(tenantNav, [
        'pharmacies.view',
        'centers.view',
        'shipments.view',
        'users.view',
        'roles.manage',
        'billing.manage',
      ]).map(i => i.href)
    ).toEqual(['/', '/farmacias', '/centros', '/albaranes', '/usuarios', '/roles', '/suscripcion'])
  })
```

En `web/src/features/pharmacies/PharmacyDetail.test.tsx`, añadir junto a los otros `vi.mock`:

```tsx
vi.mock('@/features/shipments/ShipmentsTable', () => ({
  ShipmentsTable: ({ fixed }: { fixed?: { pharmacyId?: number } }) => <div>{`shipments:${fixed?.pharmacyId}`}</div>,
}))
```

y dentro del `describe`:

```tsx
  it('con shipments.view tiene la pestaña «Albaranes» con el filtro de la farmacia', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'shipments.view'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.shipments }))

    expect(screen.getByText('shipments:10')).toBeInTheDocument()
  })

  it('sin shipments.view no hay pestaña «Albaranes»', () => {
    render(<PharmacyDetail id={10} />)

    expect(screen.queryByRole('tab', { name: t.tabs.shipments })).not.toBeInTheDocument()
  })
```

En `web/src/features/centers/CenterDetail.test.tsx`, añadir junto a los otros `vi.mock`:

```tsx
vi.mock('@/features/shipments/ShipmentsTable', () => ({
  ShipmentsTable: ({ fixed }: { fixed?: { centerId?: number } }) => <div>{`shipments:${fixed?.centerId}`}</div>,
}))
```

y dentro del `describe`:

```tsx
  it('la pestaña «Albaranes» solo aparece con shipments.view y lista los del centro', async () => {
    const { unmount } = render(<CenterDetail id={5} />)
    expect(screen.queryByRole('tab', { name: t.tabs.shipments })).not.toBeInTheDocument()
    unmount()

    account = makeAccount({ permissions: ['centers.view', 'shipments.view'] })
    render(<CenterDetail id={5} />)
    await userEvent.click(screen.getByRole('tab', { name: t.tabs.shipments }))

    expect(screen.getByText('shipments:5')).toBeInTheDocument()
  })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/ShipmentsTable.test.tsx src/features/navigation src/features/pharmacies/PharmacyDetail.test.tsx src/features/centers/CenterDetail.test.tsx`
Resultado esperado: FAIL («Failed to resolve import "./ShipmentsTable"», el menú sin `/albaranes` y las pestañas sin «Albaranes»).

- [ ] **Paso 3: Implementar**

En `web/src/components/data/DataTable.tsx`, la barra de filtros salta de línea cuando no caben (el listado de albaranes tiene siete):

```tsx
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} mb={2} flexWrap="wrap" useFlexGap>
```

`web/src/features/shipments/columns.tsx`:

```tsx
'use client'

import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'

import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { ShipmentListItem } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { STATUS_COLORS, statusLabel, typeLabel } from './labels'

const t = es.shipments

type ColumnOptions = {
  trashed?: boolean
  onRestore?: (row: ShipmentListItem) => void
  onForceDelete?: (row: ShipmentListItem) => void
  busy?: boolean
}

/** Campos que `DataTable` no pinta (`hiddenFields`). */
const HIDDEN_SHIPMENT_FIELDS = ['created_at']

/**
 * Columnas del listado de albaranes junto con los campos que no se pintan. Solo son ordenables las que admite la API
 * (`code`, `status`, `scheduled_at` y `created_at`, spec §3.3).
 */
export function shipmentColumns({ trashed = false, onRestore, onForceDelete, busy = false }: ColumnOptions): {
  columns: GridColDef<ShipmentListItem>[]
  hiddenFields: string[]
} {
  const columns: GridColDef<ShipmentListItem>[] = [
    {
      field: 'code',
      headerName: t.columns.code,
      flex: 1,
      minWidth: 150,
      // En la papelera solo se restaura o se elimina: sin enlace a la ficha.
      renderCell: ({ row }) =>
        trashed ? (
          <Typography variant="body2" component="span">
            {row.code}
          </Typography>
        ) : (
          <LinkCell href={`/albaranes/${row.id}`}>{row.code}</LinkCell>
        ),
    },
    {
      field: 'status',
      headerName: es.common.status,
      width: 130,
      renderCell: ({ row }) => <StatusChip label={statusLabel(row.status)} color={STATUS_COLORS[row.status]} />,
    },
    {
      field: 'type',
      headerName: t.columns.type,
      width: 120,
      sortable: false,
      valueGetter: (_value, row) => typeLabel(row.type),
    },
    {
      field: 'center',
      headerName: t.columns.center,
      flex: 1.2,
      minWidth: 180,
      sortable: false,
      valueGetter: (_value, row) => row.center?.name ?? t.noCenter,
    },
    {
      field: 'pharmacy',
      headerName: t.columns.pharmacy,
      flex: 1,
      minWidth: 160,
      sortable: false,
      valueGetter: (_value, row) => row.pharmacy.name,
    },
    {
      field: 'driver',
      headerName: t.columns.driver,
      flex: 1,
      minWidth: 150,
      sortable: false,
      valueGetter: (_value, row) => row.driver?.name ?? t.noDriver,
    },
    {
      field: 'scheduled_at',
      headerName: t.columns.scheduledAt,
      width: 160,
      valueFormatter: (value: string | null) => formatDateTime(value),
    },
    { field: 'items_count', headerName: t.columns.items, width: 90, sortable: false, type: 'number' },
    {
      // La API ordena por defecto por `-created_at`: sin columna con ese campo el DataGrid descartaría esa ordenación.
      field: 'created_at',
      headerName: es.common.createdAt,
      sortable: false,
    },
  ]

  if (trashed && (onRestore || onForceDelete)) {
    columns.push({
      field: 'actions',
      headerName: es.common.actions,
      width: 300,
      sortable: false,
      renderCell: ({ row }) => (
        <Stack direction="row" spacing={1} alignItems="center" sx={{ height: '100%' }}>
          {onRestore && (
            <Button
              size="small"
              aria-label={t.restoreAria(row.code)}
              disabled={busy}
              onClick={event => {
                event.stopPropagation()
                onRestore(row)
              }}
            >
              {t.restore}
            </Button>
          )}
          {onForceDelete && (
            <Button
              size="small"
              color="error"
              aria-label={t.forceDeleteAria(row.code)}
              disabled={busy}
              onClick={event => {
                event.stopPropagation()
                onForceDelete(row)
              }}
            >
              {t.forceDelete}
            </Button>
          )}
        </Stack>
      ),
    })
  }

  return { columns, hiddenFields: HIDDEN_SHIPMENT_FIELDS }
}
```

`web/src/features/shipments/ForceDeleteDialog.tsx`:

```tsx
'use client'

import {
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  Stack,
  TextField,
} from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'

const t = es.shipments

type Props = { code: string; loading: boolean; onConfirm: () => void; onClose: () => void }

/** Borrado definitivo: se confirma escribiendo el código (sin distinguir mayúsculas ni espacios de los extremos). */
export function ForceDeleteDialog({ code, loading, onConfirm, onClose }: Props) {
  const [typed, setTyped] = useState('')
  const matches = typed.trim().toUpperCase() === code.toUpperCase()

  return (
    <Dialog open onClose={loading ? undefined : onClose} maxWidth="xs" fullWidth>
      <DialogTitle>{t.forceDelete}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          <DialogContentText>{t.forceDeleteConfirm(code)}</DialogContentText>
          <TextField
            label={t.forceDeleteCode}
            value={typed}
            onChange={event => setTyped(event.target.value)}
            autoComplete="off"
            autoFocus
          />
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button onClick={onConfirm} variant="contained" color="error" disabled={!matches || loading}>
          {t.forceDelete}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
```

`web/src/features/shipments/ShipmentsTable.tsx`:

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, FormControlLabel, Stack, Switch, TextField, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { useServerList } from '@/components/data/useServerList'
import { useCenterChoices } from '@/features/centers/api'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { ShipmentListItem } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

import {
  EMPTY_SHIPMENT_FILTERS,
  useDriverChoices,
  useForceDeleteShipment,
  useRestoreShipment,
  useShipments,
  type ShipmentFilters,
} from './api'
import { shipmentColumns } from './columns'
import { ForceDeleteDialog } from './ForceDeleteDialog'
import { STATUS_OPTIONS, TYPE_OPTIONS } from './labels'

const t = es.shipments

export type FixedShipmentFilter = { pharmacyId?: number; centerId?: number }

/**
 * Listado de albaranes. Con `fixed` es la pestaña «Albaranes» de una farmacia o un centro: sin título, alta ni
 * papelera, y sin el filtro que queda fijo (spec §4).
 */
export function ShipmentsTable({ fixed }: { fixed?: FixedShipmentFilter }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const embedded = fixed !== undefined
  const list = useServerList<ShipmentFilters>({
    filters: {
      ...EMPTY_SHIPMENT_FILTERS,
      pharmacy_id: fixed?.pharmacyId === undefined ? '' : String(fixed.pharmacyId),
      center_id: fixed?.centerId === undefined ? '' : String(fixed.centerId),
    },
  })
  const query = useShipments(list.params)
  const showPharmacyFilter = fixed?.pharmacyId === undefined
  // `GET /centers` y `GET /users` exigen su permiso: sin él (un conductor) no se piden ni se ofrece el filtro.
  const showCenterFilter = fixed?.centerId === undefined && can('centers.view')
  const showDriverFilter = can('users.view')
  const centers = useCenterChoices(showCenterFilter)
  const drivers = useDriverChoices(showDriverFilter)
  const restore = useRestoreShipment()
  const forceDelete = useForceDeleteShipment()
  const [purging, setPurging] = useState<ShipmentListItem | null>(null)
  const trashed = list.filters.trashed === 'only'

  const setDateFrom = (value: string) => {
    list.setFilter('date_from', value)
    // Un rango al revés no devolvería nada: se suelta el otro extremo.
    if (value && list.filters.date_to && list.filters.date_to < value) list.setFilter('date_to', '')
  }

  const setDateTo = (value: string) => {
    list.setFilter('date_to', value)
    if (value && list.filters.date_from && list.filters.date_from > value) list.setFilter('date_from', '')
  }

  const runRestore = async (row: ShipmentListItem) => {
    try {
      await restore.mutateAsync({ id: row.id })
      enqueueSnackbar(t.restored(row.code), { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const runForceDelete = async (row: ShipmentListItem) => {
    try {
      await forceDelete.mutateAsync({ id: row.id })
      setPurging(null)
      enqueueSnackbar(t.forceDeleted(row.code), { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const { columns, hiddenFields } = shipmentColumns({
    trashed,
    onRestore: can('shipments.restore') ? row => void runRestore(row) : undefined,
    onForceDelete: can('shipments.force_delete') ? setPurging : undefined,
    busy: restore.isPending || forceDelete.isPending,
  })

  const table = (
    <DataTable
      label={t.title}
      list={list}
      query={query}
      columns={columns}
      hiddenFields={hiddenFields}
      onRowClick={trashed ? undefined : row => router.push(`/albaranes/${row.id}`)}
      toolbar={
        <>
          <FilterSelect
            label={es.common.status}
            value={list.filters.status}
            options={STATUS_OPTIONS}
            onChange={value => list.setFilter('status', value)}
          />
          <FilterSelect
            label={t.filters.type}
            value={list.filters.type}
            options={TYPE_OPTIONS}
            onChange={value => list.setFilter('type', value)}
          />
          {showPharmacyFilter && (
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
          {showCenterFilter && (
            <FilterSelect
              label={t.filters.center}
              value={list.filters.center_id}
              options={(centers.data ?? []).map(center => ({ value: String(center.id), label: center.nombre_centro }))}
              onChange={value => list.setFilter('center_id', value)}
            />
          )}
          {showDriverFilter && (
            <FilterSelect
              label={t.filters.driver}
              value={list.filters.driver_id}
              options={(drivers.data ?? []).map(driver => ({ value: String(driver.id), label: driver.name }))}
              onChange={value => list.setFilter('driver_id', value)}
            />
          )}
          <TextField
            type="date"
            label={t.filters.dateFrom}
            value={list.filters.date_from}
            onChange={event => setDateFrom(event.target.value)}
            slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: list.filters.date_to || undefined } }}
            sx={{ maxWidth: 180 }}
          />
          <TextField
            type="date"
            label={t.filters.dateTo}
            value={list.filters.date_to}
            onChange={event => setDateTo(event.target.value)}
            slotProps={{ inputLabel: { shrink: true }, htmlInput: { min: list.filters.date_from || undefined } }}
            sx={{ maxWidth: 180 }}
          />
          {!embedded && can('shipments.delete') && (
            <FormControlLabel
              label={t.showTrashed}
              control={
                <Switch
                  checked={trashed}
                  onChange={(_, checked) => list.setFilter('trashed', checked ? 'only' : '')}
                />
              }
            />
          )}
        </>
      }
    />
  )

  if (embedded) return table

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {can('shipments.create') && (
          <Button component={Link} href="/albaranes/nuevo" variant="contained" startIcon={<AddOutlined />}>
            {t.new}
          </Button>
        )}
      </Stack>
      {table}
      {purging && (
        <ForceDeleteDialog
          key={purging.id}
          code={purging.code}
          loading={forceDelete.isPending}
          onConfirm={() => void runForceDelete(purging)}
          onClose={() => setPurging(null)}
        />
      )}
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/albaranes/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { ShipmentsTable } from '@/features/shipments/ShipmentsTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.shipments.title }

export default async function ShipmentsPage() {
  await requireTenantPermission('shipments.view')

  return <ShipmentsTable />
}
```

En `web/src/features/navigation/nav.ts`, importar `ReceiptLongOutlined` (`import ReceiptLongOutlined from '@mui/icons-material/ReceiptLongOutlined'`, en orden alfabético con los demás iconos) y añadir tras la entrada de centros:

```ts
  { label: es.nav.shipments, href: '/albaranes', icon: ReceiptLongOutlined, permission: 'shipments.view' },
```

En `web/src/features/pharmacies/PharmacyDetail.tsx`:
- importar `import { ShipmentsTable } from '@/features/shipments/ShipmentsTable'`;
- `type PharmacyTab = 'summary' | 'users' | 'centers' | 'shipments' | 'documents'`;
- tras la pestaña de centros: `{can('shipments.view') && <Tab value="shipments" label={t.tabs.shipments} {...tabProps('pharmacy', 'shipments')} />}`;
- tras el panel de centros:

```tsx
      {can('shipments.view') && (
        <TabPanel idPrefix="pharmacy" value="shipments" current={tab}>
          <ShipmentsTable fixed={{ pharmacyId: id }} />
        </TabPanel>
      )}
```

En `web/src/features/centers/CenterDetail.tsx`:
- importar `import { ShipmentsTable } from '@/features/shipments/ShipmentsTable'`;
- `type CenterTab = 'summary' | 'pharmacies' | 'technicians' | 'shipments' | 'documents'`;
- tras la pestaña de técnicos: `{can('shipments.view') && <Tab value="shipments" label={t.tabs.shipments} {...tabProps('center', 'shipments')} />}`;
- tras el panel de técnicos:

```tsx
      {can('shipments.view') && (
        <TabPanel idPrefix="center" value="shipments" current={tab}>
          <ShipmentsTable fixed={{ centerId: id }} />
        </TabPanel>
      )}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments src/features/navigation src/features/pharmacies src/features/centers src/components/data && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde (las pruebas existentes de farmacia y centro no montan la pestaña nueva salvo al pulsarla).

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): listado de albaranes con filtros y papelera; pestañas en farmacia y centro

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Secciones del formulario y editor de líneas

**Archivos:**
- Crear:
  - `web/src/features/shipments/ShipmentFormFields.tsx`
  - `web/src/features/shipments/ShipmentItemsEditor.tsx`
- Test:
  - `web/src/features/shipments/ShipmentFormFields.test.tsx`
  - `web/src/features/shipments/ShipmentItemsEditor.test.tsx`

**Interfaces:**
- Consume: `useDriverCandidates`, `usePharmacyCenterChoices` (tarea 2); `TYPE_OPTIONS` (tarea 1); `type ShipmentFormValues`, `emptyItem`, `MAX_ITEMS`, `emptyShipmentForm` (tarea 3); `fieldError`.
- Produce:
  - `type SavedChoices = { pharmacy: NamedRef; center: NamedRef | null; driver: NamedRef | null }`.
  - `ShipmentFormFields({ pharmacies: NamedRef[]; saved?: SavedChoices })`: lee el formulario con `useFormContext<ShipmentFormValues>()`; secciones (`<section>` con nombre accesible) Destino, Programación, Carga, Líneas y Notas. Cambiar de farmacia vacía `center_id` y `driver_id`. Los valores guardados (`saved`) se ofrecen aunque ya no salgan en las listas mientras la farmacia sea la guardada.
  - `ShipmentItemsEditor()`: filas (`role="group"` con nombre «Línea N»), «Añadir línea» (desactivado con 200 filas) y «Quitar la línea N».

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/ShipmentFormFields.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { FormProvider, useForm, useWatch } from 'react-hook-form'

import { es } from '@/i18n/es'
import { startsWith } from '@/test/queries'

import { emptyItem, emptyShipmentForm, type ShipmentFormValues } from './schemas/form'
import { ShipmentFormFields, type SavedChoices } from './ShipmentFormFields'

const centersFor = vi.fn()
const driversFor = vi.fn()

vi.mock('./api', () => ({
  usePharmacyCenterChoices: (pharmacyId: number | null) => centersFor(pharmacyId),
  useDriverCandidates: (pharmacyId: number | null) => driversFor(pharmacyId),
}))

const t = es.shipments
const f = t.fields
const PHARMACIES = [
  { id: 10, name: 'Farmacia Centro' },
  { id: 11, name: 'Farmacia Norte' },
]

function Values() {
  const values = useWatch<ShipmentFormValues>()

  return <output data-testid="values">{JSON.stringify(values)}</output>
}

function Harness({ values, saved }: { values: ShipmentFormValues; saved?: SavedChoices }) {
  const form = useForm<ShipmentFormValues>({ defaultValues: values })

  return (
    <FormProvider {...form}>
      <ShipmentFormFields pharmacies={PHARMACIES} saved={saved} />
      <Values />
    </FormProvider>
  )
}

const current = () => JSON.parse(screen.getByTestId('values').textContent ?? '{}') as ShipmentFormValues

describe('ShipmentFormFields', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    centersFor.mockImplementation((pharmacyId: number | null) => ({
      data:
        pharmacyId === 10
          ? [{ id: 5, nombre_centro: 'Residencia Los Olivos' }]
          : pharmacyId === 11
            ? [{ id: 6, nombre_centro: 'Clínica del Mar' }]
            : undefined,
      isError: false,
    }))
    driversFor.mockImplementation((pharmacyId: number | null) => ({
      data: pharmacyId === 10 ? [{ id: 7, name: 'Ana Ruiz' }] : pharmacyId === 11 ? [] : undefined,
      isError: false,
    }))
  })

  it('sin farmacia el centro y el conductor esperan y no se piden', () => {
    render(<Harness values={emptyShipmentForm(null)} />)

    expect(centersFor).toHaveBeenLastCalledWith(null)
    expect(driversFor).toHaveBeenLastCalledWith(null)
    expect(screen.getByRole('combobox', { name: startsWith(f.center_id) })).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getAllByText(t.chooseCenterFirst)).toHaveLength(2)
  })

  it('ofrece los centros que atiende la farmacia y sus conductores, con «Sin asignar»', async () => {
    render(<Harness values={emptyShipmentForm(10)} />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.center_id) }))
    await userEvent.click(screen.getByRole('option', { name: 'Residencia Los Olivos' }))
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.driver_id) }))
    expect(screen.getByRole('option', { name: t.noDriver })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('option', { name: 'Ana Ruiz' }))

    expect(current()).toMatchObject({ pharmacy_id: '10', center_id: '5', driver_id: '7' })
  })

  it('cambiar de farmacia vacía el centro y el conductor y pide los de la nueva', async () => {
    render(<Harness values={{ ...emptyShipmentForm(10), center_id: '5', driver_id: '7' }} />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.pharmacy_id) }))
    await userEvent.click(screen.getByRole('option', { name: 'Farmacia Norte' }))

    expect(current()).toMatchObject({ pharmacy_id: '11', center_id: '', driver_id: '' })
    expect(centersFor).toHaveBeenLastCalledWith(11)
    expect(screen.getByText(t.noCandidates)).toBeInTheDocument()
  })

  it('en la edición ofrece el centro y el conductor guardados aunque ya no salgan en las listas', async () => {
    driversFor.mockReturnValue({ data: [], isError: false })
    render(
      <Harness
        values={{ ...emptyShipmentForm(10), center_id: '5', driver_id: '9' }}
        saved={{
          pharmacy: { id: 10, name: 'Farmacia Centro' },
          center: { id: 5, name: 'Residencia Los Olivos' },
          driver: { id: 9, name: 'Pedro Gil' },
        }}
      />
    )

    expect(screen.getByRole('combobox', { name: startsWith(f.driver_id) })).toHaveTextContent('Pedro Gil')
  })

  it('si los centros no cargan lo avisa en el campo', () => {
    centersFor.mockReturnValue({ data: undefined, isError: true })
    render(<Harness values={emptyShipmentForm(10)} />)

    expect(screen.getByText(t.centersError)).toBeInTheDocument()
  })

  it('el número de serie de cada nevera solo aparece al marcarla', async () => {
    render(<Harness values={emptyShipmentForm(10)} />)

    expect(screen.queryByRole('textbox', { name: f.room_cooler_serial })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('switch', { name: f.has_room_cooler }))
    await userEvent.type(screen.getByRole('textbox', { name: f.room_cooler_serial }), 'R-9')

    expect(current()).toMatchObject({ has_room_cooler: true, room_cooler_serial: 'R-9' })
    expect(screen.queryByRole('textbox', { name: f.cold_chain_cooler_serial })).not.toBeInTheDocument()
  })

  it('añade y quita líneas', async () => {
    render(<Harness values={emptyShipmentForm(10)} />)

    const items = screen.getByRole('region', { name: t.sections.items })
    await userEvent.type(within(items).getByRole('textbox', { name: t.item.name }), 'Omeprazol')
    await userEvent.click(within(items).getByRole('button', { name: t.addItem }))
    expect(within(items).getByRole('group', { name: t.itemTitle(2) })).toBeInTheDocument()

    await userEvent.click(within(items).getByRole('button', { name: t.removeItemAria(1) }))

    expect(current().items).toHaveLength(1)
    expect(current().items[0]).toEqual(emptyItem())
  })
})
```

`web/src/features/shipments/ShipmentItemsEditor.test.tsx` (el máximo se baja a 2 para no montar 200 filas en jsdom):

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { FormProvider, useForm } from 'react-hook-form'

import { es } from '@/i18n/es'

import { emptyItem, emptyShipmentForm, type ShipmentFormValues } from './schemas/form'
import { ShipmentItemsEditor } from './ShipmentItemsEditor'

vi.mock('./schemas/form', async importOriginal => ({
  ...(await importOriginal<typeof import('./schemas/form')>()),
  MAX_ITEMS: 2,
}))

const t = es.shipments

function Harness() {
  const form = useForm<ShipmentFormValues>({ defaultValues: { ...emptyShipmentForm(10), items: [emptyItem()] } })

  return (
    <FormProvider {...form}>
      <ShipmentItemsEditor />
    </FormProvider>
  )
}

describe('ShipmentItemsEditor', () => {
  it('al llegar al máximo de líneas no deja añadir más y lo explica', async () => {
    render(<Harness />)

    await userEvent.click(screen.getByRole('button', { name: t.addItem }))

    expect(screen.getAllByRole('group')).toHaveLength(2)
    expect(screen.getByRole('button', { name: t.addItem })).toBeDisabled()
    expect(screen.getByText(t.validation.maxItems)).toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/ShipmentFormFields.test.tsx src/features/shipments/ShipmentItemsEditor.test.tsx`
Resultado esperado: FAIL («Failed to resolve import "./ShipmentFormFields"» y «"./ShipmentItemsEditor"»).

- [ ] **Paso 3: Implementar**

`web/src/features/shipments/ShipmentItemsEditor.tsx`:

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import DeleteOutline from '@mui/icons-material/DeleteOutline'
import { Box, Button, FormControlLabel, Grid, IconButton, Stack, Switch, TextField, Typography } from '@mui/material'
import { Controller, useFieldArray, useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'
import { fieldError } from '@/lib/forms/fields'

import { emptyItem, MAX_ITEMS, type ShipmentFormValues } from './schemas/form'

const t = es.shipments
const ti = t.item

type ItemTextField = 'name' | 'national_code' | 'quantity' | 'batch' | 'notes'

/** Líneas de medicación libres. Las filas que se dejan vacías no se envían (`toShipmentPayload`). */
export function ShipmentItemsEditor() {
  const { control, register, formState } = useFormContext<ShipmentFormValues>()
  const { fields, append, remove } = useFieldArray({ control, name: 'items' })
  const listError = fieldError(formState.errors, 'items')
  const full = fields.length >= MAX_ITEMS

  return (
    <Stack spacing={2}>
      <Typography variant="body2" color="text.secondary">
        {t.itemsHelp}
      </Typography>
      {fields.map((row, index) => {
        const error = (name: ItemTextField | 'expiry_date') => fieldError(formState.errors, `items.${index}.${name}`)
        const text = (name: ItemTextField, label: string, numeric = false) => (
          <TextField
            label={label}
            fullWidth
            {...register(`items.${index}.${name}`)}
            error={error(name) !== undefined}
            helperText={error(name)}
            slotProps={{ htmlInput: numeric ? { inputMode: 'numeric' } : undefined }}
          />
        )

        return (
          <Box
            key={row.id}
            component="fieldset"
            aria-label={t.itemTitle(index + 1)}
            sx={{ m: 0, p: 2, border: 1, borderColor: 'divider', borderRadius: 1 }}
          >
            <Grid container spacing={2} alignItems="center">
              <Grid size={{ xs: 12, md: 5 }}>{text('name', ti.name)}</Grid>
              <Grid size={{ xs: 6, md: 2 }}>{text('quantity', ti.quantity, true)}</Grid>
              <Grid size={{ xs: 6, md: 2 }}>{text('national_code', ti.national_code)}</Grid>
              <Grid size={{ xs: 6, md: 3 }}>{text('batch', ti.batch)}</Grid>
              <Grid size={{ xs: 6, md: 3 }}>
                <TextField
                  type="date"
                  label={ti.expiry_date}
                  fullWidth
                  {...register(`items.${index}.expiry_date`)}
                  error={error('expiry_date') !== undefined}
                  helperText={error('expiry_date')}
                  slotProps={{ inputLabel: { shrink: true } }}
                />
              </Grid>
              <Grid size={{ xs: 12, md: 6 }}>{text('notes', ti.notes)}</Grid>
              <Grid size={{ xs: 8, md: 2 }}>
                <Controller
                  name={`items.${index}.requires_cold_chain`}
                  control={control}
                  render={({ field }) => (
                    <FormControlLabel
                      label={ti.requires_cold_chain}
                      control={
                        <Switch
                          checked={field.value}
                          onChange={(_, checked) => field.onChange(checked)}
                          onBlur={field.onBlur}
                          inputRef={field.ref}
                        />
                      }
                    />
                  )}
                />
              </Grid>
              <Grid size={{ xs: 4, md: 1 }} sx={{ textAlign: 'right' }}>
                <IconButton aria-label={t.removeItemAria(index + 1)} onClick={() => remove(index)}>
                  <DeleteOutline />
                </IconButton>
              </Grid>
            </Grid>
          </Box>
        )
      })}
      {listError && (
        <Typography color="error" variant="body2">
          {listError}
        </Typography>
      )}
      {full && (
        <Typography color="text.secondary" variant="body2">
          {t.validation.maxItems}
        </Typography>
      )}
      <Box>
        <Button startIcon={<AddOutlined />} onClick={() => append(emptyItem())} disabled={full}>
          {t.addItem}
        </Button>
      </Box>
    </Stack>
  )
}
```

`web/src/features/shipments/ShipmentFormFields.tsx`:

```tsx
'use client'

import { Card, CardContent, FormControlLabel, Grid, MenuItem, Switch, TextField, Typography } from '@mui/material'
import { useId, type ReactNode } from 'react'
import { Controller, useFormContext, useWatch } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { NamedRef } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useDriverCandidates, usePharmacyCenterChoices } from './api'
import { TYPE_OPTIONS } from './labels'
import type { ShipmentFormValues } from './schemas/form'
import { ShipmentItemsEditor } from './ShipmentItemsEditor'

const t = es.shipments
const f = t.fields

/** Farmacia, centro y conductor guardados del albarán que se edita. */
export type SavedChoices = { pharmacy: NamedRef; center: NamedRef | null; driver: NamedRef | null }

type Option = { value: string; label: string }

const toOption = (ref: NamedRef): Option => ({ value: String(ref.id), label: ref.name })

/** Añade el valor guardado si la lista ya no lo trae (p. ej. un conductor desactivado): la API decidirá al guardar. */
function withSaved(options: NamedRef[], saved: NamedRef | null | undefined): NamedRef[] {
  return saved && !options.some(option => option.id === saved.id) ? [saved, ...options] : options
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  const titleId = useId()

  return (
    <Card component="section" aria-labelledby={titleId}>
      <CardContent>
        <Typography id={titleId} variant="h3" component="h2" mb={2}>
          {title}
        </Typography>
        {children}
      </CardContent>
    </Card>
  )
}

type TextName =
  | 'scheduled_at'
  | 'num_packages'
  | 'num_containers'
  | 'container_serials'
  | 'other_products'
  | 'room_cooler_serial'
  | 'cold_chain_cooler_serial'
  | 'notes'

function TextInput({
  name,
  numeric,
  multiline,
  dateTime,
}: {
  name: TextName
  numeric?: boolean
  multiline?: boolean
  dateTime?: boolean
}) {
  const { register, formState } = useFormContext<ShipmentFormValues>()
  const message = fieldError(formState.errors, name)

  return (
    <TextField
      label={f[name]}
      type={dateTime ? 'datetime-local' : undefined}
      fullWidth
      multiline={multiline}
      minRows={multiline ? 3 : undefined}
      {...register(name)}
      error={message !== undefined}
      helperText={message}
      slotProps={{
        htmlInput: numeric ? { inputMode: 'numeric' } : undefined,
        inputLabel: dateTime ? { shrink: true } : undefined,
      }}
    />
  )
}

type SwitchName = 'has_food_box' | 'has_diapers' | 'documentation_included' | 'has_room_cooler' | 'has_cold_chain_cooler'

function SwitchInput({ name }: { name: SwitchName }) {
  const { control } = useFormContext<ShipmentFormValues>()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field }) => (
        <FormControlLabel
          label={f[name]}
          control={
            <Switch
              checked={field.value}
              onChange={(_, checked) => field.onChange(checked)}
              onBlur={field.onBlur}
              inputRef={field.ref}
            />
          }
        />
      )}
    />
  )
}

type SelectName = 'type' | 'pharmacy_id' | 'center_id' | 'driver_id'

function SelectInput({
  name,
  options,
  required,
  disabled,
  helperText,
  onPicked,
}: {
  name: SelectName
  options: readonly Option[]
  required?: boolean
  disabled?: boolean
  helperText?: string
  onPicked?: () => void
}) {
  const { control } = useFormContext<ShipmentFormValues>()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => (
        <TextField
          select
          fullWidth
          label={f[name]}
          required={required}
          disabled={disabled}
          value={field.value}
          onChange={event => {
            field.onChange(event.target.value)
            onPicked?.()
          }}
          onBlur={field.onBlur}
          inputRef={field.ref}
          error={!!fieldState.error}
          helperText={fieldState.error?.message ?? helperText}
        >
          {options.map(option => (
            <MenuItem key={option.value} value={option.value}>
              {option.label}
            </MenuItem>
          ))}
        </TextField>
      )}
    />
  )
}

/** Ayuda de un selector que depende de la farmacia: elegirla antes, error de carga o lista vacía. */
function dependentHelp(
  pharmacyId: number | null,
  query: { data: unknown[] | undefined; isError: boolean },
  empty: string,
  failed: string
): string | undefined {
  if (pharmacyId === null) return t.chooseCenterFirst
  if (query.isError) return failed
  if (query.data && query.data.length === 0) return empty

  return undefined
}

/** Secciones del formulario de albarán (alta y edición). Lee el formulario del `FormProvider` de `ShipmentForm`. */
export function ShipmentFormFields({ pharmacies, saved }: { pharmacies: NamedRef[]; saved?: SavedChoices }) {
  const { control, setValue } = useFormContext<ShipmentFormValues>()
  const [pharmacyValue, hasRoomCooler, hasColdChainCooler] = useWatch({
    control,
    name: ['pharmacy_id', 'has_room_cooler', 'has_cold_chain_cooler'],
  })
  const pharmacyId = pharmacyValue === '' ? null : Number(pharmacyValue)
  const centers = usePharmacyCenterChoices(pharmacyId)
  const drivers = useDriverCandidates(pharmacyId)
  // El centro y el conductor guardados solo valen con su farmacia.
  const keepSaved = saved !== undefined && pharmacyId === saved.pharmacy.id

  const pharmacyOptions = withSaved(pharmacies, saved?.pharmacy).map(toOption)
  const centerOptions = withSaved(
    (centers.data ?? []).map(center => ({ id: center.id, name: center.nombre_centro })),
    keepSaved ? saved.center : null
  ).map(toOption)
  const driverOptions = [
    { value: '', label: t.noDriver },
    ...withSaved(drivers.data ?? [], keepSaved ? saved.driver : null).map(toOption),
  ]

  // Otra farmacia: el centro y el conductor elegidos pueden no valer (la farmacia debe atender el centro y el
  // conductor debe verla). Se vacían en el mismo cambio, no en un efecto.
  const onPharmacyPicked = () => {
    setValue('center_id', '', { shouldDirty: true })
    setValue('driver_id', '', { shouldDirty: true })
  }

  return (
    <>
      <Section title={t.sections.destination}>
        <Grid container spacing={2}>
          <Grid size={{ xs: 12, md: 4 }}>
            <SelectInput name="type" options={TYPE_OPTIONS} required />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <SelectInput name="pharmacy_id" options={pharmacyOptions} required onPicked={onPharmacyPicked} />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <SelectInput
              name="center_id"
              options={centerOptions}
              required
              disabled={pharmacyId === null}
              helperText={dependentHelp(pharmacyId, centers, t.noCenters, t.centersError)}
            />
          </Grid>
        </Grid>
      </Section>
      <Section title={t.sections.schedule}>
        <Grid container spacing={2}>
          <Grid size={{ xs: 12, md: 6 }}>
            <TextInput name="scheduled_at" dateTime />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <SelectInput
              name="driver_id"
              options={driverOptions}
              disabled={pharmacyId === null}
              helperText={dependentHelp(pharmacyId, drivers, t.noCandidates, t.candidatesError)}
            />
          </Grid>
        </Grid>
      </Section>
      <Section title={t.sections.load}>
        <Grid container spacing={2}>
          <Grid size={{ xs: 6, md: 3 }}>
            <TextInput name="num_packages" numeric />
          </Grid>
          <Grid size={{ xs: 6, md: 3 }}>
            <TextInput name="num_containers" numeric />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <TextInput name="container_serials" />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <TextInput name="other_products" />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <SwitchInput name="has_food_box" />
            <SwitchInput name="has_diapers" />
            <SwitchInput name="documentation_included" />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <SwitchInput name="has_room_cooler" />
            {hasRoomCooler && <TextInput name="room_cooler_serial" />}
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <SwitchInput name="has_cold_chain_cooler" />
            {hasColdChainCooler && <TextInput name="cold_chain_cooler_serial" />}
          </Grid>
        </Grid>
      </Section>
      <Section title={t.sections.items}>
        <ShipmentItemsEditor />
      </Section>
      <Section title={t.sections.notes}>
        <TextInput name="notes" multiline />
      </Section>
    </>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments && pnpm typecheck && pnpm lint`
Resultado esperado: PASS. Si `getByRole('region', …)` no encuentra la sección, comprobar que `Card component="section"` lleva `aria-labelledby` (un `<section>` solo es `region` con nombre accesible).

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): secciones del formulario de albaranes y editor de líneas

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Alta `/albaranes/nuevo` y edición `/albaranes/[id]/editar`

**Archivos:**
- Crear:
  - `web/src/features/shipments/ShipmentForm.tsx`
  - `web/src/features/shipments/ShipmentEditView.tsx`
  - `web/src/app/(app)/(main)/albaranes/nuevo/page.tsx`
  - `web/src/app/(app)/(main)/albaranes/[id]/editar/page.tsx`
- Test:
  - `web/src/features/shipments/ShipmentForm.test.tsx`
  - `web/src/features/shipments/ShipmentEditView.test.tsx`

**Interfaces:**
- Consume: `useCreateShipment`, `useUpdateShipment`, `useShipment` (tarea 2); `shipmentFormSchema`, `toShipmentPayload`, `shipmentToForm`, `emptyShipmentForm` (tarea 3); `applyShipmentErrors` (tarea 3); `ShipmentFormFields`, `type SavedChoices` (tarea 6); `useUnsavedChangesGuard` (`features/centers/useUnsavedChangesGuard.ts`); `usePermissions`; `requireTenantPermission`, `parseId`.
- Produce:
  - `ShipmentForm({ defaultValues, pharmacies, shipment? })`: alta (sin `shipment`) o edición. En alta y borrador: «Guardar borrador» (submit) y, con `shipments.publish`, «Guardar y publicar». En pendiente: solo «Guardar cambios». Tras guardar navega a `/albaranes/{id}`.
  - `ShipmentEditView({ id, pharmacies })`: carga la ficha; si `abilities.update` es `false`, aviso y enlace a la ficha.
  - Páginas `/albaranes/nuevo` (`shipments.create`) y `/albaranes/[id]/editar` (`shipments.update`), que pasan `account.pharmacies` de la sesión del servidor.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/ShipmentForm.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeShipment } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyShipmentForm, shipmentToForm } from './schemas/form'
import { ShipmentForm } from './ShipmentForm'

const create = vi.fn()
const update = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
const guard = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/centers/useUnsavedChangesGuard', () => ({
  useUnsavedChangesGuard: (active: boolean, message: string) => guard(active, message),
}))
vi.mock('./api', () => ({
  useCreateShipment: () => ({ mutateAsync: create }),
  useUpdateShipment: () => ({ mutateAsync: update }),
  usePharmacyCenterChoices: () => ({ data: [{ id: 5, nombre_centro: 'Residencia Los Olivos' }], isError: false }),
  useDriverCandidates: () => ({ data: [{ id: 7, name: 'Ana Ruiz' }], isError: false }),
}))

const t = es.shipments
const f = t.fields
const PHARMACIES = [{ id: 10, name: 'Farmacia Centro' }]

async function pick(label: string, option: string) {
  await userEvent.click(screen.getByRole('combobox', { name: startsWith(label) }))
  await userEvent.click(screen.getByRole('option', { name: option }))
}

function renderNew() {
  render(<ShipmentForm pharmacies={PHARMACIES} defaultValues={emptyShipmentForm(10)} />)
}

describe('ShipmentForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    create.mockResolvedValue(makeShipment())
    update.mockResolvedValue(makeShipment())
    account = makeAccount({ permissions: ['shipments.view', 'shipments.create', 'shipments.publish'] })
  })

  it('«Guardar borrador» crea el albarán sin publicar, sin las filas vacías, y abre la ficha', async () => {
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await userEvent.type(screen.getByRole('textbox', { name: t.item.name }), 'Omeprazol')
    await userEvent.click(screen.getByRole('button', { name: t.addItem }))
    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(create).toHaveBeenCalledWith(
      expect.objectContaining({
        pharmacy_id: 10,
        center_id: 5,
        driver_id: null,
        publish: false,
        items: [expect.objectContaining({ name: 'Omeprazol', quantity: 1 })],
      })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.savedDraft, { variant: 'success' })
    expect(push).toHaveBeenCalledWith('/albaranes/12')
  })

  it('«Guardar y publicar» sin conductor marca el campo y no llama a la API', async () => {
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await userEvent.click(screen.getByRole('button', { name: t.saveAndPublish }))

    expect(await screen.findByText(t.driverRequiredToPublish)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('«Guardar y publicar» con conductor publica en la misma petición', async () => {
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await pick(f.driver_id, 'Ana Ruiz')
    await userEvent.click(screen.getByRole('button', { name: t.saveAndPublish }))

    expect(create).toHaveBeenCalledWith(expect.objectContaining({ driver_id: 7, publish: true }))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.savedPublished, { variant: 'success' })
  })

  it('sin shipments.publish solo se guarda como borrador', () => {
    account = makeAccount({ permissions: ['shipments.view', 'shipments.create'] })
    renderNew()

    expect(screen.getByRole('button', { name: t.saveDraft })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.saveAndPublish })).not.toBeInTheDocument()
  })

  it('un 422 de una línea se pinta en su fila aunque haya filas vacías delante', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', { 'items.0.name': ['El nombre es demasiado largo.'] })
    )
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await userEvent.click(screen.getByRole('button', { name: t.addItem }))
    const second = screen.getByRole('group', { name: t.itemTitle(2) })
    await userEvent.type(within(second).getByRole('textbox', { name: t.item.name }), 'Omeprazol')
    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(await within(second).findByText('El nombre es demasiado largo.')).toBeInTheDocument()
    expect(enqueueSnackbar).not.toHaveBeenCalled()
    expect(push).not.toHaveBeenCalled()
  })

  it('un 422 en un campo del albarán se pinta en él', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', { driver_id: ['Este conductor no ve la farmacia.'] })
    )
    renderNew()

    await pick(f.center_id, 'Residencia Los Olivos')
    await pick(f.driver_id, 'Ana Ruiz')
    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(await screen.findByText('Este conductor no ve la farmacia.')).toBeInTheDocument()
  })

  it('un albarán pendiente solo ofrece «Guardar cambios» y no se queda sin conductor', async () => {
    const shipment = makeShipment({ status: 'pending' })
    account = makeAccount({ permissions: ['shipments.view', 'shipments.update', 'shipments.publish'] })
    render(<ShipmentForm pharmacies={PHARMACIES} shipment={shipment} defaultValues={shipmentToForm(shipment)} />)

    expect(screen.queryByRole('button', { name: t.saveDraft })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.saveAndPublish })).not.toBeInTheDocument()

    await pick(f.driver_id, t.noDriver)
    await userEvent.click(screen.getByRole('button', { name: t.saveChanges }))
    expect(await screen.findByText(t.driverRequiredPending)).toBeInTheDocument()
    expect(update).not.toHaveBeenCalled()

    await pick(f.driver_id, 'Ana Ruiz')
    await userEvent.click(screen.getByRole('button', { name: t.saveChanges }))
    expect(update).toHaveBeenCalledWith(
      expect.objectContaining({ publish: false, scheduled_at: shipment.scheduled_at, items: [expect.objectContaining({ id: 5 })] })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.savedChanges, { variant: 'success' })
  })

  it('si el albarán ya no se puede editar muestra el mensaje de la API', async () => {
    const shipment = makeShipment()
    update.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'Este albarán ya está en ruta.'))
    account = makeAccount({ permissions: ['shipments.view', 'shipments.update'] })
    render(<ShipmentForm pharmacies={PHARMACIES} shipment={shipment} defaultValues={shipmentToForm(shipment)} />)

    await userEvent.click(screen.getByRole('button', { name: t.saveDraft }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('Este albarán ya está en ruta.', { variant: 'error' })
  })

  it('avisa de los cambios sin guardar en cuanto se toca algo', async () => {
    renderNew()
    expect(guard).toHaveBeenLastCalledWith(false, t.unsavedConfirm)

    await userEvent.type(screen.getByRole('textbox', { name: f.notes }), 'Llamar al llegar')

    expect(guard).toHaveBeenLastCalledWith(true, t.unsavedConfirm)
  })
})
```

`web/src/features/shipments/ShipmentEditView.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { makeShipment, NO_SHIPMENT_ABILITIES } from '@/test/fixtures'

import { ShipmentEditView } from './ShipmentEditView'

let shipment: Shipment = makeShipment()

vi.mock('./api', () => ({
  useShipment: () => ({ data: shipment, isPending: false, error: null, refetch: vi.fn() }),
}))
vi.mock('./ShipmentForm', () => ({
  ShipmentForm: ({ defaultValues }: { defaultValues: { center_id: string } }) => (
    <div>{`form:${defaultValues.center_id}`}</div>
  ),
}))

const t = es.shipments

describe('ShipmentEditView', () => {
  it('rellena el formulario con el albarán', () => {
    shipment = makeShipment()
    render(<ShipmentEditView id={12} pharmacies={[{ id: 10, name: 'Farmacia Centro' }]} />)

    expect(screen.getByRole('heading', { name: t.editTitle('ALB-2026-0007') })).toBeInTheDocument()
    expect(screen.getByText('form:5')).toBeInTheDocument()
  })

  it('si ya no se puede editar lo dice y enlaza a la ficha', () => {
    shipment = makeShipment({ status: 'in_transit', abilities: { ...NO_SHIPMENT_ABILITIES, deliver: true } })
    render(<ShipmentEditView id={12} pharmacies={[]} />)

    expect(screen.getByText(t.notEditable)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.backToDetail })).toHaveAttribute('href', '/albaranes/12')
    expect(screen.queryByText('form:5')).not.toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/ShipmentForm.test.tsx src/features/shipments/ShipmentEditView.test.tsx`
Resultado esperado: FAIL («Failed to resolve import "./ShipmentForm"» y «"./ShipmentEditView"»).

- [ ] **Paso 3: Implementar**

`web/src/features/shipments/ShipmentForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Stack } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import { useUnsavedChangesGuard } from '@/features/centers/useUnsavedChangesGuard'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { NamedRef, Shipment } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

import { useCreateShipment, useUpdateShipment } from './api'
import { applyShipmentErrors } from './schemas/errors'
import { shipmentFormSchema, toShipmentPayload, type ShipmentFormValues } from './schemas/form'
import { ShipmentFormFields } from './ShipmentFormFields'

const t = es.shipments

type Props = {
  defaultValues: ShipmentFormValues
  /** Farmacias visibles de la sesión. */
  pharmacies: NamedRef[]
  /** El albarán que se edita (borrador o pendiente). Sin él, es un alta. */
  shipment?: Shipment
}

/** Alta y edición en una página por secciones (spec §4). */
export function ShipmentForm({ defaultValues, pharmacies, shipment }: Props) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { can } = usePermissions()
  const create = useCreateShipment()
  const update = useUpdateShipment(shipment?.id ?? 0)
  const form = useForm<ShipmentFormValues>({ resolver: zodResolver(shipmentFormSchema), defaultValues })
  const { handleSubmit, setError, formState } = form
  const [saved, setSaved] = useState(false)
  const pending = shipment?.status === 'pending'
  const canPublish = !pending && can('shipments.publish')

  useUnsavedChangesGuard(formState.isDirty && !saved, t.unsavedConfirm)

  const submit = (publish: boolean) =>
    handleSubmit(async values => {
      // Publicar exige conductor y un pendiente no puede quedarse sin él (spec §2): se avisa sin llamar a la API.
      if ((publish || pending) && values.driver_id === '') {
        setError(
          'driver_id',
          { type: 'required', message: pending ? t.driverRequiredPending : t.driverRequiredToPublish },
          { shouldFocus: true }
        )
        return
      }

      const { payload, itemRows } = toShipmentPayload(values, { publish, original: shipment ?? null })

      try {
        const result = shipment ? await update.mutateAsync(payload) : await create.mutateAsync(payload)
        setSaved(true)
        enqueueSnackbar(publish ? t.savedPublished : pending ? t.savedChanges : t.savedDraft, { variant: 'success' })
        router.push(`/albaranes/${result.id}`)
      } catch (error) {
        const apiError = toApiError(error)

        if (!applyShipmentErrors(apiError, setError, itemRows)) enqueueSnackbar(apiError.message, { variant: 'error' })
      }
    })

  const busy = formState.isSubmitting

  return (
    <FormProvider {...form}>
      <Stack component="form" spacing={3} onSubmit={submit(false)} noValidate>
        <ShipmentFormFields
          pharmacies={pharmacies}
          saved={
            shipment
              ? { pharmacy: shipment.pharmacy, center: shipment.center, driver: shipment.driver }
              : undefined
          }
        />
        <Stack direction={{ xs: 'column-reverse', sm: 'row' }} justifyContent="flex-end" spacing={2}>
          <Button component={Link} href={shipment ? `/albaranes/${shipment.id}` : '/albaranes'}>
            {es.common.cancel}
          </Button>
          {pending ? (
            <Button type="submit" variant="contained" disabled={busy}>
              {t.saveChanges}
            </Button>
          ) : (
            <>
              <Button type="submit" variant={canPublish ? 'outlined' : 'contained'} disabled={busy}>
                {t.saveDraft}
              </Button>
              {canPublish && (
                <Button variant="contained" onClick={event => void submit(true)(event)} disabled={busy}>
                  {t.saveAndPublish}
                </Button>
              )}
            </>
          )}
        </Stack>
      </Stack>
    </FormProvider>
  )
}
```

`web/src/features/shipments/ShipmentEditView.tsx`:

```tsx
'use client'

import { Alert, Box, Button, CircularProgress, Stack, Typography } from '@mui/material'
import Link from 'next/link'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import type { NamedRef } from '@/lib/api/types'

import { useShipment } from './api'
import { shipmentToForm } from './schemas/form'
import { ShipmentForm } from './ShipmentForm'

const t = es.shipments

export function ShipmentEditView({ id, pharmacies }: { id: number; pharmacies: NamedRef[] }) {
  const { data: shipment, isPending, error, refetch } = useShipment(id)

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  if (error || !shipment) return <LoadError error={error} onRetry={refetch} />

  // Solo borradores y pendientes (la API ya lo refleja en `abilities.update`).
  if (!shipment.abilities.update) {
    return (
      <Stack spacing={2}>
        <Alert severity="info">{t.notEditable}</Alert>
        <Box>
          <Button component={Link} href={`/albaranes/${id}`} variant="outlined">
            {t.backToDetail}
          </Button>
        </Box>
      </Stack>
    )
  }

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{t.editTitle(shipment.code)}</Typography>
      <ShipmentForm
        key={shipment.id}
        shipment={shipment}
        pharmacies={pharmacies}
        defaultValues={shipmentToForm(shipment)}
      />
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/albaranes/nuevo/page.tsx`:

```tsx
import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { emptyShipmentForm } from '@/features/shipments/schemas/form'
import { ShipmentForm } from '@/features/shipments/ShipmentForm'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.shipments.new }

export default async function NewShipmentPage() {
  const { account } = await requireTenantPermission('shipments.create')
  const { pharmacies } = account
  // Con una sola farmacia visible ya viene elegida (spec §4).
  const defaultValues = emptyShipmentForm(pharmacies.length === 1 ? pharmacies[0].id : null)

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.shipments.new}</Typography>
      <ShipmentForm pharmacies={pharmacies} defaultValues={defaultValues} />
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/albaranes/[id]/editar/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { ShipmentEditView } from '@/features/shipments/ShipmentEditView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.shipments.edit }

export default async function EditShipmentPage({ params }: { params: Promise<{ id: string }> }) {
  const { account } = await requireTenantPermission('shipments.update')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <ShipmentEditView id={id} pharmacies={account.pharmacies} />
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments && pnpm typecheck && pnpm lint`
Resultado esperado: PASS.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): alta y edición de albaranes con borrador, publicación y errores por línea

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Firma táctil (`SignaturePad`)

**Archivos:**
- Crear:
  - `web/src/features/shipments/SignaturePad.tsx`
- Test:
  - `web/src/features/shipments/SignaturePad.test.tsx`

**Interfaces:**
- Consume: `signature_pad` (clase por defecto: `new SignaturePad(canvas, options)`, `addEventListener('endStroke', fn)`, `removeEventListener`, `isEmpty()`, `toDataURL('image/png')`, `toData()`, `fromData(data)`, `clear()`, `off()`).
- Produce: `SignaturePad({ label: string; onChange: (dataUrl: string) => void; error?: string })`. Emite el PNG en base64 (`data:image/png;base64,…`) al terminar cada trazo y `''` al borrar. El lienzo ocupa todo el ancho, se adapta al cambiar de tamaño (sin perder lo dibujado), admite el dedo (`touch-action: none`) y lleva `aria-invalid` con error.

En jsdom el `canvas` no está implementado: las pruebas simulan `signature_pad` con una clase falsa (que permite «dibujar» un trazo) y `HTMLCanvasElement.prototype.getContext` devuelve `null` (el componente lo tolera).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/SignaturePad.test.tsx`:

```tsx
import { act, fireEvent, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { SignaturePad } from './SignaturePad'

type FakePad = {
  stroke: () => void
  clear: ReturnType<typeof vi.fn>
  fromData: ReturnType<typeof vi.fn>
  off: ReturnType<typeof vi.fn>
}

const { pads } = vi.hoisted(() => ({ pads: [] as FakePad[] }))

vi.mock('signature_pad', () => ({
  default: class {
    private empty = true
    private listeners: (() => void)[] = []
    clear = vi.fn(() => {
      this.empty = true
    })
    fromData = vi.fn()
    off = vi.fn()

    constructor() {
      pads.push(this)
    }

    addEventListener(_type: string, listener: () => void) {
      this.listeners.push(listener)
    }

    removeEventListener(_type: string, listener: () => void) {
      this.listeners = this.listeners.filter(item => item !== listener)
    }

    isEmpty() {
      return this.empty
    }

    toDataURL() {
      return 'data:image/png;base64,iVBORw0KGgo='
    }

    toData() {
      return [{ points: [] }]
    }

    /** Simula que el usuario termina un trazo. */
    stroke() {
      this.empty = false
      this.listeners.forEach(listener => listener())
    }
  },
}))

const d = es.shipments.dialogs

describe('SignaturePad', () => {
  beforeEach(() => {
    pads.length = 0
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(null)
  })

  afterEach(() => vi.restoreAllMocks())

  it('emite el PNG en base64 al terminar un trazo', () => {
    const onChange = vi.fn()
    render(<SignaturePad label={d.signature} onChange={onChange} />)

    act(() => pads[0].stroke())

    expect(onChange).toHaveBeenLastCalledWith('data:image/png;base64,iVBORw0KGgo=')
  })

  it('«Borrar firma» limpia el lienzo y emite vacío', async () => {
    const onChange = vi.fn()
    render(<SignaturePad label={d.signature} onChange={onChange} />)
    act(() => pads[0].stroke())

    await userEvent.click(screen.getByRole('button', { name: d.clearSignature }))

    expect(pads[0].clear).toHaveBeenCalled()
    expect(onChange).toHaveBeenLastCalledWith('')
  })

  it('con error marca el lienzo con aria-invalid y muestra el mensaje', () => {
    const { rerender } = render(<SignaturePad label={d.signature} onChange={vi.fn()} />)
    expect(screen.getByLabelText(d.signature)).not.toHaveAttribute('aria-invalid')

    rerender(<SignaturePad label={d.signature} onChange={vi.fn()} error={es.shipments.validation.signatureRequired} />)

    expect(screen.getByLabelText(d.signature)).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText(es.shipments.validation.signatureRequired)).toBeInTheDocument()
  })

  it('al cambiar de tamaño (girar el móvil) redibuja lo firmado en vez de perderlo', () => {
    render(<SignaturePad label={d.signature} onChange={vi.fn()} />)
    pads[0].fromData.mockClear()

    fireEvent(window, new Event('resize'))

    expect(pads[0].fromData).toHaveBeenCalledWith([{ points: [] }])
  })

  it('al desmontarse suelta los eventos del lienzo', () => {
    const { unmount } = render(<SignaturePad label={d.signature} onChange={vi.fn()} />)

    unmount()

    expect(pads[0].off).toHaveBeenCalled()
  })

  it('usa siempre el último onChange', () => {
    const first = vi.fn()
    const second = vi.fn()
    const { rerender } = render(<SignaturePad label={d.signature} onChange={first} />)
    rerender(<SignaturePad label={d.signature} onChange={second} />)

    act(() => pads[0].stroke())

    expect(first).not.toHaveBeenCalled()
    expect(second).toHaveBeenCalled()
    expect(pads).toHaveLength(1)
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/SignaturePad.test.tsx`
Resultado esperado: FAIL («Failed to resolve import "./SignaturePad"»).

- [ ] **Paso 3: Implementar**

`web/src/features/shipments/SignaturePad.tsx`:

```tsx
'use client'

import { Button, FormControl, FormHelperText, FormLabel, Stack, styled } from '@mui/material'
import SignaturePadLib from 'signature_pad'
import { useEffect, useId, useRef } from 'react'

import { es } from '@/i18n/es'

const d = es.shipments.dialogs

/** `canvas` con `sx` y una ref tipada como `HTMLCanvasElement`. */
const Canvas = styled('canvas')({})

type Props = {
  label: string
  /** Data URI PNG (`data:image/png;base64,…`) al terminar cada trazo; `''` al borrar. */
  onChange: (dataUrl: string) => void
  error?: string
}

/**
 * Firma con el dedo o el ratón sobre `signature_pad`. El lienzo ocupa todo el ancho y se ajusta a la densidad de
 * píxeles; al cambiar de tamaño (girar el móvil) se redibuja lo firmado. Se crea una sola vez: `onChange` se lee de
 * una ref para no recrear el lienzo (y perder la firma) en cada render.
 */
export function SignaturePad({ label, onChange, error }: Props) {
  const canvasRef = useRef<HTMLCanvasElement>(null)
  const padRef = useRef<SignaturePadLib | null>(null)
  const onChangeRef = useRef(onChange)
  const labelId = useId()
  const helpId = useId()

  useEffect(() => {
    onChangeRef.current = onChange
  }, [onChange])

  useEffect(() => {
    const canvas = canvasRef.current

    if (!canvas) return

    const pad = new SignaturePadLib(canvas, { penColor: '#111111' })
    padRef.current = pad

    const emit = () => onChangeRef.current(pad.isEmpty() ? '' : pad.toDataURL('image/png'))

    const resize = () => {
      const ratio = Math.max(window.devicePixelRatio || 1, 1)
      const strokes = pad.toData()
      canvas.width = canvas.offsetWidth * ratio
      canvas.height = canvas.offsetHeight * ratio
      canvas.getContext('2d')?.scale(ratio, ratio)
      // Cambiar el tamaño del lienzo lo borra: se vuelve a pintar lo firmado.
      pad.clear()
      pad.fromData(strokes)
    }

    resize()
    pad.addEventListener('endStroke', emit)
    window.addEventListener('resize', resize)

    return () => {
      window.removeEventListener('resize', resize)
      pad.removeEventListener('endStroke', emit)
      pad.off()
      padRef.current = null
    }
  }, [])

  const clear = () => {
    padRef.current?.clear()
    onChange('')
  }

  return (
    <FormControl error={error !== undefined} fullWidth>
      <FormLabel id={labelId} component="span">
        {label}
      </FormLabel>
      <Stack spacing={1} mt={1}>
        <Canvas
          ref={canvasRef}
          tabIndex={0}
          aria-labelledby={labelId}
          aria-describedby={helpId}
          aria-invalid={error !== undefined ? true : undefined}
          sx={{
            width: '100%',
            height: 200,
            display: 'block',
            touchAction: 'none',
            bgcolor: 'common.white',
            border: 1,
            borderColor: error !== undefined ? 'error.main' : 'divider',
            borderRadius: 1,
          }}
        />
        <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={1}>
          <FormHelperText id={helpId} sx={{ m: 0 }}>
            {error ?? d.signatureHelp}
          </FormHelperText>
          <Button size="small" onClick={clear}>
            {d.clearSignature}
          </Button>
        </Stack>
      </Stack>
    </FormControl>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments/SignaturePad.test.tsx && pnpm typecheck && pnpm lint`
Resultado esperado: PASS. Si el lint de React Compiler marca la escritura de la ref, se mantiene dentro del `useEffect` (nunca durante el render).

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): firma táctil para la entrega de albaranes

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 9: Contenido de las pestañas de la ficha (resumen, líneas, temperaturas, fotos, entrega e historial)

**Archivos:**
- Crear:
  - `web/src/features/shipments/summary.ts`
  - `web/src/features/shipments/ShipmentSummary.tsx`
  - `web/src/features/shipments/ShipmentItemsTable.tsx`
  - `web/src/features/shipments/ShipmentTemperatures.tsx`
  - `web/src/features/shipments/ShipmentPhotos.tsx`
  - `web/src/features/shipments/ShipmentDelivery.tsx`
  - `web/src/features/shipments/ShipmentHistory.tsx`
- Test:
  - `web/src/features/shipments/ShipmentTabs.test.tsx`

**Interfaces:**
- Consume: `useUploadShipmentPhoto` (tarea 2), `useSignedFileUrl` (tarea 2, `features/files/api.ts`), `openUrl` (`features/files/openUrl.ts`), `photoProblem`, `PHOTO_ACCEPT`, `MAX_PHOTOS` (tarea 4), `statusLabel`, `coolerLabel`, `isFinal` (tarea 1), `DetailItem`, `formatDate`, `formatDateTime`.
- Produce:
  - `closingReason(shipment) → string | null` (motivo de fallida, devolución o cancelación) en `summary.ts`.
  - `ShipmentSummary({ shipment })`, `ShipmentItemsTable({ items })`, `ShipmentTemperatures({ shipment, onAdd })` (botón «Añadir lectura» con `abilities.add_temperature` y alguna nevera), `ShipmentPhotos({ shipment })` (galería con URL firmada y «Subir foto» con `abilities.add_photo`, hasta 20), `ShipmentDelivery({ signature })`, `ShipmentHistory({ history })`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/ShipmentTabs.test.tsx`:

```tsx
import { fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { ShipmentPhoto } from '@/lib/api/types'
import { makeShipment, NO_SHIPMENT_ABILITIES } from '@/test/fixtures'

import { ShipmentDelivery } from './ShipmentDelivery'
import { ShipmentHistory } from './ShipmentHistory'
import { ShipmentItemsTable } from './ShipmentItemsTable'
import { ShipmentPhotos } from './ShipmentPhotos'
import { ShipmentSummary } from './ShipmentSummary'
import { ShipmentTemperatures } from './ShipmentTemperatures'
import { closingReason } from './summary'

const upload = vi.fn()
const openUrl = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({ useUploadShipmentPhoto: () => ({ mutateAsync: upload, isPending: false }) }))
vi.mock('@/features/files/api', () => ({
  useSignedFileUrl: (id: number | null) => ({ data: id === null ? undefined : `https://files.test/${id}`, isError: false }),
}))
vi.mock('@/features/files/openUrl', () => ({ openUrl: (url: string) => openUrl(url) }))

const t = es.shipments

const photo = (id: number): ShipmentPhoto => ({
  id,
  file_id: id,
  original_name: `foto-${id}.jpg`,
  created_at: '2026-10-10T09:00:00+00:00',
  uploaded_by: { id: 7, name: 'Ana Ruiz' },
})

describe('pestañas de la ficha del albarán', () => {
  beforeEach(() => vi.clearAllMocks())

  it('Resumen: destino, conductor, neveras con su número de serie y el motivo del cierre', () => {
    const shipment = makeShipment({
      status: 'failed',
      status_history: [
        ...makeShipment().status_history,
        {
          id: 2,
          from_status: 'in_transit',
          to_status: 'failed',
          reason: 'Centro cerrado',
          changed_at: '2026-10-10T10:00:00+00:00',
          changed_by: { id: 7, name: 'Ana Ruiz' },
        },
      ],
    })
    render(<ShipmentSummary shipment={shipment} />)

    expect(screen.getByText('Calle Mayor 10, Valencia')).toBeInTheDocument()
    expect(screen.getByText('ana@farmacia.com')).toBeInTheDocument()
    expect(screen.getByText(t.summary.withSerial('R-9'))).toBeInTheDocument()
    expect(screen.getByText('Centro cerrado')).toBeInTheDocument()
    expect(closingReason(shipment)).toBe('Centro cerrado')
    expect(closingReason(makeShipment({ status: 'delivered' }))).toBeNull()
  })

  it('Líneas: caducidad con fecha española y las devueltas con su motivo', () => {
    const [item] = makeShipment().items
    render(
      <ShipmentItemsTable
        items={[item, { ...item, id: 6, position: 1, name: 'Insulina', is_returned: true, return_reason: 'Rotura' }]}
      />
    )

    expect(screen.getAllByText('31/01/2027')).toHaveLength(2)
    expect(within(screen.getByRole('row', { name: /Insulina/ })).getByText(t.itemsTable.returnedWithReason('Rotura'))).toBeInTheDocument()
  })

  it('Líneas: sin líneas lo dice', () => {
    render(<ShipmentItemsTable items={[]} />)

    expect(screen.getByText(t.noItems)).toBeInTheDocument()
  })

  it('Temperaturas: rangos, lecturas fuera de rango marcadas y «Añadir lectura»', async () => {
    const onAdd = vi.fn()
    const shipment = makeShipment({
      temperature_logs: [
        {
          id: 3,
          cooler_type: 'room',
          temp_celsius: 27.5,
          recorded_at: '2026-10-10T08:05:00+00:00',
          is_out_of_range: true,
          source: 'manual',
          recorded_by: { id: 7, name: 'Ana Ruiz' },
          notes: null,
        },
        {
          id: 4,
          cooler_type: 'room',
          temp_celsius: 20,
          recorded_at: '2026-10-10T09:05:00+00:00',
          is_out_of_range: false,
          source: 'manual',
          recorded_by: null,
          notes: 'Llegada',
        },
      ],
    })
    render(<ShipmentTemperatures shipment={shipment} onAdd={onAdd} />)

    expect(screen.getByText(t.temperatures.ranges('15–25 °C', '2–8 °C'))).toBeInTheDocument()
    expect(within(screen.getByRole('row', { name: /27,5 °C/ })).getByText(t.temperatures.outOfRange)).toBeInTheDocument()
    expect(within(screen.getByRole('row', { name: /20 °C/ })).queryByText(t.temperatures.outOfRange)).toBeNull()
    expect(screen.getByText(t.temperatures.unknownUser)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.temperatures.add }))
    expect(onAdd).toHaveBeenCalled()
  })

  it('Temperaturas: sin permiso o sin neveras no se pueden añadir', () => {
    const { unmount } = render(
      <ShipmentTemperatures shipment={makeShipment({ abilities: NO_SHIPMENT_ABILITIES })} onAdd={vi.fn()} />
    )
    expect(screen.queryByRole('button', { name: t.temperatures.add })).not.toBeInTheDocument()
    unmount()

    render(
      <ShipmentTemperatures
        shipment={makeShipment({ has_room_cooler: false, has_cold_chain_cooler: false })}
        onAdd={vi.fn()}
      />
    )
    expect(screen.queryByRole('button', { name: t.temperatures.add })).not.toBeInTheDocument()
    expect(screen.getByText(t.temperatures.noCoolers)).toBeInTheDocument()
  })

  it('Fotos: miniaturas con URL firmada que se abren en otra pestaña', async () => {
    render(<ShipmentPhotos shipment={makeShipment({ photos: [photo(40)] })} />)

    expect(screen.getByRole('img', { name: 'foto-40.jpg' })).toHaveAttribute('src', 'https://files.test/40')
    await userEvent.click(screen.getByRole('button', { name: t.photos.openAria('foto-40.jpg') }))

    expect(openUrl).toHaveBeenCalledWith('https://files.test/40')
  })

  it('Fotos: sube una imagen válida y rechaza otras sin llamar a la API', async () => {
    upload.mockResolvedValue(makeShipment())
    render(<ShipmentPhotos shipment={makeShipment()} />)
    const input = screen.getByLabelText(t.photos.upload, { selector: 'input' })

    fireEvent.change(input, { target: { files: [new File(['x'], 'plano.gif', { type: 'image/gif' })] } })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.validation.photoType, { variant: 'error' })
    expect(upload).not.toHaveBeenCalled()

    const jpg = new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })
    await userEvent.upload(input, jpg)

    expect(upload).toHaveBeenCalledWith(jpg)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.photos.uploaded, { variant: 'success' })
  })

  it('Fotos: muestra el error de la API (p. ej. el máximo de 20)', async () => {
    upload.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { photo: ['Máximo 20 fotos.'] }))
    render(<ShipmentPhotos shipment={makeShipment()} />)

    await userEvent.upload(
      screen.getByLabelText(t.photos.upload, { selector: 'input' }),
      new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })
    )

    expect(enqueueSnackbar).toHaveBeenCalledWith('Máximo 20 fotos.', { variant: 'error' })
  })

  it('Fotos: con 20 fotos o sin permiso no se puede subir', () => {
    const photos = Array.from({ length: 20 }, (_, index) => photo(index + 1))
    const { unmount } = render(<ShipmentPhotos shipment={makeShipment({ photos })} />)
    expect(screen.getByRole('button', { name: t.photos.upload })).toBeDisabled()
    expect(screen.getByText(t.photos.max)).toBeInTheDocument()
    unmount()

    render(<ShipmentPhotos shipment={makeShipment({ abilities: NO_SHIPMENT_ABILITIES })} />)
    expect(screen.queryByRole('button', { name: t.photos.upload })).not.toBeInTheDocument()
    expect(screen.getByText(t.photos.empty)).toBeInTheDocument()
  })

  it('Entrega: firma con URL firmada, quién recibe y su DNI', () => {
    render(
      <ShipmentDelivery
        signature={{
          signer_name: 'Marta Gil',
          signer_id_document: '12345678Z',
          signed_at: '2026-10-10T10:00:00+00:00',
          file_id: 41,
        }}
      />
    )

    expect(screen.getByRole('img', { name: t.delivery.signatureAlt('Marta Gil') })).toHaveAttribute(
      'src',
      'https://files.test/41'
    )
    expect(screen.getByText('12345678Z')).toBeInTheDocument()
  })

  it('Historial: creación y cambios con usuario y motivo', () => {
    render(
      <ShipmentHistory
        history={[
          ...makeShipment().status_history,
          {
            id: 2,
            from_status: 'draft',
            to_status: 'cancelled',
            reason: 'Duplicado',
            changed_at: '2026-10-09T10:00:00+00:00',
            changed_by: null,
          },
        ]}
      />
    )

    expect(screen.getByText(t.history.created('Borrador'))).toBeInTheDocument()
    expect(screen.getByText(t.history.change('Borrador', 'Cancelado'))).toBeInTheDocument()
    expect(screen.getByText('Duplicado')).toBeInTheDocument()
    expect(screen.getByText(t.history.unknownUser)).toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/ShipmentTabs.test.tsx`
Resultado esperado: FAIL («Failed to resolve import "./ShipmentDelivery"» y los demás).

- [ ] **Paso 3: Implementar**

`web/src/features/shipments/summary.ts`:

```ts
import type { Shipment } from '@/lib/api/types'

/** Motivo de una fallida, devolución o cancelación: el del último cambio a ese estado. Una entrega no lleva motivo. */
export function closingReason(shipment: Pick<Shipment, 'status' | 'status_history'>): string | null {
  if (!['failed', 'returned', 'cancelled'].includes(shipment.status)) return null

  return shipment.status_history.findLast(change => change.to_status === shipment.status)?.reason ?? null
}
```

`web/src/features/shipments/ShipmentSummary.tsx`:

```tsx
import { Card, CardContent, Grid, Stack, Typography } from '@mui/material'

import { DetailItem } from '@/components/data/DetailItem'
import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { closingReason } from './summary'

const t = es.shipments
const s = t.summary
const f = t.fields

type Pair = [string, string]

const yesNo = (value: boolean) => (value ? es.common.yes : es.common.no)
const text = (value: string | null | undefined) => value || es.common.empty
const cooler = (carried: boolean, serial: string | null) =>
  !carried ? es.common.no : serial ? s.withSerial(serial) : es.common.yes

function Block({ title, items }: { title: string; items: Pair[] }) {
  return (
    <Card>
      <CardContent>
        <Typography variant="h3" component="h2" mb={2}>
          {title}
        </Typography>
        <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
          {items.map(([label, value]) => (
            <DetailItem key={label} label={label} value={value} />
          ))}
        </Grid>
      </CardContent>
    </Card>
  )
}

/** Pestaña «Resumen»: destino, conductor, tiempos, carga, neveras y notas (spec §4). */
export function ShipmentSummary({ shipment }: { shipment: Shipment }) {
  const address = [shipment.center?.address, shipment.center?.city].filter(Boolean).join(', ')
  const reason = closingReason(shipment)
  const email = shipment.driver?.email

  const destination: Pair[] = [
    [s.center, shipment.center?.name ?? t.noCenter],
    [s.address, text(address)],
    [s.pharmacy, shipment.pharmacy.name],
    [s.driver, shipment.driver?.name ?? t.noDriver],
    ...(email ? [[s.driverEmail, email] satisfies Pair] : []),
  ]
  const times: Pair[] = [
    [s.scheduledAt, formatDateTime(shipment.scheduled_at)],
    [s.departedAt, formatDateTime(shipment.departed_at)],
    [s.arrivedAt, formatDateTime(shipment.arrived_at)],
    [s.completedAt, formatDateTime(shipment.completed_at)],
    [s.createdBy, shipment.created_by?.name ?? es.common.empty],
  ]
  const load: Pair[] = [
    [f.num_packages, String(shipment.num_packages)],
    [f.num_containers, String(shipment.num_containers)],
    [f.container_serials, text(shipment.container_serials)],
    [f.has_food_box, yesNo(shipment.has_food_box)],
    [f.has_diapers, yesNo(shipment.has_diapers)],
    [f.other_products, text(shipment.other_products)],
    [f.documentation_included, yesNo(shipment.documentation_included)],
    [f.has_room_cooler, cooler(shipment.has_room_cooler, shipment.room_cooler_serial)],
    [f.has_cold_chain_cooler, cooler(shipment.has_cold_chain_cooler, shipment.cold_chain_cooler_serial)],
  ]
  const notes: Pair[] = [[s.notes, text(shipment.notes)], ...(reason ? [[s.reason, reason] satisfies Pair] : [])]

  return (
    <Stack spacing={2}>
      <Block title={s.destination} items={destination} />
      <Block title={s.times} items={times} />
      <Block title={s.load} items={load} />
      <Block title={s.notes} items={notes} />
    </Stack>
  )
}
```

`web/src/features/shipments/ShipmentItemsTable.tsx`:

```tsx
import { Card, Chip, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { ShipmentItem } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

const t = es.shipments
const ti = t.item

/** Pestaña «Líneas»: las devueltas llevan su motivo. */
export function ShipmentItemsTable({ items }: { items: ShipmentItem[] }) {
  if (items.length === 0) return <Typography color="text.secondary">{t.noItems}</Typography>

  return (
    <Card>
      <TableContainer>
        <Table size="small" aria-label={t.tabs.items}>
          <TableHead>
            <TableRow>
              <TableCell>{t.itemsTable.position}</TableCell>
              <TableCell>{ti.name}</TableCell>
              <TableCell>{ti.national_code}</TableCell>
              <TableCell align="right">{ti.quantity}</TableCell>
              <TableCell>{ti.batch}</TableCell>
              <TableCell>{ti.expiry_date}</TableCell>
              <TableCell>{ti.requires_cold_chain}</TableCell>
              <TableCell>{t.itemsTable.status}</TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {items.map((item, index) => (
              <TableRow key={item.id}>
                <TableCell>{index + 1}</TableCell>
                <TableCell>
                  {item.name}
                  {item.notes && (
                    <Typography variant="caption" color="text.secondary" display="block">
                      {item.notes}
                    </Typography>
                  )}
                </TableCell>
                <TableCell>{item.national_code ?? es.common.empty}</TableCell>
                <TableCell align="right">{item.quantity}</TableCell>
                <TableCell>{item.batch ?? es.common.empty}</TableCell>
                <TableCell>{formatDate(item.expiry_date)}</TableCell>
                <TableCell>{item.requires_cold_chain ? es.common.yes : es.common.no}</TableCell>
                <TableCell>
                  {item.is_returned ? (
                    <Chip
                      size="small"
                      color="warning"
                      label={
                        item.return_reason ? t.itemsTable.returnedWithReason(item.return_reason) : t.itemsTable.returned
                      }
                    />
                  ) : (
                    es.common.empty
                  )}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </TableContainer>
    </Card>
  )
}
```

`web/src/features/shipments/ShipmentTemperatures.tsx`:

```tsx
import {
  Button,
  Card,
  Chip,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  Typography,
} from '@mui/material'

import { es } from '@/i18n/es'
import type { Shipment, TemperatureRange } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { coolerLabel } from './labels'

const t = es.shipments
const tt = t.temperatures

const number = new Intl.NumberFormat('es-ES', { maximumFractionDigits: 2 })
const celsius = (value: number) => tt.value(number.format(value))
const range = (value: TemperatureRange) => tt.range(number.format(value.min), number.format(value.max))

/** Pestaña «Temperaturas»: las fuera de rango (calculado por la API al guardar) en rojo, con los rangos a la vista. */
export function ShipmentTemperatures({ shipment, onAdd }: { shipment: Shipment; onAdd: () => void }) {
  const carries = shipment.has_room_cooler || shipment.has_cold_chain_cooler
  const logs = shipment.temperature_logs

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1}>
        <Typography variant="body2" color="text.secondary">
          {tt.ranges(range(shipment.temperature_ranges.room), range(shipment.temperature_ranges.cold_chain))}
        </Typography>
        {shipment.abilities.add_temperature && carries && (
          <Button variant="outlined" onClick={onAdd}>
            {tt.add}
          </Button>
        )}
      </Stack>
      {!carries && <Typography color="text.secondary">{tt.noCoolers}</Typography>}
      {logs.length === 0 ? (
        <Typography color="text.secondary">{tt.empty}</Typography>
      ) : (
        <Card>
          <TableContainer>
            <Table size="small" aria-label={t.tabs.temperatures}>
              <TableHead>
                <TableRow>
                  <TableCell>{tt.columns.cooler}</TableCell>
                  <TableCell>{tt.columns.temperature}</TableCell>
                  <TableCell>{tt.columns.recordedAt}</TableCell>
                  <TableCell>{tt.columns.recordedBy}</TableCell>
                  <TableCell>{tt.columns.notes}</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {logs.map(log => (
                  <TableRow key={log.id}>
                    <TableCell>{coolerLabel(log.cooler_type)}</TableCell>
                    <TableCell sx={log.is_out_of_range ? { color: 'error.main', fontWeight: 600 } : undefined}>
                      <Stack direction="row" spacing={1} alignItems="center">
                        <span>{celsius(log.temp_celsius)}</span>
                        {log.is_out_of_range && <Chip size="small" color="error" label={tt.outOfRange} />}
                      </Stack>
                    </TableCell>
                    <TableCell>{formatDateTime(log.recorded_at)}</TableCell>
                    <TableCell>{log.recorded_by?.name ?? tt.unknownUser}</TableCell>
                    <TableCell>{log.notes ?? es.common.empty}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </TableContainer>
        </Card>
      )}
    </Stack>
  )
}
```

`web/src/features/shipments/ShipmentPhotos.tsx`:

```tsx
'use client'

import AddAPhotoOutlined from '@mui/icons-material/AddAPhotoOutlined'
import {
  Box,
  Button,
  Card,
  CardActionArea,
  CardContent,
  CircularProgress,
  Grid,
  LinearProgress,
  Stack,
  Typography,
} from '@mui/material'
import { useSnackbar } from 'notistack'
import { useRef } from 'react'

import { useSignedFileUrl } from '@/features/files/api'
import { openUrl } from '@/features/files/openUrl'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Shipment, ShipmentPhoto } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { useUploadShipmentPhoto } from './api'
import { MAX_PHOTOS, PHOTO_ACCEPT, photoProblem } from './schemas/actions'

const p = es.shipments.photos

/** Miniatura con la URL firmada (se renueva antes de caducar); al pulsarla se abre esa misma URL. */
function PhotoThumb({ photo }: { photo: ShipmentPhoto }) {
  const url = useSignedFileUrl(photo.file_id)

  return (
    <Card variant="outlined">
      <CardActionArea
        aria-label={p.openAria(photo.original_name)}
        disabled={!url.data}
        onClick={() => {
          if (url.data) openUrl(url.data)
        }}
      >
        {url.data ? (
          <Box
            component="img"
            src={url.data}
            alt={photo.original_name}
            sx={{ width: '100%', height: 160, objectFit: 'cover', display: 'block' }}
          />
        ) : (
          <Box sx={{ height: 160, display: 'grid', placeItems: 'center' }}>
            {url.isError ? (
              <Typography variant="caption" color="error">
                {p.loadError}
              </Typography>
            ) : (
              <CircularProgress size={24} aria-label={es.common.loading} />
            )}
          </Box>
        )}
      </CardActionArea>
      <CardContent sx={{ py: 1 }}>
        <Typography variant="caption" color="text.secondary">
          {p.meta(formatDateTime(photo.created_at), photo.uploaded_by?.name ?? p.unknownUploader)}
        </Typography>
      </CardContent>
    </Card>
  )
}

/** Pestaña «Fotos». Las fotos no se borran: son prueba de la entrega (spec §2). */
export function ShipmentPhotos({ shipment }: { shipment: Shipment }) {
  const { enqueueSnackbar } = useSnackbar()
  const upload = useUploadShipmentPhoto(shipment.id)
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)
  const full = shipment.photos.length >= MAX_PHOTOS

  const onFile = async (file: File | undefined) => {
    if (!file) return

    const problem = photoProblem(file)

    if (problem) {
      enqueueSnackbar(problem, { variant: 'error' })
      return
    }

    try {
      await upload.mutateAsync(file)
      enqueueSnackbar(p.uploaded, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.fieldErrors.photo?.[0] ?? apiError.message, { variant: 'error' })
    }
  }

  return (
    <Stack spacing={2}>
      {shipment.abilities.add_photo && (
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'center' }}>
          <Box>
            <Button
              variant="outlined"
              startIcon={<AddAPhotoOutlined />}
              onClick={() => inputRef.current?.click()}
              disabled={full || upload.isPending}
            >
              {p.upload}
            </Button>
          </Box>
          {full && (
            <Typography variant="body2" color="text.secondary">
              {p.max}
            </Typography>
          )}
          <input
            ref={inputRef}
            hidden
            type="file"
            accept={PHOTO_ACCEPT}
            aria-label={p.upload}
            onChange={event => {
              const file = event.target.files?.[0]
              event.target.value = ''
              void onFile(file)
            }}
          />
        </Stack>
      )}
      {upload.isPending && <LinearProgress aria-label={p.uploading} />}
      {shipment.photos.length === 0 ? (
        <Typography color="text.secondary">{p.empty}</Typography>
      ) : (
        <Grid container spacing={2}>
          {shipment.photos.map(photo => (
            <Grid key={photo.id} size={{ xs: 6, sm: 4, md: 3 }}>
              <PhotoThumb photo={photo} />
            </Grid>
          ))}
        </Grid>
      )}
    </Stack>
  )
}
```

`web/src/features/shipments/ShipmentDelivery.tsx`:

```tsx
'use client'

import { Box, Card, CardContent, CircularProgress, Grid, Typography } from '@mui/material'

import { DetailItem } from '@/components/data/DetailItem'
import { useSignedFileUrl } from '@/features/files/api'
import { es } from '@/i18n/es'
import type { ShipmentSignature } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

const t = es.shipments
const dl = t.delivery

/** Pestaña «Entrega»: solo existe si hay firma. La imagen se pide con URL firmada. */
export function ShipmentDelivery({ signature }: { signature: ShipmentSignature }) {
  const url = useSignedFileUrl(signature.file_id)

  return (
    <Card>
      <CardContent>
        <Grid container spacing={3}>
          <Grid size={{ xs: 12, md: 6 }}>
            <Typography variant="body2" color="text.secondary" mb={1}>
              {dl.signature}
            </Typography>
            {url.data ? (
              <Box
                component="img"
                src={url.data}
                alt={dl.signatureAlt(signature.signer_name)}
                sx={{
                  maxWidth: '100%',
                  maxHeight: 200,
                  display: 'block',
                  bgcolor: 'common.white',
                  border: 1,
                  borderColor: 'divider',
                  borderRadius: 1,
                }}
              />
            ) : url.isError ? (
              <Typography color="error">{t.photos.loadError}</Typography>
            ) : (
              <CircularProgress size={24} aria-label={es.common.loading} />
            )}
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
              <DetailItem label={dl.signerName} value={signature.signer_name} />
              <DetailItem label={dl.signerId} value={signature.signer_id_document ?? es.common.empty} />
              <DetailItem label={dl.signedAt} value={formatDateTime(signature.signed_at)} />
            </Grid>
          </Grid>
        </Grid>
      </CardContent>
    </Card>
  )
}
```

`web/src/features/shipments/ShipmentHistory.tsx`:

```tsx
import { Card, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { ShipmentStatusChange } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { statusLabel } from './labels'

const t = es.shipments
const h = t.history

/** Pestaña «Historial»: cada cambio de estado con usuario, motivo y fecha (la API lo envía en orden). */
export function ShipmentHistory({ history }: { history: ShipmentStatusChange[] }) {
  if (history.length === 0) return <Typography color="text.secondary">{h.empty}</Typography>

  return (
    <Card>
      <TableContainer>
        <Table size="small" aria-label={t.tabs.history}>
          <TableHead>
            <TableRow>
              <TableCell>{h.columns.date}</TableCell>
              <TableCell>{h.columns.change}</TableCell>
              <TableCell>{h.columns.by}</TableCell>
              <TableCell>{h.columns.reason}</TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {history.map(change => (
              <TableRow key={change.id}>
                <TableCell>{formatDateTime(change.changed_at)}</TableCell>
                <TableCell>
                  {change.from_status === null
                    ? h.created(statusLabel(change.to_status))
                    : h.change(statusLabel(change.from_status), statusLabel(change.to_status))}
                </TableCell>
                <TableCell>{change.changed_by?.name ?? h.unknownUser}</TableCell>
                <TableCell>{change.reason ?? es.common.empty}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </TableContainer>
    </Card>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments/ShipmentTabs.test.tsx && pnpm typecheck && pnpm lint`
Resultado esperado: PASS. `<Box component="img">` evita la regla `@next/next/no-img-element` (las URL firmadas no pasan por `next/image`).

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): pestañas de la ficha del albarán (resumen, líneas, temperaturas, fotos, entrega e historial)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 10: Diálogos de las acciones y de la lectura de temperatura

**Archivos:**
- Crear:
  - `web/src/features/shipments/dialogs/ActionDialog.tsx`
  - `web/src/features/shipments/dialogs/useActionRunner.ts`
  - `web/src/features/shipments/dialogs/MomentAndTemperatures.tsx`
  - `web/src/features/shipments/dialogs/DepartDialog.tsx`
  - `web/src/features/shipments/dialogs/DeliverDialog.tsx`
  - `web/src/features/shipments/dialogs/ReasonDialog.tsx`
  - `web/src/features/shipments/dialogs/ReturnDialog.tsx`
  - `web/src/features/shipments/dialogs/TemperatureDialog.tsx`
- Test:
  - `web/src/features/shipments/dialogs/dialogs.test.tsx`

**Interfaces:**
- Consume: `useShipmentTransition`, `useAddTemperature` (tarea 2); esquemas, valores vacíos, `*_FIELDS` y conversores de la tarea 4; `SignaturePad` (tarea 8); `coolerLabel` (tarea 1); `applyFieldErrors`, `toApiError`, `fieldError`.
- Produce (todos se montan abiertos y se desmontan al cerrar, con `{ shipment: Shipment; onClose: () => void }`):
  - `DepartDialog`, `DeliverDialog`, `ReasonDialog` (con `action: 'fail' | 'cancel'`), `ReturnDialog`, `TemperatureDialog`.
  - `ActionDialog({ title, submitLabel, submitting, onClose, onSubmit, color?, children })`: marco común (formulario dentro del diálogo, «Volver» y el botón de la acción).
  - `useActionRunner() → run(request, { success, setError, fields, onDone })`: ejecuta la petición, avisa del éxito y cierra; los 422 van a sus campos con `applyFieldErrors` y, si ninguno corresponde, aviso con el mensaje de la API.
  - `MomentAndTemperatures({ coolers })`: fecha y hora opcional y una temperatura por nevera que lleva (lee el formulario con `useFormContext`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/dialogs/dialogs.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeShipment } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { DeliverDialog } from './DeliverDialog'
import { DepartDialog } from './DepartDialog'
import { ReasonDialog } from './ReasonDialog'
import { ReturnDialog } from './ReturnDialog'
import { TemperatureDialog } from './TemperatureDialog'

const transition = vi.fn()
const addTemperature = vi.fn()
const enqueueSnackbar = vi.fn()
const onClose = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/shipments/api', () => ({
  useShipmentTransition: () => ({ mutateAsync: transition, isPending: false }),
  useAddTemperature: () => ({ mutateAsync: addTemperature, isPending: false }),
}))
// En jsdom no hay canvas: la firma se simula con un botón que «firma» y refleja aria-invalid.
vi.mock('@/features/shipments/SignaturePad', () => ({
  SignaturePad: ({ label, onChange, error }: { label: string; onChange: (value: string) => void; error?: string }) => (
    <div>
      <button type="button" aria-label={label} aria-invalid={error ? true : undefined} onClick={() => onChange('data:image/png;base64,AAA')}>
        firmar
      </button>
      {error && <span>{error}</span>}
    </div>
  ),
}))

const t = es.shipments
const d = t.dialogs
const v = t.validation

describe('diálogos del albarán', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    transition.mockResolvedValue(makeShipment())
    addTemperature.mockResolvedValue(makeShipment())
  })

  describe('Salida', () => {
    it('pide la temperatura de la nevera que lleva y la envía como número', async () => {
      render(<DepartDialog shipment={makeShipment({ status: 'pending' })} onClose={onClose} />)
      const dialog = screen.getByRole('dialog', { name: d.departTitle })

      expect(within(dialog).queryByRole('textbox', { name: startsWith(d.coldChainTemp) })).not.toBeInTheDocument()
      await userEvent.click(within(dialog).getByRole('button', { name: t.actions.depart }))
      expect(await within(dialog).findByText(v.temperatureRequired)).toBeInTheDocument()
      expect(within(dialog).getByRole('textbox', { name: startsWith(d.roomTemp) })).toHaveAttribute('aria-invalid', 'true')
      expect(transition).not.toHaveBeenCalled()

      await userEvent.type(within(dialog).getByRole('textbox', { name: startsWith(d.roomTemp) }), '27,5')
      await userEvent.click(within(dialog).getByRole('button', { name: t.actions.depart }))

      expect(transition).toHaveBeenCalledWith({ action: 'depart', body: { room_temp: 27.5 } })
      expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.depart, { variant: 'success' })
      expect(onClose).toHaveBeenCalled()
    })

    it('rechaza una temperatura imposible sin llamar a la API', async () => {
      render(<DepartDialog shipment={makeShipment({ status: 'pending' })} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.roomTemp) }), '100')
      await userEvent.click(screen.getByRole('button', { name: t.actions.depart }))

      expect(await screen.findByText(v.temperature)).toBeInTheDocument()
      expect(transition).not.toHaveBeenCalled()
    })

    it('pinta en el diálogo los 422 de la API y no se cierra', async () => {
      transition.mockRejectedValue(
        new ApiError(422, 'VALIDATION_FAILED', 'Datos', { occurred_at: ['No puede ser anterior a la publicación.'] })
      )
      render(<DepartDialog shipment={makeShipment({ status: 'pending' })} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.roomTemp) }), '20')
      await userEvent.click(screen.getByRole('button', { name: t.actions.depart }))

      expect(await screen.findByText('No puede ser anterior a la publicación.')).toBeInTheDocument()
      expect(onClose).not.toHaveBeenCalled()
    })

    it('un cambio de estado de otro usuario se avisa con el mensaje de la API', async () => {
      transition.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'El albarán ya está en ruta.'))
      render(<DepartDialog shipment={makeShipment({ status: 'pending', has_room_cooler: false })} onClose={onClose} />)

      await userEvent.click(screen.getByRole('button', { name: t.actions.depart }))

      expect(enqueueSnackbar).toHaveBeenCalledWith('El albarán ya está en ruta.', { variant: 'error' })
    })
  })

  describe('Entrega', () => {
    it('sin firma marca el campo y no envía nada', async () => {
      render(<DeliverDialog shipment={makeShipment({ status: 'in_transit', has_room_cooler: false })} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerName) }), 'Marta Gil')
      await userEvent.click(screen.getByRole('button', { name: t.actions.deliver }))

      expect(await screen.findByText(v.signatureRequired)).toBeInTheDocument()
      expect(screen.getByRole('button', { name: d.signature })).toHaveAttribute('aria-invalid', 'true')
      expect(transition).not.toHaveBeenCalled()
    })

    it('envía en multipart el nombre, la firma, la temperatura y la foto', async () => {
      render(<DeliverDialog shipment={makeShipment({ status: 'in_transit' })} onClose={onClose} />)
      const photo = new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerName) }), 'Marta Gil')
      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerId) }), '12345678Z')
      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.roomTemp) }), '21')
      await userEvent.click(screen.getByRole('button', { name: d.signature }))
      await userEvent.upload(screen.getByLabelText(d.choosePhoto, { selector: 'input' }), photo)
      expect(screen.getByText('entrega.jpg')).toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: t.actions.deliver }))

      const [{ action, body }] = transition.mock.calls[0] as [{ action: string; body: FormData }]
      expect(action).toBe('deliver')
      expect(Object.fromEntries(body.entries())).toEqual({
        signer_name: 'Marta Gil',
        signer_id_document: '12345678Z',
        signature: 'data:image/png;base64,AAA',
        room_temp: '21',
        photo,
      })
      expect(onClose).toHaveBeenCalled()
    })

    it('un 422 de la firma se pinta en ella', async () => {
      transition.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'Datos', { signature: ['La firma no es válida.'] }))
      render(<DeliverDialog shipment={makeShipment({ status: 'in_transit', has_room_cooler: false })} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.signerName) }), 'Marta Gil')
      await userEvent.click(screen.getByRole('button', { name: d.signature }))
      await userEvent.click(screen.getByRole('button', { name: t.actions.deliver }))

      expect(await screen.findByText('La firma no es válida.')).toBeInTheDocument()
    })
  })

  describe('Fallida y cancelación', () => {
    it('la fallida exige motivo', async () => {
      render(<ReasonDialog action="fail" shipment={makeShipment({ status: 'in_transit' })} onClose={onClose} />)

      await userEvent.click(screen.getByRole('button', { name: t.actions.fail }))
      expect(await screen.findByText(es.validation.required)).toBeInTheDocument()

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.reason) }), 'Centro cerrado')
      await userEvent.click(screen.getByRole('button', { name: t.actions.fail }))

      expect(transition).toHaveBeenCalledWith({ action: 'fail', body: { reason: 'Centro cerrado' } })
      expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.fail, { variant: 'success' })
    })

    it('la cancelación admite el motivo vacío', async () => {
      render(<ReasonDialog action="cancel" shipment={makeShipment()} onClose={onClose} />)
      const dialog = screen.getByRole('dialog', { name: d.cancelTitle })

      await userEvent.click(within(dialog).getByRole('button', { name: t.actions.cancel }))

      expect(transition).toHaveBeenCalledWith({ action: 'cancel', body: {} })
      expect(within(dialog).getByRole('button', { name: d.back })).toBeInTheDocument()
    })
  })

  describe('Devolución', () => {
    it('envía el motivo y las líneas marcadas', async () => {
      const shipment = makeShipment({ status: 'in_transit' })
      render(<ReturnDialog shipment={shipment} onClose={onClose} />)

      await userEvent.type(screen.getByRole('textbox', { name: startsWith(d.reason) }), 'Rotura')
      await userEvent.click(screen.getByRole('checkbox', { name: /Omeprazol 20 mg/ }))
      await userEvent.click(screen.getByRole('button', { name: t.actions.return }))

      expect(transition).toHaveBeenCalledWith({ action: 'return', body: { reason: 'Rotura', returned_item_ids: [5] } })
    })
  })

  describe('Lectura de temperatura', () => {
    it('solo ofrece las neveras que lleva y envía la lectura', async () => {
      render(
        <TemperatureDialog
          shipment={makeShipment({ status: 'in_transit', has_cold_chain_cooler: true })}
          onClose={onClose}
        />
      )

      await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.temperatures.fields.cooler_type) }))
      expect(screen.getAllByRole('option').map(option => option.textContent)).toEqual([
        t.coolers.room,
        t.coolers.cold_chain,
      ])
      await userEvent.click(screen.getByRole('option', { name: t.coolers.cold_chain }))
      await userEvent.type(screen.getByRole('textbox', { name: startsWith(t.temperatures.fields.temp_celsius) }), '9,5')
      await userEvent.click(screen.getByRole('button', { name: t.temperatures.add }))

      expect(addTemperature).toHaveBeenCalledWith({ cooler_type: 'cold_chain', temp_celsius: 9.5 })
      expect(enqueueSnackbar).toHaveBeenCalledWith(t.temperatures.added, { variant: 'success' })
      expect(onClose).toHaveBeenCalled()
    })
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/dialogs`
Resultado esperado: FAIL («Failed to resolve import "./DeliverDialog"» y los demás).

- [ ] **Paso 3: Implementar**

`web/src/features/shipments/dialogs/ActionDialog.tsx`:

```tsx
'use client'

import { Button, Dialog, DialogActions, DialogContent, DialogTitle, Stack } from '@mui/material'
import type { BaseSyntheticEvent, ReactNode } from 'react'

import { es } from '@/i18n/es'

type Props = {
  title: string
  submitLabel: string
  submitting: boolean
  onClose: () => void
  onSubmit: (event?: BaseSyntheticEvent) => Promise<void>
  color?: 'primary' | 'success' | 'warning' | 'error'
  children: ReactNode
}

/** Marco de los diálogos de acción: se monta abierto (formulario limpio cada vez) y no se cierra mientras envía. */
export function ActionDialog({ title, submitLabel, submitting, onClose, onSubmit, color = 'primary', children }: Props) {
  return (
    <Dialog open onClose={submitting ? undefined : onClose} maxWidth="sm" fullWidth>
      <form noValidate onSubmit={event => void onSubmit(event)}>
        <DialogTitle>{title}</DialogTitle>
        <DialogContent>
          <Stack spacing={2} sx={{ pt: 1 }}>
            {children}
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={onClose} disabled={submitting}>
            {es.shipments.dialogs.back}
          </Button>
          <Button type="submit" variant="contained" color={color} disabled={submitting}>
            {submitLabel}
          </Button>
        </DialogActions>
      </form>
    </Dialog>
  )
}
```

`web/src/features/shipments/dialogs/useActionRunner.ts`:

```ts
'use client'

import { useSnackbar } from 'notistack'
import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'

import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

type RunOptions<T extends FieldValues> = {
  success: string
  setError: UseFormSetError<T>
  fields: readonly Path<T>[]
  onDone: () => void
}

/**
 * Ejecuta la petición de un diálogo: avisa del éxito y lo cierra. Los 422 se pintan en sus campos; si ninguno
 * corresponde (`INVALID_TRANSITION`, otro estado…), aviso con el mensaje de la API y el diálogo sigue abierto.
 */
export function useActionRunner() {
  const { enqueueSnackbar } = useSnackbar()

  return async function run<T extends FieldValues>(request: () => Promise<unknown>, options: RunOptions<T>) {
    try {
      await request()
      enqueueSnackbar(options.success, { variant: 'success' })
      options.onDone()
    } catch (error) {
      const apiError = toApiError(error)

      if (!applyFieldErrors(apiError, options.setError, options.fields))
        enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  }
}
```

`web/src/features/shipments/dialogs/MomentAndTemperatures.tsx`:

```tsx
'use client'

import { TextField } from '@mui/material'
import { useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'
import { fieldError } from '@/lib/forms/fields'

import type { Coolers, TemperatureFieldValues } from '../schemas/actions'

const d = es.shipments.dialogs

/**
 * Fecha y hora opcional de lo ocurrido y la temperatura de cada nevera que lleva el albarán. Sin `inputMode`
 * decimal: en iOS ese teclado no tiene el signo menos (la cadena de frío puede bajar de 0 °C).
 */
export function MomentAndTemperatures({ coolers }: { coolers: Coolers }) {
  const { register, formState } = useFormContext<TemperatureFieldValues>()
  const error = (name: keyof TemperatureFieldValues) => fieldError(formState.errors, name)

  return (
    <>
      {coolers.room && (
        <TextField
          label={d.roomTemp}
          required
          {...register('room_temp')}
          error={error('room_temp') !== undefined}
          helperText={error('room_temp')}
        />
      )}
      {coolers.cold_chain && (
        <TextField
          label={d.coldChainTemp}
          required
          {...register('cold_chain_temp')}
          error={error('cold_chain_temp') !== undefined}
          helperText={error('cold_chain_temp')}
        />
      )}
      <TextField
        type="datetime-local"
        label={d.occurredAt}
        {...register('occurred_at')}
        error={error('occurred_at') !== undefined}
        helperText={error('occurred_at') ?? d.occurredAtHelp}
        slotProps={{ inputLabel: { shrink: true } }}
      />
    </>
  )
}
```

`web/src/features/shipments/dialogs/DepartDialog.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { FormProvider, useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'

import { useShipmentTransition } from '../api'
import { coolersOf, DEPART_FIELDS, departSchema, EMPTY_DEPART, toDepartBody, type DepartValues } from '../schemas/actions'
import { ActionDialog } from './ActionDialog'
import { MomentAndTemperatures } from './MomentAndTemperatures'
import { useActionRunner } from './useActionRunner'

const t = es.shipments

export function DepartDialog({ shipment, onClose }: { shipment: Shipment; onClose: () => void }) {
  const coolers = coolersOf(shipment)
  const form = useForm<DepartValues>({ resolver: zodResolver(departSchema(coolers)), defaultValues: EMPTY_DEPART })
  const transition = useShipmentTransition(shipment.id)
  const run = useActionRunner()

  const onSubmit = form.handleSubmit(values =>
    run(() => transition.mutateAsync({ action: 'depart', body: toDepartBody(values, coolers) }), {
      success: t.done.depart,
      setError: form.setError,
      fields: DEPART_FIELDS,
      onDone: onClose,
    })
  )

  return (
    <FormProvider {...form}>
      <ActionDialog
        title={t.dialogs.departTitle}
        submitLabel={t.actions.depart}
        submitting={form.formState.isSubmitting}
        onClose={onClose}
        onSubmit={onSubmit}
      >
        <MomentAndTemperatures coolers={coolers} />
      </ActionDialog>
    </FormProvider>
  )
}
```

`web/src/features/shipments/dialogs/DeliverDialog.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import AddAPhotoOutlined from '@mui/icons-material/AddAPhotoOutlined'
import { Box, Button, FormHelperText, Stack, TextField, Typography } from '@mui/material'
import { useRef } from 'react'
import { Controller, FormProvider, useForm, useWatch } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useShipmentTransition } from '../api'
import {
  coolersOf,
  DELIVER_FIELDS,
  deliverSchema,
  EMPTY_DELIVER,
  PHOTO_ACCEPT,
  toDeliverFormData,
  type DeliverValues,
} from '../schemas/actions'
import { SignaturePad } from '../SignaturePad'
import { ActionDialog } from './ActionDialog'
import { MomentAndTemperatures } from './MomentAndTemperatures'
import { useActionRunner } from './useActionRunner'

const t = es.shipments
const d = t.dialogs

export function DeliverDialog({ shipment, onClose }: { shipment: Shipment; onClose: () => void }) {
  const coolers = coolersOf(shipment)
  const form = useForm<DeliverValues>({ resolver: zodResolver(deliverSchema(coolers)), defaultValues: EMPTY_DELIVER })
  const { register, control, formState, setValue } = form
  const photo = useWatch({ control, name: 'photo' })
  const photoInput = useRef<HTMLInputElement>(null)
  const transition = useShipmentTransition(shipment.id)
  const run = useActionRunner()
  const error = (name: 'signer_name' | 'signer_id_document' | 'photo') => fieldError(formState.errors, name)

  const onSubmit = form.handleSubmit(values =>
    run(() => transition.mutateAsync({ action: 'deliver', body: toDeliverFormData(values, coolers) }), {
      success: t.done.deliver,
      setError: form.setError,
      fields: DELIVER_FIELDS,
      onDone: onClose,
    })
  )

  return (
    <FormProvider {...form}>
      <ActionDialog
        title={d.deliverTitle}
        submitLabel={t.actions.deliver}
        color="success"
        submitting={formState.isSubmitting}
        onClose={onClose}
        onSubmit={onSubmit}
      >
        <TextField
          label={d.signerName}
          required
          {...register('signer_name')}
          error={error('signer_name') !== undefined}
          helperText={error('signer_name')}
        />
        <TextField
          label={d.signerId}
          {...register('signer_id_document')}
          error={error('signer_id_document') !== undefined}
          helperText={error('signer_id_document')}
        />
        <MomentAndTemperatures coolers={coolers} />
        <Controller
          name="signature"
          control={control}
          render={({ field, fieldState }) => (
            <SignaturePad label={d.signature} onChange={field.onChange} error={fieldState.error?.message} />
          )}
        />
        <Box>
          <Typography variant="body2" color="text.secondary" mb={1}>
            {d.photo}
          </Typography>
          <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
            <Button variant="outlined" startIcon={<AddAPhotoOutlined />} onClick={() => photoInput.current?.click()}>
              {d.choosePhoto}
            </Button>
            {photo && (
              <>
                <Typography variant="body2">{photo.name}</Typography>
                <Button size="small" onClick={() => setValue('photo', null, { shouldValidate: true })}>
                  {d.removePhoto}
                </Button>
              </>
            )}
          </Stack>
          <input
            ref={photoInput}
            hidden
            type="file"
            accept={PHOTO_ACCEPT}
            aria-label={d.choosePhoto}
            onChange={event => {
              const file = event.target.files?.[0] ?? null
              event.target.value = ''
              setValue('photo', file, { shouldValidate: true })
            }}
          />
          {error('photo') && <FormHelperText error>{error('photo')}</FormHelperText>}
        </Box>
      </ActionDialog>
    </FormProvider>
  )
}
```

`web/src/features/shipments/dialogs/ReasonDialog.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { TextField } from '@mui/material'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useShipmentTransition } from '../api'
import { REASON_FIELDS, reasonSchema, toReasonBody, type ReasonValues } from '../schemas/actions'
import { ActionDialog } from './ActionDialog'
import { useActionRunner } from './useActionRunner'

const t = es.shipments
const d = t.dialogs

type Props = { action: 'fail' | 'cancel'; shipment: Shipment; onClose: () => void }

/** «Marcar fallida» (motivo obligatorio) y «Cancelar albarán» (motivo opcional). */
export function ReasonDialog({ action, shipment, onClose }: Props) {
  const required = action === 'fail'
  const form = useForm<ReasonValues>({ resolver: zodResolver(reasonSchema(required)), defaultValues: { reason: '' } })
  const transition = useShipmentTransition(shipment.id)
  const run = useActionRunner()
  const message = fieldError(form.formState.errors, 'reason')

  const onSubmit = form.handleSubmit(values =>
    run(() => transition.mutateAsync({ action, body: toReasonBody(values) }), {
      success: t.done[action],
      setError: form.setError,
      fields: REASON_FIELDS,
      onDone: onClose,
    })
  )

  return (
    <ActionDialog
      title={required ? d.failTitle : d.cancelTitle}
      submitLabel={t.actions[action]}
      color={required ? 'error' : 'warning'}
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
    >
      <TextField
        label={required ? d.reason : d.reasonOptional}
        required={required}
        multiline
        minRows={3}
        {...form.register('reason')}
        error={message !== undefined}
        helperText={message}
      />
    </ActionDialog>
  )
}
```

`web/src/features/shipments/dialogs/ReturnDialog.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Checkbox, FormControl, FormControlLabel, FormGroup, FormHelperText, FormLabel, TextField } from '@mui/material'
import { Controller, useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useShipmentTransition } from '../api'
import { RETURN_FIELDS, returnSchema, toReturnBody, type ReturnValues } from '../schemas/actions'
import { ActionDialog } from './ActionDialog'
import { useActionRunner } from './useActionRunner'

const t = es.shipments
const d = t.dialogs

export function ReturnDialog({ shipment, onClose }: { shipment: Shipment; onClose: () => void }) {
  const form = useForm<ReturnValues>({
    resolver: zodResolver(returnSchema),
    defaultValues: { reason: '', returned_item_ids: [] },
  })
  const transition = useShipmentTransition(shipment.id)
  const run = useActionRunner()
  const message = fieldError(form.formState.errors, 'reason')

  const onSubmit = form.handleSubmit(values =>
    run(() => transition.mutateAsync({ action: 'return', body: toReturnBody(values) }), {
      success: t.done.return,
      setError: form.setError,
      fields: RETURN_FIELDS,
      onDone: onClose,
    })
  )

  return (
    <ActionDialog
      title={d.returnTitle}
      submitLabel={t.actions.return}
      color="warning"
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
    >
      <TextField
        label={d.reason}
        required
        multiline
        minRows={3}
        {...form.register('reason')}
        error={message !== undefined}
        helperText={message}
      />
      {shipment.items.length > 0 && (
        <Controller
          name="returned_item_ids"
          control={form.control}
          render={({ field, fieldState }) => (
            <FormControl component="fieldset" error={!!fieldState.error}>
              <FormLabel component="legend">{d.returnedItems}</FormLabel>
              <FormHelperText sx={{ mx: 0 }}>{fieldState.error?.message ?? d.returnedItemsHelp}</FormHelperText>
              <FormGroup>
                {shipment.items.map(item => (
                  <FormControlLabel
                    key={item.id}
                    label={`${item.name} × ${item.quantity}`}
                    control={
                      <Checkbox
                        checked={field.value.includes(item.id)}
                        onChange={(_, checked) =>
                          field.onChange(
                            checked ? [...field.value, item.id] : field.value.filter(id => id !== item.id)
                          )
                        }
                      />
                    }
                  />
                ))}
              </FormGroup>
            </FormControl>
          )}
        />
      )}
    </ActionDialog>
  )
}
```

`web/src/features/shipments/dialogs/TemperatureDialog.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { MenuItem, TextField } from '@mui/material'
import { Controller, useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useAddTemperature } from '../api'
import { coolerLabel } from '../labels'
import {
  carriedCoolers,
  coolersOf,
  emptyTemperature,
  TEMPERATURE_FIELDS,
  temperatureSchema,
  toTemperatureBody,
  type TemperatureValues,
} from '../schemas/actions'
import { ActionDialog } from './ActionDialog'
import { useActionRunner } from './useActionRunner'

const t = es.shipments
const tf = t.temperatures.fields

export function TemperatureDialog({ shipment, onClose }: { shipment: Shipment; onClose: () => void }) {
  const coolers = coolersOf(shipment)
  const form = useForm<TemperatureValues>({
    resolver: zodResolver(temperatureSchema(coolers)),
    defaultValues: emptyTemperature(coolers),
  })
  const add = useAddTemperature(shipment.id)
  const run = useActionRunner()
  const error = (name: 'temp_celsius' | 'recorded_at' | 'notes') => fieldError(form.formState.errors, name)

  const onSubmit = form.handleSubmit(values =>
    run(() => add.mutateAsync(toTemperatureBody(values)), {
      success: t.temperatures.added,
      setError: form.setError,
      fields: TEMPERATURE_FIELDS,
      onDone: onClose,
    })
  )

  return (
    <ActionDialog
      title={t.temperatures.addTitle}
      submitLabel={t.temperatures.add}
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
    >
      <Controller
        name="cooler_type"
        control={form.control}
        render={({ field, fieldState }) => (
          <TextField
            select
            label={tf.cooler_type}
            required
            value={field.value}
            onChange={event => field.onChange(event.target.value)}
            onBlur={field.onBlur}
            inputRef={field.ref}
            error={!!fieldState.error}
            helperText={fieldState.error?.message}
          >
            {carriedCoolers(coolers).map(cooler => (
              <MenuItem key={cooler} value={cooler}>
                {coolerLabel(cooler)}
              </MenuItem>
            ))}
          </TextField>
        )}
      />
      <TextField
        label={tf.temp_celsius}
        required
        {...form.register('temp_celsius')}
        error={error('temp_celsius') !== undefined}
        helperText={error('temp_celsius')}
      />
      <TextField
        type="datetime-local"
        label={tf.recorded_at}
        {...form.register('recorded_at')}
        error={error('recorded_at') !== undefined}
        helperText={error('recorded_at') ?? t.dialogs.occurredAtHelp}
        slotProps={{ inputLabel: { shrink: true } }}
      />
      <TextField
        label={tf.notes}
        multiline
        minRows={2}
        {...form.register('notes')}
        error={error('notes') !== undefined}
        helperText={error('notes')}
      />
    </ActionDialog>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments && pnpm typecheck && pnpm lint`
Resultado esperado: PASS.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): diálogos de salida, entrega con firma, fallida, devolución, cancelación y temperatura

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 11: Ficha `/albaranes/[id]`: cabecera con acciones, línea de tiempo, pestañas y PDF

**Archivos:**
- Crear:
  - `web/src/features/shipments/timeline.ts`
  - `web/src/features/shipments/ShipmentTimeline.tsx`
  - `web/src/features/shipments/ShipmentDetail.tsx`
  - `web/src/app/(app)/(main)/albaranes/[id]/page.tsx`
- Test:
  - `web/src/features/shipments/timeline.test.ts`
  - `web/src/features/shipments/ShipmentDetail.test.tsx`

**Interfaces:**
- Consume: `useShipment`, `useShipmentTransition`, `useDeleteShipment`, `useDownloadShipmentPdf` (tarea 2); pestañas (tarea 9); diálogos (tarea 10); `STATUS_COLORS`, `statusLabel`, `typeLabel` (tarea 1); `saveBlob`; `ConfirmDialog`, `LoadError`, `StatusChip`, `TabPanel`, `tabProps`; `formatDateTime`.
- Produce:
  - `type TimelineKey = 'created' | 'published' | 'inTransit' | 'delivered' | 'failed' | 'returned' | 'cancelled'`, `type TimelineStep = { key: TimelineKey; at: string | null; tone: 'normal' | 'error' }`, `timelineOf(shipment) → TimelineStep[]`.
  - `ShipmentTimeline({ shipment })`, `ShipmentDetail({ id })`, página `/albaranes/[id]` (`shipments.view`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/shipments/timeline.test.ts`:

```ts
import type { ShipmentStatus, ShipmentStatusChange } from '@/lib/api/types'
import { makeShipment } from '@/test/fixtures'

import { timelineOf } from './timeline'

const change = (id: number, from: ShipmentStatus | null, to: ShipmentStatus, at: string): ShipmentStatusChange => ({
  id,
  from_status: from,
  to_status: to,
  reason: null,
  changed_at: at,
  changed_by: null,
})

const CREATED = change(1, null, 'draft', '2026-10-09T09:00:00+00:00')
const PUBLISHED = change(2, 'draft', 'pending', '2026-10-09T10:00:00+00:00')

describe('línea de tiempo del albarán', () => {
  it('un borrador solo ha cumplido «Creado»', () => {
    expect(timelineOf(makeShipment())).toEqual([
      { key: 'created', at: '2026-10-09T09:00:00+00:00', tone: 'normal' },
      { key: 'published', at: null, tone: 'normal' },
      { key: 'inTransit', at: null, tone: 'normal' },
      { key: 'delivered', at: null, tone: 'normal' },
    ])
  })

  it('un entregado tiene todos los hitos con su hora', () => {
    const steps = timelineOf(
      makeShipment({
        status: 'delivered',
        departed_at: '2026-10-10T08:00:00+00:00',
        arrived_at: '2026-10-10T09:00:00+00:00',
        completed_at: '2026-10-10T09:00:00+00:00',
        status_history: [CREATED, PUBLISHED],
      })
    )

    expect(steps.map(step => [step.key, step.at])).toEqual([
      ['created', '2026-10-09T09:00:00+00:00'],
      ['published', '2026-10-09T10:00:00+00:00'],
      ['inTransit', '2026-10-10T08:00:00+00:00'],
      ['delivered', '2026-10-10T09:00:00+00:00'],
    ])
  })

  it('una fallida o una devolución acaban en su estado, en rojo', () => {
    const failed = timelineOf(
      makeShipment({
        status: 'failed',
        departed_at: '2026-10-10T08:00:00+00:00',
        completed_at: '2026-10-10T09:30:00+00:00',
        status_history: [CREATED, PUBLISHED],
      })
    )

    expect(failed.at(-1)).toEqual({ key: 'failed', at: '2026-10-10T09:30:00+00:00', tone: 'error' })
    expect(timelineOf(makeShipment({ status: 'returned', completed_at: 'x' })).at(-1)?.key).toBe('returned')
  })

  it('un borrador cancelado salta de «Creado» a «Cancelado»; uno publicado conserva «Publicado»', () => {
    const fromDraft = timelineOf(makeShipment({ status: 'cancelled', completed_at: '2026-10-09T11:00:00+00:00' }))
    expect(fromDraft.map(step => step.key)).toEqual(['created', 'cancelled'])

    const fromPending = timelineOf(
      makeShipment({ status: 'cancelled', completed_at: '2026-10-09T11:00:00+00:00', status_history: [CREATED, PUBLISHED] })
    )
    expect(fromPending.map(step => step.key)).toEqual(['created', 'published', 'cancelled'])
    expect(fromPending.at(-1)?.tone).toBe('error')
  })
})
```

`web/src/features/shipments/ShipmentDetail.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { Shipment } from '@/lib/api/types'
import { makeShipment, NO_SHIPMENT_ABILITIES } from '@/test/fixtures'

import { ShipmentDetail } from './ShipmentDetail'

const transition = vi.fn()
const remove = vi.fn()
const pdf = vi.fn()
const saveBlob = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let shipment: Shipment = makeShipment()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useShipment: () => ({ data: shipment, isPending: false, error: null, refetch: vi.fn() }),
  useShipmentTransition: () => ({ mutateAsync: transition, isPending: false }),
  useDeleteShipment: () => ({ mutateAsync: remove, isPending: false }),
  useDownloadShipmentPdf: () => ({ mutateAsync: pdf, isPending: false }),
  useUploadShipmentPhoto: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))
vi.mock('@/features/files/api', () => ({ useSignedFileUrl: () => ({ data: 'https://files.test/x', isError: false }) }))
vi.mock('@/features/files/download', () => ({ saveBlob: (...args: unknown[]) => saveBlob(...args) }))
vi.mock('./dialogs/DepartDialog', () => ({ DepartDialog: () => <div>dialog:depart</div> }))
vi.mock('./dialogs/DeliverDialog', () => ({ DeliverDialog: () => <div>dialog:deliver</div> }))
vi.mock('./dialogs/ReturnDialog', () => ({ ReturnDialog: () => <div>dialog:return</div> }))
vi.mock('./dialogs/TemperatureDialog', () => ({ TemperatureDialog: () => <div>dialog:temperature</div> }))
vi.mock('./dialogs/ReasonDialog', () => ({
  ReasonDialog: ({ action }: { action: string }) => <div>{`dialog:${action}`}</div>,
}))

const t = es.shipments
const IN_TRANSIT = {
  ...NO_SHIPMENT_ABILITIES,
  deliver: true,
  fail: true,
  return: true,
  add_temperature: true,
  add_photo: true,
  download_pdf: true,
}

describe('ShipmentDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    shipment = makeShipment()
  })

  it('cabecera: código, estado, tipo, origen → destino, conductor y botones de un borrador', () => {
    render(<ShipmentDetail id={12} />)

    expect(screen.getByRole('heading', { level: 1, name: 'ALB-2026-0007' })).toBeInTheDocument()
    expect(screen.getAllByText('Borrador').length).toBeGreaterThan(0)
    expect(screen.getByText(t.route('Farmacia Centro', 'Residencia Los Olivos'))).toBeInTheDocument()
    expect(screen.getByText(/Conductor: Ana Ruiz/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.publish })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.cancel })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/albaranes/12/editar')
    expect(screen.getByRole('button', { name: t.actions.pdf })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.delete })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.actions.depart })).not.toBeInTheDocument()
    expect(screen.getByRole('group', { name: t.timeline.label })).toHaveTextContent(t.timeline.created)
  })

  it('en ruta ofrece entregar, marcar fallida y devolución, y abre su diálogo', async () => {
    shipment = makeShipment({ status: 'in_transit', abilities: IN_TRANSIT })
    render(<ShipmentDetail id={12} />)

    expect(screen.queryByRole('button', { name: t.actions.publish })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.actions.deliver }))
    expect(screen.getByText('dialog:deliver')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.actions.fail }))
    expect(screen.getByText('dialog:fail')).toBeInTheDocument()
    expect(screen.queryByText('dialog:deliver')).not.toBeInTheDocument()
  })

  it('sin permisos (o en la papelera) solo queda el PDF', () => {
    shipment = makeShipment({ abilities: { ...NO_SHIPMENT_ABILITIES, download_pdf: true } })
    render(<ShipmentDetail id={12} />)

    for (const label of Object.values(t.actions).filter(label => label !== t.actions.pdf)) {
      expect(screen.queryByRole('button', { name: label })).not.toBeInTheDocument()
    }
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.pdf })).toBeInTheDocument()
  })

  it('publicar sin conductor avisa sin llamar a la API', async () => {
    shipment = makeShipment({ driver: null })
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.publish }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.publishNeedsDriver, { variant: 'warning' })
    expect(transition).not.toHaveBeenCalled()
  })

  it('publicar pide confirmación nombrando al conductor y muestra el error de la API', async () => {
    transition.mockRejectedValueOnce(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos', { driver_id: ['El conductor ya no puede entregar.'] })
    )
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.publish }))
    const dialog = screen.getByRole('dialog', { name: t.publishTitle })
    expect(dialog).toHaveTextContent(t.publishConfirm('ALB-2026-0007', 'Ana Ruiz'))
    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.publish }))

    expect(transition).toHaveBeenCalledWith({ action: 'publish' })
    expect(enqueueSnackbar).toHaveBeenCalledWith('El conductor ya no puede entregar.', { variant: 'error' })
  })

  it('descarga el PDF y avisa si falla', async () => {
    const blob = new Blob(['%PDF'])
    pdf.mockResolvedValueOnce({ blob, filename: 'Albaran_ALB-2026-0007.pdf' }).mockRejectedValueOnce(new Error('x'))
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.pdf }))
    expect(pdf).toHaveBeenCalledWith('ALB-2026-0007')
    expect(saveBlob).toHaveBeenCalledWith(blob, 'Albaran_ALB-2026-0007.pdf')

    await userEvent.click(screen.getByRole('button', { name: t.actions.pdf }))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.pdfError, { variant: 'error' })
  })

  it('eliminar pide confirmación y vuelve al listado', async () => {
    remove.mockResolvedValue(undefined)
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(remove).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/albaranes')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted, { variant: 'success' })
  })

  it('la pestaña «Entrega» solo existe con firma', () => {
    const { unmount } = render(<ShipmentDetail id={12} />)
    expect(screen.queryByRole('tab', { name: t.tabs.delivery })).not.toBeInTheDocument()
    unmount()

    shipment = makeShipment({
      status: 'delivered',
      signature: { signer_name: 'Marta Gil', signer_id_document: null, signed_at: '2026-10-10T10:00:00+00:00', file_id: 41 },
    })
    render(<ShipmentDetail id={12} />)
    expect(screen.getByRole('tab', { name: t.tabs.delivery })).toBeInTheDocument()
  })

  it('«Añadir lectura» abre el diálogo de temperatura desde su pestaña', async () => {
    shipment = makeShipment({ status: 'in_transit', abilities: IN_TRANSIT })
    render(<ShipmentDetail id={12} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.temperatures }))
    await userEvent.click(screen.getByRole('button', { name: t.temperatures.add }))

    expect(screen.getByText('dialog:temperature')).toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/shipments/timeline.test.ts src/features/shipments/ShipmentDetail.test.tsx`
Resultado esperado: FAIL («Failed to resolve import "./timeline"» y «"./ShipmentDetail"»).

- [ ] **Paso 3: Implementar**

`web/src/features/shipments/timeline.ts`:

```ts
import type { Shipment, ShipmentStatus } from '@/lib/api/types'

export type TimelineKey = 'created' | 'published' | 'inTransit' | 'delivered' | 'failed' | 'returned' | 'cancelled'

export type TimelineStep = { key: TimelineKey; at: string | null; tone: 'normal' | 'error' }

type TimelineSource = Pick<
  Shipment,
  'status' | 'created_at' | 'departed_at' | 'arrived_at' | 'completed_at' | 'status_history'
>

/**
 * Hitos del albarán: Creado → Publicado → En ruta → Entregado, o el final que corresponda (Fallido, Devuelto en
 * rojo). Un cancelado salta a «Cancelado» desde el último hito cumplido. `at` es `null` si aún no se ha cumplido.
 */
export function timelineOf(shipment: TimelineSource): TimelineStep[] {
  const reached = (status: ShipmentStatus) =>
    shipment.status_history.find(change => change.to_status === status)?.changed_at ?? null

  const steps: TimelineStep[] = [{ key: 'created', at: reached('draft') ?? shipment.created_at, tone: 'normal' }]
  const published = reached('pending')

  if (shipment.status === 'cancelled') {
    if (published) steps.push({ key: 'published', at: published, tone: 'normal' })
    steps.push({ key: 'cancelled', at: shipment.completed_at ?? reached('cancelled'), tone: 'error' })

    return steps
  }

  steps.push({ key: 'published', at: published, tone: 'normal' })
  steps.push({ key: 'inTransit', at: shipment.departed_at ?? reached('in_transit'), tone: 'normal' })

  if (shipment.status === 'failed' || shipment.status === 'returned') {
    steps.push({ key: shipment.status, at: shipment.completed_at ?? reached(shipment.status), tone: 'error' })
  } else {
    steps.push({ key: 'delivered', at: shipment.arrived_at ?? reached('delivered'), tone: 'normal' })
  }

  return steps
}
```

`web/src/features/shipments/ShipmentTimeline.tsx`:

```tsx
import { Box, Step, StepLabel, Stepper, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { timelineOf } from './timeline'

const tl = es.shipments.timeline

export function ShipmentTimeline({ shipment }: { shipment: Shipment }) {
  const steps = timelineOf(shipment)

  return (
    <Box role="group" aria-label={tl.label} sx={{ overflowX: 'auto' }}>
      <Stepper alternativeLabel nonLinear activeStep={-1} sx={{ minWidth: 480, py: 1 }}>
        {steps.map(step => (
          <Step key={step.key} completed={step.at !== null}>
            <StepLabel
              error={step.tone === 'error'}
              optional={
                <Typography variant="caption" color="text.secondary" display="block" textAlign="center">
                  {step.at ? formatDateTime(step.at) : es.common.empty}
                </Typography>
              }
            >
              {tl[step.key]}
            </StepLabel>
          </Step>
        ))}
      </Stepper>
    </Box>
  )
}
```

`web/src/features/shipments/ShipmentDetail.tsx`:

```tsx
'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import PictureAsPdfOutlined from '@mui/icons-material/PictureAsPdfOutlined'
import { Button, CircularProgress, Stack, Tab, Tabs, Typography } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { TabPanel, tabProps } from '@/components/navigation/TabPanel'
import { saveBlob } from '@/features/files/download'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { formatDateTime } from '@/lib/format'

import { useDeleteShipment, useDownloadShipmentPdf, useShipment, useShipmentTransition } from './api'
import { DeliverDialog } from './dialogs/DeliverDialog'
import { DepartDialog } from './dialogs/DepartDialog'
import { ReasonDialog } from './dialogs/ReasonDialog'
import { ReturnDialog } from './dialogs/ReturnDialog'
import { TemperatureDialog } from './dialogs/TemperatureDialog'
import { STATUS_COLORS, statusLabel, typeLabel } from './labels'
import { ShipmentDelivery } from './ShipmentDelivery'
import { ShipmentHistory } from './ShipmentHistory'
import { ShipmentItemsTable } from './ShipmentItemsTable'
import { ShipmentPhotos } from './ShipmentPhotos'
import { ShipmentSummary } from './ShipmentSummary'
import { ShipmentTemperatures } from './ShipmentTemperatures'
import { ShipmentTimeline } from './ShipmentTimeline'

const t = es.shipments

type ShipmentTab = 'summary' | 'items' | 'temperatures' | 'photos' | 'delivery' | 'history'
type OpenDialog = 'publish' | 'depart' | 'deliver' | 'fail' | 'return' | 'cancel' | 'temperature' | 'delete' | null

export function ShipmentDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const [deleted, setDeleted] = useState(false)
  const { data: shipment, isPending, error, refetch } = useShipment(id, !deleted)
  const transition = useShipmentTransition(id)
  const remove = useDeleteShipment(id)
  const pdf = useDownloadShipmentPdf(id)
  const [tab, setTab] = useState<ShipmentTab>('summary')
  const [dialog, setDialog] = useState<OpenDialog>(null)

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  if (error || !shipment) return <LoadError error={error} onRetry={refetch} />

  const can = shipment.abilities
  // Sin firma no hay pestaña «Entrega»: si estaba elegida (p. ej. tras restaurar), se vuelve al resumen.
  const currentTab: ShipmentTab = tab === 'delivery' && !shipment.signature ? 'summary' : tab
  const close = () => setDialog(null)

  const askPublish = () => {
    // `abilities.publish` no mira el conductor; sin él la API respondería 422 en `driver_id`.
    if (!shipment.driver) enqueueSnackbar(t.publishNeedsDriver, { variant: 'warning' })
    else setDialog('publish')
  }

  const publish = async () => {
    try {
      await transition.mutateAsync({ action: 'publish' })
      enqueueSnackbar(t.done.publish, { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)
      enqueueSnackbar(apiError.fieldErrors.driver_id?.[0] ?? apiError.message, { variant: 'error' })
    } finally {
      close()
    }
  }

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/albaranes')
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      close()
    }
  }

  const download = async () => {
    try {
      const { blob, filename } = await pdf.mutateAsync(shipment.code)
      saveBlob(blob, filename)
    } catch {
      // La respuesta de error llega como blob (no se puede leer su mensaje): aviso genérico.
      enqueueSnackbar(t.pdfError, { variant: 'error' })
    }
  }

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
            <Typography variant="h1">{shipment.code}</Typography>
            <StatusChip label={statusLabel(shipment.status)} color={STATUS_COLORS[shipment.status]} />
            <Typography color="text.secondary">{typeLabel(shipment.type)}</Typography>
          </Stack>
          <Typography>{t.route(shipment.pharmacy.name, shipment.center?.name ?? t.noCenter)}</Typography>
          <Typography variant="body2" color="text.secondary">
            {t.headerMeta(shipment.driver?.name ?? t.noDriver, formatDateTime(shipment.scheduled_at))}
          </Typography>
        </Stack>
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          {can.publish && (
            <Button variant="contained" onClick={askPublish}>
              {t.actions.publish}
            </Button>
          )}
          {can.depart && (
            <Button variant="contained" onClick={() => setDialog('depart')}>
              {t.actions.depart}
            </Button>
          )}
          {can.deliver && (
            <Button variant="contained" color="success" onClick={() => setDialog('deliver')}>
              {t.actions.deliver}
            </Button>
          )}
          {can.fail && (
            <Button variant="outlined" color="error" onClick={() => setDialog('fail')}>
              {t.actions.fail}
            </Button>
          )}
          {can.return && (
            <Button variant="outlined" color="warning" onClick={() => setDialog('return')}>
              {t.actions.return}
            </Button>
          )}
          {can.cancel && (
            <Button variant="outlined" color="warning" onClick={() => setDialog('cancel')}>
              {t.actions.cancel}
            </Button>
          )}
          {can.update && (
            <Button component={Link} href={`/albaranes/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {can.download_pdf && (
            <Button
              variant="outlined"
              startIcon={<PictureAsPdfOutlined />}
              onClick={() => void download()}
              disabled={pdf.isPending}
            >
              {t.actions.pdf}
            </Button>
          )}
          {can.delete && (
            <Button variant="outlined" color="error" startIcon={<DeleteOutline />} onClick={() => setDialog('delete')}>
              {es.common.delete}
            </Button>
          )}
        </Stack>
      </Stack>
      <ShipmentTimeline shipment={shipment} />
      <Tabs
        value={currentTab}
        onChange={(_, value: ShipmentTab) => setTab(value)}
        variant="scrollable"
        allowScrollButtonsMobile
      >
        <Tab value="summary" label={t.tabs.summary} {...tabProps('shipment', 'summary')} />
        <Tab value="items" label={t.tabs.items} {...tabProps('shipment', 'items')} />
        <Tab value="temperatures" label={t.tabs.temperatures} {...tabProps('shipment', 'temperatures')} />
        <Tab value="photos" label={t.tabs.photos} {...tabProps('shipment', 'photos')} />
        {shipment.signature && <Tab value="delivery" label={t.tabs.delivery} {...tabProps('shipment', 'delivery')} />}
        <Tab value="history" label={t.tabs.history} {...tabProps('shipment', 'history')} />
      </Tabs>
      <TabPanel idPrefix="shipment" value="summary" current={currentTab}>
        <ShipmentSummary shipment={shipment} />
      </TabPanel>
      <TabPanel idPrefix="shipment" value="items" current={currentTab}>
        <ShipmentItemsTable items={shipment.items} />
      </TabPanel>
      <TabPanel idPrefix="shipment" value="temperatures" current={currentTab}>
        <ShipmentTemperatures shipment={shipment} onAdd={() => setDialog('temperature')} />
      </TabPanel>
      <TabPanel idPrefix="shipment" value="photos" current={currentTab}>
        <ShipmentPhotos shipment={shipment} />
      </TabPanel>
      {shipment.signature && (
        <TabPanel idPrefix="shipment" value="delivery" current={currentTab}>
          <ShipmentDelivery signature={shipment.signature} />
        </TabPanel>
      )}
      <TabPanel idPrefix="shipment" value="history" current={currentTab}>
        <ShipmentHistory history={shipment.status_history} />
      </TabPanel>
      {dialog === 'depart' && <DepartDialog shipment={shipment} onClose={close} />}
      {dialog === 'deliver' && <DeliverDialog shipment={shipment} onClose={close} />}
      {(dialog === 'fail' || dialog === 'cancel') && (
        <ReasonDialog key={dialog} action={dialog} shipment={shipment} onClose={close} />
      )}
      {dialog === 'return' && <ReturnDialog shipment={shipment} onClose={close} />}
      {dialog === 'temperature' && <TemperatureDialog shipment={shipment} onClose={close} />}
      <ConfirmDialog
        open={dialog === 'publish'}
        title={t.publishTitle}
        message={t.publishConfirm(shipment.code, shipment.driver?.name ?? t.noDriver)}
        confirmLabel={t.actions.publish}
        loading={transition.isPending}
        onConfirm={() => void publish()}
        onClose={close}
      />
      <ConfirmDialog
        open={dialog === 'delete'}
        title={t.deleteTitle}
        message={t.deleteConfirm(shipment.code)}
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

`web/src/app/(app)/(main)/albaranes/[id]/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { ShipmentDetail } from '@/features/shipments/ShipmentDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.shipments.detailTitle }

export default async function ShipmentPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('shipments.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <ShipmentDetail id={id} />
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/shipments && pnpm typecheck && pnpm lint`
Resultado esperado: PASS.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): ficha del albarán con acciones según abilities, línea de tiempo, pestañas y PDF

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 12: Centros, farmacias y usuarios en uso por albaranes (409 `RESOURCE_IN_USE`)

La farmacia ya muestra el 409 de su borrado como aviso fijo (hito 4). El centro y el usuario lo mostraban como un aviso pasajero (notistack): con albaranes el mensaje dice qué hacer («Reasígnalos antes»), así que pasa a un `Alert` en la ficha, como en la farmacia. Además, borrar un usuario deja sus borradores sin conductor (spec §2): se invalidan las consultas de albaranes.

**Archivos:**
- Crear:
  - `web/src/features/users/api.test.tsx`
- Modificar:
  - `web/src/features/centers/CenterDetail.tsx` (409 al borrar → `Alert`)
  - `web/src/features/users/UserDetail.tsx` (409 al borrar o desactivar → `Alert`)
  - `web/src/features/users/api.ts` (`useDeleteUser` y `useUserAction` invalidan `['shipments']`)
  - `web/src/features/pharmacies/PharmacyDetail.tsx` (comentario del 409)
- Test:
  - `web/src/features/centers/CenterDetail.test.tsx`, `web/src/features/users/UserDetail.test.tsx`, `web/src/features/pharmacies/PharmacyDetail.centers.test.tsx` (ampliar)

**Interfaces:**
- Consume: `toApiError`, `ApiError.status`, `ApiError.message`.
- Produce: nada nuevo para otras tareas. La raíz `['shipments']` (= `shipmentKeys.all`) se escribe como literal en `users/api.ts` para no crear un ciclo de imports (`shipments/api.ts` importa `userKeys`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

En `web/src/features/centers/CenterDetail.test.tsx`, dentro del `describe`:

```tsx
  it('si tiene albaranes sin cerrar, el borrado muestra el mensaje de la API y se queda', async () => {
    const message = 'Este centro tiene 2 albaranes sin cerrar.'
    remove.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(enqueueSnackbar).not.toHaveBeenCalled()
    expect(push).not.toHaveBeenCalled()
  })
```

En `web/src/features/users/UserDetail.test.tsx`, dentro del `describe`:

```tsx
  it('desactivar a un conductor con albaranes en curso muestra el mensaje de la API', async () => {
    const message = 'Es el conductor de 3 albaranes pendientes o en ruta. Reasígnalos antes.'
    runAction.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.deactivate }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: t.actions.deactivate }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(enqueueSnackbar).not.toHaveBeenCalled()
  })

  it('borrar a un conductor con albaranes en curso muestra el mensaje y no sale de la ficha', async () => {
    const message = 'Es el conductor de 1 albaranes pendientes o en ruta. Reasígnalos antes.'
    removeUser.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(push).not.toHaveBeenCalled()
  })
```

En `web/src/features/pharmacies/PharmacyDetail.centers.test.tsx`, dentro del `describe`:

```tsx
  it('si tiene albaranes sin cerrar, el borrado muestra el mensaje de la API', async () => {
    const message = 'Esta farmacia tiene 4 albaranes sin cerrar.'
    remove.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    account = makeAccount({ permissions: ['pharmacies.view', 'pharmacies.delete'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
  })
```

`web/src/features/users/api.test.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeUser } from '@/test/fixtures'

import { useDeleteUser, useUserAction } from './api'

const post = vi.fn()
const del = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ post, delete: del }) }))

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('API de usuarios y albaranes', () => {
  beforeEach(() => vi.clearAllMocks())

  it('borrar un usuario refresca los albaranes (sus borradores quedan sin conductor)', async () => {
    del.mockResolvedValue({})
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useDeleteUser(5), { wrapper })
    await act(() => result.current.mutateAsync())

    expect(invalidate).toHaveBeenCalledWith({ queryKey: ['shipments'] })
  })

  it('desactivar un usuario refresca los candidatos a conductor', async () => {
    post.mockResolvedValue({ data: { data: makeUser({ id: 5, active: false }) } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useUserAction(), { wrapper })
    await act(() => result.current.mutateAsync({ id: 5, action: 'deactivate' }))

    expect(invalidate).toHaveBeenCalledWith({ queryKey: ['shipments'] })
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/CenterDetail.test.tsx src/features/users src/features/pharmacies/PharmacyDetail.centers.test.tsx`
Resultado esperado: FAIL en las pruebas nuevas del centro, del usuario y de `users/api.test.tsx` (la de la farmacia ya pasa: el 409 ya se mostraba; queda como prueba de no regresión).

- [ ] **Paso 3: Implementar**

En `web/src/features/centers/CenterDetail.tsx`:
- importar `Alert` de `@mui/material`;
- añadir `const [inUse, setInUse] = useState<string | null>(null)` junto a los demás estados;
- sustituir `onDelete` por:

```tsx
  const onDelete = async () => {
    try {
      setInUse(null)
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/centros')
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)

      // 409 RESOURCE_IN_USE: tiene albaranes sin cerrar. El mensaje de la API dice cuántos.
      if (apiError.status === 409) setInUse(apiError.message)
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    } finally {
      setConfirming(false)
    }
  }
```

- y, entre la cabecera y las `Tabs`:

```tsx
      {inUse && (
        <Alert severity="error" onClose={() => setInUse(null)}>
          {inUse}
        </Alert>
      )}
```

En `web/src/features/users/UserDetail.tsx`:
- importar `Alert` de `@mui/material`;
- añadir `const [inUse, setInUse] = useState<string | null>(null)`;
- en `run`, al principio `setInUse(null)` y, en el `catch`, antes del `else` final:

```tsx
      else if (apiError.status === 409) setInUse(apiError.message)
```

  (el `catch` queda: `PLAN_LIMIT_REACHED` → aviso del plan; `resend-invite` con 429 → `resendThrottled`; 409 → `setInUse`; resto → notistack);
- en `onDelete`, `setInUse(null)` al principio y el `catch`:

```tsx
    } catch (e) {
      const apiError = toApiError(e)

      // 409 RESOURCE_IN_USE: es el conductor de albaranes pendientes o en ruta.
      if (apiError.status === 409) setInUse(apiError.message)
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    } finally {
```

- tras `{limitReached && <PlanLimitNotice resource="users" />}`:

```tsx
      {inUse && (
        <Alert severity="error" onClose={() => setInUse(null)}>
          {inUse}
        </Alert>
      )}
```

En `web/src/features/users/api.ts`, añadir tras `userKeys`:

```ts
/** Raíz de `shipmentKeys` (`features/shipments/api.ts`): literal para no importar `shipments/api`, que importa `userKeys`. */
const SHIPMENTS_KEY = ['shipments'] as const
```

y en `useUserAction` (`onSuccess`, cuando `user` no es `null`) y en `useDeleteUser` (`onSuccess`), añadir:

```ts
      // Los candidatos a conductor y los borradores sin conductor (al borrar) cambian.
      void queryClient.invalidateQueries({ queryKey: SHIPMENTS_KEY })
```

En `web/src/features/pharmacies/PharmacyDetail.tsx`, el comentario del 409 pasa a: `// 409 RESOURCE_IN_USE: atiende en exclusiva algún centro o tiene albaranes sin cerrar. El mensaje de la API dice qué hacer.`

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers src/features/users src/features/pharmacies && pnpm typecheck && pnpm lint`
Resultado esperado: PASS (también la prueba existente del 403 al desactivar, que sigue yendo por notistack).

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): avisos fijos al borrar centros y usuarios con albaranes en curso

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 13: Reglas en CLAUDE.md, pendientes y prueba en el navegador del flujo completo

**Archivos:**
- Modificar:
  - `CLAUDE.md` (sección «Reglas de la web»)
  - `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`

**Interfaces:**
- Consume: todo lo anterior y la API de 5A en marcha.
- Produce: documentación; ningún código nuevo salvo las correcciones que destape la prueba en el navegador.

- [ ] **Paso 1: Reglas de la web en CLAUDE.md**

Añadir al final de «## Reglas de la web» de `CLAUDE.md`:

```markdown
- Albaranes (`src/features/shipments/`): los botones de la ficha salen solo de `abilities` (la API combina permiso, estado y papelera); los del listado y el alta, de los permisos de la sesión. Cada diálogo de acción (`dialogs/`) se monta al abrirse y usa `useShipmentTransition(id)`, que guarda la ficha devuelta en caché, invalida los listados (también las pestañas de farmacia y centro) y, si falla, vuelve a pedir la ficha. Los 422 de un diálogo se pintan en el diálogo (`useActionRunner`).
- Formulario de albarán: una página por secciones con un solo `useForm`. Las líneas usan `item_id` (no `id`, que es la clave de `useFieldArray`); las filas vacías no se envían y `toShipmentPayload` devuelve `itemRows` para llevar cada 422 `items.N.campo` a su fila (`applyShipmentErrors`). Cambiar de farmacia vacía centro y conductor en el mismo `onChange` (no en un efecto). Publicar o guardar un pendiente sin conductor se para en el cliente.
- Fechas y horas editables: `<input type="datetime-local">` con `toDateTimeLocal`/`fromDateTimeLocal` (`src/lib/dateTime.ts`, hora local del navegador → ISO UTC). Si el usuario no toca el campo se reenvía el ISO original (el campo pierde los segundos). Los filtros de rango van en `YYYY-MM-DD`. Para mostrar, `formatDateTime`/`formatDate`.
- Imágenes de archivos privados (fotos y firma del albarán): `useSignedFileUrl(fileId)` (`features/files/api.ts`, se renueva a los 4 minutos porque la URL caduca a los 5) en un `<Box component="img">`; al pulsar, `openUrl()` con esa URL.
- Firma: `SignaturePad` (`signature_pad`, lienzo de ancho completo con `touch-action: none`, se redibuja al cambiar de tamaño). En las pruebas se simula la librería o el componente: jsdom no tiene canvas.
- Un 409 `RESOURCE_IN_USE` al borrar (o desactivar) en una ficha se muestra como `Alert` fijo con el mensaje de la API (farmacia, centro, usuario), no como aviso pasajero.
```

- [ ] **Paso 2: Pendientes**

En `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`, añadir al final:

```markdown
## Tras el hito 5 (web)

- Filtro «Conductor» del listado de albaranes: usa `GET /users` (exige `users.view`) y lista hasta 100 usuarios, conductores o no. Si se necesita, un endpoint de conductores del cliente.
- Selector «Centro» del formulario de albaranes: usa `GET /centers` (exige `centers.view`) con los 100 primeros. Quien crea albaranes sin `centers.view` no puede elegir centro.
- Domicilio (`type = domicilio`): fuera del hito 5; la web solo tiene su etiqueta.
```

- [ ] **Paso 3: Prueba en el navegador del flujo completo**

Preparación (API de 5A en el puerto 8001; ver «Comandos (api/)» en CLAUDE.md):

```bash
# api/
php artisan migrate --force && php artisan gesfar:sync-permissions
php artisan db:seed --class=LocalDemoSeeder
php artisan serve --port=8001
php artisan queue:work        # en otra terminal (email al conductor)
# web/
pnpm dev
```

Entrar como `titular@gesfar.test` y comprobar, en este orden:

1. **Menú.** «Albaranes» aparece tras «Centros». Con un rol sin `shipments.view`, no aparece y `/albaranes` responde 404.
2. **Alta.** Crear antes un usuario con el rol Conductor de la farmacia. «Nuevo albarán»: con una sola farmacia ya viene elegida; el centro lista solo los que atiende; cambiar de farmacia vacía centro y conductor. Dejar la primera línea vacía, rellenar la segunda; «Guardar y publicar» sin conductor marca el campo sin petición. Elegir conductor, marcar «Nevera ambiente» con número de serie y «Guardar y publicar»: un único `POST /shipments` (pestaña Red) con `publish: true`, sin la fila vacía; se abre la ficha en «Pendiente» y llega el email al conductor (log de correo).
3. **Edición.** «Editar» en pendiente solo ofrece «Guardar cambios»; guardar sin tocar la fecha no cambia «Programado». Quitar el conductor y guardar: se para en el cliente. Un 422 de una línea (p. ej. nombre de 300 caracteres pegado) aparece en su fila.
4. **Salida con temperatura fuera de rango.** «Registrar salida» pide la temperatura de la nevera ambiente; «abc» da error sin petición; «27,5» registra la salida. En «Temperaturas», la lectura sale en rojo con «Fuera de rango» y el rango 15–25 °C. La línea de tiempo marca «En ruta» con la hora.
5. **Entrega con firma.** «Entregar» sin firmar marca la firma (borde rojo). En el móvil (o con las herramientas de dispositivo), firmar con el dedo, girar la pantalla (la firma se conserva), «Borrar firma» la limpia; firmar de nuevo, añadir una foto JPG y entregar. Aparecen la pestaña «Entrega» con la imagen de la firma, la foto en «Fotos» (se abre en otra pestaña) y «Entregado» en la línea de tiempo.
6. **PDF.** «PDF» descarga `Albaran_ALB-…pdf` con la temperatura fuera de rango en rojo y la firma.
7. **Conductor restringido.** Entrar como el conductor: ve solo sus albaranes no borrador de sus farmacias, sin filtros de centro ni conductor ni papelera; la ficha le ofrece las acciones de su rol. Abrir por URL un albarán que no es suyo: error 404 con «Reintentar».
8. **Papelera.** Como titular, «Eliminar» un albarán pendiente no aparece (solo borradores y finales); eliminar el entregado; «Ver eliminados» lo lista sin enlace; «Restaurar» lo devuelve; eliminarlo otra vez y «Eliminar definitivamente» exige escribir el código.
9. **Integraciones.** Pestaña «Albaranes» en la ficha de la farmacia y del centro con su filtro fijo. Borrar un centro con un albarán pendiente: aviso fijo «Este centro tiene N albaranes sin cerrar.». Desactivar al conductor de un albarán en ruta: aviso fijo «Es el conductor de N albaranes…».
10. **Aislamiento.** Con un segundo cliente, abrir `/albaranes/{id}` y `/albaranes/{id}/editar` de ids del primero: error de la API (404) con «Reintentar» y ningún dato ajeno.

Si algún punto falla, se corrige antes del commit siguiendo superpowers:systematic-debugging, con una prueba que lo reproduzca en la tarea dueña del código.

- [ ] **Paso 4: Comprobación final y commit**

```bash
pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add CLAUDE.md docs web && git commit -m "docs: reglas de la web de los albaranes y pendientes del hito 5

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

## Cobertura de la especificación

| Spec | Tarea |
|---|---|
| §4 Menú «Albaranes» (`shipments.view`) tras «Centros» | 5 |
| §4 Listado: columnas Código (`LinkCell`), Estado (chip), Tipo, Centro, Farmacia, Conductor, Programado, Líneas; búsqueda por código | 5 |
| §4 Filtros Estado, Tipo, Farmacia, Centro, Conductor y Desde/Hasta | 5 |
| §4 «Ver eliminados» con «Restaurar» y «Eliminar definitivamente» escribiendo el código; «Nuevo albarán» | 5 |
| §4 Pestañas «Albaranes» en farmacia y centro con el filtro fijo y sin ese filtro | 5 |
| §4 Formulario: Destino (tipo, farmacia preseleccionada, centro por farmacia), Programación (`datetime-local`, conductor de `driver-candidates`), Carga (contadores, series, interruptores, neveras con serie), Líneas (añadir, quitar, fila vacía inicial, vacías descartadas), Notas | 3, 6, 7 |
| §4 «Guardar borrador», «Guardar y publicar» (exige conductor), «Guardar cambios» en pendiente, aviso de cambios sin guardar, 422 con `items.N.campo` | 3, 7 |
| §4 Ficha: cabecera con botones según `abilities` (Publicar, Registrar salida, Entregar, Marcar fallida, Devolución, Cancelar, Editar, PDF, Eliminar) | 11 |
| §4 Línea de tiempo de hitos | 11 |
| §4 Pestañas Resumen, Líneas (devueltas con motivo), Temperaturas (rojo y rango, «Añadir lectura»), Fotos (URL firmada, «Subir foto»), Entrega (solo con firma), Historial | 9, 11 |
| §4 Diálogos Salida, Entrega, Fallida, Devolución, Cancelar; 422 en el diálogo; refresco de ficha y listado | 2, 4, 10 |
| §4 Firma `SignaturePad` (adaptable, dedo, «Borrar», `aria-invalid`, PNG base64) | 1, 8 |
| §4 PDF con `useApi()` y `saveBlob()` | 2, 11 |
| §4 Integraciones: 409 al borrar centro, farmacia o usuario, o desactivar usuario | 12 |
| §4 Textos en `es.ts` con etiquetas de estado y tipo | 1 (y todas) |
| §2 Domicilio no se ofrece; conductor opcional en borrador y obligatorio para publicar y en pendiente; fotos sin borrado; máximo 20 fotos | 1, 7, 9 |
| §5 Web: esquemas (alta, líneas, diálogos), formulario (centros por farmacia, candidatos, publicar sin conductor), listado y filtros, ficha según `abilities` y permisos, diálogos con sus 422, `SignaturePad` (vacío, borrar), pestañas de farmacia y centro | 3–12 |
| §5 Web: prueba en el navegador del flujo completo | 13 |
| §6 5B: tipos, esquemas y API; listado y pestañas; formulario; ficha; diálogos y firma; integraciones | 1–12 |

## Decisiones de este plan donde la spec no llega

- **Hora de los campos `datetime-local`:** la del navegador (se envía en UTC); la web sigue mostrando las fechas en Europe/Madrid con `formatDateTime`, como en el resto de módulos.
- **Fila vacía:** la que no tiene texto, ni caducidad, ni cadena de frío y cuya cantidad es la de por defecto (1) o está vacía.
- **Pestañas «Albaranes» de farmacia y centro:** sin título, alta ni papelera; conservan los demás filtros.
- **Rango de fechas al revés:** elegir un «Desde» posterior al «Hasta» (o al revés) vacía el otro extremo.
- **Filtros de centro y conductor:** solo con `centers.view` y `users.view` (un conductor no los tiene y la API respondería 403).
- **Publicar sin conductor desde la ficha:** aviso sin llamar a la API (la confirmación nombra al conductor que recibirá el email).
- **Confirmación del borrado definitivo:** el código se compara sin mayúsculas ni espacios de los extremos.
- **Fallida y cancelación** comparten `ReasonDialog`; la devolución lista todas las líneas del albarán para marcarlas.
- **409 de centro y usuario:** aviso fijo (`Alert`) como el de la farmacia, en vez de notistack.
