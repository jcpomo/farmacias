# Hito 4B: Plan de implementación de los centros en la web

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que el cliente gestione desde la web de Gesfar los centros que atienden sus farmacias:
- el alta con el asistente de 7 pasos (borrador en la pestaña y aviso de cambios sin guardar) y la edición paso a paso;
- el listado con papelera y restauración;
- la ficha con foto, informe PDF, resumen, farmacias, técnicos, documentos y ubicación en un mapa;
- las integraciones con farmacias (pestaña «Centros» y borrado bloqueado) y usuarios («Centros asignados»).

Todo respeta los permisos de la sesión, la visibilidad que decide la API y los límites del plan. La invitación pública (diálogo «Invitar centro», `/centros/invitaciones` y la página pública) es del plan 4C, que reutiliza los pasos del asistente de este plan.

**Arquitectura:**
- Una feature `src/features/centers/` con `options.ts` (slugs que intervienen en condiciones y helpers de plantas y etiquetas), `api.ts` (TanStack Query con `useApi()` y `centerKeys`), `schemas/` (un esquema Zod por paso con las reglas condicionales del anexo, conversión desde la API y hacia el cuerpo de la petición) y `steps/` (un componente por paso y controles comunes que leen el formulario con `useFormContext`).
- Los pasos no consultan nada: reciben `mode` (`internal` | `public`), `options` (el catálogo de `GET /centers/options`) y, en el paso 6, `pharmacyOptions`. Con `mode="public"` ocultan el estado y el selector de farmacias y piden el consentimiento. Así 4C los monta tal cual con las opciones que le llegan en la respuesta pública.
- Los esquemas son `z.custom<CenterForm>().superRefine(...)`: validan todo el paso de una vez (también lo condicional) sin que los campos ocultos con valores antiguos den errores. El asistente valida con ellos al pulsar «Continuar» o «Guardar paso» y pinta los errores con `setError`.
- Un único `useForm<CenterForm>` por asistente: «Atrás» no pierde datos porque React Hook Form conserva los valores de los pasos desmontados.
- El mapa (`react-leaflet`) se carga con `next/dynamic` y `ssr: false`; el geocodificado pasa siempre por `GET /geocode`.

**Stack técnico:** Next.js 16 (App Router), React 19, MUI 7 y MUI X DataGrid 8, TanStack Query 5, NextAuth 4, React Hook Form 7.89, Zod 4, Leaflet 1.9 con react-leaflet 5, Vitest y Testing Library, pnpm.

**Especificación:** `docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-design.md` (§4 salvo la invitación, la parte web de §5 y §6 «4B»; §3 es el contrato de la API que se consume) y su anexo `docs/superpowers/specs/2026-10-09-gesfar-hito4-centros-campos.md` (campos, reglas condicionales y listas de opciones). La API es el plan 4A, que se escribe a la vez: la sección «Contrato de la API consumido» recoge lo que este plan da por hecho para reconciliarlo con 4A antes de ejecutar. Las tareas 1–13 se prueban con la API simulada en Vitest; la tarea 14 necesita la API de 4A terminada.

## Restricciones globales

- Se mantienen las reglas de CLAUDE.md para la web:
  - TS estricto, sin `any` ni `@ts-ignore`;
  - todos los textos en `src/i18n/es.ts`; las etiquetas de las opciones del centro vienen de la API (`GET /centers/options`);
  - TanStack Query con `useApi()` y claves de query por feature (`centerKeys`);
  - formularios con RHF y Zod, con `Controller` para los `select`, `Switch`, `Autocomplete`, radios y casillas de MUI;
  - helpers de `src/lib/forms/fields.ts` (`requiredString`, `optionalString`, `requiredEmail`, `optionalEmail`, `emptyToNull`, `fieldError`); nunca `z.string().email()`;
  - los 422 se pintan en su campo; si no corresponden a ningún campo, aviso con notistack;
  - `pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build` en verde al final de cada tarea.
- Todas las páginas nuevas van en `src/app/(app)/(main)/centros` y llaman a `requireTenantPermission(permiso)`; los ids se leen con `parseId()`.
- Las páginas de servidor **nunca** pasan `component={Link}` a un componente de MUI: delegan en componentes `'use client'`.
- Listados: `useServerList` + `DataTable`; columna principal con `LinkCell`; filtros con `FilterSelect`; errores con `LoadError`. Ordenables solo `nombre_centro`, `ciudad`, `status` y `created_at` (spec §3.3).
- Límites del plan: un `PLAN_LIMIT_REACHED` siempre se muestra con `PlanLimitNotice resource="centers"`. Solo cuentan los centros activos: «Nuevo centro» nunca se desactiva; el asistente propone «Pendiente» si `centerLimitReached(account)` (`billing.usage.centers` de la sesión frente a `billing.limits.centers`) lo indica.
- Documentos: `FileList` con `/centers/{id}/files`; `canUpload`/`canDelete` salen de `center.can.manage_documents`.
- La sesión trae `billing.usage.centers`: los hooks de `features/centers/api.ts` llaman a `useSession().update()` tras crear, borrar, restaurar o guardar el paso 1 (estado) de un centro, para que `centerLimitReached` no quede desfasado. Aun así, el 422 `PLAN_LIMIT_REACHED` de la API manda.
- Sin `watch()` de `useForm` (el lint de React Compiler lo marca): `useWatch` (con `compute` cuando hace falta el formulario entero) y `subscribe`. Sin `setState` síncrono dentro de un `useEffect` (regla `react-hooks/set-state-in-effect`): los efectos solo llaman a `setValue`/`reset` de RHF o a APIs externas.
- Commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Todos los comandos se ejecutan desde `web/` salvo los de git, que se lanzan desde la raíz del repositorio (`cd ..`).

## Contrato de la API consumido

Sale de la spec §3 (y de su anexo para los nombres de campo) y está **verificado contra la sección «Contrato de la API para los planes 4B y 4C» de 4A** (conciliación del 2026-10-09). Si algo difiere al ejecutar, manda 4A y se ajustan los tipos y las pruebas de la tarea afectada.

| Recurso | Petición | Respuesta que se asume |
|---|---|---|
| Listado | `GET /centers?page&per_page&search&sort&filter[status]&filter[pharmacy]&filter[trashed]=only` (orden `nombre_centro\|ciudad\|status\|created_at`, por defecto `-created_at`; `search` busca en nombre y ciudad) | `Paginated<CenterListItem>`: `{id, nombre_centro, ciudad, provincia, status, plazas_autorizadas, plazas_ocupadas, avatar_url, pharmacies: [{id, name}], deleted_at}`. `filter[trashed]=only` sin `centers.delete` → 403 |
| Opciones | `GET /centers/options` | `{data: CenterOptions}` con las 29 listas del anexo, cada una `[{value, label}]` en el orden del anexo |
| Alta | `POST /centers` con `CenterPayload`: los campos de los 7 pasos del anexo con sus nombres de columna, ocultos como `null` o `[]`, enteros como número, sí/no como booleano, `camas_por_planta` como objeto `{planta_slug: entero}`, `horario` como objeto `{dia: {inicio, fin}}`, filas de profesionales `{nombre, telefono\|null, email\|null}`, `consentimiento: false` y `pharmacy_ids: number[]` | 201 `{data: Center}`; 422 `VALIDATION_FAILED` con claves con puntos (`zip`, `camas_por_planta.planta_1`, `medicos.0.nombre`, `horario.lunes.fin`, `pharmacy_ids.0`…); 422 `PLAN_LIMIT_REACHED` si `status = active` sin plaza |
| Ficha | `GET /centers/{id}` | `{data: Center}`: todos los campos del anexo, `pharmacies [{id, name}]` (siempre, solo las visibles), `technicians [{id, name, email, removable}]` (`name` = nombre y apellidos; **`[]` si quien consulta no tiene `users.view`**; `removable` = quien consulta puede quitarlo: si es `false`, `PUT /technicians` lo conserva aunque no vaya en `user_ids`), `avatar_url` (URL firmada de 5 minutos), `latitude`, `longitude`, `consent_at`, `created_at`, `updated_at`, `deleted_at`, `can: {update, delete, manage_documents, download_report}` |
| | `latitude`/`longitude` | números JSON (`39.4699075`), no cadenas, o `null` (4A convierte el `decimal(10,7)` a `float` en `CenterResource`) |
| Paso | `PUT /centers/{id}/steps/{n}` con solo los campos del paso `n` (en el 6, más `pharmacy_ids`; en el 7, `consentimiento` con el valor guardado) | `{data: Center}`; 422 en los campos del paso; 422 `PLAN_LIMIT_REACHED` (paso 1 a `active`); 422 en `numero_plantas` si deja fuera una planta de `ubicacion_farmacia`; 404 si `n` ∉ 1..7 |
| Borrado | `DELETE /centers/{id}` | 204 |
| Restaurar | `POST /centers/{id}/restore` con `{}` o `{pharmacy_ids}` | `{data: Center}`; 422 en `pharmacy_ids` («Este centro ya no tiene farmacias…»); 422 `PLAN_LIMIT_REACHED` |
| Ubicación | `PUT /centers/{id}/location` con `{latitude, longitude}` (o ambos `null`) | 200 `{data: Center}`; 422 en `latitude`/`longitude` |
| Foto | `POST /centers/{id}/avatar` (`multipart`, campo `avatar`; JPG, PNG o WEBP, máx. 2 MB), `DELETE /centers/{id}/avatar` | `POST`: 200 `{data: Center}`, 422 en `avatar`. `DELETE`: **204 sin cuerpo** (la web vuelve a pedir la ficha) |
| Técnicos | `PUT /centers/{id}/technicians` con `{user_ids: number[]}` (sustituye la lista) | 200 `{data: Center}`; 422 con claves `user_ids.N` (N = posición en el array enviado), **todas a la vez en una respuesta**, con mensajes como «Ninguna farmacia de {nombre} atiende este centro.»; 403 `FORBIDDEN` (techo de privilegios; se comprueba antes y manda sobre los 422) con `message` «Solo un Titular puede gestionar a otro Titular.» o «No puedes gestionar a un usuario con permisos que tú no tienes.». Solo se revalidan los técnicos nuevos; los que quien asigna no ve o no puede gestionar se conservan |
| Candidatos a técnico | `GET /users?filter[active]=true&filter[centers_assigned_only]=true&per_page=100&sort=name` | `Paginated<TenantUser>` con los usuarios visibles cuyo rol (salvo el Titular) tiene `centers.view_assigned_only` (filtro que añade 4A, tarea 7) |
| Roles | `GET /roles` | cada `Role` lleva `centers_assigned_only: boolean` (el rol tiene `centers.view_assigned_only` y no es el Titular), **también sin `roles.manage`** (4A, tarea 7) |
| Usuarios | `GET /users/{id}`, respuesta de `POST/PUT /users` | `TenantUser.centers: [{id, nombre_centro}]` con los centros asignados que ve quien consulta (`[]` sin `centers.view`; también en las filas de `GET /users`; `/auth/me` no la trae) |
| | `POST/PUT /users` con `center_ids: number[]` | sustituye `center_user` del usuario; si no se envía, se conserva; los centros que quien edita no ve se conservan; los ya asignados no se revalidan; 422 en `center_ids.N` (todas las posiciones a la vez; el mensaje nombra al técnico, no al centro) |
| Documentos | `GET /centers/{id}/files`, `POST` (`multipart`, `file`) | igual que farmacias: `{data: StoredFile[]}` / 201 `{data: StoredFile}` |
| Informe | `GET /centers/{id}/report` | `application/pdf` con `Content-Disposition: attachment; filename="informe-centro-{slug}-{Y-m-d}.pdf"`. La web lo pide como `blob` con el cliente autenticado; usa el nombre de la cabecera, que CORS expone (`exposed_headers` de `config/cors.php`, 4A tarea 10), y si no llega, `informe-centro-{id}.pdf` |
| Farmacia | `GET /pharmacies/{id}/centers` | igual que `GET /centers` (paginado, mismas filas) |
| | `DELETE /pharmacies/{id}` | 409 `RESOURCE_IN_USE` con `message` «Esta farmacia atiende en exclusiva a 1 centro. Asígnale otra farmacia o bórralo antes.» / «Esta farmacia atiende en exclusiva a {N} centros. Asígnales otra farmacia o bórralos antes.» (la web muestra el `message` tal cual) |
| Geocodificado | `GET /geocode?q=` (mín. 3 caracteres) | `{data: GeocodeResult[]}` (hasta 5) con `{label, latitude, longitude}`; 422 en `q`; 429 `TOO_MANY_REQUESTS` (30 por minuto); 503 `GEOCODER_UNAVAILABLE` con `message` «No se ha podido buscar la dirección. Coloca el punto en el mapa.» |
| Sesión | `/auth/login`, `/auth/me` | `billing` gana `usage: {pharmacies, centers, users}` (4A, tarea 4; mismo `PlanUsage` que `GET /billing`): `usage.centers` = centros **activos** de todo el cliente, junto a `limits.centers` |

Tipos (tarea 1, `src/lib/api/types.ts`):

```ts
type CenterStatus = 'active' | 'pending' | 'inactive'
type OptionItem = { value: string; label: string }
type CenterOptions = Record<CenterOptionList, OptionItem[]> // 29 listas del anexo
type CenterFields = { /* las columnas del anexo con sus tipos: string|null, number|null, boolean|null, string[]|null, objetos */ }
type Center = CenterFields & { id; pharmacies; technicians; avatar_url; latitude; longitude; consent_at; created_at; updated_at; deleted_at; can }
type CenterListItem = { id; nombre_centro; ciudad; provincia; status; plazas_autorizadas; plazas_ocupadas; avatar_url; pharmacies; deleted_at }
type CenterStepPayload = Partial<CenterFields> & { pharmacy_ids?: number[] }
type GeocodeResult = { label: string; latitude: number; longitude: number }
// cambios: Role.centers_assigned_only, TenantUser.centers?, UserPayload.center_ids?, SessionBilling.usage
```

## Puntos de atención en la revisión

1. **Campos ocultos con valores antiguos.** Marcar «Otros» en tipología, escribir el texto y desmarcarlo: el paso valida sin errores y el cuerpo lleva `tipologia_especificar: null`. Lo mismo con cada regla condicional del anexo. Lo prueban las tareas 3 y 4 (`steps13.test.ts`, `steps47.test.ts`).
2. **Reducir plantas en el asistente.** Pasar de 3 a 1 plantas recorta `camas_por_planta` (conservando las que siguen) y quita las plantas que dejan de existir de los comedores y de la farmacia. Lo prueba la tarea 5 (`Step3Fields.test.tsx`).
3. **Un 422 de la API en el último paso.** El asistente vuelve al primer paso con error y lo pinta en su campo; un `PLAN_LIMIT_REACHED` vuelve al paso 1 con el aviso del plan. Lo prueba la tarea 7 (`CenterWizard.test.tsx`).
4. **Borrador y salida.** Recargar la pestaña a medio alta ofrece recuperar el borrador sin pisarlo antes de decidir; salir por un enlace con cambios pide confirmación. Lo prueban la tarea 7 (`draft.test.ts`, `useUnsavedChangesGuard.test.tsx`, `CenterWizard.test.tsx`).
5. **Restaurar un centro que se ha quedado sin farmacias.** La API pide `pharmacy_ids`: se abre el diálogo, se eligen farmacias y se reintenta. Lo prueba la tarea 9 (`CentersTable.test.tsx`).
6. **Asignar técnicos con un 422 por usuario.** El mensaje aparece junto al nombre de ese usuario, no como aviso genérico (varios a la vez si la API devuelve varios). Un técnico con `removable: false` sale marcado y desactivado, y la pestaña solo existe con `users.view`. Lo prueban la tarea 11 (`TechniciansDialog.test.tsx`, `CenterDetail.test.tsx`).
7. **Leaflet y SSR.** El mapa solo se importa con `next/dynamic` y `ssr: false`; `pnpm build` lo confirma en la tarea 12.

## Mapa de archivos

| Tarea | Crear | Modificar |
|---|---|---|
| 1 | `features/centers/options.ts`, `test/queries.ts` | `package.json`, `lib/api/types.ts`, `test/fixtures.ts`, `i18n/es.ts`, pruebas de roles (`RoleForm.test.tsx`, `RoleEditor.delete.test.tsx`) y `features/billing/banner.test.ts` |
| 2 | `features/centers/api.ts`, `features/files/download.ts` | `features/billing/{limits.ts,PlanLimitNotice.tsx}` |
| 3 | `features/centers/schemas/{fields.ts,form.ts,visibility.ts,step1.ts,step2.ts,step3.ts}` | — |
| 4 | `features/centers/schemas/{step4.ts,step5.ts,step6.ts,step7.ts,index.ts,errors.ts}` | — |
| 5 | `features/centers/steps/{types.ts,controls.tsx,Step1Fields.tsx,Step2Fields.tsx,Step3Fields.tsx}`, `test/CenterFormHarness.tsx` | — |
| 6 | `features/centers/steps/{ProfessionRows.tsx,Step4Fields.tsx,Step5Fields.tsx,Step6Fields.tsx,Step7Fields.tsx,CenterStepFields.tsx}` | — |
| 7 | `features/centers/{draft.ts,useUnsavedChangesGuard.ts,CenterWizard.tsx,NewCenterView.tsx}`, página `centros/nuevo` | — |
| 8 | `features/centers/CenterStepEditor.tsx`, página `centros/[id]/editar` | — |
| 9 | `features/centers/{columns.tsx,CentersTable.tsx,RestorePharmaciesDialog.tsx}`, página `centros` | `features/navigation/nav.ts` |
| 10 | `features/centers/{summary.ts,CenterSummary.tsx,CenterPhoto.tsx,CenterPharmacies.tsx,CenterDetail.tsx}`, página `centros/[id]`, `components/navigation/TabPanel.tsx` | `features/pharmacies/PharmacyDetail.tsx` (usa `TabPanel` compartido) |
| 11 | `features/centers/{TechniciansDialog.tsx,CenterTechnicians.tsx}` | `features/centers/{CenterDetail.tsx,CenterDetail.test.tsx}` |
| 12 | `features/centers/{LocationMap.tsx,CenterLocationCard.tsx}` | `features/centers/CenterDetail.tsx` |
| 13 | `features/centers/PharmacyCentersTable.tsx`, `features/users/AssignedCentersField.tsx` | `features/pharmacies/PharmacyDetail.tsx`, `features/users/{api.ts,schemas.ts,UserForm.tsx,UserForm.test.tsx}` |
| 14 | — | `CLAUDE.md`, `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md` |

(Todas las rutas de código son relativas a `web/src/`.)

---

### Tarea 1: Dependencias, tipos, opciones del centro, textos y datos de prueba

**Archivos:**
- Crear:
  - `web/src/features/centers/options.ts`
  - `web/src/test/queries.ts`
- Modificar:
  - `web/package.json` y `web/pnpm-lock.yaml` (`react-leaflet`, `leaflet`, `@types/leaflet`)
  - `web/src/lib/api/types.ts` (tipos del centro; `Role.centers_assigned_only`; `TenantUser.centers`; `UserPayload.center_ids`; `SessionBilling.usage`)
  - `web/src/test/fixtures.ts` (`makeCenter`, `makeCenterListItem`, `makeCenterOptions`; `makeAccount` con `billing.usage`)
  - `web/src/features/billing/banner.test.ts` (`usage` en el `SessionBilling` de prueba)
  - `web/src/i18n/es.ts` (`validation`, `nav.centers`, `plan.centersReached`, `pharmacies.tabs.centers`, `users.fields.centers`, `users.centersHelp`, `centers`)
  - `web/src/features/roles/RoleForm.test.tsx`, `web/src/features/roles/RoleEditor.delete.test.tsx` (el nuevo campo obligatorio de `Role`)
- Test:
  - `web/src/features/centers/options.test.ts`

**Interfaces:**
- Consume: `ChipColor` (`components/data/StatusChip.tsx`).
- Produce:
  - Tipos `CenterStatus`, `OptionItem`, `CenterOptionList`, `CenterOptions`, `CenterContact`, `CenterProfessional`, `CenterSchedule`, `CenterFields`, `CenterAbilities`, `Center`, `CenterListItem`, `CenterStepPayload`, `GeocodeResult`; `Role.centers_assigned_only: boolean`; `TenantUser.centers?: {id, nombre_centro}[]`; `UserPayload.center_ids?: number[]`; `SessionBilling.usage: PlanQuantities`. `Center.technicians[]` lleva `removable: boolean` (4A). Las listas de `CenterFields` son `string[]` / `CenterProfessional[]`, nunca `null`: la API las envía siempre como array (`[]` si no aplican).
  - `CENTER_OPTION_LISTS`, `CENTER_STATUSES`, `STATUS_COLORS`, `DIAS_SEMANA`, `PLANTA_BAJA`, `MAX_PLANTAS`, `MAX_PROFESSION_COUNT`, `PROFESSIONS` (`{slug, count, rows}`), `type Profession`, constantes de slugs de las reglas condicionales (`TIPOLOGIA_OTROS`, `PROFESION_OTROS`, `MIEMBROS_OTROS`, `PERIODICIDAD_REUNION_OTRAS`, `SOLICITUD_CADA_DIAS`, `SOLICITUD_OTROS_MEDIOS`, `ENTREGA_VARIOS_DIAS`, `CONTROL_OTROS_MEDIOS`, `ALMACENAMIENTO_OTRO`, `PREPARA_CON_DIAS`, `REGISTRO_ADMIN_OTROS`, `AUTO_ADMIN_OTRO`, `PROCEDIMIENTO_MESES`), `plantasFor(count)`, `optionLabel(options, list, value)`, `optionLabels(options, list, values)`.
  - `makeCenter(overrides?)` (un centro con los 7 pasos válidos), `makeCenterListItem(overrides?)`, `makeCenterOptions()` (las 29 listas del anexo) en `@/test/fixtures`.
  - `startsWith(text)` en `@/test/queries`: `RegExp` que empieza por el texto (escapado), para nombres accesibles con asterisco de obligatorio.
  - `es.centers` completo (lo usan todas las tareas siguientes; incluye `technicians.notRemovable`) y `es.validation.{min,between,chooseAtLeastOne,hour,hourOrder}`.

- [ ] **Paso 1: Instalar las dependencias**

react-leaflet 5 es la versión para React 19 (`peerDependencies`: `react ^19`, `react-dom ^19`, `leaflet ^1.9`).

```bash
pnpm add react-leaflet@^5.0.0 leaflet@^1.9.4
pnpm add -D @types/leaflet@^1.9.22
```

Resultado esperado: `package.json` con `"leaflet": "^1.9.4"`, `"react-leaflet": "^5.0.0"` y `"@types/leaflet": "^1.9.22"`, sin avisos de *peer dependencies*.

- [ ] **Paso 2: Escribir las pruebas que fallan**

`web/src/test/queries.ts` (helper de pruebas; no es un archivo de pruebas):

```ts
/**
 * Nombre accesible que empieza por `text`. Los campos obligatorios de MUI añaden « *» a la etiqueta y los `select`
 * incluyen el valor mostrado: con esto se buscan igual. Escapa los caracteres especiales de las etiquetas («¿», «(»…).
 */
export function startsWith(text: string): RegExp {
  return new RegExp(`^${text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`)
}
```

`web/src/features/centers/options.test.ts`:

```ts
import { makeCenterOptions } from '@/test/fixtures'

import { CENTER_OPTION_LISTS, optionLabel, optionLabels, plantasFor, PROFESSIONS } from './options'

describe('opciones del centro', () => {
  it('el catálogo de prueba tiene exactamente las listas del anexo', () => {
    expect(Object.keys(makeCenterOptions()).sort()).toEqual([...CENTER_OPTION_LISTS].sort())
  })

  it('las plantas válidas van de la baja a la n, con un máximo de 10', () => {
    expect(plantasFor(0)).toEqual(['planta_baja'])
    expect(plantasFor(2)).toEqual(['planta_baja', 'planta_1', 'planta_2'])
    expect(plantasFor(12)).toHaveLength(11)
    expect(plantasFor(-1)).toEqual(['planta_baja'])
  })

  it('traduce slugs a etiquetas y deja el slug si no lo conoce', () => {
    const options = makeCenterOptions()

    expect(optionLabel(options, 'publica_privada', 'publica')).toBe('Pública')
    expect(optionLabel(options, 'publica_privada', 'desconocido')).toBe('desconocido')
    expect(optionLabel(undefined, 'publica_privada', 'publica')).toBe('publica')
    expect(optionLabels(options, 'dias_semana', ['lunes', 'miercoles'])).toBe('Lunes, Miércoles')
    expect(optionLabels(options, 'dias_semana', null)).toBe('')
  })

  it('cada profesión tiene su cantidad y su lista de filas (regla 4 del anexo)', () => {
    expect(PROFESSIONS.map(p => [p.slug, p.count, p.rows])).toEqual([
      ['medico', 'cantidad_medicos', 'medicos'],
      ['enfermero', 'cantidad_enfermeros', 'enfermeros'],
      ['fisioterapeuta', 'cantidad_fisioterapeutas', 'fisioterapeutas'],
      ['terapeuta_ocupacional', 'cantidad_terapeutas', 'terapeutas'],
      ['trabajador_social', 'cantidad_trabajadores_sociales', 'trabajadores_sociales'],
      ['dietista', 'cantidad_dietistas', 'dietistas'],
      ['otros', 'cantidad_otros', 'otros'],
    ])
    expect(PROFESSIONS.map(p => p.slug)).toEqual(makeCenterOptions().profesiones_centro.map(o => o.value))
  })
})
```

- [ ] **Paso 3: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/options.test.ts`
Resultado esperado: FAIL (no existen `./options` ni `makeCenterOptions`).

- [ ] **Paso 4: Tipos**

En `web/src/lib/api/types.ts`, en `TenantUser`, añadir tras `has_password: boolean`:

```ts
  /** Centros asignados (`center_user`) que ve quien consulta (`[]` sin `centers.view`). En `/users` (listado, ficha, alta y edición); `/auth/me` no la trae. */
  centers?: { id: number; nombre_centro: string }[]
```

En `UserPayload`, añadir tras `pharmacy_ids: number[]`:

```ts
  /** Solo si el rol elegido tiene `centers.view_assigned_only`; si no se envía, la API conserva la lista. */
  center_ids?: number[]
```

En `Role`, añadir tras `assignable: boolean`:

```ts
  /** Si el rol tiene `centers.view_assigned_only` (técnicos). Viene también sin `roles.manage`. */
  centers_assigned_only: boolean
```

En `SessionBilling`, añadir tras `limits: PlanQuantities`:

```ts
  /** Uso actual del plan (4A): `centers` cuenta solo los centros activos de todo el cliente. */
  usage: PlanQuantities
```

Y añadir al final del archivo:

```ts
export type CenterStatus = 'active' | 'pending' | 'inactive'

export type OptionItem = { value: string; label: string }

/** Listas de `config/gesfar/center_options.php` (anexo de la spec del hito 4). */
export type CenterOptionList =
  | 'estados_centro'
  | 'tipos_centro'
  | 'publica_privada'
  | 'tipologias'
  | 'plantas'
  | 'profesiones_centro'
  | 'miembros_equipo_interdisciplinar'
  | 'periodicidades_reunion'
  | 'dias_laborables'
  | 'dias_semana'
  | 'niveles_coordinacion'
  | 'lugares_custodia'
  | 'sistemas_distribucion'
  | 'periodicidades_solicitud'
  | 'facturaciones_prestacion'
  | 'medios_solicitud'
  | 'frecuencias_entrega'
  | 'controles_medicacion'
  | 'criterios_almacenamiento'
  | 'frecuencias_preparacion'
  | 'preparadores_medicacion'
  | 'revisiones_medicacion'
  | 'administradores_medicacion'
  | 'tipos_registro_admin'
  | 'info_registro_admin'
  | 'tipos_auto_admin'
  | 'destinos_caducada'
  | 'procedimientos_archivo'
  | 'documentacion_archivo'

export type CenterOptions = Record<CenterOptionList, OptionItem[]>

export type CenterContact = { nombre: string; telefono: string; email: string }

export type CenterProfessional = { nombre: string; telefono: string | null; email: string | null }

/** Claves: slugs de `dias_semana`; valores en 24 h (`HH:MM`). */
export type CenterSchedule = Partial<Record<string, { inicio: string; fin: string }>>

/** Columnas del anexo. Los si/no son booleanos (null = sin responder) y las opciones, slugs. Las listas llegan siempre como array (`[]` si no aplican). */
export type CenterFields = {
  // Paso 1
  nombre_centro: string
  status: CenterStatus
  direccion: string | null
  ciudad: string | null
  provincia: string | null
  zip: string | null
  pais: string | null
  tipos_centro: string[]
  gestion: string | null
  titularidad: string | null
  plazas_autorizadas: number | null
  media_ocupacion: number | null
  plazas_ocupadas: number | null
  actividad_sanitaria: boolean | null
  deposito_medicamentos: boolean | null
  servicio_farmacia: boolean | null
  // Paso 2
  tipologia: string[]
  tipologia_especificar: string | null
  // Paso 3
  numero_plantas: number | null
  camas_por_planta: Partial<Record<string, number>> | null
  numero_comedores: number | null
  ubicacion_comedores: string[]
  // Paso 4
  director: CenterContact | null
  supervisor: CenterContact | null
  miembros_equipo_profesional: string[]
  cantidad_medicos: number | null
  medicos: CenterProfessional[]
  cantidad_enfermeros: number | null
  enfermeros: CenterProfessional[]
  cantidad_fisioterapeutas: number | null
  fisioterapeutas: CenterProfessional[]
  cantidad_terapeutas: number | null
  terapeutas: CenterProfessional[]
  cantidad_trabajadores_sociales: number | null
  trabajadores_sociales: CenterProfessional[]
  cantidad_dietistas: number | null
  dietistas: CenterProfessional[]
  cantidad_otros: number | null
  otros: CenterProfessional[]
  otros_profesionales_descripcion: string | null
  miembros_equipo: string[]
  otros_miembros: string | null
  periodicidad_reuniones: string | null
  periodicidad_otras: string | null
  dias_semana: string[]
  // Paso 5
  horario: CenterSchedule | null
  sistema_informatico_recetas: boolean | null
  recetas_centro_salud: boolean | null
  nombre_centro_salud: string | null
  nivel_coordinacion: string | null
  // Paso 6
  tiene_espacio_farmacia: boolean | null
  ubicacion_farmacia: string[]
  superficie_farmacia: number | null
  acceso_sanitario: boolean | null
  senalizado: boolean | null
  nevera: boolean | null
  estanterias: boolean | null
  armario_estupefacientes: boolean | null
  libro_estupefacientes: boolean | null
  termometro_ambiente: boolean | null
  termometro_nevera: boolean | null
  mesa_preparacion: boolean | null
  ordenador: boolean | null
  carros_medicacion: boolean | null
  custodia: string[]
  sistema_distribucion: string[]
  otro_almacen: boolean | null
  donde_otro_almacen: string | null
  // Paso 7
  periodicidad_solicitud: string | null
  cada_cuantos_dias: number | null
  urgencia_medicacion: boolean | null
  nombre_responsable_pedidos: string | null
  cargo_responsable_pedidos: string | null
  facturacion_prestacion: string | null
  solicitud_oficina: string | null
  especificar_solicitud: string | null
  entrega_medicamentos: string | null
  cuantos_dias_entrega: number | null
  control_medicacion: string[]
  especificar_control_medicacion: string | null
  almacenamiento: string | null
  descripcion_almacenamiento: string | null
  distribucion_descripcion: string | null
  distribucion_sistema_correcto: boolean | null
  medicamentos_identificados: boolean | null
  medicacion_prepara: string | null
  dias_especificar: string[]
  quien_prepara: string | null
  revision_medicacion: string | null
  sistemas_liquidas: boolean | null
  admin_realiza: string[]
  registro_admin: boolean | null
  especificar_registro_admin: string | null
  especificar_registro_admin_valor: string | null
  info_registro_admin: string[]
  auto_admin: boolean | null
  especificar_auto_admin: string | null
  especificar_auto_admin_valor: string | null
  destruccion_medicacion: string | null
  procedimiento: string | null
  tiempo_meses: number | null
  doc_archivo: string[]
  consentimiento: boolean
}

export type CenterAbilities = { update: boolean; delete: boolean; manage_documents: boolean; download_report: boolean }

export type Center = CenterFields & {
  id: number
  pharmacies: { id: number; name: string }[]
  /** `[]` si quien consulta no tiene `users.view`. `removable`: quien consulta puede quitarlo (si es `false`, la API lo conserva). */
  technicians: { id: number; name: string; email: string; removable: boolean }[]
  avatar_url: string | null
  latitude: number | null
  longitude: number | null
  /** Lo rellena el flujo público (4C). */
  consent_at: string | null
  created_at: string
  updated_at: string
  deleted_at: string | null
  can: CenterAbilities
}

export type CenterListItem = {
  id: number
  nombre_centro: string
  ciudad: string | null
  provincia: string | null
  status: CenterStatus
  plazas_autorizadas: number | null
  plazas_ocupadas: number | null
  avatar_url: string | null
  pharmacies: { id: number; name: string }[]
  deleted_at: string | null
}

/** Cuerpo de `POST /centers` (todos los pasos) o de `PUT /centers/{id}/steps/{n}` (los campos del paso). */
export type CenterStepPayload = Partial<CenterFields> & { pharmacy_ids?: number[] }

export type GeocodeResult = { label: string; latitude: number; longitude: number }
```

- [ ] **Paso 5: Opciones**

`web/src/features/centers/options.ts`:

```ts
import type { ChipColor } from '@/components/data/StatusChip'
import type { CenterOptionList, CenterOptions, CenterStatus } from '@/lib/api/types'

/** Listas de `GET /centers/options`, en el orden del anexo. */
export const CENTER_OPTION_LISTS = [
  'estados_centro',
  'tipos_centro',
  'publica_privada',
  'tipologias',
  'plantas',
  'profesiones_centro',
  'miembros_equipo_interdisciplinar',
  'periodicidades_reunion',
  'dias_laborables',
  'dias_semana',
  'niveles_coordinacion',
  'lugares_custodia',
  'sistemas_distribucion',
  'periodicidades_solicitud',
  'facturaciones_prestacion',
  'medios_solicitud',
  'frecuencias_entrega',
  'controles_medicacion',
  'criterios_almacenamiento',
  'frecuencias_preparacion',
  'preparadores_medicacion',
  'revisiones_medicacion',
  'administradores_medicacion',
  'tipos_registro_admin',
  'info_registro_admin',
  'tipos_auto_admin',
  'destinos_caducada',
  'procedimientos_archivo',
  'documentacion_archivo',
] as const satisfies readonly CenterOptionList[]

export const CENTER_STATUSES = ['active', 'pending', 'inactive'] as const satisfies readonly CenterStatus[]

export const STATUS_COLORS: Record<CenterStatus, ChipColor> = {
  active: 'success',
  pending: 'warning',
  inactive: 'default',
}

/** Slugs de `dias_semana` en orden: el horario del médico se pinta y se envía así. */
export const DIAS_SEMANA = ['lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado', 'domingo'] as const

export const PLANTA_BAJA = 'planta_baja'
export const MAX_PLANTAS = 10
export const MAX_PROFESSION_COUNT = 100

/** Regla 4 del anexo: cada profesión con su cantidad y su lista de filas `{nombre, telefono, email}`. */
export const PROFESSIONS = [
  { slug: 'medico', count: 'cantidad_medicos', rows: 'medicos' },
  { slug: 'enfermero', count: 'cantidad_enfermeros', rows: 'enfermeros' },
  { slug: 'fisioterapeuta', count: 'cantidad_fisioterapeutas', rows: 'fisioterapeutas' },
  { slug: 'terapeuta_ocupacional', count: 'cantidad_terapeutas', rows: 'terapeutas' },
  { slug: 'trabajador_social', count: 'cantidad_trabajadores_sociales', rows: 'trabajadores_sociales' },
  { slug: 'dietista', count: 'cantidad_dietistas', rows: 'dietistas' },
  { slug: 'otros', count: 'cantidad_otros', rows: 'otros' },
] as const

export type Profession = (typeof PROFESSIONS)[number]

// Slugs que intervienen en las reglas condicionales del anexo (el número es el de la regla).
/** 1 */
export const TIPOLOGIA_OTROS = 'otros'
/** 4 y 5 */
export const PROFESION_OTROS = 'otros'
/** 6 */
export const MIEMBROS_OTROS = 'otros'
/** 7 */
export const PERIODICIDAD_REUNION_OTRAS = 'otras'
/** 11 */
export const SOLICITUD_CADA_DIAS = 'cada_cierta_cantidad_dias'
/** 12 */
export const SOLICITUD_OTROS_MEDIOS = 'otros_medios'
/** 13 */
export const ENTREGA_VARIOS_DIAS = 'varios_dias_semana'
/** 14 */
export const CONTROL_OTROS_MEDIOS = 'otros_medios'
/** 15 */
export const ALMACENAMIENTO_OTRO = 'otro'
/** 16 */
export const PREPARA_CON_DIAS: readonly string[] = ['semanal', 'varias_veces_semana']
/** 18 */
export const REGISTRO_ADMIN_OTROS = 'otros'
/** 20 */
export const AUTO_ADMIN_OTRO = 'otro'
/** 21 */
export const PROCEDIMIENTO_MESES = 'archivan_ordenes_meses'

/** Plantas válidas de un centro con `count` plantas sobre la baja: `planta_baja` … `planta_{count}` (0–10). */
export function plantasFor(count: number): string[] {
  const n = Math.max(0, Math.min(MAX_PLANTAS, Math.trunc(count)))

  return [PLANTA_BAJA, ...Array.from({ length: n }, (_, index) => `planta_${index + 1}`)]
}

/** Etiqueta de un slug; si el catálogo aún no ha llegado o no lo conoce, el propio slug. */
export function optionLabel(options: CenterOptions | undefined, list: CenterOptionList, value: string): string {
  return options?.[list].find(option => option.value === value)?.label ?? value
}

export function optionLabels(
  options: CenterOptions | undefined,
  list: CenterOptionList,
  values: readonly string[] | null | undefined
): string {
  return (values ?? []).map(value => optionLabel(options, list, value)).join(', ')
}
```

- [ ] **Paso 6: Datos de prueba**

En `web/src/test/fixtures.ts`, dentro de `makeAccount()`, sustituir `limits: { pharmacies: 2, centers: 0, users: 5 },` por:

```ts
      limits: { pharmacies: 2, centers: 0, users: 5 },
      usage: { pharmacies: 1, centers: 0, users: 1 },
```

En `web/src/features/billing/banner.test.ts`, sustituir la constante `base` por (el tipo `SessionBilling` exige ahora `usage`):

```ts
const base = {
  trial_ends_at: null,
  purge_scheduled_at: null,
  limits: { pharmacies: 1, centers: 0, users: 1 },
  usage: { pharmacies: 1, centers: 0, users: 1 },
}
```

En `web/src/test/fixtures.ts`, sustituir la primera línea por:

```ts
import type {
  Center,
  CenterListItem,
  CenterOptions,
  OptionItem,
  Pharmacy,
  SessionData,
  TenantUser,
} from '@/lib/api/types'
```

y añadir al final:

```ts
/** Un centro con los 7 pasos válidos según el anexo (lo usan las pruebas de esquemas, asistente y ficha). */
export function makeCenter(overrides: Partial<Center> = {}): Center {
  return {
    id: 5,
    nombre_centro: 'Residencia Los Olivos',
    status: 'active',
    direccion: 'Calle Mayor 10',
    ciudad: 'Valencia',
    provincia: 'Valencia',
    zip: '46001',
    pais: 'España',
    tipos_centro: ['residencia'],
    gestion: 'privada',
    titularidad: 'privada',
    plazas_autorizadas: 50,
    media_ocupacion: 45,
    plazas_ocupadas: 40,
    actividad_sanitaria: true,
    deposito_medicamentos: true,
    servicio_farmacia: false,
    tipologia: ['mayores_autonomos'],
    tipologia_especificar: null,
    numero_plantas: 1,
    camas_por_planta: { planta_baja: 20, planta_1: 30 },
    numero_comedores: 1,
    ubicacion_comedores: ['planta_baja'],
    director: { nombre: 'Marta Ruiz', telefono: '960000001', email: 'direccion@olivos.es' },
    supervisor: { nombre: 'Pedro Gil', telefono: '960000002', email: 'supervision@olivos.es' },
    miembros_equipo_profesional: ['medico'],
    cantidad_medicos: 1,
    medicos: [{ nombre: 'Dra. Sanz', telefono: null, email: null }],
    cantidad_enfermeros: null,
    enfermeros: [],
    cantidad_fisioterapeutas: null,
    fisioterapeutas: [],
    cantidad_terapeutas: null,
    terapeutas: [],
    cantidad_trabajadores_sociales: null,
    trabajadores_sociales: [],
    cantidad_dietistas: null,
    dietistas: [],
    cantidad_otros: null,
    otros: [],
    otros_profesionales_descripcion: null,
    miembros_equipo: ['medico', 'farmaceutico'],
    otros_miembros: null,
    periodicidad_reuniones: 'semanal',
    periodicidad_otras: null,
    dias_semana: ['lunes'],
    horario: { lunes: { inicio: '09:00', fin: '14:00' } },
    sistema_informatico_recetas: true,
    recetas_centro_salud: false,
    nombre_centro_salud: null,
    nivel_coordinacion: 'bueno',
    tiene_espacio_farmacia: true,
    ubicacion_farmacia: ['planta_baja'],
    superficie_farmacia: 12,
    acceso_sanitario: true,
    senalizado: false,
    nevera: true,
    estanterias: true,
    armario_estupefacientes: true,
    libro_estupefacientes: true,
    termometro_ambiente: true,
    termometro_nevera: true,
    mesa_preparacion: true,
    ordenador: true,
    carros_medicacion: false,
    custodia: ['farmacia'],
    sistema_distribucion: ['blisters_sellados'],
    otro_almacen: false,
    donde_otro_almacen: null,
    periodicidad_solicitud: 'semanal',
    cada_cuantos_dias: null,
    urgencia_medicacion: true,
    nombre_responsable_pedidos: 'Lucía Martín',
    cargo_responsable_pedidos: 'Enfermera jefe',
    facturacion_prestacion: 'a_los_usuarios',
    solicitud_oficina: 'correo_electronico',
    especificar_solicitud: null,
    entrega_medicamentos: 'diaria',
    cuantos_dias_entrega: null,
    control_medicacion: ['revisa_conforma'],
    especificar_control_medicacion: null,
    almacenamiento: 'paciente_alfabetico',
    descripcion_almacenamiento: null,
    distribucion_descripcion: null,
    distribucion_sistema_correcto: true,
    medicamentos_identificados: true,
    medicacion_prepara: 'semanal',
    dias_especificar: ['lunes'],
    quien_prepara: 'enfermeria',
    revision_medicacion: 'persona_distinta',
    sistemas_liquidas: false,
    admin_realiza: ['enfermeria'],
    registro_admin: true,
    especificar_registro_admin: 'paciente_toma',
    especificar_registro_admin_valor: null,
    info_registro_admin: ['persona', 'fecha'],
    auto_admin: false,
    especificar_auto_admin: null,
    especificar_auto_admin_valor: null,
    destruccion_medicacion: 'devuelve_farmacia',
    procedimiento: 'archiva_documentacion',
    tiempo_meses: null,
    doc_archivo: ['obtencion'],
    consentimiento: false,
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    technicians: [{ id: 3, name: 'Eva Torres', email: 'eva@farmacia.com', removable: true }],
    avatar_url: null,
    latitude: null,
    longitude: null,
    consent_at: null,
    created_at: '2026-10-01T10:00:00Z',
    updated_at: '2026-10-01T10:00:00Z',
    deleted_at: null,
    can: { update: true, delete: true, manage_documents: true, download_report: true },
    ...overrides,
  }
}

export function makeCenterListItem(overrides: Partial<CenterListItem> = {}): CenterListItem {
  return {
    id: 5,
    nombre_centro: 'Residencia Los Olivos',
    ciudad: 'Valencia',
    provincia: 'Valencia',
    status: 'active',
    plazas_autorizadas: 50,
    plazas_ocupadas: 40,
    avatar_url: null,
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    deleted_at: null,
    ...overrides,
  }
}

const list = (...pairs: [string, string][]): OptionItem[] => pairs.map(([value, label]) => ({ value, label }))

const DIAS: [string, string][] = [
  ['lunes', 'Lunes'],
  ['martes', 'Martes'],
  ['miercoles', 'Miércoles'],
  ['jueves', 'Jueves'],
  ['viernes', 'Viernes'],
  ['sabado', 'Sábado'],
  ['domingo', 'Domingo'],
]

/** El catálogo de `GET /centers/options` tal como lo define el anexo. */
export function makeCenterOptions(): CenterOptions {
  return {
    estados_centro: list(['active', 'Activo'], ['pending', 'Pendiente'], ['inactive', 'Inactivo']),
    tipos_centro: list(
      ['residencia', 'Residencia'],
      ['centro_dia', 'Centro de Día'],
      ['centro_sociosanitario', 'Centro Sociosanitario']
    ),
    publica_privada: list(['publica', 'Pública'], ['privada', 'Privada']),
    tipologias: list(
      ['mayores_autonomos', 'Personas mayores autónomas'],
      ['mayores_diversidad_funcional', 'Personas mayores con diversidad funcional'],
      ['dano_cerebral_adquirido', 'Personas con daño cerebral adquirido'],
      ['menores_65_diversidad_funcional', 'Personas menores de 65 con diversidad funcional intelectual o DCA'],
      ['otros', 'Otros']
    ),
    plantas: list(
      ['planta_baja', 'Planta Baja'],
      ...Array.from({ length: 10 }, (_, index): [string, string] => [`planta_${index + 1}`, `Planta ${index + 1}`])
    ),
    profesiones_centro: list(
      ['medico', 'Médico'],
      ['enfermero', 'Enfermero'],
      ['fisioterapeuta', 'Fisioterapeuta'],
      ['terapeuta_ocupacional', 'Terapeuta Ocupacional'],
      ['trabajador_social', 'Trabajador/a Social'],
      ['dietista', 'Dietista'],
      ['otros', 'Otros']
    ),
    miembros_equipo_interdisciplinar: list(
      ['medico', 'Médico'],
      ['farmaceutico', 'Farmacéutico'],
      ['enfermero', 'Enfermero'],
      ['psicologo', 'Psicólogo'],
      ['trabajador_social', 'Trabajador social'],
      ['dietista', 'Dietista'],
      ['auxiliar_enfermeria', 'Auxiliar de enfermería'],
      ['fisioterapeuta', 'Fisioterapeuta'],
      ['otros', 'Otros']
    ),
    periodicidades_reunion: list(
      ['semanal', 'Semanal'],
      ['quincenal', 'Quincenal'],
      ['mensual', 'Mensual'],
      ['otras', 'Otras']
    ),
    dias_laborables: list(...DIAS.slice(0, 5)),
    dias_semana: list(...DIAS),
    niveles_coordinacion: list(['muy_bueno', 'Muy Bueno'], ['bueno', 'Bueno'], ['regular', 'Regular'], ['malo', 'Malo']),
    lugares_custodia: list(
      ['farmacia', 'Farmacia'],
      ['enfermeria', 'Enfermería'],
      ['comedor', 'Comedor'],
      ['en_planta', 'En planta'],
      ['otros', 'Otros']
    ),
    sistemas_distribucion: list(
      ['dosis_unitarias_24h', 'Dosis Unitarias c/24 horas'],
      ['dosis_unitarias_semanal', 'Dosis Unitarias semanal'],
      ['blisters_sellados', 'Blisters de medicación sellados (sistema Venalink)'],
      ['estuches', 'Estuches de medicación'],
      ['bandejas', 'Bandejas de medicación']
    ),
    periodicidades_solicitud: list(
      ['varias_veces_dia', 'Varias veces al día'],
      ['diaria', 'Diaria'],
      ['semanal', 'Semanal'],
      ['cada_cierta_cantidad_dias', 'Cada cierta cantidad de días']
    ),
    facturaciones_prestacion: list(
      ['al_centro', 'Se facturan como tal al centro'],
      ['a_los_usuarios', 'Se facturan como tal a los usuarios']
    ),
    medios_solicitud: list(
      ['telefono', 'Se realiza por teléfono'],
      ['correo_electronico', 'Correo electrónico'],
      ['sistema_informatico', 'Sistema informático'],
      ['otros_medios', 'Otros medios']
    ),
    frecuencias_entrega: list(
      ['varias_veces_dia', 'Varias veces al día'],
      ['diaria', 'Diaria'],
      ['semanal', 'Semanal'],
      ['varios_dias_semana', 'Varios días a la semana']
    ),
    controles_medicacion: list(
      ['revisa_conforma', 'El centro revisa y conforma la medicación recibida'],
      [
        'responsable_asignado',
        'Existe un responsable asignado a la función de revisión y validación de la medicación recibida',
      ],
      ['registra_incidencias', 'Se registran por escrito las incidencias en el proceso de obtención de medicamentos'],
      [
        'sistema_archivo',
        'Existe un sistema de archivo de pedidos emitidos y recibidos con la oficina de farmacia',
      ],
      ['otros_medios', 'Otros medios']
    ),
    criterios_almacenamiento: list(
      ['especialidades_alfabetico', 'Especialidades farmacéuticas, orden alfabético'],
      [
        'paciente_alfabetico',
        'Paciente, por orden alfabético y especialidades farmacéuticas (cajas individuales por paciente)',
      ],
      ['otro', 'Otro']
    ),
    frecuencias_preparacion: list(
      ['varias_veces_dia', 'Varias veces al día'],
      ['diaria', 'Diaria'],
      ['semanal', 'Semanal'],
      ['varias_veces_semana', 'Varias veces a la semana']
    ),
    preparadores_medicacion: list(
      ['enfermeria', 'Enfermería'],
      ['auxiliar_enfermeria', 'Auxiliar de enfermería'],
      ['tecnico_farmacia', 'Técnico en farmacia']
    ),
    revisiones_medicacion: list(
      [
        'persona_distinta',
        'La medicación se revisa previamente a la distribución por una persona distinta a la que la prepara',
      ],
      ['misma_persona', 'La medicación se revisa previamente a la distribución por la misma persona que la prepara'],
      ['no_se_revisa', 'No se revisa la medicación preparada']
    ),
    administradores_medicacion: list(['enfermeria', 'Enfermería'], ['auxiliar_enfermeria', 'Auxiliar de enfermería']),
    tipos_registro_admin: list(
      ['paciente_toma_medicamento', 'El registro es por paciente, toma y medicamento'],
      ['paciente_toma', 'El registro es por paciente y toma'],
      ['general_por_toma', 'El registro es general por toma'],
      ['otros', 'Otros']
    ),
    info_registro_admin: list(
      ['persona', 'Persona que la ha realizado'],
      ['fecha', 'Fecha'],
      ['hora', 'Hora de la administración'],
      ['dosis_no_administradas', 'Dosis no administradas'],
      ['dosis_no_administradas_causa', 'Dosis no administradas especificando causa o razón']
    ),
    tipos_auto_admin: list(
      ['registro', 'Existe un registro de pacientes en esta situación'],
      ['dispositivo', 'La medicación se prepara en algún dispositivo especial de dosis unitarias'],
      ['orden', 'El médico indica en la orden esta situación'],
      ['otro', 'Otro']
    ),
    destinos_caducada: list(
      ['devuelve_farmacia', 'Se devuelve a la oficina de farmacia'],
      ['tira_directamente', 'Se tira directamente'],
      ['procedimientos_destruccion', 'Existen procedimientos para la destrucción de medicamentos caducados'],
      [
        'empresa_especializada',
        'El centro tiene contratada con empresa especializada la recogida de residuos sanitarios y medicación caducada',
      ]
    ),
    procedimientos_archivo: list(
      [
        'no_se_archivan',
        'No se archivan los registros generados en los procedimientos en relación al medicamento',
      ],
      ['archivan_ordenes_meses', 'Se archivan las órdenes médicas durante cierta cantidad de meses'],
      ['archiva_documentacion', 'Se archiva la documentación generada en los procedimientos de:']
    ),
    documentacion_archivo: list(
      ['obtencion', 'Obtención (hojas de pedido, incidencias, ...)'],
      ['almacenamiento', 'Almacenamiento (gestión de stocks)'],
      ['distribucion', 'Distribución (hojas de elaboración de dosis unitarias, hojas de revisión)'],
      ['administracion', 'Administración (hojas de registro de la administración)']
    ),
  }
}
```

En `web/src/features/roles/RoleForm.test.tsx`, añadir `centers_assigned_only: false,` tras `assignable: true,` en las dos definiciones de rol (`pharmacist` y el rol Titular de la prueba «el rol Titular se muestra en solo lectura»). En `web/src/features/roles/RoleEditor.delete.test.tsx`, añadir `centers_assigned_only: false,` tras `assignable: true,` en `role`.

- [ ] **Paso 7: Textos**

En `web/src/i18n/es.ts`:

1. En `validation`, añadir tras `max`:

```ts
    min: (n: number) => `Mínimo ${n} caracteres.`,
    between: (min: number, max: number) => `Introduce un número entero entre ${min} y ${max}.`,
    chooseAtLeastOne: 'Elige al menos una opción.',
    hour: 'Introduce una hora válida (HH:MM).',
    hourOrder: 'La hora de fin debe ser posterior a la de inicio.',
```

2. En `nav`, añadir tras `pharmacies: 'Farmacias',`: `centers: 'Centros',`.
3. En `plan`, añadir tras `usersReached`: `centersReached: 'Has alcanzado el máximo de centros activos de tu plan.',`.
4. En `pharmacies.tabs`, sustituir la línea por: `tabs: { summary: 'Resumen', users: 'Usuarios', centers: 'Centros', documents: 'Documentos' },`.
5. En `users.fields`, añadir tras `pharmacies: 'Farmacias',`: `centers: 'Centros asignados',`; y en `users`, tras `pharmacyRequired`: `centersHelp: 'Con su rol solo verá estos centros, y solo si los atiende alguna de sus farmacias.',`.
6. Añadir antes de `account:` el bloque `centers` completo (las etiquetas de los campos son las del anexo; las de las opciones vienen de la API):

```ts
  centers: {
    title: 'Centros',
    detailTitle: 'Centro',
    new: 'Nuevo centro',
    edit: 'Editar centro',
    editTitle: (name: string) => `Editar ${name}`,
    columns: { center: 'Centro', pharmacies: 'Farmacias', places: 'Plazas' },
    filterPharmacy: 'Farmacia',
    showTrashed: 'Ver eliminados',
    restore: 'Restaurar',
    restoreAria: (name: string) => `Restaurar ${name}`,
    restored: (name: string) => `${name} vuelve a estar en la lista de centros.`,
    restoreTitle: 'Elige las farmacias del centro',
    created: 'Centro creado.',
    stepSaved: 'Paso guardado.',
    deleted: 'Centro eliminado. Se puede restaurar desde «Ver eliminados».',
    deleteTitle: 'Eliminar centro',
    deleteConfirm: (name: string) =>
      `Se eliminará ${name}. Quien tenga permiso para eliminar centros podrá restaurarlo desde «Ver eliminados». ¿Continuar?`,
    occupancy: (occupied: string, authorized: string) => `Ocupación: ${occupied} de ${authorized} plazas`,
    downloadReport: 'Descargar informe',
    reportError: 'No se ha podido descargar el informe. Inténtalo de nuevo.',
    steps: [
      'Datos del centro',
      'Tipología',
      'Camas y comedores',
      'Equipo',
      'Atención médica',
      'Farmacia',
      'Procedimientos',
    ],
    stepTitles: [
      '1. Datos del Centro',
      '2. Tipología',
      '3. Camas y Comedores',
      '4. Recursos Humanos y Equipo Interdisciplinar',
      '5. Atención Médica y Prestación Farmacéutica',
      '6. Recursos disponibles para el servicio de atención farmacéutica',
      '7. Procedimientos relacionados con los medicamentos y el material sanitario',
    ],
    next: 'Continuar',
    back: 'Atrás',
    create: 'Crear centro',
    saveStep: 'Guardar paso',
    backToDetail: 'Volver a la ficha',
    editStepAria: (title: string) => `Editar ${title}`,
    draftFound: 'Tienes un centro a medio crear en esta pestaña.',
    draftRestore: 'Recuperarlo',
    draftDiscard: 'Empezar de cero',
    unsavedConfirm: 'Hay cambios sin guardar. ¿Salir de todos modos?',
    unsavedStep: 'Hay cambios sin guardar en este paso. ¿Descartarlos y cambiar de paso?',
    limitStartsPending:
      'Por eso el centro empieza como «Pendiente», que no ocupa plaza. Podrás activarlo cuando tengas plazas libres.',
    foreignPharmacy: 'no la gestionas',
    tabs: { summary: 'Resumen', pharmacies: 'Farmacias', technicians: 'Técnicos', documents: 'Documentos' },
    noPharmacies: 'Ninguna de las farmacias de este centro es visible para ti.',
    editPharmacies: 'Cambiar farmacias',
    technicians: {
      empty: 'Este centro no tiene técnicos asignados.',
      assign: 'Asignar técnicos',
      dialogTitle: 'Técnicos del centro',
      help: 'Aparecen los usuarios activos cuyo rol está limitado a los centros asignados.',
      none: 'No hay usuarios con un rol limitado a los centros asignados.',
      saved: 'Técnicos guardados.',
      notRemovable: 'No puedes quitarlo: tiene permisos que tú no tienes.',
    },
    photo: {
      alt: (name: string) => `Foto de ${name}`,
      change: 'Cambiar foto',
      remove: 'Quitar foto',
      invalid: 'La foto debe ser una imagen JPG, PNG o WEBP de 2 MB como máximo.',
      saved: 'Foto actualizada.',
      removed: 'Foto eliminada.',
    },
    location: {
      title: 'Ubicación',
      none: 'Este centro todavía no tiene ubicación.',
      add: 'Añadir ubicación',
      change: 'Cambiar ubicación',
      remove: 'Quitar',
      save: 'Guardar ubicación',
      searchLabel: 'Dirección a buscar',
      search: 'Buscar dirección',
      results: 'Resultados de la búsqueda',
      noResults: 'No se ha encontrado esa dirección. Coloca el punto en el mapa.',
      editHelp: 'Haz clic en el mapa o arrastra el marcador para ajustar el punto.',
      mapLabel: 'Mapa con la ubicación del centro',
      coordinates: (lat: number, lng: number) => `Coordenadas: ${lat.toFixed(6)}, ${lng.toFixed(6)}`,
      saved: 'Ubicación guardada.',
      removed: 'Ubicación eliminada.',
    },
    sections: {
      autorizaciones: 'Autorizaciones Sanitarias',
      figuraProfesional: 'Figura profesional',
      espacios: 'Espacios',
      equipamiento: 'Equipamiento',
      almacen: 'Almacén de medicamentos:',
      obtencion: '7.1 Obtención',
      distribucion: '7.2 Distribución',
      administracion: '7.3 Administración',
      destruccion: '7.4 Destrucción',
      archivo: '7.5 Archivo',
    },
    help: {
      actividad_sanitaria:
        'El centro dispone de autorización sanitaria para la actividad (médica, enfermería y rehabilitación) concedida por la administración sanitaria autonómica',
      solo_planta_baja: 'Marca esta opción si el centro solo tiene planta baja (sin plantas adicionales)',
      numero_plantas: 'Indica cuántas plantas hay además de la planta baja',
      tipologia_especificar: 'Especifique otra tipología',
    },
    professions: {
      medico: { plural: 'médicos', singular: 'Médico' },
      enfermero: { plural: 'enfermeros', singular: 'Enfermero' },
      fisioterapeuta: { plural: 'fisioterapeutas', singular: 'Fisioterapeuta' },
      terapeuta_ocupacional: { plural: 'terapeutas ocupacionales', singular: 'Terapeuta Ocupacional' },
      trabajador_social: { plural: 'trabajadores sociales', singular: 'Trabajador/a Social' },
      dietista: { plural: 'dietistas', singular: 'Dietista' },
      otros: { plural: 'otros profesionales', singular: 'Otro' },
    },
    fields: {
      nombre_centro: 'Nombre de Centro',
      status: 'Estado',
      direccion: 'Dirección',
      ciudad: 'Ciudad',
      provincia: 'Provincia',
      zip: 'Código Postal',
      pais: 'País',
      tipos_centro: 'Tipo de Centro',
      gestion: 'Gestión',
      titularidad: 'Titularidad',
      plazas_autorizadas: 'Nº Plazas autorizadas',
      media_ocupacion: 'Media de ocupación',
      plazas_ocupadas: 'Plazas ocupadas actualmente',
      actividad_sanitaria: 'Actividad Sanitaria',
      deposito_medicamentos: 'Depósito de Medicamentos',
      servicio_farmacia: 'Servicio de Farmacia',
      tipologia: 'Tipología del centro:',
      tipologia_especificar: 'Especificar',
      solo_planta_baja: 'Solo planta baja',
      numero_plantas: 'Nº de plantas sobre planta baja',
      camas: (planta: string) => `Nº camas en ${planta}`,
      camasGroup: 'Camas por planta',
      numero_comedores: 'Nº de comedores',
      ubicacion_comedores: 'Ubicación de los comedores:',
      director: {
        title: 'Director',
        nombre: 'Nombre y apellidos Director',
        telefono: 'Teléfono',
        email: 'Email',
      },
      supervisor: {
        title: 'Supervisor/Coordinador',
        nombre: 'Nombre y apellidos Supervisor/Coordinador',
        telefono: 'Teléfono',
        email: 'Email',
      },
      contactSummary: (field: string, who: string) => `${field} (${who})`,
      miembros_equipo_profesional: 'Profesionales del centro',
      cantidad: (plural: string) => `Cantidad de ${plural}`,
      row: (singular: string, n: number, part: string) => `${singular} ${n} - ${part}`,
      rowSummary: (singular: string, n: number) => `${singular} ${n}`,
      rowParts: { nombre: 'Nombre', telefono: 'Teléfono', email: 'Email' },
      otros_profesionales_descripcion: 'Especificar otros profesionales',
      miembros_equipo: 'Miembros de equipo interdisciplinar:',
      otros_miembros: 'Especificar otros miembros',
      periodicidad_reuniones: 'Periodicidad de las reuniones:',
      periodicidad_otras: 'Especificar periodicidad',
      dias_semana: 'Día de la semana',
      horario: 'Horario del Médico',
      horarioDia: (dia: string) => `Horario ${dia}`,
      inicio: (dia: string) => `Inicio ${dia}`,
      fin: (dia: string) => `Fin ${dia}`,
      sistema_informatico_recetas: '¿El centro dispone de un sistema informático para emisión de recetas?',
      recetas_centro_salud: '¿Las recetas se generan por parte de los médicos del centro de salud?',
      nombre_centro_salud: 'Nombre del centro de salud',
      nivel_coordinacion:
        'El nivel de coordinación de la prestación farmacéutica (obtención de recetas) con el centro de salud es:',
      pharmacy_ids: 'Farmacias que atienden al centro',
      tiene_espacio_farmacia: 'El centro dispone de un espacio específico para farmacia',
      ubicacion_farmacia: 'Ubicación (planta)',
      superficie_farmacia: 'Superficie aproximada m²',
      acceso_sanitario: '¿El acceso está limitado al personal sanitario?',
      senalizado: '¿Está señalizado?',
      nevera: 'Nevera',
      estanterias: 'Estanterías suficientes para la medicación',
      armario_estupefacientes: 'Armario con seguridad para estupefacientes',
      libro_estupefacientes: 'Libro de contabilidad de estupefacientes',
      termometro_ambiente: 'Termómetro de temperatura ambiente',
      termometro_nevera: 'Termómetro de máximos y mínimos nevera',
      mesa_preparacion: 'Mesa para preparación de medicación',
      ordenador: 'Ordenador',
      carros_medicacion: 'Carros de medicación',
      custodia: '¿Dónde se custodian?',
      sistema_distribucion: 'Sistema de distribución de medicamentos',
      otro_almacen: '¿Existe otro espacio destinado para el almacén de medicación y productos sanitarios?',
      donde_otro_almacen: '¿Dónde?',
      periodicidad_solicitud: 'La solicitud de medicamentos a la oficina de farmacia se realiza con periodicidad:',
      cada_cuantos_dias: '¿Cada cuántos días?',
      urgencia_medicacion: '¿La oficina de farmacia atiende la medicación de urgencia?',
      nombre_responsable_pedidos: 'Nombre completo de la persona responsable de la recepción de pedidos',
      cargo_responsable_pedidos: 'Cargo',
      facturacion_prestacion: 'Los medicamentos y material no incluidos en la prestación:',
      solicitud_oficina: 'La solicitud a la oficina de farmacia:',
      especificar_solicitud: 'Especificar otros medios',
      entrega_medicamentos: 'La entrega de medicamentos en el centro se realiza:',
      cuantos_dias_entrega: '¿Cuántos días?',
      control_medicacion: 'Control de la medicación:',
      especificar_control_medicacion: 'Especificar otros medios de control',
      almacenamiento: 'El almacenamiento se realiza en base a:',
      descripcion_almacenamiento: 'Describir',
      distribucion_descripcion:
        'Describir brevemente el procedimiento de distribución actual de la medicación del centro',
      distribucion_sistema_correcto:
        'El sistema de distribución utilizado permite una correcta identificación de los medicamentos',
      medicamentos_identificados: 'Los medicamentos están identificados con el nombre de cada residente',
      medicacion_prepara: 'La medicación se prepara:',
      dias_especificar: 'Especificar días',
      quien_prepara: 'La medicación la prepara:',
      revision_medicacion: 'Revisión de la medicación:',
      sistemas_liquidas: '¿Existen sistemas de distribución en dosis unitarias para formas orales líquidas?',
      admin_realiza: 'La administración de medicamentos la realiza:',
      registro_admin: '¿Existe un registro de la administración del tratamiento farmacológico?',
      especificar_registro_admin: 'Especificar tipo de registro',
      especificar_registro_admin_valor: 'Especificar otros',
      info_registro_admin: 'La información contenida en el registro de la administración es:',
      auto_admin: '¿Existen pacientes responsables de la autoadministración de medicamentos?',
      especificar_auto_admin: 'Especificar',
      especificar_auto_admin_valor: 'Especificar otro',
      destruccion_medicacion: 'La medicación caducada:',
      procedimiento: 'Procedimiento:',
      tiempo_meses: 'Especificar el tiempo en meses',
      doc_archivo: 'Especificar cómo se archiva la documentación generada',
      consentimiento: 'Estoy de acuerdo con la política de privacidad.',
      privacyLink: 'Leer la política de privacidad',
    },
    validation: {
      pharmacyRequired: 'Elige al menos una farmacia.',
      invalidPlant: 'Elige solo plantas que existan en el centro.',
      rowsMismatch: 'El número de filas no coincide con la cantidad.',
      consentRequired: 'Debes aceptar la política de privacidad para enviar la ficha.',
      statusLimit: 'No te quedan plazas de centros activos: elige «Pendiente» o «Inactivo».',
    },
  },
```

(La etiqueta de `especificar_control_medicacion` del anexo es «Especificar otros medios», igual que la de `especificar_solicitud` en el mismo paso; se le añade «de control» para que los dos campos tengan nombres accesibles distintos.)

- [ ] **Paso 8: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers src/features/roles && pnpm typecheck`
Resultado esperado: PASS y sin errores de tipos.

- [ ] **Paso 9: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): tipos, opciones y textos de los centros; dependencias del mapa

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: API de centros, descarga de archivos y límite de centros del plan

**Archivos:**
- Crear:
  - `web/src/features/centers/api.ts`
  - `web/src/features/files/download.ts`
- Modificar:
  - `web/src/features/billing/limits.ts` (`centerLimitReached`)
  - `web/src/features/billing/PlanLimitNotice.tsx` (recurso `centers`)
- Test:
  - `web/src/features/centers/api.test.tsx`, `web/src/features/files/download.test.ts`
  - `web/src/features/billing/limits.test.ts`, `web/src/features/billing/PlanLimitNotice.test.tsx` (ampliar)

**Interfaces:**
- Consume: `useApi()`, `toListQuery`, `ListParams`, tipos de la tarea 1; la raíz `['users']` de `userKeys` (`features/users/api.ts`), escrita como literal para no crear un ciclo de imports (`users/api.ts` importa `centerKeys` en la tarea 13).
- Produce:
  - `type CenterFilters = { status: string; pharmacy: string; trashed: '' | 'only' }`, `type CenterListParams = ListParams<CenterFilters>`.
  - `centerKeys = { all, lists, list(params), pharmacyList(pharmacyId, params), choices, detail(id), options, technicianCandidates }` (todas las de listados cuelgan de `lists`).
  - Consultas: `useCenters(params)`, `usePharmacyCenters(pharmacyId, params)`, `useCenterChoices(enabled) → {id, nombre_centro}[]`, `useCenter(id, enabled?)`, `useCenterOptions()` (`staleTime: Infinity`), `useTechnicianCandidates(enabled) → TenantUser[]`.
  - Mutaciones (`mutateAsync`; crear, borrar, restaurar y el paso 1 llaman a `useSession().update()` para refrescar `billing.usage.centers`): `useCreateCenter()(payload) → Center`, `useUpdateCenterStep(id)({step, payload}) → Center`, `useDeleteCenter(id)()`, `useRestoreCenter()({id, pharmacyIds?}) → Center`, `useUpdateCenterLocation(id)({latitude, longitude}) → Center`, `useUploadCenterAvatar(id)(file) → Center`, `useDeleteCenterAvatar(id)() → void` (204; vuelve a pedir la ficha), `useUpdateCenterTechnicians(id)(userIds) → Center` (además descarta las consultas de usuarios sin montar e invalida las demás: `GET /users/{id}` trae `centers` y el formulario de edición se rellena con la caché), `useGeocode()(q) → GeocodeResult[]`, `useDownloadCenterReport(id)() → {blob, filename}`.
  - `filenameFrom(header, fallback)` y `saveBlob(blob, filename)` en `features/files/download.ts`.
  - `centerLimitReached(account)` (`billing.usage.centers >= billing.limits.centers`); `PlanLimitResource` admite `'centers'`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/files/download.test.ts`:

```ts
import { filenameFrom, saveBlob } from './download'

describe('filenameFrom', () => {
  it('lee filename y filename* de Content-Disposition', () => {
    expect(filenameFrom('attachment; filename="informe-centro-olivos-2026-10-09.pdf"', 'x.pdf')).toBe(
      'informe-centro-olivos-2026-10-09.pdf'
    )
    expect(filenameFrom("attachment; filename*=UTF-8''informe%20%C3%A1.pdf", 'x.pdf')).toBe('informe á.pdf')
    expect(filenameFrom('attachment; filename=informe.pdf', 'x.pdf')).toBe('informe.pdf')
  })

  it('sin cabecera (CORS no la expone) usa el nombre de reserva', () => {
    expect(filenameFrom(undefined, 'informe-centro-5.pdf')).toBe('informe-centro-5.pdf')
    expect(filenameFrom('attachment', 'informe-centro-5.pdf')).toBe('informe-centro-5.pdf')
  })
})

describe('saveBlob', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    URL.createObjectURL = vi.fn(() => 'blob:informe')
    URL.revokeObjectURL = vi.fn()
  })
  afterEach(() => vi.useRealTimers())

  it('descarga el blob con su nombre y libera la URL después', () => {
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined)

    saveBlob(new Blob(['%PDF']), 'informe.pdf')

    const link = click.mock.contexts[0] as HTMLAnchorElement
    expect(link.download).toBe('informe.pdf')
    expect(link.href).toBe('blob:informe')
    expect(document.querySelector('a[download]')).toBeNull()
    expect(URL.revokeObjectURL).not.toHaveBeenCalled()

    vi.runAllTimers()
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:informe')
    click.mockRestore()
  })
})
```

`web/src/features/centers/api.test.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeCenter } from '@/test/fixtures'

import {
  centerKeys,
  useCenters,
  useCreateCenter,
  useDeleteCenter,
  useDownloadCenterReport,
  useGeocode,
  useRestoreCenter,
  useTechnicianCandidates,
  useUpdateCenterStep,
  useUpdateCenterTechnicians,
} from './api'

const get = vi.fn()
const post = vi.fn()
const put = vi.fn()

const del = vi.fn()
const update = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, post, put, delete: del }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: null, update }) }))

const page = (total: number) => ({ data: [], meta: { current_page: 1, per_page: 1, total, last_page: 1 } })

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('API de centros', () => {
  beforeEach(() => vi.clearAllMocks())

  it('el listado envía búsqueda, orden y filtros (también la papelera)', async () => {
    get.mockResolvedValue({ data: page(0) })
    const { wrapper } = setup()

    const { result } = renderHook(
      () =>
        useCenters({
          page: 2,
          perPage: 25,
          search: 'olivos',
          sort: 'nombre_centro',
          filters: { status: 'active', pharmacy: '', trashed: 'only' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledWith('/centers', {
      params: {
        page: 2,
        per_page: 25,
        search: 'olivos',
        sort: 'nombre_centro',
        'filter[status]': 'active',
        'filter[pharmacy]': undefined,
        'filter[trashed]': 'only',
      },
    })
  })

  it('guardar un paso usa PUT /steps/{n} y actualiza la ficha en caché', async () => {
    const center = makeCenter({ tipologia: ['otros'], tipologia_especificar: 'Salud mental' })
    put.mockResolvedValue({ data: { data: center } })
    const { client, wrapper } = setup()

    const { result } = renderHook(() => useUpdateCenterStep(5), { wrapper })
    await act(() =>
      result.current.mutateAsync({
        step: 2,
        payload: { tipologia: ['otros'], tipologia_especificar: 'Salud mental' },
      })
    )

    expect(put).toHaveBeenCalledWith('/centers/5/steps/2', {
      tipologia: ['otros'],
      tipologia_especificar: 'Salud mental',
    })
    expect(client.getQueryData(centerKeys.detail(5))).toEqual(center)
    // Solo el paso 1 (estado) refresca el uso del plan de la sesión.
    expect(update).not.toHaveBeenCalled()

    await act(() => result.current.mutateAsync({ step: 1, payload: { status: 'inactive' } }))
    expect(update).toHaveBeenCalledTimes(1)
  })

  it('crear y borrar un centro refrescan la sesión (billing.usage.centers)', async () => {
    post.mockResolvedValue({ data: { data: makeCenter() } })
    del.mockResolvedValue({})
    const { wrapper } = setup()

    const { result: created } = renderHook(() => useCreateCenter(), { wrapper })
    await act(() => created.current.mutateAsync({ nombre_centro: 'Residencia Sol' }))
    expect(update).toHaveBeenCalledTimes(1)

    const { result: deleted } = renderHook(() => useDeleteCenter(5), { wrapper })
    await act(() => deleted.current.mutateAsync())
    expect(del).toHaveBeenCalledWith('/centers/5')
    expect(update).toHaveBeenCalledTimes(2)
  })

  it('restaurar envía las farmacias solo cuando se eligen', async () => {
    post.mockResolvedValue({ data: { data: makeCenter() } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useRestoreCenter(), { wrapper })
    await act(() => result.current.mutateAsync({ id: 5 }))
    await act(() => result.current.mutateAsync({ id: 5, pharmacyIds: [10, 11] }))

    expect(post).toHaveBeenNthCalledWith(1, '/centers/5/restore', {})
    expect(post).toHaveBeenNthCalledWith(2, '/centers/5/restore', { pharmacy_ids: [10, 11] })
    expect(update).toHaveBeenCalledTimes(2)
  })

  it('el informe se pide como blob y toma el nombre de la cabecera o uno de reserva', async () => {
    const blob = new Blob(['%PDF'])
    get.mockResolvedValueOnce({
      data: blob,
      headers: { 'content-disposition': 'attachment; filename="informe-centro-olivos-2026-10-09.pdf"' },
    })
    get.mockResolvedValueOnce({ data: blob, headers: {} })
    const { wrapper } = setup()

    const { result } = renderHook(() => useDownloadCenterReport(5), { wrapper })
    const first = await act(() => result.current.mutateAsync())
    const second = await act(() => result.current.mutateAsync())

    expect(get).toHaveBeenCalledWith('/centers/5/report', { responseType: 'blob', timeout: 60_000 })
    expect(first).toEqual({ blob, filename: 'informe-centro-olivos-2026-10-09.pdf' })
    expect(second.filename).toBe('informe-centro-5.pdf')
  })

  it('los candidatos a técnico son los usuarios activos con rol limitado a centros asignados', async () => {
    get.mockResolvedValue({ data: page(0) })
    const { wrapper } = setup()

    const { result } = renderHook(() => useTechnicianCandidates(true), { wrapper })
    await waitFor(() => expect(result.current.isSuccess).toBe(true))

    expect(get).toHaveBeenCalledWith('/users', {
      params: { per_page: 100, sort: 'name', 'filter[active]': 'true', 'filter[centers_assigned_only]': 'true' },
    })
  })

  it('guardar técnicos descarta las fichas de usuario en caché (sus centros asignados cambian)', async () => {
    put.mockResolvedValue({ data: { data: makeCenter() } })
    const { client, wrapper } = setup()
    client.setQueryData(['users', 'detail', 3], { id: 3 })

    const { result } = renderHook(() => useUpdateCenterTechnicians(5), { wrapper })
    await act(() => result.current.mutateAsync([3]))

    expect(put).toHaveBeenCalledWith('/centers/5/technicians', { user_ids: [3] })
    expect(client.getQueryData(['users', 'detail', 3])).toBeUndefined()
  })

  it('el geocodificado pasa por la API', async () => {
    const results = [{ label: 'Calle Mayor 10, Valencia', latitude: 39.47, longitude: -0.376 }]
    get.mockResolvedValue({ data: { data: results } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useGeocode(), { wrapper })
    const found = await act(() => result.current.mutateAsync('Calle Mayor 10'))

    expect(get).toHaveBeenCalledWith('/geocode', { params: { q: 'Calle Mayor 10' } })
    expect(found).toEqual(results)
  })
})
```

En `web/src/features/billing/limits.test.ts`, sustituir la línea `import { pharmacyLimitReached } from './limits'` por `import { centerLimitReached, pharmacyLimitReached } from './limits'` y añadir al final:

```ts
describe('centerLimitReached', () => {
  const withActive = (centers: number) =>
    makeAccount({
      permissions: ['centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 3, users: 5 },
        usage: { pharmacies: 1, centers, users: 1 },
      },
    })

  it('compara los centros activos del cliente (uso de la sesión) con el límite, sin mirar la visibilidad', () => {
    expect(centerLimitReached(withActive(2))).toBe(false)
    expect(centerLimitReached(withActive(3))).toBe(true)
    expect(centerLimitReached(withActive(4))).toBe(true)
  })

  it('sin facturación en la sesión deja decidir a la API', () => {
    expect(centerLimitReached(makeAccount({ billing: null }))).toBe(false)
    expect(centerLimitReached(undefined)).toBe(false)
  })
})
```

En `web/src/features/billing/PlanLimitNotice.test.tsx`, añadir dentro del `describe`:

```tsx
  it('tiene texto propio para los centros', () => {
    account = makeAccount({ permissions: ['billing.manage'] })
    render(<PlanLimitNotice resource="centers" />)

    expect(screen.getByRole('alert')).toHaveTextContent(es.plan.centersReached)
  })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/api.test.tsx src/features/files/download.test.ts src/features/billing`
Resultado esperado: FAIL (no existen `./api`, `./download` ni `centerLimitReached`).

- [ ] **Paso 3: Implementar**

`web/src/features/files/download.ts`:

```ts
/**
 * Nombre de archivo de `Content-Disposition` (`filename*=UTF-8''…` o `filename=…`). Si la cabecera no llega
 * (CORS no la expone) o no trae nombre, `fallback`.
 */
export function filenameFrom(header: unknown, fallback: string): string {
  if (typeof header !== 'string') return fallback

  const encoded = /filename\*\s*=\s*UTF-8''([^;]+)/i.exec(header)?.[1]

  if (encoded) {
    try {
      return decodeURIComponent(encoded.trim())
    } catch {
      // Codificación rota: se prueba con `filename=`.
    }
  }

  const plain = /filename\s*=\s*"?([^";]+)"?/i.exec(header)?.[1]?.trim()

  return plain || fallback
}

/** Guarda un blob ya descargado (p. ej. un PDF pedido con el token de la sesión) con su nombre. */
export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  // Se libera después de que el navegador haya empezado la descarga.
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
```

`web/src/features/centers/api.ts`:

```ts
'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSession } from 'next-auth/react'

import { filenameFrom } from '@/features/files/download'
import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  Center,
  CenterListItem,
  CenterOptions,
  CenterStepPayload,
  GeocodeResult,
  Paginated,
  TenantUser,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export type CenterFilters = { status: string; pharmacy: string; trashed: '' | 'only' }
export type CenterListParams = ListParams<CenterFilters>
export type CenterChoice = { id: number; nombre_centro: string }
export type CenterLocation = { latitude: number | null; longitude: number | null }

export const centerKeys = {
  all: ['centers'] as const,
  lists: ['centers', 'list'] as const,
  list: (params: CenterListParams) => [...centerKeys.lists, params] as const,
  pharmacyList: (pharmacyId: number, params: ListParams) =>
    [...centerKeys.lists, 'pharmacy', pharmacyId, params] as const,
  choices: ['centers', 'list', 'choices'] as const,
  detail: (id: number) => ['centers', 'detail', id] as const,
  options: ['centers', 'options'] as const,
  technicianCandidates: ['centers', 'technician-candidates'] as const,
}

export function useCenters(params: CenterListParams) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.list(params),
    queryFn: async () => (await api.get<Paginated<CenterListItem>>('/centers', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/** Pestaña «Centros» de la ficha de farmacia. */
export function usePharmacyCenters(pharmacyId: number, params: ListParams) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.pharmacyList(pharmacyId, params),
    queryFn: async () =>
      (
        await api.get<Paginated<CenterListItem>>(`/pharmacies/${pharmacyId}/centers`, {
          params: toListQuery(params),
        })
      ).data,
    placeholderData: keepPreviousData,
  })
}

/** Centros para elegir (campo «Centros asignados» del usuario): los 100 primeros por nombre. */
export function useCenterChoices(enabled: boolean) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.choices,
    queryFn: async (): Promise<CenterChoice[]> =>
      (
        await api.get<Paginated<CenterListItem>>('/centers', { params: { per_page: 100, sort: 'nombre_centro' } })
      ).data.data.map(center => ({ id: center.id, nombre_centro: center.nombre_centro })),
    enabled,
  })
}

/** `enabled` se desactiva al borrar la ficha para que no se vuelva a pedir un centro que ya no existe. */
export function useCenter(id: number, enabled = true) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Center }>(`/centers/${id}`)).data.data,
    enabled,
  })
}

/** Catálogo de opciones del anexo: no cambia mientras dura la sesión. */
export function useCenterOptions() {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.options,
    queryFn: async () => (await api.get<{ data: CenterOptions }>('/centers/options')).data.data,
    staleTime: Infinity,
  })
}

/** Usuarios activos y visibles cuyo rol tiene `centers.view_assigned_only` (los técnicos que se pueden asignar). */
export function useTechnicianCandidates(enabled: boolean) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.technicianCandidates,
    queryFn: async () =>
      (
        await api.get<Paginated<TenantUser>>('/users', {
          params: { per_page: 100, sort: 'name', 'filter[active]': 'true', 'filter[centers_assigned_only]': 'true' },
        })
      ).data.data,
    enabled,
  })
}

/**
 * Crear, borrar, restaurar o cambiar el estado (paso 1) de un centro puede cambiar `billing.usage.centers` de la
 * sesión: se refresca con `useSession().update()` para que `centerLimitReached` no quede desfasado.
 */
export function useCreateCenter() {
  const api = useApi()
  const queryClient = useQueryClient()
  const { update } = useSession()

  return useMutation({
    mutationFn: async (payload: CenterStepPayload) =>
      (await api.post<{ data: Center }>('/centers', payload)).data.data,
    onSuccess: () => {
      void update()
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
    },
  })
}

/** Actualiza la ficha en caché con la respuesta y marca los listados como desfasados. */
function useCenterMutation<V>(id: number, request: (variables: V) => Promise<Center>, after?: (variables: V) => void) {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: request,
    onSuccess: (center, variables) => {
      queryClient.setQueryData(centerKeys.detail(id), center)
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
      after?.(variables)
    },
  })
}

export function useUpdateCenterStep(id: number) {
  const api = useApi()
  const { update } = useSession()

  return useCenterMutation(
    id,
    async ({ step, payload }: { step: number; payload: CenterStepPayload }) =>
      (await api.put<{ data: Center }>(`/centers/${id}/steps/${step}`, payload)).data.data,
    // El paso 1 lleva el estado: activar o desactivar cambia el uso del plan.
    ({ step }) => {
      if (step === 1) void update()
    }
  )
}

export function useUpdateCenterLocation(id: number) {
  const api = useApi()

  return useCenterMutation(
    id,
    async (location: CenterLocation) =>
      (await api.put<{ data: Center }>(`/centers/${id}/location`, location)).data.data
  )
}

export function useUploadCenterAvatar(id: number) {
  const api = useApi()

  return useCenterMutation(id, async (file: File) => {
    const body = new FormData()
    body.append('avatar', file)

    return (await api.post<{ data: Center }>(`/centers/${id}/avatar`, body, { timeout: 60_000 })).data.data
  })
}

/** `DELETE /centers/{id}/avatar` responde 204 sin cuerpo: se vuelve a pedir la ficha. */
export function useDeleteCenterAvatar(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/centers/${id}/avatar`)
    },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: centerKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
    },
  })
}

/** Raíz de `userKeys` (`features/users/api.ts`): literal para no importar `users/api`, que importa `centerKeys`. */
const USERS_KEY = ['users'] as const

/**
 * Los centros asignados también se guardan desde el usuario (`center_ids` sustituye la lista). Se descartan las
 * consultas de usuarios sin montar (el formulario de edición se rellena con la caché y reenviaría centros desfasados)
 * y se invalidan las demás.
 */
export function useUpdateCenterTechnicians(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useCenterMutation(
    id,
    async (userIds: number[]) =>
      (await api.put<{ data: Center }>(`/centers/${id}/technicians`, { user_ids: userIds })).data.data,
    () => {
      queryClient.removeQueries({ queryKey: USERS_KEY, type: 'inactive' })
      void queryClient.invalidateQueries({ queryKey: USERS_KEY })
    }
  )
}

export function useDeleteCenter(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()
  const { update } = useSession()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/centers/${id}`)
    },
    onSuccess: () => {
      void update()
      // No se elimina la query de la ficha: seguiría montada y volvería a pedir un centro que ya no existe.
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
    },
  })
}

export function useRestoreCenter() {
  const api = useApi()
  const queryClient = useQueryClient()
  const { update } = useSession()

  return useMutation({
    mutationFn: async ({ id, pharmacyIds }: { id: number; pharmacyIds?: number[] }) =>
      (
        await api.post<{ data: Center }>(
          `/centers/${id}/restore`,
          pharmacyIds ? { pharmacy_ids: pharmacyIds } : {}
        )
      ).data.data,
    onSuccess: center => {
      void update()
      queryClient.setQueryData(centerKeys.detail(center.id), center)
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
    },
  })
}

export function useGeocode() {
  const api = useApi()

  return useMutation({
    mutationFn: async (q: string) =>
      (await api.get<{ data: GeocodeResult[] }>('/geocode', { params: { q } })).data.data,
  })
}

/** El PDF se pide con el token de la sesión (no hay URL firmada): llega como blob. */
export function useDownloadCenterReport(id: number) {
  const api = useApi()

  return useMutation({
    mutationFn: async () => {
      const response = await api.get<Blob>(`/centers/${id}/report`, { responseType: 'blob', timeout: 60_000 })

      return {
        blob: response.data,
        filename: filenameFrom(response.headers['content-disposition'], `informe-centro-${id}.pdf`),
      }
    },
  })
}
```

En `web/src/features/billing/limits.ts`, añadir al final:

```ts
/**
 * Solo cuentan los centros activos (spec del hito 4, §2). La sesión trae el uso real del plan
 * (`billing.usage.centers`, de todo el cliente), así que no depende de qué centros ve quien pide. La sesión se
 * refresca cada 5 minutos: si el dato está desfasado, decide la API con un 422 `PLAN_LIMIT_REACHED`.
 */
export function centerLimitReached(account: SessionData | undefined): boolean {
  if (!account?.billing) return false

  return account.billing.usage.centers >= account.billing.limits.centers
}
```

En `web/src/features/billing/PlanLimitNotice.tsx`, sustituir el tipo y el mapa por:

```ts
export type PlanLimitResource = 'pharmacies' | 'centers' | 'users'

const REACHED: Record<PlanLimitResource, string> = {
  pharmacies: es.plan.pharmaciesReached,
  centers: es.plan.centersReached,
  users: es.plan.usersReached,
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers src/features/files src/features/billing && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): API de centros, descarga de blobs y límite de centros activos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: Formulario del centro y esquemas de los pasos 1 a 3

**Archivos:**
- Crear:
  - `web/src/features/centers/schemas/fields.ts`
  - `web/src/features/centers/schemas/form.ts`
  - `web/src/features/centers/schemas/visibility.ts`
  - `web/src/features/centers/schemas/step1.ts`, `step2.ts`, `step3.ts`
- Test:
  - `web/src/features/centers/schemas/form.test.ts`
  - `web/src/features/centers/schemas/steps13.test.ts`

**Interfaces:**
- Consume: `options.ts` (tarea 1); `requiredString`, `optionalString`, `requiredEmail`, `optionalEmail`, `emptyToNull` de `lib/forms/fields.ts`.
- Produce:
  - `CENTER_STEPS`, `type CenterStep = 1 | … | 7`, `type CenterFormMode = 'internal' | 'public'`, `parseStep(value)`.
  - `type CenterForm`: los valores del formulario (texto y números como `string`, sí/no como `boolean | null`, opciones como slug o `string[]`, `solo_planta_baja`, `camas_por_planta: Record<planta, string>`, `horario_dias` + `horario: Record<dia, {inicio, fin}>`, filas de profesionales con `string`, `pharmacy_ids: number[]`, `consentimiento: boolean`); `ContactForm`, `ProfessionalForm`, `HourRange`.
  - `emptyCenterForm()`, `newCenterForm(visiblePharmacies)` (preselecciona la farmacia si solo hay una), `centerToForm(center)`.
  - `parseIntOrNull`, `plantasCount(values)` (`null` si `numero_plantas` no es válido), `professionCount(value)`, `emptyRow()`, `resizeRows(rows, count)`.
  - `visible`: un predicado por regla condicional del anexo, sobre `CenterForm`.
  - `defineStep<T>(rules)` (esquema Zod de un paso), `collectIssues(schema, values) → StepIssue[]` (`{path, message}`, uno por ruta), `type Check`, validadores `requiredText`, `text`, `intField`, `yesNo`, `choice`, `atLeastOne`, `hour`, `isHour`, `onlyFrom`, `UNSIGNED_SMALL_MAX`.
  - Por paso N (1–3): `STEPN_FIELDS` (claves de la API del paso), `stepNSchema(...)` y `stepNPayload(...)`: `step1Schema(ctx)`/`step1Payload(values, mode)`, `step2Schema()`/`step2Payload(values)`, `step3Schema()`/`step3Payload(values)`; `type StepContext = { mode: CenterFormMode }` (en `step1.ts`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centers/schemas/form.test.ts`:

```ts
import { makeCenter } from '@/test/fixtures'

import {
  centerToForm,
  emptyCenterForm,
  newCenterForm,
  parseStep,
  plantasCount,
  professionCount,
  resizeRows,
} from './form'

describe('formulario del centro', () => {
  it('convierte la ficha de la API a valores del formulario', () => {
    const form = centerToForm(makeCenter())

    expect(form).toMatchObject({
      nombre_centro: 'Residencia Los Olivos',
      plazas_autorizadas: '50',
      solo_planta_baja: false,
      numero_plantas: '1',
      camas_por_planta: { planta_baja: '20', planta_1: '30' },
      numero_comedores: '1',
      cantidad_medicos: '1',
      medicos: [{ nombre: 'Dra. Sanz', telefono: '', email: '' }],
      cantidad_enfermeros: '',
      horario_dias: ['lunes'],
      superficie_farmacia: '12',
      pharmacy_ids: [10],
      especificar_auto_admin: '',
      tiempo_meses: '',
    })
    expect(form.horario.lunes).toEqual({ inicio: '09:00', fin: '14:00' })
    expect(form.horario.martes).toEqual({ inicio: '', fin: '' })
  })

  it('un centro solo con planta baja activa el interruptor', () => {
    const form = centerToForm(makeCenter({ numero_plantas: 0, camas_por_planta: { planta_baja: 12 } }))

    expect(form).toMatchObject({ solo_planta_baja: true, numero_plantas: '', camas_por_planta: { planta_baja: '12' } })
  })

  it('el alta empieza activa, en España y con la única farmacia visible ya elegida', () => {
    expect(emptyCenterForm()).toMatchObject({ status: 'active', pais: 'España', pharmacy_ids: [], consentimiento: false })
    expect(newCenterForm([{ id: 10 }]).pharmacy_ids).toEqual([10])
    expect(newCenterForm([{ id: 10 }, { id: 11 }]).pharmacy_ids).toEqual([])
    expect(emptyCenterForm().tipos_centro).not.toBe(emptyCenterForm().tipos_centro)
  })

  it('cuenta plantas solo con un número válido', () => {
    expect(plantasCount({ solo_planta_baja: true, numero_plantas: '7' })).toBe(0)
    expect(plantasCount({ solo_planta_baja: false, numero_plantas: '3' })).toBe(3)
    expect(plantasCount({ solo_planta_baja: false, numero_plantas: '' })).toBeNull()
    expect(plantasCount({ solo_planta_baja: false, numero_plantas: '11' })).toBeNull()
    expect(plantasCount({ solo_planta_baja: false, numero_plantas: '0' })).toBeNull()
  })

  it('la cantidad de profesionales vacía es 0 y las filas se ajustan conservando las que había', () => {
    expect(professionCount('')).toBe(0)
    expect(professionCount('3')).toBe(3)
    expect(professionCount('101')).toBeNull()
    expect(professionCount('dos')).toBeNull()

    const rows = [{ nombre: 'Ana', telefono: '', email: '' }]
    expect(resizeRows(rows, 2)).toEqual([rows[0], { nombre: '', telefono: '', email: '' }])
    expect(resizeRows(rows, 0)).toEqual([])
  })

  it('lee el paso de la URL y si no es válido empieza por el 1', () => {
    expect(parseStep('6')).toBe(6)
    expect(parseStep('8')).toBe(1)
    expect(parseStep(['2'])).toBe(1)
    expect(parseStep(undefined)).toBe(1)
  })
})
```

`web/src/features/centers/schemas/steps13.test.ts`:

```ts
import { es } from '@/i18n/es'
import { makeCenter } from '@/test/fixtures'

import { collectIssues } from './fields'
import { centerToForm, type CenterForm } from './form'
import { step1Payload, step1Schema } from './step1'
import { step2Payload, step2Schema } from './step2'
import { step3Payload, step3Schema } from './step3'

const internal = { mode: 'internal' } as const
const valid = (): CenterForm => centerToForm(makeCenter())
const paths = (issues: { path: string }[]) => issues.map(issue => issue.path)
const messageAt = (issues: { path: string; message: string }[], path: string) =>
  issues.find(issue => issue.path === path)?.message

describe('paso 1', () => {
  it('la ficha de ejemplo es válida', () => {
    expect(collectIssues(step1Schema(internal), valid())).toEqual([])
  })

  it('exige los obligatorios con sus límites', () => {
    const issues = collectIssues(step1Schema(internal), {
      ...valid(),
      nombre_centro: 'A',
      zip: '46',
      tipos_centro: [],
      gestion: '',
      plazas_autorizadas: '',
      media_ocupacion: '4,5',
      plazas_ocupadas: '70000',
      actividad_sanitaria: null,
    })

    expect(messageAt(issues, 'nombre_centro')).toBe(es.validation.min(2))
    expect(messageAt(issues, 'zip')).toBe(es.validation.min(3))
    expect(messageAt(issues, 'tipos_centro')).toBe(es.validation.chooseAtLeastOne)
    expect(messageAt(issues, 'gestion')).toBe(es.validation.required)
    expect(messageAt(issues, 'plazas_autorizadas')).toBe(es.validation.required)
    expect(messageAt(issues, 'media_ocupacion')).toBe(es.validation.integer)
    expect(messageAt(issues, 'plazas_ocupadas')).toBe(es.validation.between(0, 65535))
    expect(messageAt(issues, 'actividad_sanitaria')).toBe(es.validation.required)
  })

  it('el cuerpo convierte números y vacíos, y solo el flujo interno envía el estado', () => {
    const values = { ...valid(), direccion: '  ', status: 'pending' as const }

    expect(step1Payload(values, 'internal')).toMatchObject({
      status: 'pending',
      direccion: null,
      plazas_autorizadas: 50,
      actividad_sanitaria: true,
    })
    expect(step1Payload(values, 'public')).not.toHaveProperty('status')
  })
})

describe('paso 2 (regla 1)', () => {
  it('«Otros» exige especificar y, si no está, el texto viaja como null', () => {
    const otros = { ...valid(), tipologia: ['otros'], tipologia_especificar: '' }

    expect(paths(collectIssues(step2Schema(), otros))).toEqual(['tipologia_especificar'])
    expect(
      step2Payload({ ...valid(), tipologia: ['mayores_autonomos'], tipologia_especificar: 'Viejo' })
    ).toEqual({ tipologia: ['mayores_autonomos'], tipologia_especificar: null })
  })

  it('un texto oculto demasiado largo no da error', () => {
    const values = { ...valid(), tipologia: ['mayores_autonomos'], tipologia_especificar: 'x'.repeat(300) }

    expect(collectIssues(step2Schema(), values)).toEqual([])
  })
})

describe('paso 3 (reglas 2 y 3)', () => {
  it('sin «solo planta baja» exige entre 1 y 10 plantas', () => {
    const issues = collectIssues(step3Schema(), { ...valid(), numero_plantas: '11' })

    expect(messageAt(issues, 'numero_plantas')).toBe(es.validation.between(1, 10))
  })

  it('exige las camas de cada planta válida', () => {
    const values = { ...valid(), numero_plantas: '2', camas_por_planta: { planta_baja: '10', planta_1: '' } }

    expect(paths(collectIssues(step3Schema(), values))).toEqual([
      'camas_por_planta.planta_1',
      'camas_por_planta.planta_2',
    ])
  })

  it('con comedores exige ubicación en plantas que existan; sin comedores la envía vacía', () => {
    const sinUbicacion = collectIssues(step3Schema(), { ...valid(), ubicacion_comedores: [] })
    const plantaInexistente = collectIssues(step3Schema(), {
      ...valid(),
      ubicacion_comedores: ['planta_3'],
    })

    expect(messageAt(sinUbicacion, 'ubicacion_comedores')).toBe(es.validation.chooseAtLeastOne)
    expect(messageAt(plantaInexistente, 'ubicacion_comedores')).toBe(es.centers.validation.invalidPlant)
    expect(step3Payload({ ...valid(), numero_comedores: '0' })).toMatchObject({
      numero_comedores: 0,
      ubicacion_comedores: [],
    })
  })

  it('solo planta baja envía 0 plantas y solo las camas de la baja', () => {
    const values = {
      ...valid(),
      solo_planta_baja: true,
      numero_plantas: '4',
      camas_por_planta: { planta_baja: '12', planta_1: '30' },
    }

    expect(collectIssues(step3Schema(), values)).toEqual([])
    expect(step3Payload(values)).toEqual({
      numero_plantas: 0,
      camas_por_planta: { planta_baja: 12 },
      numero_comedores: 1,
      ubicacion_comedores: ['planta_baja'],
    })
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/schemas`
Resultado esperado: FAIL (no existen los módulos).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/schemas/fields.ts`:

```ts
import { z } from 'zod'

import { es } from '@/i18n/es'
import { optionalString, requiredString } from '@/lib/forms/fields'

export const UNSIGNED_SMALL_MAX = 65535

export type StepIssue = { path: string; message: string }

export type Check = {
  /** Valida `value` con `schema` y, si falla, apunta su primer mensaje en `path` (ruta con puntos del formulario). */
  field: (path: string, schema: z.ZodType, value: unknown) => void
  fail: (path: string, message: string) => void
}

/**
 * Esquema de un paso. Las reglas se escriben como código porque casi todas dependen de otros campos (anexo,
 * «Reglas condicionales»): un campo oculto no se valida aunque conserve un valor antiguo. Con `z.custom` todas las
 * reglas se evalúan a la vez (un `z.object` no ejecutaría las condicionales si fallara un campo base).
 */
export function defineStep<T>(rules: (values: T, check: Check) => void) {
  return z.custom<T>().superRefine((values, ctx) => {
    const fail = (path: string, message: string) => ctx.addIssue({ code: 'custom', path: path.split('.'), message })

    rules(values, {
      field: (path, schema, value) => {
        const result = schema.safeParse(value)

        if (!result.success) fail(path, result.error.issues[0]?.message ?? es.validation.required)
      },
      fail,
    })
  })
}

/** Errores de un paso, uno por ruta (el primero). */
export function collectIssues(schema: z.ZodType, values: unknown): StepIssue[] {
  const result = schema.safeParse(values)

  if (result.success) return []

  const seen = new Set<string>()

  return result.error.issues.flatMap(issue => {
    const path = issue.path.map(String).join('.')

    if (seen.has(path)) return []
    seen.add(path)

    return [{ path, message: issue.message }]
  })
}

export const text = (max = 255) => optionalString(max)

export const requiredText = (max = 255, min = 1) =>
  min > 1 ? requiredString(max).min(min, es.validation.min(min)) : requiredString(max)

const DIGITS = /^\d+$/

/** Entero escrito en un campo de texto, dentro de [min, max]. */
export function intField({
  min = 0,
  max = UNSIGNED_SMALL_MAX,
  required,
}: {
  min?: number
  max?: number
  required: boolean
}) {
  return z
    .string()
    .trim()
    .refine(value => !required || value !== '', es.validation.required)
    .refine(value => value === '' || DIGITS.test(value), es.validation.integer)
    .refine(
      value => !DIGITS.test(value) || (Number(value) >= min && Number(value) <= max),
      es.validation.between(min, max)
    )
}

/** Sí/No obligatorio: `null` (sin responder) no vale. */
export const yesNo = z.boolean({ error: es.validation.required })

/** Elección única obligatoria (el valor sale del catálogo; la API comprueba que esté en la lista). */
export const choice = z.string().min(1, es.validation.required)

export const atLeastOne = z.array(z.string()).min(1, es.validation.chooseAtLeastOne)

const HOUR = /^([01]\d|2[0-3]):[0-5]\d$/

export const isHour = (value: string) => HOUR.test(value)

export const hour = z.string().min(1, es.validation.required).regex(HOUR, es.validation.hour)

/** Lista cuyos valores están todos en `allowed` (plantas que existen en el centro). */
export const onlyFrom = (allowed: readonly string[]) =>
  z.array(z.string()).refine(values => values.every(value => allowed.includes(value)), es.centers.validation.invalidPlant)
```

`web/src/features/centers/schemas/form.ts`:

```ts
import type { Center, CenterProfessional, CenterStatus } from '@/lib/api/types'

import { DIAS_SEMANA, MAX_PLANTAS, MAX_PROFESSION_COUNT, plantasFor } from '../options'

export const CENTER_STEPS = [1, 2, 3, 4, 5, 6, 7] as const
export type CenterStep = (typeof CENTER_STEPS)[number]

/** `internal`: asistente de la aplicación (con estado y farmacias). `public`: invitación (sin ellos y con consentimiento). */
export type CenterFormMode = 'internal' | 'public'

export type ContactForm = { nombre: string; telefono: string; email: string }
export type ProfessionalForm = { nombre: string; telefono: string; email: string }
export type HourRange = { inicio: string; fin: string }

/** Valores del formulario del centro: textos y números como `string`, sí/no como `boolean | null`. */
export type CenterForm = {
  // Paso 1
  nombre_centro: string
  status: CenterStatus
  direccion: string
  ciudad: string
  provincia: string
  zip: string
  pais: string
  tipos_centro: string[]
  gestion: string
  titularidad: string
  plazas_autorizadas: string
  media_ocupacion: string
  plazas_ocupadas: string
  actividad_sanitaria: boolean | null
  deposito_medicamentos: boolean | null
  servicio_farmacia: boolean | null
  // Paso 2
  tipologia: string[]
  tipologia_especificar: string
  // Paso 3 (`solo_planta_baja` es solo de la web: encendido = 0 plantas)
  solo_planta_baja: boolean
  numero_plantas: string
  camas_por_planta: Record<string, string>
  numero_comedores: string
  ubicacion_comedores: string[]
  // Paso 4
  director: ContactForm
  supervisor: ContactForm
  miembros_equipo_profesional: string[]
  cantidad_medicos: string
  medicos: ProfessionalForm[]
  cantidad_enfermeros: string
  enfermeros: ProfessionalForm[]
  cantidad_fisioterapeutas: string
  fisioterapeutas: ProfessionalForm[]
  cantidad_terapeutas: string
  terapeutas: ProfessionalForm[]
  cantidad_trabajadores_sociales: string
  trabajadores_sociales: ProfessionalForm[]
  cantidad_dietistas: string
  dietistas: ProfessionalForm[]
  cantidad_otros: string
  otros: ProfessionalForm[]
  otros_profesionales_descripcion: string
  miembros_equipo: string[]
  otros_miembros: string
  periodicidad_reuniones: string
  periodicidad_otras: string
  dias_semana: string[]
  // Paso 5 (`horario_dias` es solo de la web: los días con horario son las claves de `horario` en la API)
  horario_dias: string[]
  horario: Record<string, HourRange>
  sistema_informatico_recetas: boolean | null
  recetas_centro_salud: boolean | null
  nombre_centro_salud: string
  nivel_coordinacion: string
  // Paso 6
  pharmacy_ids: number[]
  tiene_espacio_farmacia: boolean | null
  ubicacion_farmacia: string[]
  superficie_farmacia: string
  acceso_sanitario: boolean | null
  senalizado: boolean | null
  nevera: boolean | null
  estanterias: boolean | null
  armario_estupefacientes: boolean | null
  libro_estupefacientes: boolean | null
  termometro_ambiente: boolean | null
  termometro_nevera: boolean | null
  mesa_preparacion: boolean | null
  ordenador: boolean | null
  carros_medicacion: boolean | null
  custodia: string[]
  sistema_distribucion: string[]
  otro_almacen: boolean | null
  donde_otro_almacen: string
  // Paso 7
  periodicidad_solicitud: string
  cada_cuantos_dias: string
  urgencia_medicacion: boolean | null
  nombre_responsable_pedidos: string
  cargo_responsable_pedidos: string
  facturacion_prestacion: string
  solicitud_oficina: string
  especificar_solicitud: string
  entrega_medicamentos: string
  cuantos_dias_entrega: string
  control_medicacion: string[]
  especificar_control_medicacion: string
  almacenamiento: string
  descripcion_almacenamiento: string
  distribucion_descripcion: string
  distribucion_sistema_correcto: boolean | null
  medicamentos_identificados: boolean | null
  medicacion_prepara: string
  dias_especificar: string[]
  quien_prepara: string
  revision_medicacion: string
  sistemas_liquidas: boolean | null
  admin_realiza: string[]
  registro_admin: boolean | null
  especificar_registro_admin: string
  especificar_registro_admin_valor: string
  info_registro_admin: string[]
  auto_admin: boolean | null
  especificar_auto_admin: string
  especificar_auto_admin_valor: string
  destruccion_medicacion: string
  procedimiento: string
  tiempo_meses: string
  doc_archivo: string[]
  consentimiento: boolean
}

/** Paso de la URL (`?paso=N`); si no es 1–7, el 1. */
export function parseStep(value: unknown): CenterStep {
  const step = typeof value === 'string' ? Number(value) : Number.NaN

  return CENTER_STEPS.find(candidate => candidate === step) ?? 1
}

export function parseIntOrNull(value: string): number | null {
  const trimmed = value.trim()

  return /^\d+$/.test(trimmed) ? Number(trimmed) : null
}

/** Plantas sobre la baja: 0 con «solo planta baja»; `null` si el número escrito no es 1–10. */
export function plantasCount(values: Pick<CenterForm, 'solo_planta_baja' | 'numero_plantas'>): number | null {
  if (values.solo_planta_baja) return 0

  const count = parseIntOrNull(values.numero_plantas)

  return count !== null && count >= 1 && count <= MAX_PLANTAS ? count : null
}

/** Cantidad de una profesión: vacía = 0 (anexo, regla 4); `null` si no es un entero 0–100. */
export function professionCount(value: string): number | null {
  if (value.trim() === '') return 0

  const count = parseIntOrNull(value)

  return count !== null && count <= MAX_PROFESSION_COUNT ? count : null
}

export const emptyRow = (): ProfessionalForm => ({ nombre: '', telefono: '', email: '' })

/** Ajusta las filas a `count` conservando las que ya había. */
export function resizeRows(rows: ProfessionalForm[], count: number): ProfessionalForm[] {
  return Array.from({ length: count }, (_, index) => rows[index] ?? emptyRow())
}

const emptyContact = (): ContactForm => ({ nombre: '', telefono: '', email: '' })

const emptySchedule = (): Record<string, HourRange> =>
  Object.fromEntries(DIAS_SEMANA.map(dia => [dia, { inicio: '', fin: '' }]))

/** Formulario vacío (cada llamada, objetos y listas nuevos). */
export function emptyCenterForm(): CenterForm {
  return {
    nombre_centro: '',
    status: 'active',
    direccion: '',
    ciudad: '',
    provincia: '',
    zip: '',
    pais: 'España',
    tipos_centro: [],
    gestion: '',
    titularidad: '',
    plazas_autorizadas: '',
    media_ocupacion: '',
    plazas_ocupadas: '',
    actividad_sanitaria: null,
    deposito_medicamentos: null,
    servicio_farmacia: null,
    tipologia: [],
    tipologia_especificar: '',
    solo_planta_baja: false,
    numero_plantas: '',
    camas_por_planta: { planta_baja: '' },
    numero_comedores: '',
    ubicacion_comedores: [],
    director: emptyContact(),
    supervisor: emptyContact(),
    miembros_equipo_profesional: [],
    cantidad_medicos: '',
    medicos: [],
    cantidad_enfermeros: '',
    enfermeros: [],
    cantidad_fisioterapeutas: '',
    fisioterapeutas: [],
    cantidad_terapeutas: '',
    terapeutas: [],
    cantidad_trabajadores_sociales: '',
    trabajadores_sociales: [],
    cantidad_dietistas: '',
    dietistas: [],
    cantidad_otros: '',
    otros: [],
    otros_profesionales_descripcion: '',
    miembros_equipo: [],
    otros_miembros: '',
    periodicidad_reuniones: '',
    periodicidad_otras: '',
    dias_semana: [],
    horario_dias: [],
    horario: emptySchedule(),
    sistema_informatico_recetas: null,
    recetas_centro_salud: null,
    nombre_centro_salud: '',
    nivel_coordinacion: '',
    pharmacy_ids: [],
    tiene_espacio_farmacia: null,
    ubicacion_farmacia: [],
    superficie_farmacia: '',
    acceso_sanitario: null,
    senalizado: null,
    nevera: null,
    estanterias: null,
    armario_estupefacientes: null,
    libro_estupefacientes: null,
    termometro_ambiente: null,
    termometro_nevera: null,
    mesa_preparacion: null,
    ordenador: null,
    carros_medicacion: null,
    custodia: [],
    sistema_distribucion: [],
    otro_almacen: null,
    donde_otro_almacen: '',
    periodicidad_solicitud: '',
    cada_cuantos_dias: '',
    urgencia_medicacion: null,
    nombre_responsable_pedidos: '',
    cargo_responsable_pedidos: '',
    facturacion_prestacion: '',
    solicitud_oficina: '',
    especificar_solicitud: '',
    entrega_medicamentos: '',
    cuantos_dias_entrega: '',
    control_medicacion: [],
    especificar_control_medicacion: '',
    almacenamiento: '',
    descripcion_almacenamiento: '',
    distribucion_descripcion: '',
    distribucion_sistema_correcto: null,
    medicamentos_identificados: null,
    medicacion_prepara: '',
    dias_especificar: [],
    quien_prepara: '',
    revision_medicacion: '',
    sistemas_liquidas: null,
    admin_realiza: [],
    registro_admin: null,
    especificar_registro_admin: '',
    especificar_registro_admin_valor: '',
    info_registro_admin: [],
    auto_admin: null,
    especificar_auto_admin: '',
    especificar_auto_admin_valor: '',
    destruccion_medicacion: '',
    procedimiento: '',
    tiempo_meses: '',
    doc_archivo: [],
    consentimiento: false,
  }
}

/** Alta desde la aplicación: si quien crea solo ve una farmacia, ya viene elegida (spec §4, paso 6). */
export function newCenterForm(visiblePharmacies: readonly { id: number }[]): CenterForm {
  const form = emptyCenterForm()

  return visiblePharmacies.length === 1 ? { ...form, pharmacy_ids: [visiblePharmacies[0].id] } : form
}

const str = (value: string | number | null | undefined) => (value === null || value === undefined ? '' : String(value))
const list = (value: string[]) => [...value]
const contact = (value: Center['director']): ContactForm => ({
  nombre: value?.nombre ?? '',
  telefono: value?.telefono ?? '',
  email: value?.email ?? '',
})
const rows = (value: CenterProfessional[]): ProfessionalForm[] =>
  value.map(row => ({ nombre: row.nombre, telefono: row.telefono ?? '', email: row.email ?? '' }))

/** Ficha de la API → valores del formulario (edición por pasos y resumen). */
export function centerToForm(center: Center): CenterForm {
  const plantas = center.numero_plantas ?? 0

  return {
    nombre_centro: center.nombre_centro,
    status: center.status,
    direccion: str(center.direccion),
    ciudad: str(center.ciudad),
    provincia: str(center.provincia),
    zip: str(center.zip),
    pais: str(center.pais),
    tipos_centro: list(center.tipos_centro),
    gestion: str(center.gestion),
    titularidad: str(center.titularidad),
    plazas_autorizadas: str(center.plazas_autorizadas),
    media_ocupacion: str(center.media_ocupacion),
    plazas_ocupadas: str(center.plazas_ocupadas),
    actividad_sanitaria: center.actividad_sanitaria,
    deposito_medicamentos: center.deposito_medicamentos,
    servicio_farmacia: center.servicio_farmacia,
    tipologia: list(center.tipologia),
    tipologia_especificar: str(center.tipologia_especificar),
    solo_planta_baja: center.numero_plantas === 0,
    numero_plantas: plantas > 0 ? String(plantas) : '',
    camas_por_planta: Object.fromEntries(
      plantasFor(plantas).map(planta => [planta, str(center.camas_por_planta?.[planta])])
    ),
    numero_comedores: str(center.numero_comedores),
    ubicacion_comedores: list(center.ubicacion_comedores),
    director: contact(center.director),
    supervisor: contact(center.supervisor),
    miembros_equipo_profesional: list(center.miembros_equipo_profesional),
    cantidad_medicos: str(center.cantidad_medicos),
    medicos: rows(center.medicos),
    cantidad_enfermeros: str(center.cantidad_enfermeros),
    enfermeros: rows(center.enfermeros),
    cantidad_fisioterapeutas: str(center.cantidad_fisioterapeutas),
    fisioterapeutas: rows(center.fisioterapeutas),
    cantidad_terapeutas: str(center.cantidad_terapeutas),
    terapeutas: rows(center.terapeutas),
    cantidad_trabajadores_sociales: str(center.cantidad_trabajadores_sociales),
    trabajadores_sociales: rows(center.trabajadores_sociales),
    cantidad_dietistas: str(center.cantidad_dietistas),
    dietistas: rows(center.dietistas),
    cantidad_otros: str(center.cantidad_otros),
    otros: rows(center.otros),
    otros_profesionales_descripcion: str(center.otros_profesionales_descripcion),
    miembros_equipo: list(center.miembros_equipo),
    otros_miembros: str(center.otros_miembros),
    periodicidad_reuniones: str(center.periodicidad_reuniones),
    periodicidad_otras: str(center.periodicidad_otras),
    dias_semana: list(center.dias_semana),
    horario_dias: DIAS_SEMANA.filter(dia => center.horario?.[dia] !== undefined),
    horario: Object.fromEntries(
      DIAS_SEMANA.map(dia => [dia, { inicio: center.horario?.[dia]?.inicio ?? '', fin: center.horario?.[dia]?.fin ?? '' }])
    ),
    sistema_informatico_recetas: center.sistema_informatico_recetas,
    recetas_centro_salud: center.recetas_centro_salud,
    nombre_centro_salud: str(center.nombre_centro_salud),
    nivel_coordinacion: str(center.nivel_coordinacion),
    pharmacy_ids: center.pharmacies.map(pharmacy => pharmacy.id),
    tiene_espacio_farmacia: center.tiene_espacio_farmacia,
    ubicacion_farmacia: list(center.ubicacion_farmacia),
    superficie_farmacia: str(center.superficie_farmacia),
    acceso_sanitario: center.acceso_sanitario,
    senalizado: center.senalizado,
    nevera: center.nevera,
    estanterias: center.estanterias,
    armario_estupefacientes: center.armario_estupefacientes,
    libro_estupefacientes: center.libro_estupefacientes,
    termometro_ambiente: center.termometro_ambiente,
    termometro_nevera: center.termometro_nevera,
    mesa_preparacion: center.mesa_preparacion,
    ordenador: center.ordenador,
    carros_medicacion: center.carros_medicacion,
    custodia: list(center.custodia),
    sistema_distribucion: list(center.sistema_distribucion),
    otro_almacen: center.otro_almacen,
    donde_otro_almacen: str(center.donde_otro_almacen),
    periodicidad_solicitud: str(center.periodicidad_solicitud),
    cada_cuantos_dias: str(center.cada_cuantos_dias),
    urgencia_medicacion: center.urgencia_medicacion,
    nombre_responsable_pedidos: str(center.nombre_responsable_pedidos),
    cargo_responsable_pedidos: str(center.cargo_responsable_pedidos),
    facturacion_prestacion: str(center.facturacion_prestacion),
    solicitud_oficina: str(center.solicitud_oficina),
    especificar_solicitud: str(center.especificar_solicitud),
    entrega_medicamentos: str(center.entrega_medicamentos),
    cuantos_dias_entrega: str(center.cuantos_dias_entrega),
    control_medicacion: list(center.control_medicacion),
    especificar_control_medicacion: str(center.especificar_control_medicacion),
    almacenamiento: str(center.almacenamiento),
    descripcion_almacenamiento: str(center.descripcion_almacenamiento),
    distribucion_descripcion: str(center.distribucion_descripcion),
    distribucion_sistema_correcto: center.distribucion_sistema_correcto,
    medicamentos_identificados: center.medicamentos_identificados,
    medicacion_prepara: str(center.medicacion_prepara),
    dias_especificar: list(center.dias_especificar),
    quien_prepara: str(center.quien_prepara),
    revision_medicacion: str(center.revision_medicacion),
    sistemas_liquidas: center.sistemas_liquidas,
    admin_realiza: list(center.admin_realiza),
    registro_admin: center.registro_admin,
    especificar_registro_admin: str(center.especificar_registro_admin),
    especificar_registro_admin_valor: str(center.especificar_registro_admin_valor),
    info_registro_admin: list(center.info_registro_admin),
    auto_admin: center.auto_admin,
    especificar_auto_admin: str(center.especificar_auto_admin),
    especificar_auto_admin_valor: str(center.especificar_auto_admin_valor),
    destruccion_medicacion: str(center.destruccion_medicacion),
    procedimiento: str(center.procedimiento),
    tiempo_meses: str(center.tiempo_meses),
    doc_archivo: list(center.doc_archivo),
    consentimiento: center.consentimiento,
  }
}
```

`web/src/features/centers/schemas/visibility.ts`:

```ts
import {
  ALMACENAMIENTO_OTRO,
  AUTO_ADMIN_OTRO,
  CONTROL_OTROS_MEDIOS,
  ENTREGA_VARIOS_DIAS,
  MIEMBROS_OTROS,
  PERIODICIDAD_REUNION_OTRAS,
  PREPARA_CON_DIAS,
  PROCEDIMIENTO_MESES,
  PROFESION_OTROS,
  REGISTRO_ADMIN_OTROS,
  SOLICITUD_CADA_DIAS,
  SOLICITUD_OTROS_MEDIOS,
  TIPOLOGIA_OTROS,
} from '../options'

import { parseIntOrNull, type CenterForm } from './form'

/**
 * Reglas condicionales del anexo (el número es el de la regla): qué campos se ven, se validan y se envían.
 * Un campo no visible se envía como `null` (o `[]` si es una lista). Las usan los pasos, los esquemas, los cuerpos
 * de la petición y el resumen de la ficha.
 */
export const visible = {
  /** 1 */
  tipologia_especificar: (v: CenterForm) => v.tipologia.includes(TIPOLOGIA_OTROS),
  /** 3 */
  ubicacion_comedores: (v: CenterForm) => (parseIntOrNull(v.numero_comedores) ?? 0) >= 1,
  /** 4 */
  profession: (v: CenterForm, slug: string) => v.miembros_equipo_profesional.includes(slug),
  /** 5 */
  otros_profesionales_descripcion: (v: CenterForm) => v.miembros_equipo_profesional.includes(PROFESION_OTROS),
  /** 6 */
  otros_miembros: (v: CenterForm) => v.miembros_equipo.includes(MIEMBROS_OTROS),
  /** 7 */
  periodicidad_otras: (v: CenterForm) => v.periodicidad_reuniones === PERIODICIDAD_REUNION_OTRAS,
  /** 7 */
  dias_semana: (v: CenterForm) => v.periodicidad_reuniones !== PERIODICIDAD_REUNION_OTRAS,
  /** 8 */
  nombre_centro_salud: (v: CenterForm) => v.recetas_centro_salud === true,
  /** 9: `ubicacion_farmacia`, `superficie_farmacia`, `acceso_sanitario` y `senalizado`. */
  espacio_farmacia: (v: CenterForm) => v.tiene_espacio_farmacia === true,
  /** 10 */
  donde_otro_almacen: (v: CenterForm) => v.otro_almacen === true,
  /** 11 */
  cada_cuantos_dias: (v: CenterForm) => v.periodicidad_solicitud === SOLICITUD_CADA_DIAS,
  /** 12 */
  especificar_solicitud: (v: CenterForm) => v.solicitud_oficina === SOLICITUD_OTROS_MEDIOS,
  /** 13 */
  cuantos_dias_entrega: (v: CenterForm) => v.entrega_medicamentos === ENTREGA_VARIOS_DIAS,
  /** 14 */
  especificar_control_medicacion: (v: CenterForm) => v.control_medicacion.includes(CONTROL_OTROS_MEDIOS),
  /** 15 */
  descripcion_almacenamiento: (v: CenterForm) => v.almacenamiento === ALMACENAMIENTO_OTRO,
  /** 16 */
  dias_especificar: (v: CenterForm) => PREPARA_CON_DIAS.includes(v.medicacion_prepara),
  /** 17: `especificar_registro_admin` e `info_registro_admin`. */
  registro_admin_detalle: (v: CenterForm) => v.registro_admin === true,
  /** 18 */
  especificar_registro_admin_valor: (v: CenterForm) =>
    v.registro_admin === true && v.especificar_registro_admin === REGISTRO_ADMIN_OTROS,
  /** 19 */
  especificar_auto_admin: (v: CenterForm) => v.auto_admin === true,
  /** 20 */
  especificar_auto_admin_valor: (v: CenterForm) => v.auto_admin === true && v.especificar_auto_admin === AUTO_ADMIN_OTRO,
  /** 21 */
  tiempo_meses: (v: CenterForm) => v.procedimiento === PROCEDIMIENTO_MESES,
}
```

`web/src/features/centers/schemas/step1.ts`:

```ts
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { atLeastOne, choice, defineStep, intField, requiredText, text, yesNo } from './fields'
import { parseIntOrNull, type CenterForm, type CenterFormMode } from './form'

export type StepContext = { mode: CenterFormMode }

export const STEP1_FIELDS = [
  'nombre_centro',
  'status',
  'direccion',
  'ciudad',
  'provincia',
  'zip',
  'pais',
  'tipos_centro',
  'gestion',
  'titularidad',
  'plazas_autorizadas',
  'media_ocupacion',
  'plazas_ocupadas',
  'actividad_sanitaria',
  'deposito_medicamentos',
  'servicio_farmacia',
] as const

const PLACES = ['plazas_autorizadas', 'media_ocupacion', 'plazas_ocupadas'] as const
const AUTHORIZATIONS = ['actividad_sanitaria', 'deposito_medicamentos', 'servicio_farmacia'] as const

/** Paso 1 — Datos del Centro. El estado solo existe en el asistente interno (la invitación crea pendientes). */
export const step1Schema = ({ mode }: StepContext) =>
  defineStep<CenterForm>((v, check) => {
    check.field('nombre_centro', requiredText(255, 2), v.nombre_centro)
    if (mode === 'internal') check.field('status', choice, v.status)
    check.field('direccion', text(), v.direccion)
    check.field('ciudad', text(), v.ciudad)
    check.field('provincia', text(), v.provincia)
    check.field('zip', requiredText(10, 3), v.zip)
    check.field('pais', text(), v.pais)
    check.field('tipos_centro', atLeastOne, v.tipos_centro)
    check.field('gestion', choice, v.gestion)
    check.field('titularidad', choice, v.titularidad)
    for (const name of PLACES) check.field(name, intField({ required: true }), v[name])
    for (const name of AUTHORIZATIONS) check.field(name, yesNo, v[name])
  })

export function step1Payload(v: CenterForm, mode: CenterFormMode): CenterStepPayload {
  return {
    nombre_centro: v.nombre_centro.trim(),
    ...(mode === 'internal' ? { status: v.status } : {}),
    direccion: emptyToNull(v.direccion),
    ciudad: emptyToNull(v.ciudad),
    provincia: emptyToNull(v.provincia),
    zip: emptyToNull(v.zip),
    pais: emptyToNull(v.pais),
    tipos_centro: v.tipos_centro,
    gestion: v.gestion,
    titularidad: v.titularidad,
    plazas_autorizadas: parseIntOrNull(v.plazas_autorizadas),
    media_ocupacion: parseIntOrNull(v.media_ocupacion),
    plazas_ocupadas: parseIntOrNull(v.plazas_ocupadas),
    actividad_sanitaria: v.actividad_sanitaria,
    deposito_medicamentos: v.deposito_medicamentos,
    servicio_farmacia: v.servicio_farmacia,
  }
}
```

`web/src/features/centers/schemas/step2.ts`:

```ts
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { atLeastOne, defineStep, requiredText } from './fields'
import type { CenterForm } from './form'
import { visible } from './visibility'

export const STEP2_FIELDS = ['tipologia', 'tipologia_especificar'] as const

/** Paso 2 — Tipología (regla 1). */
export const step2Schema = () =>
  defineStep<CenterForm>((v, check) => {
    check.field('tipologia', atLeastOne, v.tipologia)
    if (visible.tipologia_especificar(v)) check.field('tipologia_especificar', requiredText(), v.tipologia_especificar)
  })

export function step2Payload(v: CenterForm): CenterStepPayload {
  return {
    tipologia: v.tipologia,
    tipologia_especificar: visible.tipologia_especificar(v) ? emptyToNull(v.tipologia_especificar) : null,
  }
}
```

`web/src/features/centers/schemas/step3.ts`:

```ts
import type { CenterStepPayload } from '@/lib/api/types'

import { MAX_PLANTAS, plantasFor } from '../options'

import { atLeastOne, defineStep, intField, onlyFrom } from './fields'
import { parseIntOrNull, plantasCount, type CenterForm } from './form'
import { visible } from './visibility'

export const STEP3_FIELDS = ['numero_plantas', 'camas_por_planta', 'numero_comedores', 'ubicacion_comedores'] as const

/** Paso 3 — Camas y Comedores (reglas 2 y 3). */
export const step3Schema = () =>
  defineStep<CenterForm>((v, check) => {
    if (!v.solo_planta_baja) {
      check.field('numero_plantas', intField({ min: 1, max: MAX_PLANTAS, required: true }), v.numero_plantas)
    }

    const count = plantasCount(v)

    if (count !== null) {
      for (const planta of plantasFor(count)) {
        check.field(`camas_por_planta.${planta}`, intField({ required: true }), v.camas_por_planta[planta] ?? '')
      }
    }

    check.field('numero_comedores', intField({ required: true }), v.numero_comedores)

    if (visible.ubicacion_comedores(v)) {
      check.field('ubicacion_comedores', atLeastOne, v.ubicacion_comedores)
      if (count !== null) check.field('ubicacion_comedores', onlyFrom(plantasFor(count)), v.ubicacion_comedores)
    }
  })

export function step3Payload(v: CenterForm): CenterStepPayload {
  const plantas = plantasFor(plantasCount(v) ?? 0)

  return {
    numero_plantas: plantasCount(v) ?? 0,
    camas_por_planta: Object.fromEntries(
      plantas.map(planta => [planta, parseIntOrNull(v.camas_por_planta[planta] ?? '') ?? 0])
    ),
    numero_comedores: parseIntOrNull(v.numero_comedores),
    ubicacion_comedores: visible.ubicacion_comedores(v)
      ? v.ubicacion_comedores.filter(planta => plantas.includes(planta))
      : [],
  }
}
```

(Cada paso recibe solo lo que usa: el contexto `{mode}` los pasos 1, 6 y 7, y el modo del cuerpo los pasos 1 y 6. El índice de la tarea 4 los reúne con una firma común, a la que una función con menos parámetros es asignable.)

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers/schemas && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): formulario del centro y esquemas de los pasos 1 a 3

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Esquemas de los pasos 4 a 7, índice de pasos y errores de la API

**Archivos:**
- Crear:
  - `web/src/features/centers/schemas/step4.ts`, `step5.ts`, `step6.ts`, `step7.ts`
  - `web/src/features/centers/schemas/index.ts`
  - `web/src/features/centers/schemas/errors.ts`
- Test:
  - `web/src/features/centers/schemas/steps47.test.ts`
  - `web/src/features/centers/schemas/index.test.ts`

**Interfaces:**
- Consume: lo de la tarea 3; `ApiError` (`lib/api/errors.ts`).
- Produce:
  - `STEP4_FIELDS` … `STEP7_FIELDS`; `step4Schema()`/`step4Payload(v)`, `step5Schema()`/`step5Payload(v)`, `step6Schema(ctx)`/`step6Payload(v, mode)`, `step7Schema(ctx)`/`step7Payload(v)`; `EQUIPMENT_FIELDS` (sí/no del equipamiento del paso 6).
  - `index.ts`: `STEP_FIELDS: Record<CenterStep, readonly string[]>`, `stepIssues(step, values, ctx) → StepIssue[]`, `firstInvalidStep(values, ctx) → CenterStep | null`, `stepPayload(step, values, mode) → CenterStepPayload`, `toCenterPayload(values, mode)` (los 7 pasos), `showIssues(issues, setError)`; reexporta `StepContext`, `StepIssue`.
  - `errors.ts`: `stepOfField(key) → CenterStep | null`, `toFormPath(key) → string` (una lista de filas sin índice, p. ej. `medicos` por su `size`, va a su `cantidad_*`), `applyCenterErrors(error, setError, onlyStep?) → CenterStep | null` (el primer paso con errores pintados, o `null` si ninguno correspondía a un campo).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centers/schemas/steps47.test.ts`:

```ts
import { es } from '@/i18n/es'
import { makeCenter } from '@/test/fixtures'

import { collectIssues } from './fields'
import { centerToForm, type CenterForm } from './form'
import { step4Payload, step4Schema } from './step4'
import { step5Payload, step5Schema } from './step5'
import { step6Payload, step6Schema } from './step6'
import { step7Payload, step7Schema } from './step7'

const internal = { mode: 'internal' } as const
const valid = (): CenterForm => centerToForm(makeCenter())
const messageAt = (issues: { path: string; message: string }[], path: string) =>
  issues.find(issue => issue.path === path)?.message

describe('paso 4 (reglas 4 a 7)', () => {
  it('director y supervisor exigen nombre, teléfono y email válido', () => {
    const issues = collectIssues(step4Schema(), {
      ...valid(),
      director: { nombre: '', telefono: '', email: 'direccion@' },
    })

    expect(messageAt(issues, 'director.nombre')).toBe(es.validation.required)
    expect(messageAt(issues, 'director.telefono')).toBe(es.validation.required)
    expect(messageAt(issues, 'director.email')).toBe(es.validation.email)
  })

  it('cada profesión marcada exige tantas filas como su cantidad, con nombre', () => {
    const values = {
      ...valid(),
      miembros_equipo_profesional: ['medico', 'enfermero'],
      cantidad_medicos: '2',
      medicos: [
        { nombre: 'Dra. Sanz', telefono: '', email: '' },
        { nombre: '', telefono: '', email: 'mal' },
      ],
      cantidad_enfermeros: '1',
      enfermeros: [],
    }
    const issues = collectIssues(step4Schema(), values)

    expect(messageAt(issues, 'medicos.1.nombre')).toBe(es.validation.required)
    expect(messageAt(issues, 'medicos.1.email')).toBe(es.validation.email)
    expect(messageAt(issues, 'cantidad_enfermeros')).toBe(es.centers.validation.rowsMismatch)
  })

  it('las profesiones no marcadas viajan como null y [] aunque tengan datos', () => {
    const payload = step4Payload({
      ...valid(),
      miembros_equipo_profesional: ['medico'],
      cantidad_otros: '1',
      otros: [{ nombre: 'Podólogo', telefono: '', email: '' }],
      otros_profesionales_descripcion: 'Podología',
    })

    expect(payload).toMatchObject({
      cantidad_medicos: 1,
      medicos: [{ nombre: 'Dra. Sanz', telefono: null, email: null }],
      cantidad_otros: null,
      otros: [],
      otros_profesionales_descripcion: null,
    })
  })

  it('una cantidad vacía de una profesión marcada es 0 filas', () => {
    expect(
      step4Payload({ ...valid(), miembros_equipo_profesional: ['dietista'], cantidad_dietistas: '' })
    ).toMatchObject({ cantidad_dietistas: 0, dietistas: [] })
  })

  it('periodicidad «otras» vacía los días y cualquier otra anula el texto', () => {
    expect(
      step4Payload({ ...valid(), periodicidad_reuniones: 'otras', periodicidad_otras: 'Bimestral' })
    ).toMatchObject({ periodicidad_otras: 'Bimestral', dias_semana: [] })
    expect(step4Payload({ ...valid(), periodicidad_otras: 'Viejo' })).toMatchObject({
      periodicidad_otras: null,
      dias_semana: ['lunes'],
    })
  })
})

describe('paso 5 (regla 8 y horario)', () => {
  it('exige al menos un día y, en cada día marcado, inicio y fin con fin posterior', () => {
    expect(messageAt(collectIssues(step5Schema(), { ...valid(), horario_dias: [] }), 'horario_dias')).toBe(
      es.validation.chooseAtLeastOne
    )

    const issues = collectIssues(step5Schema(), {
      ...valid(),
      horario_dias: ['lunes', 'martes'],
      horario: { ...valid().horario, lunes: { inicio: '14:00', fin: '09:00' }, martes: { inicio: '9', fin: '' } },
    })

    expect(messageAt(issues, 'horario.lunes.fin')).toBe(es.validation.hourOrder)
    expect(messageAt(issues, 'horario.martes.inicio')).toBe(es.validation.hour)
    expect(messageAt(issues, 'horario.martes.fin')).toBe(es.validation.required)
  })

  it('envía solo los días marcados y el centro de salud si las recetas son suyas', () => {
    const values = {
      ...valid(),
      horario: { ...valid().horario, martes: { inicio: '10:00', fin: '12:00' } },
      nombre_centro_salud: 'CS Ruzafa',
    }

    expect(step5Payload(values)).toMatchObject({
      horario: { lunes: { inicio: '09:00', fin: '14:00' } },
      nombre_centro_salud: null,
    })
    expect(
      collectIssues(step5Schema(), { ...valid(), recetas_centro_salud: true, nombre_centro_salud: '' })
    ).toEqual([{ path: 'nombre_centro_salud', message: es.validation.required }])
  })
})

describe('paso 6 (regla 9 y farmacias)', () => {
  it('en el asistente interno exige al menos una farmacia; en el público no', () => {
    const values = { ...valid(), pharmacy_ids: [] }

    expect(messageAt(collectIssues(step6Schema(internal), values), 'pharmacy_ids')).toBe(
      es.centers.validation.pharmacyRequired
    )
    expect(collectIssues(step6Schema({ mode: 'public' }), values)).toEqual([])
    expect(step6Payload(values, 'public')).not.toHaveProperty('pharmacy_ids')
  })

  it('con espacio de farmacia exige ubicación en plantas del centro, acceso y señalización', () => {
    const issues = collectIssues(step6Schema(internal), {
      ...valid(),
      ubicacion_farmacia: ['planta_4'],
      acceso_sanitario: null,
      senalizado: null,
    })

    expect(messageAt(issues, 'ubicacion_farmacia')).toBe(es.centers.validation.invalidPlant)
    expect(messageAt(issues, 'acceso_sanitario')).toBe(es.validation.required)
    expect(messageAt(issues, 'senalizado')).toBe(es.validation.required)
  })

  it('sin espacio de farmacia anula sus datos', () => {
    expect(step6Payload({ ...valid(), tiene_espacio_farmacia: false }, 'internal')).toMatchObject({
      pharmacy_ids: [10],
      ubicacion_farmacia: [],
      superficie_farmacia: null,
      acceso_sanitario: null,
      senalizado: null,
    })
  })
})

describe('paso 7 (reglas 11 a 22)', () => {
  it('cada «especificar» obligatorio aparece con su condición', () => {
    const issues = collectIssues(step7Schema(internal), {
      ...valid(),
      periodicidad_solicitud: 'cada_cierta_cantidad_dias',
      cada_cuantos_dias: '400',
      control_medicacion: ['otros_medios'],
      especificar_control_medicacion: '',
      medicacion_prepara: 'varias_veces_semana',
      dias_especificar: [],
      auto_admin: true,
      especificar_auto_admin: '',
      procedimiento: 'archivan_ordenes_meses',
      tiempo_meses: '0',
    })

    expect(messageAt(issues, 'cada_cuantos_dias')).toBe(es.validation.between(1, 365))
    expect(messageAt(issues, 'especificar_control_medicacion')).toBe(es.validation.required)
    expect(messageAt(issues, 'dias_especificar')).toBe(es.validation.chooseAtLeastOne)
    expect(messageAt(issues, 'especificar_auto_admin')).toBe(es.validation.required)
    expect(messageAt(issues, 'tiempo_meses')).toBe(es.validation.between(1, 600))
  })

  it('anula lo que deja de verse', () => {
    const payload = step7Payload({
      ...valid(),
      especificar_solicitud: 'Fax',
      cuantos_dias_entrega: '3',
      descripcion_almacenamiento: 'Por plantas',
      medicacion_prepara: 'diaria',
      registro_admin: false,
      especificar_registro_admin_valor: 'Viejo',
      tiempo_meses: '12',
    })

    expect(payload).toMatchObject({
      especificar_solicitud: null,
      cuantos_dias_entrega: null,
      descripcion_almacenamiento: null,
      dias_especificar: [],
      especificar_registro_admin: null,
      especificar_registro_admin_valor: null,
      info_registro_admin: [],
      tiempo_meses: null,
      consentimiento: false,
    })
  })

  it('el consentimiento solo es obligatorio en la invitación pública (regla 22)', () => {
    expect(collectIssues(step7Schema(internal), valid())).toEqual([])
    expect(collectIssues(step7Schema({ mode: 'public' }), valid())).toEqual([
      { path: 'consentimiento', message: es.centers.validation.consentRequired },
    ])
  })
})
```

`web/src/features/centers/schemas/index.test.ts`:

```ts
import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeCenter } from '@/test/fixtures'

import { applyCenterErrors, stepOfField, toFormPath } from './errors'
import { centerToForm } from './form'
import { firstInvalidStep, stepPayload, toCenterPayload } from './index'

const internal = { mode: 'internal' } as const

describe('índice de pasos', () => {
  it('la ficha de ejemplo es válida en los 7 pasos', () => {
    expect(firstInvalidStep(centerToForm(makeCenter()), internal)).toBeNull()
  })

  it('devuelve el primer paso con errores', () => {
    expect(firstInvalidStep({ ...centerToForm(makeCenter()), doc_archivo: [], tipologia: [] }, internal)).toBe(2)
  })

  it('el cuerpo del alta junta los 7 pasos; el de un paso solo lleva sus campos', () => {
    const values = centerToForm(makeCenter())
    const payload = toCenterPayload(values, 'internal')

    expect(payload).toMatchObject({ nombre_centro: 'Residencia Los Olivos', numero_plantas: 1, pharmacy_ids: [10] })
    expect(payload).not.toHaveProperty('solo_planta_baja')
    expect(payload).not.toHaveProperty('horario_dias')
    expect(Object.keys(stepPayload(2, values, 'internal')).sort()).toEqual(['tipologia', 'tipologia_especificar'])
  })
})

describe('errores de la API', () => {
  it('sabe a qué paso pertenece cada clave y la lleva a su campo del formulario', () => {
    expect(stepOfField('zip')).toBe(1)
    expect(stepOfField('camas_por_planta.planta_1')).toBe(3)
    expect(stepOfField('medicos.0.nombre')).toBe(4)
    expect(stepOfField('horario.lunes.fin')).toBe(5)
    expect(stepOfField('pharmacy_ids.0')).toBe(6)
    expect(stepOfField('consentimiento')).toBe(7)
    expect(stepOfField('desconocido')).toBeNull()

    expect(toFormPath('pharmacy_ids.0')).toBe('pharmacy_ids')
    expect(toFormPath('tipos_centro.1')).toBe('tipos_centro')
    expect(toFormPath('horario')).toBe('horario_dias')
    expect(toFormPath('horario.lunes')).toBe('horario_dias')
    expect(toFormPath('horario.lunes.fin')).toBe('horario.lunes.fin')
    expect(toFormPath('director')).toBe('director.nombre')
    expect(toFormPath('medicos.0.nombre')).toBe('medicos.0.nombre')
    expect(toFormPath('medicos')).toBe('cantidad_medicos')
  })

  it('pinta los errores y devuelve el primer paso afectado', () => {
    const setError = vi.fn()
    const error = new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
      'horario.lunes.fin': ['Fin anterior al inicio.'],
      zip: ['El código postal es obligatorio.'],
      otra_cosa: ['No es un campo'],
    })

    expect(applyCenterErrors(error, setError)).toBe(1)
    expect(setError).toHaveBeenCalledWith('zip', { type: 'server', message: 'El código postal es obligatorio.' })
    expect(setError).toHaveBeenCalledWith('horario.lunes.fin', { type: 'server', message: 'Fin anterior al inicio.' })
    expect(setError).toHaveBeenCalledTimes(2)
  })

  it('al guardar un paso solo pinta los de ese paso; sin campos conocidos devuelve null', () => {
    const setError = vi.fn()
    const error = new ApiError(422, 'VALIDATION_FAILED', 'x', {
      numero_plantas: [es.validation.required],
      zip: ['Otro paso'],
    })

    expect(applyCenterErrors(error, setError, 3)).toBe(3)
    expect(setError).toHaveBeenCalledTimes(1)
    expect(applyCenterErrors(new ApiError(500, 'SERVER_ERROR', 'Fallo'), setError)).toBeNull()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/schemas`
Resultado esperado: FAIL en `steps47.test.ts` e `index.test.ts` (no existen los módulos).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/schemas/step4.ts`:

```ts
import { es } from '@/i18n/es'
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull, optionalEmail, optionalString, requiredEmail } from '@/lib/forms/fields'

import { MAX_PROFESSION_COUNT, PROFESSIONS } from '../options'

import { atLeastOne, choice, defineStep, intField, requiredText, text } from './fields'
import { professionCount, type CenterForm, type ContactForm } from './form'
import { visible } from './visibility'

export const STEP4_FIELDS = [
  'director',
  'supervisor',
  'miembros_equipo_profesional',
  ...PROFESSIONS.flatMap(profession => [profession.count, profession.rows]),
  'otros_profesionales_descripcion',
  'miembros_equipo',
  'otros_miembros',
  'periodicidad_reuniones',
  'periodicidad_otras',
  'dias_semana',
] as const

const CONTACTS = ['director', 'supervisor'] as const

/** Paso 4 — Equipo (reglas 4 a 7 y regla de filas de profesionales). */
export const step4Schema = () =>
  defineStep<CenterForm>((v, check) => {
    for (const who of CONTACTS) {
      check.field(`${who}.nombre`, requiredText(), v[who].nombre)
      check.field(`${who}.telefono`, requiredText(30), v[who].telefono)
      check.field(`${who}.email`, requiredEmail, v[who].email)
    }

    check.field('miembros_equipo_profesional', atLeastOne, v.miembros_equipo_profesional)

    for (const profession of PROFESSIONS) {
      if (!visible.profession(v, profession.slug)) continue

      check.field(profession.count, intField({ max: MAX_PROFESSION_COUNT, required: false }), v[profession.count])

      const count = professionCount(v[profession.count])
      if (count === null) continue

      const rows = v[profession.rows]
      if (rows.length !== count) check.fail(profession.count, es.centers.validation.rowsMismatch)

      rows.slice(0, count).forEach((row, index) => {
        check.field(`${profession.rows}.${index}.nombre`, requiredText(), row.nombre)
        check.field(`${profession.rows}.${index}.telefono`, optionalString(30), row.telefono)
        check.field(`${profession.rows}.${index}.email`, optionalEmail, row.email)
      })
    }

    if (visible.otros_profesionales_descripcion(v)) {
      check.field('otros_profesionales_descripcion', text(5000), v.otros_profesionales_descripcion)
    }
    check.field('miembros_equipo', atLeastOne, v.miembros_equipo)
    if (visible.otros_miembros(v)) check.field('otros_miembros', text(5000), v.otros_miembros)
    check.field('periodicidad_reuniones', choice, v.periodicidad_reuniones)
    if (visible.periodicidad_otras(v)) check.field('periodicidad_otras', text(), v.periodicidad_otras)
  })

const contactPayload = (contact: ContactForm) => ({
  nombre: contact.nombre.trim(),
  telefono: contact.telefono.trim(),
  email: contact.email.trim(),
})

export function step4Payload(v: CenterForm): CenterStepPayload {
  const payload: CenterStepPayload = {
    director: contactPayload(v.director),
    supervisor: contactPayload(v.supervisor),
    miembros_equipo_profesional: v.miembros_equipo_profesional,
    otros_profesionales_descripcion: visible.otros_profesionales_descripcion(v)
      ? emptyToNull(v.otros_profesionales_descripcion)
      : null,
    miembros_equipo: v.miembros_equipo,
    otros_miembros: visible.otros_miembros(v) ? emptyToNull(v.otros_miembros) : null,
    periodicidad_reuniones: v.periodicidad_reuniones,
    periodicidad_otras: visible.periodicidad_otras(v) ? emptyToNull(v.periodicidad_otras) : null,
    dias_semana: visible.dias_semana(v) ? v.dias_semana : [],
  }

  for (const profession of PROFESSIONS) {
    const count = visible.profession(v, profession.slug) ? (professionCount(v[profession.count]) ?? 0) : null

    payload[profession.count] = count
    payload[profession.rows] =
      count === null
        ? []
        : v[profession.rows].slice(0, count).map(row => ({
            nombre: row.nombre.trim(),
            telefono: emptyToNull(row.telefono),
            email: emptyToNull(row.email),
          }))
  }

  return payload
}
```

`web/src/features/centers/schemas/step5.ts`:

```ts
import { es } from '@/i18n/es'
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { DIAS_SEMANA } from '../options'

import { atLeastOne, choice, defineStep, hour, isHour, requiredText, yesNo } from './fields'
import type { CenterForm } from './form'
import { visible } from './visibility'

export const STEP5_FIELDS = [
  'horario',
  'sistema_informatico_recetas',
  'recetas_centro_salud',
  'nombre_centro_salud',
  'nivel_coordinacion',
] as const

/** Paso 5 — Atención Médica (regla 8; `horario` con al menos un día y `fin` > `inicio`). */
export const step5Schema = () =>
  defineStep<CenterForm>((v, check) => {
    check.field('horario_dias', atLeastOne, v.horario_dias)

    for (const dia of DIAS_SEMANA) {
      if (!v.horario_dias.includes(dia)) continue

      const slot = v.horario[dia] ?? { inicio: '', fin: '' }
      check.field(`horario.${dia}.inicio`, hour, slot.inicio)
      check.field(`horario.${dia}.fin`, hour, slot.fin)
      // «HH:MM» en 24 h se compara bien como texto.
      if (isHour(slot.inicio) && isHour(slot.fin) && slot.fin <= slot.inicio) {
        check.fail(`horario.${dia}.fin`, es.validation.hourOrder)
      }
    }

    check.field('sistema_informatico_recetas', yesNo, v.sistema_informatico_recetas)
    check.field('recetas_centro_salud', yesNo, v.recetas_centro_salud)
    if (visible.nombre_centro_salud(v)) check.field('nombre_centro_salud', requiredText(), v.nombre_centro_salud)
    check.field('nivel_coordinacion', choice, v.nivel_coordinacion)
  })

export function step5Payload(v: CenterForm): CenterStepPayload {
  return {
    horario: Object.fromEntries(
      DIAS_SEMANA.filter(dia => v.horario_dias.includes(dia)).map(dia => [
        dia,
        { inicio: v.horario[dia]?.inicio ?? '', fin: v.horario[dia]?.fin ?? '' },
      ])
    ),
    sistema_informatico_recetas: v.sistema_informatico_recetas,
    recetas_centro_salud: v.recetas_centro_salud,
    nombre_centro_salud: visible.nombre_centro_salud(v) ? emptyToNull(v.nombre_centro_salud) : null,
    nivel_coordinacion: v.nivel_coordinacion,
  }
}
```

`web/src/features/centers/schemas/step6.ts`:

```ts
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { plantasFor } from '../options'

import { atLeastOne, defineStep, intField, onlyFrom, text, yesNo } from './fields'
import { parseIntOrNull, plantasCount, type CenterForm, type CenterFormMode } from './form'
import type { StepContext } from './step1'
import { visible } from './visibility'

export const EQUIPMENT_FIELDS = [
  'nevera',
  'estanterias',
  'armario_estupefacientes',
  'libro_estupefacientes',
  'termometro_ambiente',
  'termometro_nevera',
  'mesa_preparacion',
  'ordenador',
  'carros_medicacion',
] as const

export const STEP6_FIELDS = [
  'pharmacy_ids',
  'tiene_espacio_farmacia',
  'ubicacion_farmacia',
  'superficie_farmacia',
  'acceso_sanitario',
  'senalizado',
  ...EQUIPMENT_FIELDS,
  'custodia',
  'sistema_distribucion',
  'otro_almacen',
  'donde_otro_almacen',
] as const

const pharmacies = z.array(z.number()).min(1, es.centers.validation.pharmacyRequired)

/**
 * Paso 6 — Farmacia (regla 9). Las plantas válidas salen del paso 3 del mismo formulario: en el alta, lo que se
 * acaba de escribir; al editar un paso suelto, lo guardado (el formulario se carga con la ficha completa).
 */
export const step6Schema = ({ mode }: StepContext) =>
  defineStep<CenterForm>((v, check) => {
    if (mode === 'internal') check.field('pharmacy_ids', pharmacies, v.pharmacy_ids)
    check.field('tiene_espacio_farmacia', yesNo, v.tiene_espacio_farmacia)

    if (visible.espacio_farmacia(v)) {
      const count = plantasCount(v)

      check.field('ubicacion_farmacia', atLeastOne, v.ubicacion_farmacia)
      if (count !== null) check.field('ubicacion_farmacia', onlyFrom(plantasFor(count)), v.ubicacion_farmacia)
      check.field('superficie_farmacia', intField({ required: false }), v.superficie_farmacia)
      check.field('acceso_sanitario', yesNo, v.acceso_sanitario)
      check.field('senalizado', yesNo, v.senalizado)
    }

    for (const name of EQUIPMENT_FIELDS) check.field(name, yesNo, v[name])
    check.field('custodia', atLeastOne, v.custodia)
    check.field('sistema_distribucion', atLeastOne, v.sistema_distribucion)
    check.field('otro_almacen', yesNo, v.otro_almacen)
    if (visible.donde_otro_almacen(v)) check.field('donde_otro_almacen', text(), v.donde_otro_almacen)
  })

export function step6Payload(v: CenterForm, mode: CenterFormMode): CenterStepPayload {
  const espacio = visible.espacio_farmacia(v)

  return {
    ...(mode === 'internal' ? { pharmacy_ids: v.pharmacy_ids } : {}),
    tiene_espacio_farmacia: v.tiene_espacio_farmacia,
    ubicacion_farmacia: espacio ? v.ubicacion_farmacia : [],
    superficie_farmacia: espacio ? parseIntOrNull(v.superficie_farmacia) : null,
    acceso_sanitario: espacio ? v.acceso_sanitario : null,
    senalizado: espacio ? v.senalizado : null,
    nevera: v.nevera,
    estanterias: v.estanterias,
    armario_estupefacientes: v.armario_estupefacientes,
    libro_estupefacientes: v.libro_estupefacientes,
    termometro_ambiente: v.termometro_ambiente,
    termometro_nevera: v.termometro_nevera,
    mesa_preparacion: v.mesa_preparacion,
    ordenador: v.ordenador,
    carros_medicacion: v.carros_medicacion,
    custodia: v.custodia,
    sistema_distribucion: v.sistema_distribucion,
    otro_almacen: v.otro_almacen,
    donde_otro_almacen: visible.donde_otro_almacen(v) ? emptyToNull(v.donde_otro_almacen) : null,
  }
}
```

`web/src/features/centers/schemas/step7.ts`:

```ts
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { CenterStepPayload } from '@/lib/api/types'
import { emptyToNull } from '@/lib/forms/fields'

import { atLeastOne, choice, defineStep, intField, requiredText, text, yesNo } from './fields'
import { parseIntOrNull, type CenterForm } from './form'
import type { StepContext } from './step1'
import { visible } from './visibility'

export const STEP7_FIELDS = [
  'periodicidad_solicitud',
  'cada_cuantos_dias',
  'urgencia_medicacion',
  'nombre_responsable_pedidos',
  'cargo_responsable_pedidos',
  'facturacion_prestacion',
  'solicitud_oficina',
  'especificar_solicitud',
  'entrega_medicamentos',
  'cuantos_dias_entrega',
  'control_medicacion',
  'especificar_control_medicacion',
  'almacenamiento',
  'descripcion_almacenamiento',
  'distribucion_descripcion',
  'distribucion_sistema_correcto',
  'medicamentos_identificados',
  'medicacion_prepara',
  'dias_especificar',
  'quien_prepara',
  'revision_medicacion',
  'sistemas_liquidas',
  'admin_realiza',
  'registro_admin',
  'especificar_registro_admin',
  'especificar_registro_admin_valor',
  'info_registro_admin',
  'auto_admin',
  'especificar_auto_admin',
  'especificar_auto_admin_valor',
  'destruccion_medicacion',
  'procedimiento',
  'tiempo_meses',
  'doc_archivo',
  'consentimiento',
] as const

const accepted = z.literal(true, { error: es.centers.validation.consentRequired })

/** Paso 7 — Procedimientos (reglas 11 a 22). */
export const step7Schema = ({ mode }: StepContext) =>
  defineStep<CenterForm>((v, check) => {
    // 7.1 Obtención
    check.field('periodicidad_solicitud', choice, v.periodicidad_solicitud)
    if (visible.cada_cuantos_dias(v)) {
      check.field('cada_cuantos_dias', intField({ min: 1, max: 365, required: true }), v.cada_cuantos_dias)
    }
    check.field('urgencia_medicacion', yesNo, v.urgencia_medicacion)
    check.field('nombre_responsable_pedidos', requiredText(), v.nombre_responsable_pedidos)
    check.field('cargo_responsable_pedidos', requiredText(), v.cargo_responsable_pedidos)
    check.field('facturacion_prestacion', choice, v.facturacion_prestacion)
    check.field('solicitud_oficina', choice, v.solicitud_oficina)
    if (visible.especificar_solicitud(v)) check.field('especificar_solicitud', text(), v.especificar_solicitud)
    check.field('entrega_medicamentos', choice, v.entrega_medicamentos)
    if (visible.cuantos_dias_entrega(v)) {
      check.field('cuantos_dias_entrega', intField({ min: 1, max: 7, required: false }), v.cuantos_dias_entrega)
    }
    check.field('control_medicacion', atLeastOne, v.control_medicacion)
    if (visible.especificar_control_medicacion(v)) {
      check.field('especificar_control_medicacion', requiredText(), v.especificar_control_medicacion)
    }
    check.field('almacenamiento', choice, v.almacenamiento)
    if (visible.descripcion_almacenamiento(v)) {
      check.field('descripcion_almacenamiento', text(5000), v.descripcion_almacenamiento)
    }
    // 7.2 Distribución
    check.field('distribucion_descripcion', text(5000), v.distribucion_descripcion)
    check.field('distribucion_sistema_correcto', yesNo, v.distribucion_sistema_correcto)
    check.field('medicamentos_identificados', yesNo, v.medicamentos_identificados)
    check.field('medicacion_prepara', choice, v.medicacion_prepara)
    if (visible.dias_especificar(v)) check.field('dias_especificar', atLeastOne, v.dias_especificar)
    check.field('quien_prepara', choice, v.quien_prepara)
    check.field('revision_medicacion', choice, v.revision_medicacion)
    check.field('sistemas_liquidas', yesNo, v.sistemas_liquidas)
    // 7.3 Administración
    check.field('admin_realiza', atLeastOne, v.admin_realiza)
    check.field('registro_admin', yesNo, v.registro_admin)
    if (visible.especificar_registro_admin_valor(v)) {
      check.field('especificar_registro_admin_valor', text(), v.especificar_registro_admin_valor)
    }
    check.field('auto_admin', yesNo, v.auto_admin)
    if (visible.especificar_auto_admin(v)) check.field('especificar_auto_admin', choice, v.especificar_auto_admin)
    if (visible.especificar_auto_admin_valor(v)) {
      check.field('especificar_auto_admin_valor', text(), v.especificar_auto_admin_valor)
    }
    // 7.4 Destrucción y 7.5 Archivo
    check.field('destruccion_medicacion', choice, v.destruccion_medicacion)
    check.field('procedimiento', choice, v.procedimiento)
    if (visible.tiempo_meses(v)) {
      check.field('tiempo_meses', intField({ min: 1, max: 600, required: false }), v.tiempo_meses)
    }
    check.field('doc_archivo', atLeastOne, v.doc_archivo)
    if (mode === 'public') check.field('consentimiento', accepted, v.consentimiento)
  })

/**
 * `consentimiento` viaja siempre con el valor del formulario: en el alta interna es `false` y al editar el paso 7
 * se reenvía el guardado, para no perder el que dio el centro en la invitación.
 */
export function step7Payload(v: CenterForm): CenterStepPayload {
  const registro = visible.registro_admin_detalle(v)

  return {
    periodicidad_solicitud: v.periodicidad_solicitud,
    cada_cuantos_dias: visible.cada_cuantos_dias(v) ? parseIntOrNull(v.cada_cuantos_dias) : null,
    urgencia_medicacion: v.urgencia_medicacion,
    nombre_responsable_pedidos: emptyToNull(v.nombre_responsable_pedidos),
    cargo_responsable_pedidos: emptyToNull(v.cargo_responsable_pedidos),
    facturacion_prestacion: v.facturacion_prestacion,
    solicitud_oficina: v.solicitud_oficina,
    especificar_solicitud: visible.especificar_solicitud(v) ? emptyToNull(v.especificar_solicitud) : null,
    entrega_medicamentos: v.entrega_medicamentos,
    cuantos_dias_entrega: visible.cuantos_dias_entrega(v) ? parseIntOrNull(v.cuantos_dias_entrega) : null,
    control_medicacion: v.control_medicacion,
    especificar_control_medicacion: visible.especificar_control_medicacion(v)
      ? emptyToNull(v.especificar_control_medicacion)
      : null,
    almacenamiento: v.almacenamiento,
    descripcion_almacenamiento: visible.descripcion_almacenamiento(v) ? emptyToNull(v.descripcion_almacenamiento) : null,
    distribucion_descripcion: emptyToNull(v.distribucion_descripcion),
    distribucion_sistema_correcto: v.distribucion_sistema_correcto,
    medicamentos_identificados: v.medicamentos_identificados,
    medicacion_prepara: v.medicacion_prepara,
    dias_especificar: visible.dias_especificar(v) ? v.dias_especificar : [],
    quien_prepara: v.quien_prepara,
    revision_medicacion: v.revision_medicacion,
    sistemas_liquidas: v.sistemas_liquidas,
    admin_realiza: v.admin_realiza,
    registro_admin: v.registro_admin,
    especificar_registro_admin: registro ? emptyToNull(v.especificar_registro_admin) : null,
    especificar_registro_admin_valor: visible.especificar_registro_admin_valor(v)
      ? emptyToNull(v.especificar_registro_admin_valor)
      : null,
    info_registro_admin: registro ? v.info_registro_admin : [],
    auto_admin: v.auto_admin,
    especificar_auto_admin: visible.especificar_auto_admin(v) ? emptyToNull(v.especificar_auto_admin) : null,
    especificar_auto_admin_valor: visible.especificar_auto_admin_valor(v)
      ? emptyToNull(v.especificar_auto_admin_valor)
      : null,
    destruccion_medicacion: v.destruccion_medicacion,
    procedimiento: v.procedimiento,
    tiempo_meses: visible.tiempo_meses(v) ? parseIntOrNull(v.tiempo_meses) : null,
    doc_archivo: v.doc_archivo,
    consentimiento: v.consentimiento,
  }
}
```

`web/src/features/centers/schemas/errors.ts`:

```ts
import type { Path, UseFormSetError } from 'react-hook-form'

import type { ApiError } from '@/lib/api/errors'

import { PROFESSIONS } from '../options'

import type { CenterForm, CenterStep } from './form'
import { STEP_FIELDS } from './index'

/** Campos de lista: un error de la API en un elemento (`custodia.2`) se pinta en la lista. */
const LIST_FIELDS = new Set([
  'tipos_centro',
  'tipologia',
  'ubicacion_comedores',
  'miembros_equipo_profesional',
  'miembros_equipo',
  'dias_semana',
  'pharmacy_ids',
  'ubicacion_farmacia',
  'custodia',
  'sistema_distribucion',
  'control_medicacion',
  'dias_especificar',
  'admin_realiza',
  'info_registro_admin',
  'doc_archivo',
])

/** Paso al que pertenece una clave de error de la API (`camas_por_planta.planta_1` → 3), o `null`. */
export function stepOfField(key: string): CenterStep | null {
  const root = key.split('.')[0]
  const entry = Object.entries(STEP_FIELDS).find(([, fields]) => fields.includes(root))

  return entry ? (Number(entry[0]) as CenterStep) : null
}

/** Clave de la API → ruta del formulario donde se pinta. */
export function toFormPath(key: string): string {
  const segments = key.split('.')
  const root = segments[0]

  if (root === 'horario' && segments.length < 3) return 'horario_dias'
  if ((root === 'director' || root === 'supervisor') && segments.length === 1) return `${root}.nombre`
  // Las filas sin índice (`medicos`: su `size` no cuadra con la cantidad) no tienen campo: se pinta en la cantidad.
  const profession = PROFESSIONS.find(candidate => candidate.rows === root)
  if (profession && segments.length === 1) return profession.count
  if (LIST_FIELDS.has(root) && segments.length === 2 && /^\d+$/.test(segments[1])) return root

  return key
}

/**
 * Pinta los 422 de la API en el formulario del centro. Con `onlyStep` (edición de un paso) ignora los de otros pasos.
 * Devuelve el primer paso con errores pintados o `null` si ninguno correspondía a un campo.
 */
export function applyCenterErrors(
  error: ApiError,
  setError: UseFormSetError<CenterForm>,
  onlyStep?: CenterStep
): CenterStep | null {
  let first: CenterStep | null = null

  for (const [key, messages] of Object.entries(error.fieldErrors)) {
    const step = stepOfField(key)
    const message = messages[0]

    if (step === null || !message || (onlyStep !== undefined && step !== onlyStep)) continue

    setError(toFormPath(key) as Path<CenterForm>, { type: 'server', message })
    if (first === null || step < first) first = step
  }

  return first
}
```

`web/src/features/centers/schemas/index.ts`:

```ts
import type { Path, UseFormSetError } from 'react-hook-form'
import type { z } from 'zod'

import type { CenterStepPayload } from '@/lib/api/types'

import { collectIssues, type StepIssue } from './fields'
import { CENTER_STEPS, type CenterForm, type CenterFormMode, type CenterStep } from './form'
import { STEP1_FIELDS, step1Payload, step1Schema, type StepContext } from './step1'
import { STEP2_FIELDS, step2Payload, step2Schema } from './step2'
import { STEP3_FIELDS, step3Payload, step3Schema } from './step3'
import { STEP4_FIELDS, step4Payload, step4Schema } from './step4'
import { STEP5_FIELDS, step5Payload, step5Schema } from './step5'
import { STEP6_FIELDS, step6Payload, step6Schema } from './step6'
import { STEP7_FIELDS, step7Payload, step7Schema } from './step7'

export type { StepContext } from './step1'
export type { StepIssue } from './fields'

/** Claves de la API de cada paso (las que manda `PUT /centers/{id}/steps/{n}`). */
export const STEP_FIELDS: Record<CenterStep, readonly string[]> = {
  1: STEP1_FIELDS,
  2: STEP2_FIELDS,
  3: STEP3_FIELDS,
  4: STEP4_FIELDS,
  5: STEP5_FIELDS,
  6: STEP6_FIELDS,
  7: STEP7_FIELDS,
}

const SCHEMAS: Record<CenterStep, (ctx: StepContext) => z.ZodType> = {
  1: step1Schema,
  2: step2Schema,
  3: step3Schema,
  4: step4Schema,
  5: step5Schema,
  6: step6Schema,
  7: step7Schema,
}

const PAYLOADS: Record<CenterStep, (values: CenterForm, mode: CenterFormMode) => CenterStepPayload> = {
  1: step1Payload,
  2: step2Payload,
  3: step3Payload,
  4: step4Payload,
  5: step5Payload,
  6: step6Payload,
  7: step7Payload,
}

export function stepIssues(step: CenterStep, values: CenterForm, ctx: StepContext): StepIssue[] {
  return collectIssues(SCHEMAS[step](ctx), values)
}

export function firstInvalidStep(values: CenterForm, ctx: StepContext): CenterStep | null {
  return CENTER_STEPS.find(step => stepIssues(step, values, ctx).length > 0) ?? null
}

/** Cuerpo de `PUT /centers/{id}/steps/{n}`: solo los campos del paso, con los ocultos a `null` o `[]`. */
export function stepPayload(step: CenterStep, values: CenterForm, mode: CenterFormMode): CenterStepPayload {
  return PAYLOADS[step](values, mode)
}

/** Cuerpo del alta: los 7 pasos juntos. */
export function toCenterPayload(values: CenterForm, mode: CenterFormMode): CenterStepPayload {
  return CENTER_STEPS.reduce<CenterStepPayload>(
    (payload, step) => ({ ...payload, ...stepPayload(step, values, mode) }),
    {}
  )
}

/** Pinta los errores de validación de un paso (uno por campo). */
export function showIssues(issues: StepIssue[], setError: UseFormSetError<CenterForm>): void {
  for (const issue of issues) setError(issue.path as Path<CenterForm>, { type: 'validate', message: issue.message })
}
```

`errors.ts` importa `STEP_FIELDS` de `./index` y `index.ts` no importa `errors.ts`, así que no hay ciclo.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers/schemas && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): esquemas de los pasos 4 a 7 del centro y errores de la API por paso

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Controles del formulario y pasos 1 a 3

**Archivos:**
- Crear:
  - `web/src/features/centers/steps/types.ts`
  - `web/src/features/centers/steps/controls.tsx`
  - `web/src/features/centers/steps/Step1Fields.tsx`, `Step2Fields.tsx`, `Step3Fields.tsx`
  - `web/src/test/CenterFormHarness.tsx`
- Test:
  - `web/src/features/centers/steps/Step1Fields.test.tsx`
  - `web/src/features/centers/steps/Step2Fields.test.tsx`
  - `web/src/features/centers/steps/Step3Fields.test.tsx`

**Interfaces:**
- Consume: `CenterForm`, `plantasCount`, `visible` (tarea 3); `plantasFor`, `optionLabel`, `MAX_PLANTAS` (tarea 1); `fieldError`.
- Produce:
  - `type PharmacyOption = { id: number; name: string; foreign?: boolean }`, `type StepFieldsProps = { mode: CenterFormMode; options: CenterOptions; pharmacyOptions?: PharmacyOption[] }`.
  - Controles (leen el formulario con `useFormContext<CenterForm>()` y limpian el error del campo al cambiarlo): `CenterTextField`, `CenterSelect`, `CenterMultiSelect`, `ChoiceRadios`, `YesNoRadios`, `OptionCheckboxes`, `CenterSwitch`, `SectionTitle`; `useCenterValues()` (el formulario entero, re-renderizando al cambiar).
  - `<Step1Fields {...StepFieldsProps} />`, `<Step2Fields />`, `<Step3Fields />`: van dentro de un `FormProvider` de `CenterForm`. Con «Solo planta baja» encendido, `Step3Fields` pinta el error de `numero_plantas` (el 422 «Quita antes esa planta de la ubicación de la farmacia.») bajo el interruptor, porque el campo está oculto (lo prueba la tarea 8).
  - `<CenterFormHarness values>{children}</CenterFormHarness>` y `formValues()` en `@/test/CenterFormHarness` (pruebas).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/test/CenterFormHarness.tsx` (helper de pruebas; no es un archivo de pruebas):

```tsx
'use client'

import { screen } from '@testing-library/react'
import type { ReactNode } from 'react'
import { FormProvider, useForm, useWatch } from 'react-hook-form'

import type { CenterForm } from '@/features/centers/schemas/form'

function FormValues() {
  const values = useWatch<CenterForm>()

  return <output data-testid="form-values">{JSON.stringify(values)}</output>
}

/** Monta pasos del asistente con un formulario real y deja leer sus valores con `formValues()`. */
export function CenterFormHarness({ values, children }: { values: CenterForm; children: ReactNode }) {
  const form = useForm<CenterForm>({ defaultValues: values })

  return (
    <FormProvider {...form}>
      {children}
      <FormValues />
    </FormProvider>
  )
}

export function formValues(): CenterForm {
  return JSON.parse(screen.getByTestId('form-values').textContent ?? '{}') as CenterForm
}
```

`web/src/features/centers/steps/Step1Fields.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { Step1Fields } from './Step1Fields'

const f = es.centers.fields
const options = makeCenterOptions()

describe('Step1Fields', () => {
  it('en el asistente interno elige el estado con las etiquetas del catálogo', async () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step1Fields mode="internal" options={options} />
      </CenterFormHarness>
    )

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.status) }))
    await userEvent.click(screen.getByRole('option', { name: 'Pendiente' }))

    expect(formValues().status).toBe('pending')
  })

  it('en la invitación pública no hay estado', () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step1Fields mode="public" options={options} />
      </CenterFormHarness>
    )

    expect(screen.queryByRole('combobox', { name: startsWith(f.status) })).not.toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) })).toBeInTheDocument()
  })

  it('guarda tipos, gestión y sí/no como slugs y booleanos', async () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step1Fields mode="internal" options={options} />
      </CenterFormHarness>
    )

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.tipos_centro) }))
    await userEvent.click(screen.getByRole('option', { name: 'Residencia' }))
    await userEvent.click(screen.getByRole('option', { name: 'Centro de Día' }))
    await userEvent.keyboard('{Escape}')
    await userEvent.click(within(screen.getByRole('radiogroup', { name: startsWith(f.gestion) })).getByLabelText('Pública'))
    await userEvent.click(
      within(screen.getByRole('radiogroup', { name: startsWith(f.servicio_farmacia) })).getByLabelText(es.common.no)
    )

    expect(formValues()).toMatchObject({
      tipos_centro: ['residencia', 'centro_dia'],
      gestion: 'publica',
      servicio_farmacia: false,
    })
    expect(screen.getByText(es.centers.help.actividad_sanitaria)).toBeInTheDocument()
  })
})
```

`web/src/features/centers/steps/Step2Fields.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { Step2Fields } from './Step2Fields'

const f = es.centers.fields

describe('Step2Fields', () => {
  it('«Especificar» solo aparece con «Otros» marcado (regla 1)', async () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step2Fields mode="internal" options={makeCenterOptions()} />
      </CenterFormHarness>
    )

    expect(screen.queryByRole('textbox', { name: startsWith(f.tipologia_especificar) })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('checkbox', { name: 'Otros' }))
    expect(screen.getByRole('textbox', { name: startsWith(f.tipologia_especificar) })).toHaveAttribute(
      'placeholder',
      es.centers.help.tipologia_especificar
    )

    await userEvent.click(screen.getByRole('checkbox', { name: 'Otros' }))
    expect(screen.queryByRole('textbox', { name: startsWith(f.tipologia_especificar) })).not.toBeInTheDocument()
  })
})
```

`web/src/features/centers/steps/Step3Fields.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm, type CenterForm } from '../schemas/form'

import { Step3Fields } from './Step3Fields'

const f = es.centers.fields
const options = makeCenterOptions()
const plantas = () => screen.getByRole('textbox', { name: startsWith(f.numero_plantas) })

function renderStep(values: CenterForm) {
  render(
    <CenterFormHarness values={values}>
      <Step3Fields mode="internal" options={options} />
    </CenterFormHarness>
  )
}

describe('Step3Fields', () => {
  it('pide las camas de cada planta según el número de plantas', async () => {
    renderStep(emptyCenterForm())

    await userEvent.type(plantas(), '2')

    expect(screen.getByRole('textbox', { name: startsWith(f.camas('Planta Baja')) })).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: startsWith(f.camas('Planta 2')) })).toBeInTheDocument()
    expect(formValues().camas_por_planta).toEqual({ planta_baja: '', planta_1: '', planta_2: '' })
  })

  it('«Solo planta baja» oculta el número de plantas y deja solo la baja', async () => {
    renderStep({ ...emptyCenterForm(), numero_plantas: '1', camas_por_planta: { planta_baja: '4', planta_1: '9' } })

    await userEvent.click(screen.getByRole('switch', { name: f.solo_planta_baja }))

    expect(screen.queryByRole('textbox', { name: startsWith(f.numero_plantas) })).not.toBeInTheDocument()
    expect(formValues().camas_por_planta).toEqual({ planta_baja: '4' })
  })

  it('al reducir plantas conserva las camas que siguen y quita las plantas que ya no existen', async () => {
    renderStep({
      ...emptyCenterForm(),
      numero_plantas: '3',
      camas_por_planta: { planta_baja: '5', planta_1: '6', planta_2: '7', planta_3: '8' },
      numero_comedores: '2',
      ubicacion_comedores: ['planta_1', 'planta_3'],
      ubicacion_farmacia: ['planta_3'],
    })

    await userEvent.clear(plantas())
    await userEvent.type(plantas(), '1')

    expect(formValues()).toMatchObject({
      camas_por_planta: { planta_baja: '5', planta_1: '6' },
      ubicacion_comedores: ['planta_1'],
      ubicacion_farmacia: [],
    })
    expect(screen.getAllByRole('checkbox').map(box => box.closest('label')?.textContent)).toEqual([
      'Planta Baja',
      'Planta 1',
    ])
  })

  it('sin comedores no pide su ubicación (regla 3)', async () => {
    renderStep({ ...emptyCenterForm(), numero_comedores: '1' })

    expect(screen.getByRole('group', { name: startsWith(f.ubicacion_comedores) })).toBeInTheDocument()

    await userEvent.clear(screen.getByRole('textbox', { name: startsWith(f.numero_comedores) }))
    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.numero_comedores) }), '0')

    expect(screen.queryByRole('group', { name: startsWith(f.ubicacion_comedores) })).not.toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/steps`
Resultado esperado: FAIL (no existen los componentes).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/steps/types.ts`:

```ts
import type { CenterOptions } from '@/lib/api/types'

import type { CenterFormMode } from '../schemas/form'

/**
 * Farmacia elegible en el paso 6. `foreign`: la tiene el centro pero no está en la sesión (sesión desfasada; la API solo
 * devuelve las farmacias que ve quien consulta y conserva las demás): se muestra desactivada y se reenvía.
 */
export type PharmacyOption = { id: number; name: string; foreign?: boolean }

/**
 * Props de todos los pasos. No consultan nada: el asistente interno pasa las opciones de `useCenterOptions()` y la
 * invitación pública (4C) las de su respuesta. Con `mode="public"` no hay estado ni farmacias y sí consentimiento.
 */
export type StepFieldsProps = {
  mode: CenterFormMode
  options: CenterOptions
  pharmacyOptions?: PharmacyOption[]
}
```

`web/src/features/centers/steps/controls.tsx`:

```tsx
'use client'

import {
  Checkbox,
  FormControl,
  FormControlLabel,
  FormGroup,
  FormHelperText,
  FormLabel,
  MenuItem,
  Radio,
  RadioGroup,
  Stack,
  Switch,
  TextField,
  Typography,
} from '@mui/material'
import { useId, type ReactNode } from 'react'
import { Controller, useFormContext, useWatch, type Path } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { OptionItem } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import type { CenterForm } from '../schemas/form'

export type CenterFieldName = Path<CenterForm>

type BaseProps = { name: CenterFieldName; label: string; required?: boolean }

const YES_NO: readonly OptionItem[] = [
  { value: 'true', label: es.common.yes },
  { value: 'false', label: es.common.no },
]

/**
 * El formulario entero, re-renderizando al cambiar (para las reglas condicionales). Sin `watch()` de `useForm`, que el
 * lint de React Compiler marca. `compute` compara con `deepEqual`: se clona para que un cambio se detecte siempre.
 */
export function useCenterValues(): CenterForm {
  const { control } = useFormContext<CenterForm>()

  return useWatch({ control, compute: (values: CenterForm) => structuredClone(values) })
}

export function SectionTitle({ children }: { children: ReactNode }) {
  return (
    <Typography component="h3" variant="subtitle1" fontWeight={600}>
      {children}
    </Typography>
  )
}

type TextProps = BaseProps & {
  multiline?: boolean
  placeholder?: string
  helperText?: string
  numeric?: boolean
  type?: 'email' | 'tel' | 'time'
}

export function CenterTextField({ name, label, required, multiline, placeholder, helperText, numeric, type }: TextProps) {
  const { register, formState, clearErrors } = useFormContext<CenterForm>()
  const message = fieldError(formState.errors, name)

  return (
    <TextField
      label={label}
      required={required}
      type={type}
      multiline={multiline}
      minRows={multiline ? 3 : undefined}
      placeholder={placeholder}
      fullWidth
      {...register(name, { onChange: () => clearErrors(name) })}
      error={message !== undefined}
      helperText={message ?? helperText}
      slotProps={{
        htmlInput: numeric ? { inputMode: 'numeric' } : undefined,
        inputLabel: type === 'time' ? { shrink: true } : undefined,
      }}
    />
  )
}

type OptionsProps = BaseProps & { options: readonly OptionItem[] }

export function CenterSelect({ name, label, options, required }: OptionsProps) {
  const { control, clearErrors } = useFormContext<CenterForm>()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => (
        <TextField
          select
          fullWidth
          label={label}
          required={required}
          value={(field.value as string | null) ?? ''}
          onChange={event => {
            clearErrors(name)
            field.onChange(event.target.value)
          }}
          onBlur={field.onBlur}
          inputRef={field.ref}
          error={!!fieldState.error}
          helperText={fieldState.error?.message}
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

export function CenterMultiSelect({ name, label, options, required }: OptionsProps) {
  const { control, clearErrors } = useFormContext<CenterForm>()
  const labelOf = (value: string) => options.find(option => option.value === value)?.label ?? value

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => (
        <TextField
          select
          fullWidth
          label={label}
          required={required}
          value={(field.value as string[] | null) ?? []}
          onChange={event => {
            const value: unknown = event.target.value
            clearErrors(name)
            field.onChange(Array.isArray(value) ? value.map(String) : String(value).split(',').filter(Boolean))
          }}
          onBlur={field.onBlur}
          inputRef={field.ref}
          error={!!fieldState.error}
          helperText={fieldState.error?.message}
          slotProps={{
            select: { multiple: true, renderValue: selected => (selected as string[]).map(labelOf).join(', ') },
          }}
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

type RadioProps = OptionsProps & { row?: boolean; helperText?: string }

/** Grupo de radios con `fieldset` + `legend`: el `radiogroup` toma su nombre de la leyenda. */
function RadioField({
  name,
  label,
  options,
  required,
  row,
  helperText,
  toValue,
  fromValue,
}: RadioProps & { toValue: (value: unknown) => string; fromValue: (value: string) => unknown }) {
  const { control, clearErrors } = useFormContext<CenterForm>()
  const labelId = useId()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => {
        const message = fieldState.error?.message ?? helperText

        return (
          <FormControl component="fieldset" error={!!fieldState.error} required={required}>
            <FormLabel component="legend" id={labelId}>
              {label}
            </FormLabel>
            <RadioGroup
              aria-labelledby={labelId}
              row={row}
              name={field.name}
              value={toValue(field.value)}
              onChange={(_, value) => {
                clearErrors(name)
                field.onChange(fromValue(value))
              }}
            >
              {options.map(option => (
                <FormControlLabel key={option.value} value={option.value} control={<Radio />} label={option.label} />
              ))}
            </RadioGroup>
            {message && <FormHelperText>{message}</FormHelperText>}
          </FormControl>
        )
      }}
    />
  )
}

export function ChoiceRadios(props: RadioProps) {
  return (
    <RadioField
      {...props}
      toValue={value => (typeof value === 'string' ? value : '')}
      fromValue={value => value}
    />
  )
}

/** Sí/No del anexo: guarda `true`/`false` (nunca «si»/«no»); sin responder es `null`. */
export function YesNoRadios({ name, label, required = true, helperText }: BaseProps & { helperText?: string }) {
  return (
    <RadioField
      name={name}
      label={label}
      required={required}
      helperText={helperText}
      options={YES_NO}
      row
      toValue={value => (value === true ? 'true' : value === false ? 'false' : '')}
      fromValue={value => value === 'true'}
    />
  )
}

/** Casillas de una lista de opciones; guarda los slugs en el orden del catálogo. */
export function OptionCheckboxes({ name, label, options, required }: OptionsProps) {
  const { control, clearErrors } = useFormContext<CenterForm>()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => {
        const selected = (field.value as string[] | null) ?? []
        const toggle = (value: string, checked: boolean) => {
          const next = checked ? [...selected, value] : selected.filter(item => item !== value)
          clearErrors(name)
          field.onChange(options.map(option => option.value).filter(item => next.includes(item)))
        }

        return (
          <FormControl component="fieldset" error={!!fieldState.error} required={required}>
            <FormLabel component="legend">{label}</FormLabel>
            <FormGroup>
              {options.map(option => (
                <FormControlLabel
                  key={option.value}
                  label={option.label}
                  control={
                    <Checkbox
                      checked={selected.includes(option.value)}
                      onChange={(_, checked) => toggle(option.value, checked)}
                    />
                  }
                />
              ))}
            </FormGroup>
            {fieldState.error && <FormHelperText>{fieldState.error.message}</FormHelperText>}
          </FormControl>
        )
      }}
    />
  )
}

export function CenterSwitch({ name, label, helperText }: { name: CenterFieldName; label: string; helperText?: string }) {
  const { control } = useFormContext<CenterForm>()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field }) => (
        <Stack>
          <FormControlLabel
            label={label}
            control={
              <Switch
                checked={field.value === true}
                onChange={(_, checked) => field.onChange(checked)}
                onBlur={field.onBlur}
                inputRef={field.ref}
              />
            }
          />
          {helperText && <FormHelperText>{helperText}</FormHelperText>}
        </Stack>
      )}
    />
  )
}
```

`web/src/features/centers/steps/Step1Fields.tsx`:

```tsx
'use client'

import { Grid } from '@mui/material'

import { es } from '@/i18n/es'

import {
  CenterMultiSelect,
  CenterSelect,
  CenterTextField,
  ChoiceRadios,
  SectionTitle,
  YesNoRadios,
} from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields

/** Paso 1 — Datos del Centro. */
export function Step1Fields({ mode, options }: StepFieldsProps) {
  const internal = mode === 'internal'

  return (
    <Grid container spacing={2}>
      <Grid size={{ xs: 12, md: internal ? 8 : 12 }}>
        <CenterTextField name="nombre_centro" label={f.nombre_centro} required />
      </Grid>
      {internal && (
        <Grid size={{ xs: 12, md: 4 }}>
          <CenterSelect name="status" label={f.status} options={options.estados_centro} required />
        </Grid>
      )}
      <Grid size={12}>
        <CenterTextField name="direccion" label={f.direccion} />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="ciudad" label={f.ciudad} />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="provincia" label={f.provincia} />
      </Grid>
      <Grid size={{ xs: 6, md: 2 }}>
        <CenterTextField name="zip" label={f.zip} required />
      </Grid>
      <Grid size={{ xs: 6, md: 2 }}>
        <CenterTextField name="pais" label={f.pais} />
      </Grid>
      <Grid size={{ xs: 12, md: 6 }}>
        <CenterMultiSelect name="tipos_centro" label={f.tipos_centro} options={options.tipos_centro} required />
      </Grid>
      <Grid size={{ xs: 12, sm: 6, md: 3 }}>
        <ChoiceRadios name="gestion" label={f.gestion} options={options.publica_privada} required row />
      </Grid>
      <Grid size={{ xs: 12, sm: 6, md: 3 }}>
        <ChoiceRadios name="titularidad" label={f.titularidad} options={options.publica_privada} required row />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="plazas_autorizadas" label={f.plazas_autorizadas} numeric required />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="media_ocupacion" label={f.media_ocupacion} numeric required />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="plazas_ocupadas" label={f.plazas_ocupadas} numeric required />
      </Grid>
      <Grid size={12}>
        <YesNoRadios
          name="actividad_sanitaria"
          label={f.actividad_sanitaria}
          helperText={es.centers.help.actividad_sanitaria}
        />
      </Grid>
      <Grid size={12}>
        <SectionTitle>{es.centers.sections.autorizaciones}</SectionTitle>
      </Grid>
      <Grid size={{ xs: 12, md: 6 }}>
        <YesNoRadios name="deposito_medicamentos" label={f.deposito_medicamentos} />
      </Grid>
      <Grid size={{ xs: 12, md: 6 }}>
        <YesNoRadios name="servicio_farmacia" label={f.servicio_farmacia} />
      </Grid>
    </Grid>
  )
}
```

`web/src/features/centers/steps/Step2Fields.tsx`:

```tsx
'use client'

import { Stack } from '@mui/material'

import { es } from '@/i18n/es'

import { visible } from '../schemas/visibility'

import { CenterTextField, OptionCheckboxes, useCenterValues } from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields

/** Paso 2 — Tipología (regla 1). */
export function Step2Fields({ options }: StepFieldsProps) {
  const values = useCenterValues()

  return (
    <Stack spacing={2}>
      <OptionCheckboxes name="tipologia" label={f.tipologia} options={options.tipologias} required />
      {visible.tipologia_especificar(values) && (
        <CenterTextField
          name="tipologia_especificar"
          label={f.tipologia_especificar}
          placeholder={es.centers.help.tipologia_especificar}
          required
        />
      )}
    </Stack>
  )
}
```

`web/src/features/centers/steps/Step3Fields.tsx`:

```tsx
'use client'

import { FormHelperText, Grid } from '@mui/material'
import { useEffect } from 'react'
import { useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'
import { fieldError } from '@/lib/forms/fields'

import { MAX_PLANTAS, optionLabel, plantasFor } from '../options'
import { plantasCount, type CenterForm } from '../schemas/form'
import { visible } from '../schemas/visibility'

import { CenterSwitch, CenterTextField, OptionCheckboxes, SectionTitle, useCenterValues } from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields

/** Paso 3 — Camas y Comedores (reglas 2 y 3). */
export function Step3Fields({ options }: StepFieldsProps) {
  const { getValues, setValue, formState } = useFormContext<CenterForm>()
  const values = useCenterValues()
  const count = plantasCount(values)

  // Al cambiar el número de plantas (anexo, paso 3): las camas se ajustan conservando las de las plantas que siguen,
  // y las plantas que dejan de existir salen de los comedores y de la ubicación de la farmacia (paso 6).
  useEffect(() => {
    if (count === null) return

    const plantas = plantasFor(count)
    const camas = getValues('camas_por_planta')

    if (Object.keys(camas).length === plantas.length && plantas.every(planta => planta in camas)) return

    setValue('camas_por_planta', Object.fromEntries(plantas.map(planta => [planta, camas[planta] ?? ''])), {
      shouldDirty: true,
    })
    setValue(
      'ubicacion_comedores',
      getValues('ubicacion_comedores').filter(planta => plantas.includes(planta)),
      { shouldDirty: true }
    )
    setValue(
      'ubicacion_farmacia',
      getValues('ubicacion_farmacia').filter(planta => plantas.includes(planta)),
      { shouldDirty: true }
    )
  }, [count, getValues, setValue])

  // Se pintan las plantas que hay en `camas_por_planta`: mientras el número escrito no es válido, las últimas buenas.
  const plantas = plantasFor(MAX_PLANTAS).filter(planta => planta in values.camas_por_planta)
  const plantaOptions = options.plantas.filter(option => plantas.includes(option.value))
  const camasError = fieldError(formState.errors, 'camas_por_planta')
  // Con «Solo planta baja» el número de plantas está oculto, pero la API puede rechazarlo al editar el paso.
  const plantasError = values.solo_planta_baja ? fieldError(formState.errors, 'numero_plantas') : undefined

  return (
    <Grid container spacing={2}>
      <Grid size={12}>
        <CenterSwitch name="solo_planta_baja" label={f.solo_planta_baja} helperText={es.centers.help.solo_planta_baja} />
        {plantasError && <FormHelperText error>{plantasError}</FormHelperText>}
      </Grid>
      {!values.solo_planta_baja && (
        <Grid size={{ xs: 12, md: 6 }}>
          <CenterTextField
            name="numero_plantas"
            label={f.numero_plantas}
            helperText={es.centers.help.numero_plantas}
            numeric
            required
          />
        </Grid>
      )}
      <Grid size={12}>
        <SectionTitle>{f.camasGroup}</SectionTitle>
        {camasError && <FormHelperText error>{camasError}</FormHelperText>}
      </Grid>
      {plantas.map(planta => (
        <Grid key={planta} size={{ xs: 12, sm: 6, md: 3 }}>
          <CenterTextField
            name={`camas_por_planta.${planta}`}
            label={f.camas(optionLabel(options, 'plantas', planta))}
            numeric
            required
          />
        </Grid>
      ))}
      <Grid size={{ xs: 12, md: 6 }}>
        <CenterTextField name="numero_comedores" label={f.numero_comedores} numeric required />
      </Grid>
      {visible.ubicacion_comedores(values) && (
        <Grid size={12}>
          <OptionCheckboxes name="ubicacion_comedores" label={f.ubicacion_comedores} options={plantaOptions} required />
        </Grid>
      )}
    </Grid>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers/steps && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): controles del formulario del centro y pasos 1 a 3

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Pasos 4 a 7 y selector de paso

**Archivos:**
- Crear:
  - `web/src/features/centers/steps/ProfessionRows.tsx`
  - `web/src/features/centers/steps/Step4Fields.tsx`, `Step5Fields.tsx`, `Step6Fields.tsx`, `Step7Fields.tsx`
  - `web/src/features/centers/steps/CenterStepFields.tsx`
- Test:
  - `web/src/features/centers/steps/Step4Fields.test.tsx`
  - `web/src/features/centers/steps/Step5Fields.test.tsx`
  - `web/src/features/centers/steps/Step6Fields.test.tsx`
  - `web/src/features/centers/steps/Step7Fields.test.tsx`

**Interfaces:**
- Consume: controles y `StepFieldsProps` (tarea 5); `visible`, `professionCount`, `resizeRows`, `plantasCount` (tarea 3); `EQUIPMENT_FIELDS` (tarea 4); `PROFESSIONS`, `plantasFor` (tarea 1).
- Produce:
  - `<ProfessionRows profession />`: cantidad y filas «{Profesión} N - Nombre/Teléfono/Email» que siguen a la cantidad.
  - `<Step4Fields />` … `<Step7Fields />` con las mismas props que los pasos 1–3. En el paso 4, el teléfono y el email de director y supervisor se etiquetan con `f.contactSummary(…, title)` («Teléfono (Director)»…) para que cada campo tenga un nombre accesible distinto. El paso 6 pinta el selector de farmacias solo con `mode="internal"` (opciones en `pharmacyOptions`); el paso 7 pinta el consentimiento solo con `mode="public"`.
  - `<CenterStepFields step {...StepFieldsProps} />`: el paso pedido (lo usan el asistente, la edición y la invitación pública de 4C).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centers/steps/Step4Fields.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { Step4Fields } from './Step4Fields'

const f = es.centers.fields
const medico = es.centers.professions.medico
const professionals = () => within(screen.getByRole('group', { name: startsWith(f.miembros_equipo_profesional) }))

describe('Step4Fields', () => {
  beforeEach(() => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step4Fields mode="internal" options={makeCenterOptions()} />
      </CenterFormHarness>
    )
  })

  it('cada profesión marcada pide su cantidad y tantas filas como indica (regla 4)', async () => {
    expect(screen.queryByRole('textbox', { name: f.cantidad(medico.plural) })).not.toBeInTheDocument()

    await userEvent.click(professionals().getByRole('checkbox', { name: 'Médico' }))
    await userEvent.type(screen.getByRole('textbox', { name: f.cantidad(medico.plural) }), '2')
    await userEvent.type(
      screen.getByRole('textbox', { name: startsWith(f.row(medico.singular, 1, f.rowParts.nombre)) }),
      'Dra. Sanz'
    )

    expect(screen.getByRole('textbox', { name: startsWith(f.row(medico.singular, 2, f.rowParts.nombre)) })).toBeInTheDocument()

    await userEvent.clear(screen.getByRole('textbox', { name: f.cantidad(medico.plural) }))
    await userEvent.type(screen.getByRole('textbox', { name: f.cantidad(medico.plural) }), '1')

    expect(formValues().medicos).toEqual([{ nombre: 'Dra. Sanz', telefono: '', email: '' }])
    expect(
      screen.queryByRole('textbox', { name: startsWith(f.row(medico.singular, 2, f.rowParts.nombre)) })
    ).not.toBeInTheDocument()
  })

  it('«Otros» profesionales pide la descripción (regla 5)', async () => {
    await userEvent.click(professionals().getByRole('checkbox', { name: 'Otros' }))

    expect(screen.getByRole('textbox', { name: f.otros_profesionales_descripcion })).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: f.cantidad(es.centers.professions.otros.plural) })).toBeInTheDocument()
  })

  it('periodicidad «Otras» pide especificarla y oculta los días (regla 7)', async () => {
    expect(screen.getByRole('group', { name: f.dias_semana })).toBeInTheDocument()

    await userEvent.click(
      within(screen.getByRole('radiogroup', { name: startsWith(f.periodicidad_reuniones) })).getByLabelText('Otras')
    )

    expect(screen.getByRole('textbox', { name: f.periodicidad_otras })).toBeInTheDocument()
    expect(screen.queryByRole('group', { name: f.dias_semana })).not.toBeInTheDocument()
  })
})
```

`web/src/features/centers/steps/Step5Fields.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { Step5Fields } from './Step5Fields'

const f = es.centers.fields

describe('Step5Fields', () => {
  beforeEach(() => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step5Fields mode="internal" options={makeCenterOptions()} />
      </CenterFormHarness>
    )
  })

  it('cada día marcado pide su hora de inicio y de fin', async () => {
    expect(screen.queryByLabelText(startsWith(f.inicio('Lunes')))).not.toBeInTheDocument()

    await userEvent.click(
      within(screen.getByRole('group', { name: startsWith(f.horario) })).getByRole('checkbox', { name: 'Lunes' })
    )

    expect(screen.getByRole('heading', { name: f.horarioDia('Lunes') })).toBeInTheDocument()
    expect(screen.getByLabelText(startsWith(f.inicio('Lunes')))).toHaveAttribute('type', 'time')
    expect(screen.getByLabelText(startsWith(f.fin('Lunes')))).toHaveAttribute('type', 'time')
    expect(formValues().horario_dias).toEqual(['lunes'])
  })

  it('si las recetas son del centro de salud pide su nombre (regla 8)', async () => {
    await userEvent.click(
      within(screen.getByRole('radiogroup', { name: startsWith(f.recetas_centro_salud) })).getByLabelText(es.common.yes)
    )

    expect(screen.getByRole('textbox', { name: startsWith(f.nombre_centro_salud) })).toBeInTheDocument()
  })
})
```

`web/src/features/centers/steps/Step6Fields.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { Step6Fields } from './Step6Fields'
import type { PharmacyOption } from './types'

const f = es.centers.fields
const options = makeCenterOptions()
const pharmacies: PharmacyOption[] = [
  { id: 10, name: 'Farmacia Centro' },
  { id: 11, name: 'Farmacia Norte' },
  { id: 12, name: 'Farmacia Sur', foreign: true },
]

describe('Step6Fields', () => {
  it('en el asistente interno elige farmacias visibles; las ajenas no se pueden añadir', async () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step6Fields mode="internal" options={options} pharmacyOptions={pharmacies} />
      </CenterFormHarness>
    )

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.pharmacy_ids) }))
    expect(screen.getByRole('option', { name: `Farmacia Sur (${es.centers.foreignPharmacy})` })).toHaveAttribute(
      'aria-disabled',
      'true'
    )
    await userEvent.click(screen.getByRole('option', { name: 'Farmacia Norte' }))

    expect(formValues().pharmacy_ids).toEqual([11])
  })

  it('en la invitación pública no hay selector de farmacias', () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step6Fields mode="public" options={options} />
      </CenterFormHarness>
    )

    expect(screen.queryByRole('combobox', { name: startsWith(f.pharmacy_ids) })).not.toBeInTheDocument()
  })

  it('con espacio de farmacia ofrece solo las plantas del centro (regla 9)', async () => {
    render(
      <CenterFormHarness
        values={{ ...emptyCenterForm(), numero_plantas: '1', camas_por_planta: { planta_baja: '', planta_1: '' } }}
      >
        <Step6Fields mode="internal" options={options} pharmacyOptions={pharmacies} />
      </CenterFormHarness>
    )

    expect(screen.queryByRole('group', { name: startsWith(f.ubicacion_farmacia) })).not.toBeInTheDocument()

    await userEvent.click(
      within(screen.getByRole('radiogroup', { name: startsWith(f.tiene_espacio_farmacia) })).getByLabelText(
        es.common.yes
      )
    )

    const ubicacion = within(screen.getByRole('group', { name: startsWith(f.ubicacion_farmacia) }))
    expect(ubicacion.getAllByRole('checkbox').map(box => box.closest('label')?.textContent)).toEqual([
      'Planta Baja',
      'Planta 1',
    ])
    expect(screen.getByRole('radiogroup', { name: startsWith(f.acceso_sanitario) })).toBeInTheDocument()
    expect(screen.getByRole('radiogroup', { name: startsWith(f.senalizado) })).toBeInTheDocument()
  })
})
```

`web/src/features/centers/steps/Step7Fields.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { CenterStepFields } from './CenterStepFields'

const f = es.centers.fields
const radios = (label: string) => within(screen.getByRole('radiogroup', { name: startsWith(label) }))

function renderStep(mode: 'internal' | 'public') {
  render(
    <CenterFormHarness values={emptyCenterForm()}>
      <CenterStepFields step={7} mode={mode} options={makeCenterOptions()} />
    </CenterFormHarness>
  )
}

describe('Step7Fields', () => {
  it('muestra cada «especificar» con su condición (reglas 11, 17, 18 y 21)', async () => {
    renderStep('internal')

    await userEvent.click(radios(f.periodicidad_solicitud).getByLabelText('Cada cierta cantidad de días'))
    expect(screen.getByRole('textbox', { name: startsWith(f.cada_cuantos_dias) })).toBeInTheDocument()

    expect(screen.queryByRole('radiogroup', { name: startsWith(f.especificar_registro_admin) })).not.toBeInTheDocument()
    await userEvent.click(radios(f.registro_admin).getByLabelText(es.common.yes))
    await userEvent.click(radios(f.especificar_registro_admin).getByLabelText('Otros'))
    expect(screen.getByRole('textbox', { name: f.especificar_registro_admin_valor })).toBeInTheDocument()
    expect(screen.getByRole('group', { name: f.info_registro_admin })).toBeInTheDocument()

    await userEvent.click(radios(f.procedimiento).getByLabelText(/^Se archivan las órdenes médicas/))
    expect(screen.getByRole('textbox', { name: f.tiempo_meses })).toBeInTheDocument()
  })

  it('el consentimiento solo aparece en la invitación pública (regla 22)', async () => {
    renderStep('public')

    await userEvent.click(screen.getByRole('checkbox', { name: startsWith(f.consentimiento) }))

    expect(formValues().consentimiento).toBe(true)
    expect(screen.getByRole('link', { name: f.privacyLink })).toHaveAttribute('href', '/legal/privacidad')
  })

  it('en el asistente interno no se pide el consentimiento', () => {
    renderStep('internal')

    expect(screen.queryByRole('checkbox', { name: startsWith(f.consentimiento) })).not.toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/steps`
Resultado esperado: FAIL en los cuatro archivos nuevos (no existen los componentes).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/steps/ProfessionRows.tsx`:

```tsx
'use client'

import { Grid, Stack } from '@mui/material'
import { useEffect } from 'react'
import { useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'

import type { Profession } from '../options'
import { professionCount, resizeRows, type CenterForm } from '../schemas/form'

import { CenterTextField, useCenterValues } from './controls'

const f = es.centers.fields

/** Cantidad de una profesión y sus filas (regla 4): las filas siguen a la cantidad y conservan lo ya escrito. */
export function ProfessionRows({ profession }: { profession: Profession }) {
  const { getValues, setValue } = useFormContext<CenterForm>()
  const values = useCenterValues()
  const labels = es.centers.professions[profession.slug]
  const count = professionCount(values[profession.count])

  useEffect(() => {
    if (count === null) return

    const rows = getValues(profession.rows)
    if (rows.length !== count) setValue(profession.rows, resizeRows(rows, count), { shouldDirty: true })
  }, [count, getValues, setValue, profession.rows])

  return (
    <Stack spacing={2}>
      <CenterTextField name={profession.count} label={f.cantidad(labels.plural)} numeric />
      {values[profession.rows].map((_, index) => (
        <Grid container spacing={2} key={index}>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${profession.rows}.${index}.nombre`}
              label={f.row(labels.singular, index + 1, f.rowParts.nombre)}
              required
            />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${profession.rows}.${index}.telefono`}
              label={f.row(labels.singular, index + 1, f.rowParts.telefono)}
              type="tel"
            />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${profession.rows}.${index}.email`}
              label={f.row(labels.singular, index + 1, f.rowParts.email)}
              type="email"
            />
          </Grid>
        </Grid>
      ))}
    </Stack>
  )
}
```

`web/src/features/centers/steps/Step4Fields.tsx`:

```tsx
'use client'

import { Grid, Stack } from '@mui/material'

import { es } from '@/i18n/es'

import { PROFESSIONS } from '../options'
import { visible } from '../schemas/visibility'

import { CenterTextField, ChoiceRadios, OptionCheckboxes, SectionTitle, useCenterValues } from './controls'
import { ProfessionRows } from './ProfessionRows'
import type { StepFieldsProps } from './types'

const f = es.centers.fields
const CONTACTS = ['director', 'supervisor'] as const

/** Paso 4 — Recursos Humanos y Equipo Interdisciplinar (reglas 4 a 7). */
export function Step4Fields({ options }: StepFieldsProps) {
  const values = useCenterValues()

  return (
    <Stack spacing={3}>
      <SectionTitle>{es.centers.sections.figuraProfesional}</SectionTitle>
      {CONTACTS.map(who => (
        <Grid container spacing={2} key={who}>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField name={`${who}.nombre`} label={f[who].nombre} required />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${who}.telefono`}
              label={f.contactSummary(f[who].telefono, f[who].title)}
              type="tel"
              required
            />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${who}.email`}
              label={f.contactSummary(f[who].email, f[who].title)}
              type="email"
              required
            />
          </Grid>
        </Grid>
      ))}
      <OptionCheckboxes
        name="miembros_equipo_profesional"
        label={f.miembros_equipo_profesional}
        options={options.profesiones_centro}
        required
      />
      {PROFESSIONS.filter(profession => visible.profession(values, profession.slug)).map(profession => (
        <ProfessionRows key={profession.slug} profession={profession} />
      ))}
      {visible.otros_profesionales_descripcion(values) && (
        <CenterTextField name="otros_profesionales_descripcion" label={f.otros_profesionales_descripcion} multiline />
      )}
      <OptionCheckboxes
        name="miembros_equipo"
        label={f.miembros_equipo}
        options={options.miembros_equipo_interdisciplinar}
        required
      />
      {visible.otros_miembros(values) && <CenterTextField name="otros_miembros" label={f.otros_miembros} multiline />}
      <ChoiceRadios
        name="periodicidad_reuniones"
        label={f.periodicidad_reuniones}
        options={options.periodicidades_reunion}
        required
        row
      />
      {visible.periodicidad_otras(values) && <CenterTextField name="periodicidad_otras" label={f.periodicidad_otras} />}
      {visible.dias_semana(values) && (
        <OptionCheckboxes name="dias_semana" label={f.dias_semana} options={options.dias_laborables} />
      )}
    </Stack>
  )
}
```

`web/src/features/centers/steps/Step5Fields.tsx`:

```tsx
'use client'

import { Grid, Stack } from '@mui/material'

import { es } from '@/i18n/es'

import { visible } from '../schemas/visibility'

import { CenterTextField, ChoiceRadios, OptionCheckboxes, SectionTitle, useCenterValues, YesNoRadios } from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields

/** Paso 5 — Atención Médica y Prestación Farmacéutica (regla 8; los días con horario son las claves de `horario`). */
export function Step5Fields({ options }: StepFieldsProps) {
  const values = useCenterValues()
  const days = options.dias_semana.filter(day => values.horario_dias.includes(day.value))

  return (
    <Stack spacing={3}>
      <OptionCheckboxes name="horario_dias" label={f.horario} options={options.dias_semana} required />
      {days.map(day => (
        <Stack key={day.value} spacing={1}>
          <SectionTitle>{f.horarioDia(day.label)}</SectionTitle>
          <Grid container spacing={2}>
            <Grid size={{ xs: 6, md: 3 }}>
              <CenterTextField name={`horario.${day.value}.inicio`} label={f.inicio(day.label)} type="time" required />
            </Grid>
            <Grid size={{ xs: 6, md: 3 }}>
              <CenterTextField name={`horario.${day.value}.fin`} label={f.fin(day.label)} type="time" required />
            </Grid>
          </Grid>
        </Stack>
      ))}
      <YesNoRadios name="sistema_informatico_recetas" label={f.sistema_informatico_recetas} />
      <YesNoRadios name="recetas_centro_salud" label={f.recetas_centro_salud} />
      {visible.nombre_centro_salud(values) && (
        <CenterTextField name="nombre_centro_salud" label={f.nombre_centro_salud} required />
      )}
      <ChoiceRadios
        name="nivel_coordinacion"
        label={f.nivel_coordinacion}
        options={options.niveles_coordinacion}
        required
        row
      />
    </Stack>
  )
}
```

`web/src/features/centers/steps/Step6Fields.tsx`:

```tsx
'use client'

import { Autocomplete, Grid, Stack, TextField, Typography } from '@mui/material'
import { Controller, useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'

import { plantasFor } from '../options'
import { plantasCount, type CenterForm } from '../schemas/form'
import { EQUIPMENT_FIELDS } from '../schemas/step6'
import { visible } from '../schemas/visibility'

import { CenterTextField, OptionCheckboxes, SectionTitle, useCenterValues, YesNoRadios } from './controls'
import type { PharmacyOption, StepFieldsProps } from './types'

const f = es.centers.fields
const s = es.centers.sections

function PharmacySelect({ options }: { options: PharmacyOption[] }) {
  const { control, clearErrors } = useFormContext<CenterForm>()

  return (
    <Controller
      name="pharmacy_ids"
      control={control}
      render={({ field, fieldState }) => (
        <Autocomplete
          multiple
          options={options}
          value={options.filter(option => field.value.includes(option.id))}
          onChange={(_, selected) => {
            clearErrors('pharmacy_ids')
            field.onChange(selected.map(option => option.id))
          }}
          onBlur={field.onBlur}
          getOptionLabel={option => (option.foreign ? `${option.name} (${es.centers.foreignPharmacy})` : option.name)}
          getOptionDisabled={option => option.foreign === true}
          isOptionEqualToValue={(option, value) => option.id === value.id}
          renderInput={params => (
            <TextField
              {...params}
              label={f.pharmacy_ids}
              required
              error={!!fieldState.error}
              helperText={fieldState.error?.message}
            />
          )}
        />
      )}
    />
  )
}

/** Paso 6 — Recursos disponibles para el servicio de atención farmacéutica (regla 9). */
export function Step6Fields({ mode, options, pharmacyOptions = [] }: StepFieldsProps) {
  const values = useCenterValues()
  const plantas = plantasFor(plantasCount(values) ?? 0)
  const plantaOptions = options.plantas.filter(option => plantas.includes(option.value))

  return (
    <Stack spacing={3}>
      {mode === 'internal' && <PharmacySelect options={pharmacyOptions} />}
      <SectionTitle>{s.espacios}</SectionTitle>
      <YesNoRadios name="tiene_espacio_farmacia" label={f.tiene_espacio_farmacia} />
      {visible.espacio_farmacia(values) && (
        <>
          <OptionCheckboxes name="ubicacion_farmacia" label={f.ubicacion_farmacia} options={plantaOptions} required />
          <CenterTextField name="superficie_farmacia" label={f.superficie_farmacia} numeric />
          <YesNoRadios name="acceso_sanitario" label={f.acceso_sanitario} />
          <YesNoRadios name="senalizado" label={f.senalizado} />
        </>
      )}
      <SectionTitle>{s.equipamiento}</SectionTitle>
      <Typography variant="body2" color="text.secondary">
        {s.almacen}
      </Typography>
      <Grid container spacing={2}>
        {EQUIPMENT_FIELDS.map(name => (
          <Grid key={name} size={{ xs: 12, md: 6 }}>
            <YesNoRadios name={name} label={f[name]} />
          </Grid>
        ))}
      </Grid>
      <OptionCheckboxes name="custodia" label={f.custodia} options={options.lugares_custodia} required />
      <OptionCheckboxes
        name="sistema_distribucion"
        label={f.sistema_distribucion}
        options={options.sistemas_distribucion}
        required
      />
      <YesNoRadios name="otro_almacen" label={f.otro_almacen} />
      {visible.donde_otro_almacen(values) && <CenterTextField name="donde_otro_almacen" label={f.donde_otro_almacen} />}
    </Stack>
  )
}
```

`web/src/features/centers/steps/Step7Fields.tsx`:

```tsx
'use client'

import { Checkbox, FormControl, FormControlLabel, FormHelperText, Link, Stack } from '@mui/material'
import { Controller, useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'

import type { CenterForm } from '../schemas/form'
import { visible } from '../schemas/visibility'

import {
  CenterTextField,
  ChoiceRadios,
  OptionCheckboxes,
  SectionTitle,
  useCenterValues,
  YesNoRadios,
} from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields
const s = es.centers.sections

/** Regla 22: solo en la invitación pública, y obligatorio. */
function Consent() {
  const { control, clearErrors } = useFormContext<CenterForm>()

  return (
    <Controller
      name="consentimiento"
      control={control}
      render={({ field, fieldState }) => (
        <FormControl error={!!fieldState.error} required>
          <FormControlLabel
            label={f.consentimiento}
            control={
              <Checkbox
                checked={field.value}
                onChange={(_, checked) => {
                  clearErrors('consentimiento')
                  field.onChange(checked)
                }}
              />
            }
          />
          <Link href="/legal/privacidad" target="_blank" rel="noopener noreferrer">
            {f.privacyLink}
          </Link>
          {fieldState.error && <FormHelperText>{fieldState.error.message}</FormHelperText>}
        </FormControl>
      )}
    />
  )
}

/** Paso 7 — Procedimientos relacionados con los medicamentos y el material sanitario (reglas 11 a 22). */
export function Step7Fields({ mode, options }: StepFieldsProps) {
  const values = useCenterValues()

  return (
    <Stack spacing={3}>
      <SectionTitle>{s.obtencion}</SectionTitle>
      <ChoiceRadios
        name="periodicidad_solicitud"
        label={f.periodicidad_solicitud}
        options={options.periodicidades_solicitud}
        required
      />
      {visible.cada_cuantos_dias(values) && (
        <CenterTextField name="cada_cuantos_dias" label={f.cada_cuantos_dias} numeric required />
      )}
      <YesNoRadios name="urgencia_medicacion" label={f.urgencia_medicacion} />
      <CenterTextField name="nombre_responsable_pedidos" label={f.nombre_responsable_pedidos} required />
      <CenterTextField name="cargo_responsable_pedidos" label={f.cargo_responsable_pedidos} required />
      <ChoiceRadios
        name="facturacion_prestacion"
        label={f.facturacion_prestacion}
        options={options.facturaciones_prestacion}
        required
      />
      <ChoiceRadios name="solicitud_oficina" label={f.solicitud_oficina} options={options.medios_solicitud} required />
      {visible.especificar_solicitud(values) && (
        <CenterTextField name="especificar_solicitud" label={f.especificar_solicitud} />
      )}
      <ChoiceRadios
        name="entrega_medicamentos"
        label={f.entrega_medicamentos}
        options={options.frecuencias_entrega}
        required
      />
      {visible.cuantos_dias_entrega(values) && (
        <CenterTextField name="cuantos_dias_entrega" label={f.cuantos_dias_entrega} numeric />
      )}
      <OptionCheckboxes
        name="control_medicacion"
        label={f.control_medicacion}
        options={options.controles_medicacion}
        required
      />
      {visible.especificar_control_medicacion(values) && (
        <CenterTextField name="especificar_control_medicacion" label={f.especificar_control_medicacion} required />
      )}
      <ChoiceRadios
        name="almacenamiento"
        label={f.almacenamiento}
        options={options.criterios_almacenamiento}
        required
      />
      {visible.descripcion_almacenamiento(values) && (
        <CenterTextField name="descripcion_almacenamiento" label={f.descripcion_almacenamiento} multiline />
      )}

      <SectionTitle>{s.distribucion}</SectionTitle>
      <CenterTextField name="distribucion_descripcion" label={f.distribucion_descripcion} multiline />
      <YesNoRadios name="distribucion_sistema_correcto" label={f.distribucion_sistema_correcto} />
      <YesNoRadios name="medicamentos_identificados" label={f.medicamentos_identificados} />
      <ChoiceRadios
        name="medicacion_prepara"
        label={f.medicacion_prepara}
        options={options.frecuencias_preparacion}
        required
      />
      {visible.dias_especificar(values) && (
        <OptionCheckboxes name="dias_especificar" label={f.dias_especificar} options={options.dias_semana} required />
      )}
      <ChoiceRadios name="quien_prepara" label={f.quien_prepara} options={options.preparadores_medicacion} required />
      <ChoiceRadios
        name="revision_medicacion"
        label={f.revision_medicacion}
        options={options.revisiones_medicacion}
        required
      />
      <YesNoRadios name="sistemas_liquidas" label={f.sistemas_liquidas} />

      <SectionTitle>{s.administracion}</SectionTitle>
      <OptionCheckboxes
        name="admin_realiza"
        label={f.admin_realiza}
        options={options.administradores_medicacion}
        required
      />
      <YesNoRadios name="registro_admin" label={f.registro_admin} />
      {visible.registro_admin_detalle(values) && (
        <>
          <ChoiceRadios
            name="especificar_registro_admin"
            label={f.especificar_registro_admin}
            options={options.tipos_registro_admin}
          />
          {visible.especificar_registro_admin_valor(values) && (
            <CenterTextField name="especificar_registro_admin_valor" label={f.especificar_registro_admin_valor} />
          )}
          <OptionCheckboxes
            name="info_registro_admin"
            label={f.info_registro_admin}
            options={options.info_registro_admin}
          />
        </>
      )}
      <YesNoRadios name="auto_admin" label={f.auto_admin} />
      {visible.especificar_auto_admin(values) && (
        <ChoiceRadios
          name="especificar_auto_admin"
          label={f.especificar_auto_admin}
          options={options.tipos_auto_admin}
          required
        />
      )}
      {visible.especificar_auto_admin_valor(values) && (
        <CenterTextField name="especificar_auto_admin_valor" label={f.especificar_auto_admin_valor} />
      )}

      <SectionTitle>{s.destruccion}</SectionTitle>
      <ChoiceRadios
        name="destruccion_medicacion"
        label={f.destruccion_medicacion}
        options={options.destinos_caducada}
        required
      />

      <SectionTitle>{s.archivo}</SectionTitle>
      <ChoiceRadios name="procedimiento" label={f.procedimiento} options={options.procedimientos_archivo} required />
      {visible.tiempo_meses(values) && <CenterTextField name="tiempo_meses" label={f.tiempo_meses} numeric />}
      <OptionCheckboxes name="doc_archivo" label={f.doc_archivo} options={options.documentacion_archivo} required />

      {mode === 'public' && <Consent />}
    </Stack>
  )
}
```

`web/src/features/centers/steps/CenterStepFields.tsx`:

```tsx
'use client'

import type { CenterStep } from '../schemas/form'

import { Step1Fields } from './Step1Fields'
import { Step2Fields } from './Step2Fields'
import { Step3Fields } from './Step3Fields'
import { Step4Fields } from './Step4Fields'
import { Step5Fields } from './Step5Fields'
import { Step6Fields } from './Step6Fields'
import { Step7Fields } from './Step7Fields'
import type { StepFieldsProps } from './types'

/** El paso pedido del asistente. Va dentro de un `FormProvider` de `CenterForm`. */
export function CenterStepFields({ step, ...props }: StepFieldsProps & { step: CenterStep }) {
  switch (step) {
    case 1:
      return <Step1Fields {...props} />
    case 2:
      return <Step2Fields {...props} />
    case 3:
      return <Step3Fields {...props} />
    case 4:
      return <Step4Fields {...props} />
    case 5:
      return <Step5Fields {...props} />
    case 6:
      return <Step6Fields {...props} />
    case 7:
      return <Step7Fields {...props} />
  }
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers/steps && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): pasos 4 a 7 del centro con sus reglas condicionales

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Asistente de alta `/centros/nuevo` con borrador y aviso de cambios sin guardar

**Archivos:**
- Crear:
  - `web/src/features/centers/draft.ts`
  - `web/src/features/centers/useUnsavedChangesGuard.ts`
  - `web/src/features/centers/CenterWizard.tsx`
  - `web/src/features/centers/NewCenterView.tsx`
  - `web/src/app/(app)/(main)/centros/nuevo/page.tsx`
- Test:
  - `web/src/features/centers/draft.test.ts`
  - `web/src/features/centers/useUnsavedChangesGuard.test.tsx`
  - `web/src/features/centers/CenterWizard.test.tsx`

**Interfaces:**
- Consume: `useCenterOptions`, `useCreateCenter` (tarea 2); `centerLimitReached`, `PlanLimitNotice` (tarea 2); `newCenterForm`, `stepIssues`, `showIssues`, `firstInvalidStep`, `toCenterPayload`, `applyCenterErrors` (tareas 3 y 4); `CenterStepFields` (tarea 6).
- Produce:
  - `draftKey(tenantId, userId)`, `readDraftRaw(key)`, `parseDraft(raw) → CenterDraft | null`, `saveDraft(key, draft)`, `clearDraft(key)`; `type CenterDraft = { step: CenterStep; values: CenterForm }`. Todo tolera un `sessionStorage` que falla.
  - `useUnsavedChangesGuard(active, message)`: con `active`, avisa al cerrar o recargar (`beforeunload`) y pide confirmación al seguir un enlace interno.
  - `<CenterWizard />`: el asistente de alta (solo cliente).
  - `<NewCenterView />`: carga `CenterWizard` con `next/dynamic` y `ssr: false` (el borrador vive en `sessionStorage`; así el primer render ya puede leerlo sin desajustes de hidratación).
  - Página `/centros/nuevo` (`centers.create`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centers/draft.test.ts`:

```ts
import { makeCenter } from '@/test/fixtures'

import { clearDraft, draftKey, parseDraft, readDraftRaw, saveDraft } from './draft'
import { centerToForm, emptyCenterForm } from './schemas/form'

describe('borrador del asistente', () => {
  beforeEach(() => sessionStorage.clear())
  afterEach(() => vi.restoreAllMocks())

  it('guarda, lee y borra por cliente y usuario', () => {
    const key = draftKey(1, 2)
    const draft = { step: 3 as const, values: centerToForm(makeCenter()) }

    saveDraft(key, draft)
    expect(key).toBe('gesfar.center-draft.1.2')
    expect(parseDraft(readDraftRaw(key))).toEqual(draft)

    clearDraft(key)
    expect(readDraftRaw(key)).toBeNull()
  })

  it('descarta lo que no es un borrador y completa los campos que falten', () => {
    expect(parseDraft(null)).toBeNull()
    expect(parseDraft('no es json')).toBeNull()
    expect(parseDraft(JSON.stringify({ step: 9, values: {} }))).toBeNull()
    expect(parseDraft(JSON.stringify({ step: 2, values: { nombre_centro: 'Olivos' } }))).toEqual({
      step: 2,
      values: { ...emptyCenterForm(), nombre_centro: 'Olivos' },
    })
  })

  it('si el almacenamiento falla, no hay borrador y no se rompe nada', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('bloqueado')
    })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('cuota')
    })

    expect(readDraftRaw('x')).toBeNull()
    expect(() => saveDraft('x', { step: 1, values: emptyCenterForm() })).not.toThrow()
  })
})
```

`web/src/features/centers/useUnsavedChangesGuard.test.tsx`:

```tsx
import { fireEvent, render, screen } from '@testing-library/react'

import { useUnsavedChangesGuard } from './useUnsavedChangesGuard'

const onLinkClick = vi.fn()

function Page({ active }: { active: boolean }) {
  useUnsavedChangesGuard(active, '¿Salir?')

  // El `preventDefault` evita que jsdom intente navegar cuando el enlace sí sigue adelante.
  return (
    <div
      onClick={event => {
        event.preventDefault()
        onLinkClick()
      }}
    >
      <a href="/otra">Otra página</a>
      <a href="/otra" target="_blank">Nueva pestaña</a>
    </div>
  )
}

describe('useUnsavedChangesGuard', () => {
  beforeEach(() => vi.clearAllMocks())
  afterEach(() => vi.restoreAllMocks())

  it('con cambios pide confirmación antes de seguir un enlace y lo cancela si no se acepta', () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    render(<Page active />)

    const event = fireEvent.click(screen.getByRole('link', { name: 'Otra página' }))

    expect(confirm).toHaveBeenCalledWith('¿Salir?')
    expect(event).toBe(false)
    expect(onLinkClick).not.toHaveBeenCalled()
  })

  it('si se acepta, deja seguir; las pestañas nuevas no preguntan', () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    render(<Page active />)

    fireEvent.click(screen.getByRole('link', { name: 'Nueva pestaña' }))
    expect(confirm).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('link', { name: 'Otra página' }))
    expect(onLinkClick).toHaveBeenCalledTimes(2)
  })

  it('avisa al cerrar o recargar la pestaña, y sin cambios no hace nada', () => {
    const { rerender } = render(<Page active />)
    const leaving = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(leaving)
    expect(leaving.defaultPrevented).toBe(true)

    rerender(<Page active={false} />)
    const confirm = vi.spyOn(window, 'confirm')
    const again = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(again)
    fireEvent.click(screen.getByRole('link', { name: 'Otra página' }))

    expect(again.defaultPrevented).toBe(false)
    expect(confirm).not.toHaveBeenCalled()
  })
})
```

`web/src/features/centers/CenterWizard.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeCenter, makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { CenterWizard } from './CenterWizard'
import { draftKey } from './draft'
import { toCenterPayload } from './schemas'
import { centerToForm } from './schemas/form'

const create = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCenterOptions: () => ({ data: makeCenterOptions(), isPending: false, error: null, refetch: vi.fn() }),
  useCreateCenter: () => ({ mutateAsync: create, isPending: false }),
}))

const t = es.centers
const f = t.fields
const KEY = draftKey(1, 1)
const title = (step: number) => screen.getByRole('heading', { name: t.stepTitles[step - 1] })
const yes = (label: string) =>
  userEvent.click(within(screen.getByRole('radiogroup', { name: startsWith(label) })).getByLabelText(es.common.yes))

function storeDraft(step: number) {
  sessionStorage.setItem(KEY, JSON.stringify({ step, values: centerToForm(makeCenter()) }))
}

async function fillStep1() {
  await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) }), 'Residencia Sol')
  await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.zip) }), '46001')
  await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.tipos_centro) }))
  await userEvent.click(screen.getByRole('option', { name: 'Residencia' }))
  await userEvent.keyboard('{Escape}')
  await userEvent.click(within(screen.getByRole('radiogroup', { name: startsWith(f.gestion) })).getByLabelText('Pública'))
  await userEvent.click(
    within(screen.getByRole('radiogroup', { name: startsWith(f.titularidad) })).getByLabelText('Pública')
  )
  for (const name of [f.plazas_autorizadas, f.media_ocupacion, f.plazas_ocupadas]) {
    await userEvent.type(screen.getByRole('textbox', { name: startsWith(name) }), '30')
  }
  await yes(f.actividad_sanitaria)
  await yes(f.deposito_medicamentos)
  await yes(f.servicio_farmacia)
}

describe('CenterWizard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    sessionStorage.clear()
    // Con plazas de centros libres (el `makeAccount()` por defecto tiene 0 de 0): el caso sin plazas tiene su prueba.
    account = makeAccount({
      permissions: ['centers.view', 'centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 3, users: 5 },
        usage: { pharmacies: 1, centers: 0, users: 1 },
      },
    })
  })

  it('«Continuar» valida el paso y «Atrás» no pierde lo escrito', async () => {
    render(<CenterWizard />)

    expect(screen.getByRole('combobox', { name: startsWith(f.status) })).toHaveTextContent('Activo')
    expect(screen.queryByText(t.limitStartsPending)).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.next }))
    expect(title(1)).toBeInTheDocument()
    expect(screen.getAllByText(es.validation.required).length).toBeGreaterThan(0)

    await fillStep1()
    await userEvent.click(screen.getByRole('button', { name: t.next }))
    expect(title(2)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.back }))
    expect(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) })).toHaveValue('Residencia Sol')
  })

  it('recupera el borrador y crea el centro con un único POST', async () => {
    storeDraft(7)
    create.mockResolvedValue(makeCenter({ id: 9 }))
    render(<CenterWizard />)

    expect(screen.getByText(t.draftFound)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    expect(title(7)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(create).toHaveBeenCalledTimes(1)
    expect(create).toHaveBeenCalledWith(toCenterPayload(centerToForm(makeCenter()), 'internal'))
    expect(push).toHaveBeenCalledWith('/centros/9')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.created, { variant: 'success' })
    expect(sessionStorage.getItem(KEY)).toBeNull()
  })

  it('«Empezar de cero» descarta el borrador', async () => {
    storeDraft(4)
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftDiscard }))

    expect(screen.queryByText(t.draftFound)).not.toBeInTheDocument()
    expect(sessionStorage.getItem(KEY)).toBeNull()
    expect(title(1)).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) })).toHaveValue('')
  })

  it('un 422 lleva al primer paso con error y lo pinta en su campo', async () => {
    storeDraft(7)
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
        'medicos.0.nombre': ['Falta el nombre.'],
        zip: ['El código postal no es válido.'],
      })
    )
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(title(1)).toBeInTheDocument()
    expect(screen.getByText('El código postal no es válido.')).toBeInTheDocument()
    expect(push).not.toHaveBeenCalled()
  })

  it('si la API dice que no quedan plazas, vuelve al estado con el aviso del plan', async () => {
    storeDraft(7)
    create.mockRejectedValue(new ApiError(422, 'PLAN_LIMIT_REACHED', 'Límite'))
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(title(1)).toBeInTheDocument()
    expect(screen.getByRole('alert')).toHaveTextContent(es.plan.centersReached)
    expect(screen.getByText(t.validation.statusLimit)).toBeInTheDocument()
  })

  it('sin plazas de centros activos empieza como «Pendiente» y lo explica', () => {
    // El uso de la sesión cuenta los activos de todo el cliente: vale aunque quien crea no vea todas las farmacias.
    account = makeAccount({
      permissions: ['centers.view', 'centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 2, users: 5 },
        usage: { pharmacies: 1, centers: 2, users: 1 },
      },
    })
    render(<CenterWizard />)

    expect(screen.getByRole('combobox', { name: startsWith(f.status) })).toHaveTextContent('Pendiente')
    expect(screen.getByText(t.limitStartsPending)).toBeInTheDocument()
  })

  it('con cambios sin guardar pregunta antes de salir por «Cancelar»', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    render(<CenterWizard />)

    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) }), 'Res')
    await userEvent.click(screen.getByRole('link', { name: es.common.cancel }))

    expect(confirm).toHaveBeenCalledWith(t.unsavedConfirm)
    confirm.mockRestore()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/draft.test.ts src/features/centers/useUnsavedChangesGuard.test.tsx src/features/centers/CenterWizard.test.tsx`
Resultado esperado: FAIL (no existen los módulos).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/draft.ts`:

```ts
import { CENTER_STEPS, emptyCenterForm, type CenterForm, type CenterStep } from './schemas/form'

export type CenterDraft = { step: CenterStep; values: CenterForm }

/** El borrador es de la pestaña (`sessionStorage`) y de cada usuario de cada cliente. */
export function draftKey(tenantId: number, userId: number): string {
  return `gesfar.center-draft.${tenantId}.${userId}`
}

/** Texto guardado, o `null`. Un almacenamiento que falla (modo privado, bloqueado) es «sin borrador». */
export function readDraftRaw(key: string): string | null {
  try {
    return window.sessionStorage.getItem(key)
  } catch {
    return null
  }
}

export function parseDraft(raw: string | null): CenterDraft | null {
  if (!raw) return null

  try {
    const data: unknown = JSON.parse(raw)

    if (typeof data !== 'object' || data === null) return null

    const { step, values } = data as { step?: unknown; values?: unknown }
    const validStep = CENTER_STEPS.find(candidate => candidate === step)

    if (validStep === undefined || typeof values !== 'object' || values === null) return null

    // Se completa con el formulario vacío por si el borrador es de una versión con menos campos.
    return { step: validStep, values: { ...emptyCenterForm(), ...(values as Partial<CenterForm>) } }
  } catch {
    return null
  }
}

export function saveDraft(key: string, draft: CenterDraft): void {
  try {
    window.sessionStorage.setItem(key, JSON.stringify(draft))
  } catch {
    // Sin almacenamiento disponible no hay borrador; el asistente sigue funcionando.
  }
}

export function clearDraft(key: string): void {
  try {
    window.sessionStorage.removeItem(key)
  } catch {
    // Igual que al guardar.
  }
}
```

`web/src/features/centers/useUnsavedChangesGuard.ts`:

```ts
'use client'

import { useEffect } from 'react'

/**
 * Con cambios sin guardar (`active`): el navegador avisa al cerrar o recargar, y seguir un enlace interno pide
 * confirmación. El App Router no tiene eventos de navegación, así que se interceptan los clics en enlaces en fase de
 * captura, antes de que `next/link` navegue. Las navegaciones por código (`router.push` tras guardar) no preguntan.
 */
export function useUnsavedChangesGuard(active: boolean, message: string): void {
  useEffect(() => {
    if (!active) return

    const onBeforeUnload = (event: BeforeUnloadEvent) => {
      event.preventDefault()
      // Navegadores antiguos solo avisan si se asigna un valor.
      event.returnValue = ''
    }

    const onClick = (event: MouseEvent) => {
      if (event.defaultPrevented || event.button !== 0) return
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return

      const anchor = event.target instanceof Element ? event.target.closest('a[href]') : null

      if (!(anchor instanceof HTMLAnchorElement) || anchor.target === '_blank' || anchor.hasAttribute('download')) return

      const url = new URL(anchor.href, window.location.href)
      const here = window.location

      if (url.origin !== here.origin) return
      if (url.pathname === here.pathname && url.search === here.search) return

      if (!window.confirm(message)) {
        event.preventDefault()
        event.stopPropagation()
      }
    }

    window.addEventListener('beforeunload', onBeforeUnload)
    document.addEventListener('click', onClick, true)

    return () => {
      window.removeEventListener('beforeunload', onBeforeUnload)
      document.removeEventListener('click', onClick, true)
    }
  }, [active, message])
}
```

`web/src/features/centers/CenterWizard.tsx`:

```tsx
'use client'

import {
  Alert,
  Button,
  Card,
  CardContent,
  CircularProgress,
  Stack,
  Step,
  StepLabel,
  Stepper,
  Typography,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useEffect, useState } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import { LoadError } from '@/components/feedback/LoadError'
import { centerLimitReached } from '@/features/billing/limits'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { CenterOptions } from '@/lib/api/types'

import { useCenterOptions, useCreateCenter } from './api'
import { clearDraft, draftKey, parseDraft, readDraftRaw, saveDraft, type CenterDraft } from './draft'
import { firstInvalidStep, showIssues, stepIssues, toCenterPayload, type StepContext } from './schemas'
import { applyCenterErrors } from './schemas/errors'
import { newCenterForm, type CenterForm, type CenterStep } from './schemas/form'
import { CenterStepFields } from './steps/CenterStepFields'
import { useUnsavedChangesGuard } from './useUnsavedChangesGuard'

const t = es.centers
const CTX: StepContext = { mode: 'internal' }

/** Asistente de alta (spec §4): solo se monta en el cliente (`NewCenterView`), porque lee el borrador al empezar. */
export function CenterWizard() {
  const options = useCenterOptions()

  if (options.isPending) return <CircularProgress aria-label={es.common.loading} />
  if (options.error || !options.data) return <LoadError error={options.error} onRetry={options.refetch} />

  return <WizardForm options={options.data} />
}

function WizardForm({ options }: { options: CenterOptions }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session } = useSession()
  const account = session?.account
  const pharmacies = account?.pharmacies ?? []
  const key = account?.tenant ? draftKey(account.tenant.id, account.user.id) : null

  const [foundDraft, setFoundDraft] = useState<CenterDraft | null>(() => (key ? parseDraft(readDraftRaw(key)) : null))
  const [step, setStep] = useState<CenterStep>(1)
  const [planLimitError, setPlanLimitError] = useState(false)
  const [created, setCreated] = useState(false)
  const form = useForm<CenterForm>({ defaultValues: newCenterForm(pharmacies) })
  const { getValues, setValue, reset, setError, clearErrors, subscribe, formState } = form
  const create = useCreateCenter()

  // Uso del plan de la sesión (`billing.usage.centers`: activos de todo el cliente).
  const limitReached = centerLimitReached(account)

  useUnsavedChangesGuard(formState.isDirty && !created, t.unsavedConfirm)

  // Sin plazas de centros activos, el alta empieza como «Pendiente», que no ocupa plaza (spec §4).
  useEffect(() => {
    if (limitReached && getValues('status') === 'active') setValue('status', 'pending')
  }, [limitReached, getValues, setValue])

  // El borrador se guarda en cada cambio, pero no antes de decidir qué hacer con uno anterior (no se pisa).
  useEffect(() => {
    if (!key || foundDraft) return

    return subscribe({
      formState: { values: true, isDirty: true },
      callback: ({ values, isDirty }) => {
        if (isDirty) saveDraft(key, { step, values })
      },
    })
  }, [key, foundDraft, step, subscribe])

  const goTo = (next: CenterStep) => {
    setStep(next)
    if (key && !foundDraft && formState.isDirty) saveDraft(key, { step: next, values: getValues() })
  }

  const validate = (target: CenterStep): boolean => {
    clearErrors()
    const issues = stepIssues(target, getValues(), CTX)
    showIssues(issues, setError)

    return issues.length === 0
  }

  const restore = () => {
    if (!foundDraft) return

    reset(foundDraft.values)
    setStep(foundDraft.step)
    setFoundDraft(null)
  }

  const discard = () => {
    if (key) clearDraft(key)
    setFoundDraft(null)
  }

  const next = () => {
    if (validate(step)) goTo((step + 1) as CenterStep)
  }

  const submit = async () => {
    const values = getValues()
    const invalid = firstInvalidStep(values, CTX)

    if (invalid !== null) {
      goTo(invalid)
      validate(invalid)

      return
    }

    setPlanLimitError(false)

    try {
      const center = await create.mutateAsync(toCenterPayload(values, 'internal'))
      setCreated(true)
      if (key) clearDraft(key)
      enqueueSnackbar(t.created, { variant: 'success' })
      router.push(`/centros/${center.id}`)
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'PLAN_LIMIT_REACHED') {
        setPlanLimitError(true)
        goTo(1)
        setError('status', { type: 'server', message: t.validation.statusLimit })

        return
      }

      // Un único POST con los 7 pasos: se vuelve al primer paso con errores y se pintan en su campo.
      const first = applyCenterErrors(apiError, setError)
      if (first !== null) goTo(first)
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  }

  return (
    <FormProvider {...form}>
      <Stack
        component="form"
        spacing={3}
        noValidate
        onSubmit={event => {
          event.preventDefault()
          if (step === 7) void submit()
          else next()
        }}
      >
        {foundDraft && (
          <Alert
            severity="info"
            action={
              <Stack direction="row" spacing={1}>
                <Button color="inherit" size="small" onClick={restore}>
                  {t.draftRestore}
                </Button>
                <Button color="inherit" size="small" onClick={discard}>
                  {t.draftDiscard}
                </Button>
              </Stack>
            }
          >
            {t.draftFound}
          </Alert>
        )}
        {(limitReached || planLimitError) && (
          <Stack spacing={1}>
            <PlanLimitNotice resource="centers" />
            {limitReached && (
              <Typography variant="body2" color="text.secondary">
                {t.limitStartsPending}
              </Typography>
            )}
          </Stack>
        )}
        <Stepper activeStep={step - 1} alternativeLabel sx={{ display: { xs: 'none', md: 'flex' } }}>
          {t.steps.map(label => (
            <Step key={label}>
              <StepLabel>{label}</StepLabel>
            </Step>
          ))}
        </Stepper>
        <Card>
          <CardContent>
            <Stack spacing={3}>
              <Typography variant="h2">{t.stepTitles[step - 1]}</Typography>
              <CenterStepFields step={step} mode="internal" options={options} pharmacyOptions={pharmacies} />
            </Stack>
          </CardContent>
        </Card>
        <Stack direction="row" justifyContent="space-between" spacing={2}>
          <Button component={Link} href="/centros">
            {es.common.cancel}
          </Button>
          <Stack direction="row" spacing={1}>
            {step > 1 && <Button onClick={() => goTo((step - 1) as CenterStep)}>{t.back}</Button>}
            <Button type="submit" variant="contained" disabled={create.isPending}>
              {step === 7 ? t.create : t.next}
            </Button>
          </Stack>
        </Stack>
      </Stack>
    </FormProvider>
  )
}
```

`web/src/features/centers/NewCenterView.tsx`:

```tsx
'use client'

import { CircularProgress } from '@mui/material'
import dynamic from 'next/dynamic'

import { es } from '@/i18n/es'

/** El asistente lee el borrador de `sessionStorage` en su primer render: se monta solo en el cliente. */
const CenterWizard = dynamic(() => import('./CenterWizard').then(mod => mod.CenterWizard), {
  ssr: false,
  loading: () => <CircularProgress aria-label={es.common.loading} />,
})

export function NewCenterView() {
  return <CenterWizard />
}
```

`web/src/app/(app)/(main)/centros/nuevo/page.tsx`:

```tsx
import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { NewCenterView } from '@/features/centers/NewCenterView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.centers.new }

export default async function NewCenterPage() {
  await requireTenantPermission('centers.create')

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.centers.new}</Typography>
      <NewCenterView />
    </Stack>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde y sin avisos de `react-hooks` en `CenterWizard.tsx`.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): asistente de alta de centros con borrador y aviso de cambios sin guardar

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Edición por pasos `/centros/[id]/editar?paso=N`

**Archivos:**
- Crear:
  - `web/src/features/centers/CenterStepEditor.tsx`
  - `web/src/app/(app)/(main)/centros/[id]/editar/page.tsx`
- Test:
  - `web/src/features/centers/CenterStepEditor.test.tsx`

**Interfaces:**
- Consume: `useCenter`, `useCenterOptions`, `useUpdateCenterStep` (tarea 2); `centerToForm`, `parseStep`, `CENTER_STEPS`, `stepIssues`, `showIssues`, `stepPayload`, `applyCenterErrors` (tareas 3 y 4); `CenterStepFields`, `PharmacyOption` (tareas 5 y 6); `useUnsavedChangesGuard` (tarea 7); `PlanLimitNotice`.
- Produce:
  - `<CenterStepEditor id initialStep />`: el mismo asistente con navegación libre entre pasos (`Stepper` `nonLinear`), «Guardar paso» (`PUT /centers/{id}/steps/{n}`), aviso al cambiar de paso o salir con cambios, y la URL al día (`?paso=N`, con `router.replace`).
  - Página `/centros/[id]/editar` (`centers.update`), que lee `?paso` con `parseStep`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centers/CenterStepEditor.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { Center } from '@/lib/api/types'
import { makeAccount, makeCenter, makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { CenterStepEditor } from './CenterStepEditor'

const save = vi.fn()
const replace = vi.fn()
const enqueueSnackbar = vi.fn()
let center: Center = makeCenter()

vi.mock('next/navigation', () => ({ useRouter: () => ({ replace, push: vi.fn() }) }))
vi.mock('next-auth/react', () => ({
  useSession: () => ({ data: { account: makeAccount({ permissions: ['centers.view', 'centers.update'] }) } }),
}))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCenter: () => ({ data: center, isPending: false, error: null, refetch: vi.fn() }),
  useCenterOptions: () => ({ data: makeCenterOptions(), isPending: false, error: null, refetch: vi.fn() }),
  useUpdateCenterStep: () => ({ mutateAsync: save, isPending: false }),
}))

const t = es.centers
const f = t.fields
const title = (step: number) => screen.getByRole('heading', { name: t.stepTitles[step - 1] })
const saveStep = () => userEvent.click(screen.getByRole('button', { name: t.saveStep }))

describe('CenterStepEditor', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    center = makeCenter()
  })

  it('abre el paso de la URL y guarda solo sus campos', async () => {
    save.mockResolvedValue(
      makeCenter({ tipologia: ['mayores_autonomos', 'otros'], tipologia_especificar: 'Salud mental' })
    )
    render(<CenterStepEditor id={5} initialStep={2} />)

    expect(title(2)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('checkbox', { name: 'Otros' }))
    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.tipologia_especificar) }), 'Salud mental')
    await saveStep()

    expect(save).toHaveBeenCalledWith({
      step: 2,
      payload: { tipologia: ['mayores_autonomos', 'otros'], tipologia_especificar: 'Salud mental' },
    })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.stepSaved, { variant: 'success' })
  })

  it('valida el paso antes de guardar', async () => {
    render(<CenterStepEditor id={5} initialStep={1} />)

    await userEvent.clear(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) }))
    await saveStep()

    expect(save).not.toHaveBeenCalled()
    expect(screen.getByText(es.validation.required)).toBeInTheDocument()
  })

  it('pinta en su campo el 422 de la API para ese paso', async () => {
    save.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', {
        numero_plantas: ['Quita antes esa planta de la ubicación de la farmacia.'],
      })
    )
    render(<CenterStepEditor id={5} initialStep={3} />)

    await saveStep()

    expect(screen.getByText('Quita antes esa planta de la ubicación de la farmacia.')).toBeInTheDocument()
  })

  it('con «Solo planta baja» el 422 de numero_plantas se ve bajo el interruptor', async () => {
    center = makeCenter({ numero_plantas: 0, camas_por_planta: { planta_baja: 20 } })
    save.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', {
        numero_plantas: ['Quita antes esa planta de la ubicación de la farmacia.'],
      })
    )
    render(<CenterStepEditor id={5} initialStep={3} />)

    await saveStep()

    expect(screen.getByText('Quita antes esa planta de la ubicación de la farmacia.')).toBeInTheDocument()
  })

  it('pasar a «Activo» sin plazas muestra el aviso del plan', async () => {
    center = makeCenter({ status: 'pending' })
    save.mockRejectedValue(new ApiError(422, 'PLAN_LIMIT_REACHED', 'Límite'))
    render(<CenterStepEditor id={5} initialStep={1} />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.status) }))
    await userEvent.click(screen.getByRole('option', { name: 'Activo' }))
    await saveStep()

    expect(screen.getByRole('alert')).toHaveTextContent(es.plan.centersReached)
    expect(screen.getByText(t.validation.statusLimit)).toBeInTheDocument()
  })

  it('al cambiar de paso con cambios pide confirmación y actualiza la URL', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true)
    render(<CenterStepEditor id={5} initialStep={1} />)

    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) }), ' II')
    await userEvent.click(screen.getByRole('button', { name: new RegExp(t.steps[1]) }))
    expect(confirm).toHaveBeenCalledWith(t.unsavedStep)
    expect(title(1)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: new RegExp(t.steps[1]) }))
    expect(title(2)).toBeInTheDocument()
    expect(replace).toHaveBeenCalledWith('/centros/5/editar?paso=2', { scroll: false })
    confirm.mockRestore()
  })

  it('una farmacia del centro que no está en la sesión (desfasada) se muestra desactivada y se reenvía', async () => {
    center = makeCenter({
      pharmacies: [
        { id: 10, name: 'Farmacia Centro' },
        { id: 12, name: 'Farmacia Sur' },
      ],
    })
    save.mockResolvedValue(center)
    render(<CenterStepEditor id={5} initialStep={6} />)

    expect(screen.getByText(`Farmacia Sur (${t.foreignPharmacy})`)).toBeInTheDocument()
    await saveStep()

    expect(save).toHaveBeenCalledWith({
      step: 6,
      payload: expect.objectContaining({ pharmacy_ids: [10, 12] }),
    })
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/CenterStepEditor.test.tsx`
Resultado esperado: FAIL (no existe `./CenterStepEditor`).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/CenterStepEditor.tsx`:

```tsx
'use client'

import {
  Button,
  Card,
  CardContent,
  CircularProgress,
  Stack,
  Step,
  StepButton,
  Stepper,
  Typography,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import { LoadError } from '@/components/feedback/LoadError'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Center, CenterOptions } from '@/lib/api/types'

import { useCenter, useCenterOptions, useUpdateCenterStep } from './api'
import { showIssues, stepIssues, stepPayload, type StepContext } from './schemas'
import { applyCenterErrors } from './schemas/errors'
import { CENTER_STEPS, centerToForm, type CenterForm, type CenterStep } from './schemas/form'
import { CenterStepFields } from './steps/CenterStepFields'
import type { PharmacyOption } from './steps/types'
import { useUnsavedChangesGuard } from './useUnsavedChangesGuard'

const t = es.centers
const CTX: StepContext = { mode: 'internal' }

export function CenterStepEditor({ id, initialStep }: { id: number; initialStep: CenterStep }) {
  const center = useCenter(id)
  const options = useCenterOptions()

  if (center.isPending || options.isPending) return <CircularProgress aria-label={es.common.loading} />
  if (center.error || !center.data) return <LoadError error={center.error} onRetry={center.refetch} />
  if (options.error || !options.data) return <LoadError error={options.error} onRetry={options.refetch} />

  return <StepEditorForm key={center.data.id} center={center.data} options={options.data} initialStep={initialStep} />
}

function StepEditorForm({
  center,
  options,
  initialStep,
}: {
  center: Center
  options: CenterOptions
  initialStep: CenterStep
}) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session } = useSession()
  const [step, setStep] = useState<CenterStep>(initialStep)
  const [planLimit, setPlanLimit] = useState(false)
  // El formulario lleva la ficha completa: las reglas que cruzan pasos usan lo guardado del otro paso (anexo).
  const form = useForm<CenterForm>({ defaultValues: centerToForm(center) })
  const { getValues, reset, setError, clearErrors, formState } = form
  const save = useUpdateCenterStep(center.id)

  useUnsavedChangesGuard(formState.isDirty, t.unsavedConfirm)

  // Farmacias elegibles: las de la sesión. La API solo devuelve las farmacias del centro que ve quien consulta (y
  // conserva las demás por su cuenta); si la sesión está desfasada y llega una que no está en ella, se muestra
  // desactivada y se reenvía, como en `UserForm`.
  const own = session?.account?.pharmacies ?? []
  const ownIds = new Set(own.map(pharmacy => pharmacy.id))
  const pharmacyOptions: PharmacyOption[] = [
    ...own,
    ...center.pharmacies.filter(pharmacy => !ownIds.has(pharmacy.id)).map(pharmacy => ({ ...pharmacy, foreign: true })),
  ]

  const goTo = (next: CenterStep) => {
    if (next === step) return
    if (formState.isDirty && !window.confirm(t.unsavedStep)) return

    reset(centerToForm(center))
    setPlanLimit(false)
    setStep(next)
    router.replace(`/centros/${center.id}/editar?paso=${next}`, { scroll: false })
  }

  const submit = async () => {
    clearErrors()
    const values = getValues()
    const issues = stepIssues(step, values, CTX)

    if (issues.length > 0) {
      showIssues(issues, setError)

      return
    }

    setPlanLimit(false)

    try {
      const saved = await save.mutateAsync({ step, payload: stepPayload(step, values, 'internal') })
      reset(centerToForm(saved))
      enqueueSnackbar(t.stepSaved, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'PLAN_LIMIT_REACHED') {
        setPlanLimit(true)
        setError('status', { type: 'server', message: t.validation.statusLimit })

        return
      }

      if (applyCenterErrors(apiError, setError, step) === null) enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  }

  return (
    <FormProvider {...form}>
      <Stack
        component="form"
        spacing={3}
        noValidate
        onSubmit={event => {
          event.preventDefault()
          void submit()
        }}
      >
        <Stack
          direction={{ xs: 'column', sm: 'row' }}
          justifyContent="space-between"
          alignItems={{ sm: 'center' }}
          spacing={2}
        >
          <Typography variant="h1">{t.editTitle(center.nombre_centro)}</Typography>
          <Button component={Link} href={`/centros/${center.id}`}>
            {t.backToDetail}
          </Button>
        </Stack>
        {planLimit && <PlanLimitNotice resource="centers" />}
        <Stepper nonLinear activeStep={step - 1} alternativeLabel>
          {CENTER_STEPS.map(candidate => (
            <Step key={candidate}>
              <StepButton onClick={() => goTo(candidate)}>{t.steps[candidate - 1]}</StepButton>
            </Step>
          ))}
        </Stepper>
        <Card>
          <CardContent>
            <Stack spacing={3}>
              <Typography variant="h2">{t.stepTitles[step - 1]}</Typography>
              <CenterStepFields step={step} mode="internal" options={options} pharmacyOptions={pharmacyOptions} />
            </Stack>
          </CardContent>
        </Card>
        <Stack direction="row" justifyContent="flex-end">
          <Button type="submit" variant="contained" disabled={save.isPending}>
            {t.saveStep}
          </Button>
        </Stack>
      </Stack>
    </FormProvider>
  )
}
```

`web/src/app/(app)/(main)/centros/[id]/editar/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { CenterStepEditor } from '@/features/centers/CenterStepEditor'
import { parseStep } from '@/features/centers/schemas/form'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.centers.edit }

export default async function EditCenterPage({
  params,
  searchParams,
}: {
  params: Promise<{ id: string }>
  searchParams: Promise<{ paso?: string | string[] }>
}) {
  await requireTenantPermission('centers.update')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <CenterStepEditor id={id} initialStep={parseStep((await searchParams).paso)} />
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): edición de centros paso a paso

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 9: Listado `/centros` con papelera y restauración; entrada en el menú

**Archivos:**
- Crear:
  - `web/src/features/centers/columns.tsx`
  - `web/src/features/centers/RestorePharmaciesDialog.tsx`
  - `web/src/features/centers/CentersTable.tsx`
  - `web/src/app/(app)/(main)/centros/page.tsx`
- Modificar:
  - `web/src/features/navigation/nav.ts`
- Test:
  - `web/src/features/centers/CentersTable.test.tsx`
  - `web/src/features/navigation/nav.test.ts` (adaptar)

**Interfaces:**
- Consume: `useServerList`, `DataTable`, `FilterSelect`, `LinkCell`, `StatusChip`; `useCenters`, `useCenterOptions`, `useRestoreCenter` (tarea 2); `optionLabel`, `STATUS_COLORS` (tarea 1); `PlanLimitNotice`.
- Produce:
  - `centerColumns({options, trashed?, onRestore?, restoring?}) → GridColDef<CenterListItem>[]`: Centro (foto + `LinkCell`, o texto en la papelera), Ciudad, Farmacias, Plazas (ocupadas/autorizadas), Estado (chip con la etiqueta del catálogo) y, en la papelera, «Restaurar». Ordenables: `nombre_centro`, `ciudad`, `status` (el orden por defecto `-created_at` no necesita columna: el `DataGrid` en modo servidor lo envía tal cual).
  - `<RestorePharmaciesDialog message pharmacies loading onConfirm onClose />`: elige farmacias para restaurar un centro que se ha quedado sin ellas.
  - `<CentersTable />` y la página `/centros` (`centers.view`).
  - Entrada «Centros» en `tenantNav` (`centers.view`) tras «Farmacias».
  - El botón «Invitar centro» lo añade 4C junto a «Nuevo centro».

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centers/CentersTable.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeCenterListItem, makeCenterOptions } from '@/test/fixtures'

import type { CenterListParams } from './api'
import { CentersTable } from './CentersTable'

const useCenters = vi.fn()
const restore = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCenters: (params: CenterListParams) => useCenters(params),
  useCenterOptions: () => ({ data: makeCenterOptions() }),
  useRestoreCenter: () => ({ mutateAsync: restore, isPending: false }),
}))

const t = es.centers
const lastParams = () => useCenters.mock.calls.at(-1)?.[0] as CenterListParams

describe('CentersTable', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useCenters.mockReturnValue({
      data: { data: [makeCenterListItem()], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
    account = makeAccount({ permissions: ['centers.view', 'centers.create', 'centers.delete'] })
  })

  it('enlaza cada centro a su ficha, con plazas, farmacias y estado del catálogo', () => {
    render(<CentersTable />)

    expect(screen.getByRole('link', { name: 'Residencia Los Olivos' })).toHaveAttribute('href', '/centros/5')
    expect(screen.getByText('40/50')).toBeInTheDocument()
    expect(screen.getByText('Farmacia Centro')).toBeInTheDocument()
    expect(screen.getByText('Activo')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.new })).toHaveAttribute('href', '/centros/nuevo')
    expect(lastParams()).toMatchObject({ sort: '-created_at', filters: { status: '', pharmacy: '', trashed: '' } })
  })

  it('solo permite ordenar por las columnas que admite la API', () => {
    render(<CentersTable />)

    const sortable = screen
      .getAllByRole('columnheader')
      .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
      .map(header => header.getAttribute('data-field'))

    expect(sortable).toEqual(['nombre_centro', 'ciudad', 'status'])
  })

  it('sin centers.delete no hay papelera ni «Nuevo centro» sin centers.create', () => {
    account = makeAccount({ permissions: ['centers.view'] })
    render(<CentersTable />)

    expect(screen.queryByRole('switch', { name: t.showTrashed })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: t.new })).not.toBeInTheDocument()
  })

  it('«Ver eliminados» pide la papelera y ofrece restaurar', async () => {
    restore.mockResolvedValue({})
    render(<CentersTable />)

    await userEvent.click(screen.getByRole('switch', { name: t.showTrashed }))
    expect(lastParams()).toMatchObject({ page: 1, filters: { trashed: 'only' } })
    expect(screen.queryByRole('link', { name: 'Residencia Los Olivos' })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.restoreAria('Residencia Los Olivos') }))

    expect(restore).toHaveBeenCalledWith({ id: 5, pharmacyIds: undefined })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.restored('Residencia Los Olivos'), { variant: 'success' })
  })

  it('si al centro no le quedan farmacias, pide elegirlas y reintenta', async () => {
    const message = 'Este centro ya no tiene farmacias. Elige al menos una para restaurarlo.'
    restore
      .mockRejectedValueOnce(new ApiError(422, 'VALIDATION_FAILED', 'Datos', { pharmacy_ids: [message] }))
      .mockResolvedValueOnce({})
    render(<CentersTable />)

    await userEvent.click(screen.getByRole('switch', { name: t.showTrashed }))
    await userEvent.click(screen.getByRole('button', { name: t.restoreAria('Residencia Los Olivos') }))

    const dialog = screen.getByRole('dialog', { name: t.restoreTitle })
    expect(within(dialog).getByText(message)).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: t.restore })).toBeDisabled()

    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Farmacia Centro' }))
    await userEvent.click(within(dialog).getByRole('button', { name: t.restore }))

    expect(restore).toHaveBeenLastCalledWith({ id: 5, pharmacyIds: [10] })
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('restaurar un centro activo sin plazas muestra el aviso del plan', async () => {
    restore.mockRejectedValue(new ApiError(422, 'PLAN_LIMIT_REACHED', 'Límite'))
    render(<CentersTable />)

    await userEvent.click(screen.getByRole('switch', { name: t.showTrashed }))
    await userEvent.click(screen.getByRole('button', { name: t.restoreAria('Residencia Los Olivos') }))

    expect(screen.getByRole('alert')).toHaveTextContent(es.plan.centersReached)
  })
})
```

En `web/src/features/navigation/nav.test.ts`, en la prueba «el menú de cliente enseña cada módulo solo con su permiso», sustituir la segunda expectativa por:

```ts
    expect(
      filterNav(tenantNav, ['pharmacies.view', 'centers.view', 'users.view', 'roles.manage', 'billing.manage']).map(
        i => i.href
      )
    ).toEqual(['/', '/farmacias', '/centros', '/usuarios', '/roles', '/suscripcion'])
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/CentersTable.test.tsx src/features/navigation`
Resultado esperado: FAIL (no existe `./CentersTable` y el menú no tiene «Centros»).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/columns.tsx`:

```tsx
'use client'

import HomeWorkOutlined from '@mui/icons-material/HomeWorkOutlined'
import { Avatar, Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'

import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { CenterListItem, CenterOptions } from '@/lib/api/types'

import { optionLabel, STATUS_COLORS } from './options'

const t = es.centers
const count = (value: number | null) => (value === null ? es.common.empty : String(value))

type ColumnOptions = {
  options: CenterOptions | undefined
  trashed?: boolean
  onRestore?: (center: CenterListItem) => void
  restoring?: boolean
}

/** Columnas de los listados de centros. Solo son ordenables las que admite la API (spec §3.3). */
export function centerColumns({
  options,
  trashed = false,
  onRestore,
  restoring = false,
}: ColumnOptions): GridColDef<CenterListItem>[] {
  const columns: GridColDef<CenterListItem>[] = [
    {
      field: 'nombre_centro',
      headerName: t.columns.center,
      flex: 1.5,
      minWidth: 220,
      renderCell: ({ row }) => (
        <Stack direction="row" spacing={1.5} alignItems="center" sx={{ height: '100%' }}>
          <Avatar src={row.avatar_url ?? undefined} alt="" variant="rounded" sx={{ width: 28, height: 28 }}>
            <HomeWorkOutlined fontSize="small" />
          </Avatar>
          {/* Un centro de la papelera no tiene ficha (la API responde 404): sin enlace. */}
          {trashed ? (
            <Typography variant="body2">{row.nombre_centro}</Typography>
          ) : (
            <LinkCell href={`/centros/${row.id}`}>{row.nombre_centro}</LinkCell>
          )}
        </Stack>
      ),
    },
    { field: 'ciudad', headerName: t.fields.ciudad, flex: 1, minWidth: 120 },
    {
      field: 'pharmacies',
      headerName: t.columns.pharmacies,
      flex: 1,
      minWidth: 160,
      sortable: false,
      valueGetter: (_value, row) => row.pharmacies.map(pharmacy => pharmacy.name).join(', '),
    },
    {
      field: 'plazas',
      headerName: t.columns.places,
      width: 110,
      sortable: false,
      valueGetter: (_value, row) => `${count(row.plazas_ocupadas)}/${count(row.plazas_autorizadas)}`,
    },
    {
      field: 'status',
      headerName: es.common.status,
      width: 130,
      renderCell: ({ row }) => (
        <StatusChip label={optionLabel(options, 'estados_centro', row.status)} color={STATUS_COLORS[row.status]} />
      ),
    },
  ]

  if (trashed && onRestore) {
    columns.push({
      field: 'actions',
      headerName: es.common.actions,
      width: 140,
      sortable: false,
      renderCell: ({ row }) => (
        <Button
          size="small"
          aria-label={t.restoreAria(row.nombre_centro)}
          disabled={restoring}
          onClick={event => {
            event.stopPropagation()
            onRestore(row)
          }}
        >
          {t.restore}
        </Button>
      ),
    })
  }

  return columns
}
```

`web/src/features/centers/RestorePharmaciesDialog.tsx`:

```tsx
'use client'

import {
  Button,
  Checkbox,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  FormControlLabel,
  FormGroup,
  Stack,
} from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'

type Props = {
  /** Mensaje de la API en `pharmacy_ids` («Este centro ya no tiene farmacias…»). */
  message: string
  pharmacies: { id: number; name: string }[]
  loading: boolean
  onConfirm: (pharmacyIds: number[]) => void
  onClose: () => void
}

/** Se monta abierto: quien lo usa lo pinta solo mientras hace falta, y así cada apertura empieza sin selección. */
export function RestorePharmaciesDialog({ message, pharmacies, loading, onConfirm, onClose }: Props) {
  const [selected, setSelected] = useState<number[]>([])
  const toggle = (id: number, checked: boolean) =>
    setSelected(current => (checked ? [...current, id] : current.filter(item => item !== id)))

  return (
    <Dialog open onClose={loading ? undefined : onClose} maxWidth="xs" fullWidth aria-labelledby="restore-pharmacies-title">
      <DialogTitle id="restore-pharmacies-title">{es.centers.restoreTitle}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          <DialogContentText>{message}</DialogContentText>
          <FormGroup>
            {pharmacies.map(pharmacy => (
              <FormControlLabel
                key={pharmacy.id}
                label={pharmacy.name}
                control={
                  <Checkbox
                    checked={selected.includes(pharmacy.id)}
                    onChange={(_, checked) => toggle(pharmacy.id, checked)}
                  />
                }
              />
            ))}
          </FormGroup>
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button variant="contained" onClick={() => onConfirm(selected)} disabled={loading || selected.length === 0}>
          {es.centers.restore}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
```

`web/src/features/centers/CentersTable.tsx`:

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, FormControlLabel, Stack, Switch, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { useServerList } from '@/components/data/useServerList'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { CenterListItem } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

import { useCenterOptions, useCenters, useRestoreCenter, type CenterFilters } from './api'
import { centerColumns } from './columns'
import { RestorePharmaciesDialog } from './RestorePharmaciesDialog'

const t = es.centers

export function CentersTable() {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const options = useCenterOptions()
  const list = useServerList<CenterFilters>({ filters: { status: '', pharmacy: '', trashed: '' } })
  const query = useCenters(list.params)
  const restore = useRestoreCenter()
  const [picking, setPicking] = useState<{ center: CenterListItem; message: string } | null>(null)
  const [limitReached, setLimitReached] = useState(false)
  const trashed = list.filters.trashed === 'only'
  const pharmacies = session?.account?.pharmacies ?? []

  const runRestore = async (center: CenterListItem, pharmacyIds?: number[]) => {
    setLimitReached(false)

    try {
      await restore.mutateAsync({ id: center.id, pharmacyIds })
      setPicking(null)
      enqueueSnackbar(t.restored(center.nombre_centro), { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)
      const pharmacyMessage = apiError.fieldErrors.pharmacy_ids?.[0]

      if (apiError.code === 'PLAN_LIMIT_REACHED') {
        setPicking(null)
        setLimitReached(true)
      } else if (pharmacyMessage) {
        // Se borraron sus farmacias mientras estaba en la papelera: la API pide elegir otras (spec §3.3).
        setPicking({ center, message: pharmacyMessage })
      } else {
        enqueueSnackbar(apiError.message, { variant: 'error' })
      }
    }
  }

  const columns = centerColumns({
    options: options.data,
    trashed,
    onRestore: center => void runRestore(center),
    restoring: restore.isPending,
  })

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {can('centers.create') && (
          <Button component={Link} href="/centros/nuevo" variant="contained" startIcon={<AddOutlined />}>
            {t.new}
          </Button>
        )}
      </Stack>
      {limitReached && <PlanLimitNotice resource="centers" />}
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        onRowClick={trashed ? undefined : row => router.push(`/centros/${row.id}`)}
        toolbar={
          <>
            <FilterSelect
              label={es.common.status}
              value={list.filters.status}
              options={options.data?.estados_centro ?? []}
              onChange={value => list.setFilter('status', value)}
            />
            <FilterSelect
              label={t.filterPharmacy}
              value={list.filters.pharmacy}
              options={pharmacies.map(pharmacy => ({ value: String(pharmacy.id), label: pharmacy.name }))}
              onChange={value => list.setFilter('pharmacy', value)}
            />
            {can('centers.delete') && (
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
      {picking && (
        <RestorePharmaciesDialog
          key={picking.center.id}
          message={picking.message}
          pharmacies={pharmacies}
          loading={restore.isPending}
          onConfirm={pharmacyIds => void runRestore(picking.center, pharmacyIds)}
          onClose={() => setPicking(null)}
        />
      )}
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/centros/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { CentersTable } from '@/features/centers/CentersTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.centers.title }

export default async function CentersPage() {
  await requireTenantPermission('centers.view')

  return <CentersTable />
}
```

En `web/src/features/navigation/nav.ts`, añadir el import (en orden alfabético, tras `HomeOutlined`):

```ts
import HomeWorkOutlined from '@mui/icons-material/HomeWorkOutlined'
```

y en `tenantNav`, tras la entrada de farmacias:

```ts
  { label: es.nav.centers, href: '/centros', icon: HomeWorkOutlined, permission: 'centers.view' },
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers src/features/navigation && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): listado de centros con papelera y restauración

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 10: Ficha `/centros/[id]` (I): cabecera con foto e informe, resumen, farmacias y documentos

**Archivos:**
- Crear:
  - `web/src/features/centers/summary.ts`
  - `web/src/features/centers/CenterSummary.tsx`
  - `web/src/features/centers/CenterPhoto.tsx`
  - `web/src/features/centers/CenterPharmacies.tsx`
  - `web/src/features/centers/CenterDetail.tsx`
  - `web/src/app/(app)/(main)/centros/[id]/page.tsx`
  - `web/src/components/navigation/TabPanel.tsx` (pestañas compartidas)
- Modificar:
  - `web/src/features/pharmacies/PharmacyDetail.tsx` (usa el `TabPanel` compartido en vez de su copia local)
- Test:
  - `web/src/features/centers/summary.test.ts`
  - `web/src/features/centers/CenterDetail.test.tsx`

**Interfaces:**
- Consume: `useCenter`, `useCenterOptions`, `useDeleteCenter`, `useDownloadCenterReport`, `useUploadCenterAvatar`, `useDeleteCenterAvatar` (tarea 2); `saveBlob` (tarea 2); `centerToForm`, `visible`, `EQUIPMENT_FIELDS` (tareas 3 y 4); `optionLabel`, `optionLabels`, `STATUS_COLORS`, `PROFESSIONS`, `plantasFor`, `DIAS_SEMANA` (tarea 1); `DetailItem`, `StatusChip`, `ConfirmDialog`, `LoadError`, `FileList`; `isValidAvatar`, `AVATAR_TYPES` (`features/profile/schemas.ts`).
- Produce:
  - `centerSummary(center, options) → SummarySection[]` (`{step, title, items: {label, value}[]}`): las 7 secciones en lectura, con etiquetas del catálogo, sí/no reales y sin los campos que oculta una regla condicional.
  - `<CenterSummary center options />`: una tarjeta por paso con «Editar» (a `/centros/{id}/editar?paso=N`) si `center.can.update`.
  - `<CenterPhoto center />`: foto con «Cambiar foto» y «Quitar foto» si `center.can.update`.
  - `<CenterPharmacies center />`: farmacias del centro (enlazadas con `pharmacies.view`) y «Cambiar farmacias» (paso 6).
  - `<CenterDetail id />`: cabecera (foto, nombre, estado, ocupación, Editar, Descargar informe, Eliminar con confirmación) y pestañas Resumen, Farmacias y Documentos. Las tareas 11 y 12 le añaden la pestaña Técnicos y la tarjeta Ubicación.
  - `TabPanel({idPrefix, value, current, children})` y `tabProps(idPrefix, value)` en `components/navigation/TabPanel.tsx`: los usan `CenterDetail` (`idPrefix="center"`) y `PharmacyDetail` (`idPrefix="pharmacy"`, mismos ids que hoy), y la tarea 13.
  - Página `/centros/[id]` (`centers.view`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centers/summary.test.ts`:

```ts
import { es } from '@/i18n/es'
import { makeCenter, makeCenterOptions } from '@/test/fixtures'

import { centerSummary } from './summary'

const f = es.centers.fields
const valueOf = (sections: ReturnType<typeof centerSummary>, step: number, label: string) =>
  sections.find(section => section.step === step)?.items.find(item => item.label === label)?.value
const labelsOf = (sections: ReturnType<typeof centerSummary>, step: number) =>
  sections.find(section => section.step === step)?.items.map(item => item.label) ?? []

describe('resumen del centro', () => {
  it('pinta las 7 secciones con las etiquetas del catálogo y sí/no reales', () => {
    const sections = centerSummary(makeCenter(), makeCenterOptions())

    expect(sections.map(section => section.title)).toEqual([...es.centers.stepTitles])
    expect(valueOf(sections, 1, f.gestion)).toBe('Privada')
    expect(valueOf(sections, 1, f.servicio_farmacia)).toBe(es.common.no)
    expect(valueOf(sections, 1, f.tipos_centro)).toBe('Residencia')
    expect(valueOf(sections, 3, f.camas('Planta 1'))).toBe('30')
    expect(valueOf(sections, 4, f.rowSummary('Médico', 1))).toBe('Dra. Sanz')
    expect(valueOf(sections, 5, f.horarioDia('Lunes'))).toBe('09:00–14:00')
    expect(valueOf(sections, 6, f.pharmacy_ids)).toBe('Farmacia Centro')
    expect(valueOf(sections, 7, f.info_registro_admin)).toBe('Persona que la ha realizado, Fecha')
  })

  it('no lista los campos que oculta una regla condicional', () => {
    const sections = centerSummary(makeCenter(), makeCenterOptions())

    expect(labelsOf(sections, 2)).not.toContain(f.tipologia_especificar)
    expect(labelsOf(sections, 5)).not.toContain(f.nombre_centro_salud)
    expect(labelsOf(sections, 7)).not.toContain(f.tiempo_meses)
    expect(labelsOf(sections, 4)).not.toContain(f.cantidad(es.centers.professions.enfermero.plural))

    const otros = centerSummary(
      makeCenter({ tipologia: ['otros'], tipologia_especificar: 'Salud mental' }),
      makeCenterOptions()
    )
    expect(valueOf(otros, 2, f.tipologia_especificar)).toBe('Salud mental')
  })

  it('sin catálogo todavía, muestra los slugs y los vacíos como guion', () => {
    const sections = centerSummary(makeCenter({ direccion: null }), undefined)

    expect(valueOf(sections, 1, f.gestion)).toBe('privada')
    expect(valueOf(sections, 1, f.direccion)).toBe(es.common.empty)
  })
})
```

`web/src/features/centers/CenterDetail.test.tsx`:

```tsx
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { Center, SessionData } from '@/lib/api/types'
import { makeAccount, makeCenter, makeCenterOptions } from '@/test/fixtures'

import { CenterDetail } from './CenterDetail'

const remove = vi.fn()
const report = vi.fn()
const upload = vi.fn()
const removeAvatar = vi.fn()
const saveBlob = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let center: Center = makeCenter()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCenter: () => ({ data: center, isPending: false, error: null, refetch: vi.fn() }),
  useCenterOptions: () => ({ data: makeCenterOptions() }),
  useDeleteCenter: () => ({ mutateAsync: remove, isPending: false }),
  useDownloadCenterReport: () => ({ mutateAsync: report, isPending: false }),
  useUploadCenterAvatar: () => ({ mutateAsync: upload, isPending: false }),
  useDeleteCenterAvatar: () => ({ mutateAsync: removeAvatar, isPending: false }),
}))
vi.mock('@/features/files/download', () => ({ saveBlob: (...args: unknown[]) => saveBlob(...args) }))
vi.mock('@/features/files/FileList', () => ({
  FileList: ({ endpoint, canUpload }: { endpoint: string; canUpload: boolean }) => (
    <div>{`files:${endpoint}:${canUpload ? 'rw' : 'r'}`}</div>
  ),
}))

const t = es.centers
const noAbilities = { update: false, delete: false, manage_documents: false, download_report: false }

describe('CenterDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    center = makeCenter()
    account = makeAccount({ permissions: ['centers.view', 'pharmacies.view'] })
  })

  it('muestra la cabecera y el resumen con un enlace para editar cada paso', () => {
    render(<CenterDetail id={5} />)

    expect(screen.getByRole('heading', { level: 1, name: 'Residencia Los Olivos' })).toBeInTheDocument()
    expect(screen.getByText(t.occupancy('40', '50'))).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: t.stepTitles[4] })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.editStepAria(t.stepTitles[1]) })).toHaveAttribute(
      'href',
      '/centros/5/editar?paso=2'
    )
    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/centros/5/editar')
  })

  it('sin permisos sobre el centro no ofrece editar, informe, eliminar ni cambiar la foto', async () => {
    center = makeCenter({ can: noAbilities })
    render(<CenterDetail id={5} />)

    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: t.editStepAria(t.stepTitles[0]) })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.downloadReport })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.photo.change })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.documents }))
    expect(screen.getByText('files:/centers/5/files:r')).toBeInTheDocument()
  })

  it('descarga el informe en PDF con el cliente autenticado', async () => {
    const blob = new Blob(['%PDF'])
    report.mockResolvedValue({ blob, filename: 'informe-centro-olivos-2026-10-09.pdf' })
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadReport }))

    expect(saveBlob).toHaveBeenCalledWith(blob, 'informe-centro-olivos-2026-10-09.pdf')
  })

  it('si el informe falla lo avisa', async () => {
    report.mockRejectedValue(new ApiError(500, 'HTTP_ERROR', 'Fallo'))
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadReport }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.reportError, { variant: 'error' })
    expect(saveBlob).not.toHaveBeenCalled()
  })

  it('elimina tras confirmar y vuelve al listado', async () => {
    remove.mockResolvedValue(undefined)
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    const dialog = screen.getByRole('dialog')
    expect(dialog).toHaveTextContent(t.deleteConfirm('Residencia Los Olivos'))
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    await waitFor(() => expect(push).toHaveBeenCalledWith('/centros'))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted, { variant: 'success' })
  })

  it('la pestaña Farmacias enlaza a cada farmacia y lleva al paso 6 para cambiarlas', async () => {
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.pharmacies }))

    expect(screen.getByRole('link', { name: 'Farmacia Centro' })).toHaveAttribute('href', '/farmacias/10')
    expect(screen.getByRole('link', { name: t.editPharmacies })).toHaveAttribute('href', '/centros/5/editar?paso=6')
  })

  it('cambia la foto con una imagen válida y rechaza las demás sin llamar a la API', async () => {
    // Sin `applyAccept`, el GIF llega al componente aunque el `accept` del input no lo admita (como al arrastrarlo).
    const user = userEvent.setup({ applyAccept: false })
    upload.mockResolvedValue(makeCenter())
    render(<CenterDetail id={5} />)
    const input = screen.getByLabelText(t.photo.change, { selector: 'input' })

    await user.upload(input, new File(['x'], 'logo.png', { type: 'image/png' }))
    expect(upload).toHaveBeenCalledTimes(1)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.photo.saved, { variant: 'success' })

    await user.upload(input, new File(['x'], 'logo.gif', { type: 'image/gif' }))
    expect(upload).toHaveBeenCalledTimes(1)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.photo.invalid, { variant: 'error' })
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/summary.test.ts src/features/centers/CenterDetail.test.tsx`
Resultado esperado: FAIL (no existen los módulos).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/summary.ts`:

```ts
import { es } from '@/i18n/es'
import type { Center, CenterContact, CenterOptionList, CenterOptions } from '@/lib/api/types'

import { DIAS_SEMANA, optionLabel, optionLabels, plantasFor, PROFESSIONS } from './options'
import { centerToForm, type CenterStep } from './schemas/form'
import { EQUIPMENT_FIELDS } from './schemas/step6'
import { visible } from './schemas/visibility'

export type SummaryItem = { label: string; value: string }
export type SummarySection = { step: CenterStep; title: string; items: SummaryItem[] }

const t = es.centers
const f = t.fields
const EMPTY = es.common.empty

const yesNo = (value: boolean | null) => (value === null ? EMPTY : value ? es.common.yes : es.common.no)
const text = (value: string | number | null | undefined) =>
  value === null || value === undefined || value === '' ? EMPTY : String(value)
const item = (label: string, value: string): SummaryItem => ({ label, value })
const when = (condition: boolean, ...items: SummaryItem[]) => (condition ? items : [])

type ContactLabels = { title: string; nombre: string; telefono: string; email: string }

/** Las 7 secciones de la ficha en lectura. Lo que oculta una regla condicional del anexo no aparece. */
export function centerSummary(center: Center, options: CenterOptions | undefined): SummarySection[] {
  const form = centerToForm(center)
  const one = (list: CenterOptionList, value: string | null) => (value ? optionLabel(options, list, value) : EMPTY)
  const many = (list: CenterOptionList, values: string[]) =>
    values.length > 0 ? optionLabels(options, list, values) : EMPTY
  const contact = (labels: ContactLabels, value: CenterContact | null) => [
    item(labels.nombre, text(value?.nombre)),
    item(f.contactSummary(labels.telefono, labels.title), text(value?.telefono)),
    item(f.contactSummary(labels.email, labels.title), text(value?.email)),
  ]
  const days = DIAS_SEMANA.filter(dia => center.horario?.[dia] !== undefined)

  return [
    {
      step: 1,
      title: t.stepTitles[0],
      items: [
        item(f.nombre_centro, center.nombre_centro),
        item(f.status, one('estados_centro', center.status)),
        item(f.direccion, text(center.direccion)),
        item(f.ciudad, text(center.ciudad)),
        item(f.provincia, text(center.provincia)),
        item(f.zip, text(center.zip)),
        item(f.pais, text(center.pais)),
        item(f.tipos_centro, many('tipos_centro', center.tipos_centro)),
        item(f.gestion, one('publica_privada', center.gestion)),
        item(f.titularidad, one('publica_privada', center.titularidad)),
        item(f.plazas_autorizadas, text(center.plazas_autorizadas)),
        item(f.media_ocupacion, text(center.media_ocupacion)),
        item(f.plazas_ocupadas, text(center.plazas_ocupadas)),
        item(f.actividad_sanitaria, yesNo(center.actividad_sanitaria)),
        item(f.deposito_medicamentos, yesNo(center.deposito_medicamentos)),
        item(f.servicio_farmacia, yesNo(center.servicio_farmacia)),
      ],
    },
    {
      step: 2,
      title: t.stepTitles[1],
      items: [
        item(f.tipologia, many('tipologias', center.tipologia)),
        ...when(visible.tipologia_especificar(form), item(f.tipologia_especificar, text(center.tipologia_especificar))),
      ],
    },
    {
      step: 3,
      title: t.stepTitles[2],
      items: [
        item(f.numero_plantas, text(center.numero_plantas)),
        ...plantasFor(center.numero_plantas ?? 0).map(planta =>
          item(f.camas(optionLabel(options, 'plantas', planta)), text(center.camas_por_planta?.[planta]))
        ),
        item(f.numero_comedores, text(center.numero_comedores)),
        ...when(
          visible.ubicacion_comedores(form),
          item(f.ubicacion_comedores, many('plantas', center.ubicacion_comedores))
        ),
      ],
    },
    {
      step: 4,
      title: t.stepTitles[3],
      items: [
        ...contact(f.director, center.director),
        ...contact(f.supervisor, center.supervisor),
        item(f.miembros_equipo_profesional, many('profesiones_centro', center.miembros_equipo_profesional)),
        ...PROFESSIONS.flatMap(profession => {
          if (!visible.profession(form, profession.slug)) return []

          const labels = t.professions[profession.slug]

          return [
            item(f.cantidad(labels.plural), text(center[profession.count])),
            ...center[profession.rows].map((row, index) =>
              item(
                f.rowSummary(labels.singular, index + 1),
                [row.nombre, row.telefono, row.email].filter(Boolean).join(' · ')
              )
            ),
          ]
        }),
        ...when(
          visible.otros_profesionales_descripcion(form),
          item(f.otros_profesionales_descripcion, text(center.otros_profesionales_descripcion))
        ),
        item(f.miembros_equipo, many('miembros_equipo_interdisciplinar', center.miembros_equipo)),
        ...when(visible.otros_miembros(form), item(f.otros_miembros, text(center.otros_miembros))),
        item(f.periodicidad_reuniones, one('periodicidades_reunion', center.periodicidad_reuniones)),
        ...when(visible.periodicidad_otras(form), item(f.periodicidad_otras, text(center.periodicidad_otras))),
        ...when(visible.dias_semana(form), item(f.dias_semana, many('dias_laborables', center.dias_semana))),
      ],
    },
    {
      step: 5,
      title: t.stepTitles[4],
      items: [
        ...(days.length === 0
          ? [item(f.horario, EMPTY)]
          : days.map(dia =>
              item(
                f.horarioDia(optionLabel(options, 'dias_semana', dia)),
                `${center.horario?.[dia]?.inicio ?? ''}–${center.horario?.[dia]?.fin ?? ''}`
              )
            )),
        item(f.sistema_informatico_recetas, yesNo(center.sistema_informatico_recetas)),
        item(f.recetas_centro_salud, yesNo(center.recetas_centro_salud)),
        ...when(visible.nombre_centro_salud(form), item(f.nombre_centro_salud, text(center.nombre_centro_salud))),
        item(f.nivel_coordinacion, one('niveles_coordinacion', center.nivel_coordinacion)),
      ],
    },
    {
      step: 6,
      title: t.stepTitles[5],
      items: [
        item(f.pharmacy_ids, text(center.pharmacies.map(pharmacy => pharmacy.name).join(', '))),
        item(f.tiene_espacio_farmacia, yesNo(center.tiene_espacio_farmacia)),
        ...when(
          visible.espacio_farmacia(form),
          item(f.ubicacion_farmacia, many('plantas', center.ubicacion_farmacia)),
          item(f.superficie_farmacia, text(center.superficie_farmacia)),
          item(f.acceso_sanitario, yesNo(center.acceso_sanitario)),
          item(f.senalizado, yesNo(center.senalizado))
        ),
        ...EQUIPMENT_FIELDS.map(name => item(f[name], yesNo(center[name]))),
        item(f.custodia, many('lugares_custodia', center.custodia)),
        item(f.sistema_distribucion, many('sistemas_distribucion', center.sistema_distribucion)),
        item(f.otro_almacen, yesNo(center.otro_almacen)),
        ...when(visible.donde_otro_almacen(form), item(f.donde_otro_almacen, text(center.donde_otro_almacen))),
      ],
    },
    {
      step: 7,
      title: t.stepTitles[6],
      items: [
        item(f.periodicidad_solicitud, one('periodicidades_solicitud', center.periodicidad_solicitud)),
        ...when(visible.cada_cuantos_dias(form), item(f.cada_cuantos_dias, text(center.cada_cuantos_dias))),
        item(f.urgencia_medicacion, yesNo(center.urgencia_medicacion)),
        item(f.nombre_responsable_pedidos, text(center.nombre_responsable_pedidos)),
        item(f.cargo_responsable_pedidos, text(center.cargo_responsable_pedidos)),
        item(f.facturacion_prestacion, one('facturaciones_prestacion', center.facturacion_prestacion)),
        item(f.solicitud_oficina, one('medios_solicitud', center.solicitud_oficina)),
        ...when(visible.especificar_solicitud(form), item(f.especificar_solicitud, text(center.especificar_solicitud))),
        item(f.entrega_medicamentos, one('frecuencias_entrega', center.entrega_medicamentos)),
        ...when(visible.cuantos_dias_entrega(form), item(f.cuantos_dias_entrega, text(center.cuantos_dias_entrega))),
        item(f.control_medicacion, many('controles_medicacion', center.control_medicacion)),
        ...when(
          visible.especificar_control_medicacion(form),
          item(f.especificar_control_medicacion, text(center.especificar_control_medicacion))
        ),
        item(f.almacenamiento, one('criterios_almacenamiento', center.almacenamiento)),
        ...when(
          visible.descripcion_almacenamiento(form),
          item(f.descripcion_almacenamiento, text(center.descripcion_almacenamiento))
        ),
        item(f.distribucion_descripcion, text(center.distribucion_descripcion)),
        item(f.distribucion_sistema_correcto, yesNo(center.distribucion_sistema_correcto)),
        item(f.medicamentos_identificados, yesNo(center.medicamentos_identificados)),
        item(f.medicacion_prepara, one('frecuencias_preparacion', center.medicacion_prepara)),
        ...when(visible.dias_especificar(form), item(f.dias_especificar, many('dias_semana', center.dias_especificar))),
        item(f.quien_prepara, one('preparadores_medicacion', center.quien_prepara)),
        item(f.revision_medicacion, one('revisiones_medicacion', center.revision_medicacion)),
        item(f.sistemas_liquidas, yesNo(center.sistemas_liquidas)),
        item(f.admin_realiza, many('administradores_medicacion', center.admin_realiza)),
        item(f.registro_admin, yesNo(center.registro_admin)),
        ...when(
          visible.registro_admin_detalle(form),
          item(f.especificar_registro_admin, one('tipos_registro_admin', center.especificar_registro_admin)),
          item(f.info_registro_admin, many('info_registro_admin', center.info_registro_admin))
        ),
        ...when(
          visible.especificar_registro_admin_valor(form),
          item(f.especificar_registro_admin_valor, text(center.especificar_registro_admin_valor))
        ),
        item(f.auto_admin, yesNo(center.auto_admin)),
        ...when(
          visible.especificar_auto_admin(form),
          item(f.especificar_auto_admin, one('tipos_auto_admin', center.especificar_auto_admin))
        ),
        ...when(
          visible.especificar_auto_admin_valor(form),
          item(f.especificar_auto_admin_valor, text(center.especificar_auto_admin_valor))
        ),
        item(f.destruccion_medicacion, one('destinos_caducada', center.destruccion_medicacion)),
        item(f.procedimiento, one('procedimientos_archivo', center.procedimiento)),
        ...when(visible.tiempo_meses(form), item(f.tiempo_meses, text(center.tiempo_meses))),
        item(f.doc_archivo, many('documentacion_archivo', center.doc_archivo)),
      ],
    },
  ]
}
```

`web/src/features/centers/CenterSummary.tsx`:

```tsx
'use client'

import EditOutlined from '@mui/icons-material/EditOutlined'
import { Button, Card, CardContent, Grid, Stack, Typography } from '@mui/material'
import Link from 'next/link'

import { DetailItem } from '@/components/data/DetailItem'
import { es } from '@/i18n/es'
import type { Center, CenterOptions } from '@/lib/api/types'

import { centerSummary } from './summary'

export function CenterSummary({ center, options }: { center: Center; options: CenterOptions | undefined }) {
  return (
    <Stack spacing={2}>
      {centerSummary(center, options).map(section => (
        <Card key={section.step}>
          <CardContent>
            <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={2} mb={2}>
              <Typography variant="h3">{section.title}</Typography>
              {center.can.update && (
                <Button
                  component={Link}
                  href={`/centros/${center.id}/editar?paso=${section.step}`}
                  size="small"
                  startIcon={<EditOutlined />}
                  aria-label={es.centers.editStepAria(section.title)}
                >
                  {es.common.edit}
                </Button>
              )}
            </Stack>
            <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
              {section.items.map((entry, index) => (
                <DetailItem key={`${entry.label}-${index}`} label={entry.label} value={entry.value} />
              ))}
            </Grid>
          </CardContent>
        </Card>
      ))}
    </Stack>
  )
}
```

`web/src/features/centers/CenterPhoto.tsx`:

```tsx
'use client'

import HomeWorkOutlined from '@mui/icons-material/HomeWorkOutlined'
import { Avatar, Button, Stack } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useRef } from 'react'

import { AVATAR_TYPES, isValidAvatar } from '@/features/profile/schemas'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Center } from '@/lib/api/types'

import { useDeleteCenterAvatar, useUploadCenterAvatar } from './api'

const t = es.centers.photo

/** Foto del centro (un `File` de categoría `avatar`): misma validación que el avatar del perfil (JPG, PNG o WEBP, 2 MB). */
export function CenterPhoto({ center }: { center: Center }) {
  const { enqueueSnackbar } = useSnackbar()
  const upload = useUploadCenterAvatar(center.id)
  const remove = useDeleteCenterAvatar(center.id)
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)

  const choose = async (file: File | undefined) => {
    if (!file) return

    if (!isValidAvatar(file)) {
      enqueueSnackbar(t.invalid, { variant: 'error' })

      return
    }

    try {
      await upload.mutateAsync(file)
      enqueueSnackbar(t.saved, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.fieldErrors.avatar?.[0] ?? apiError.message, { variant: 'error' })
    }
  }

  const clear = async () => {
    try {
      await remove.mutateAsync()
      enqueueSnackbar(t.removed, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  return (
    <Stack direction="row" spacing={2} alignItems="center">
      <Avatar
        src={center.avatar_url ?? undefined}
        alt={t.alt(center.nombre_centro)}
        variant="rounded"
        sx={{ width: 72, height: 72 }}
      >
        <HomeWorkOutlined />
      </Avatar>
      {center.can.update && (
        <Stack spacing={0.5} alignItems="flex-start">
          <Button size="small" onClick={() => inputRef.current?.click()} disabled={upload.isPending}>
            {t.change}
          </Button>
          <input
            ref={inputRef}
            hidden
            type="file"
            accept={AVATAR_TYPES.join(',')}
            aria-label={t.change}
            onChange={event => {
              const file = event.target.files?.[0]
              event.target.value = ''
              void choose(file)
            }}
          />
          {center.avatar_url && (
            <Button size="small" color="error" onClick={() => void clear()} disabled={remove.isPending}>
              {t.remove}
            </Button>
          )}
        </Stack>
      )}
    </Stack>
  )
}
```

`web/src/features/centers/CenterPharmacies.tsx`:

```tsx
'use client'

import EditOutlined from '@mui/icons-material/EditOutlined'
import { Box, Button, Card, CardContent, List, ListItem, ListItemText, Link as MuiLink, Stack, Typography } from '@mui/material'
import NextLink from 'next/link'

import { es } from '@/i18n/es'
import type { Center } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

const t = es.centers

/** Farmacias que atienden el centro (solo las que ve quien consulta). Se cambian en el paso 6. */
export function CenterPharmacies({ center }: { center: Center }) {
  const { can } = usePermissions()

  return (
    <Card>
      <CardContent>
        <Stack spacing={2}>
          {center.pharmacies.length === 0 ? (
            <Typography color="text.secondary">{t.noPharmacies}</Typography>
          ) : (
            <List dense disablePadding>
              {center.pharmacies.map(pharmacy => (
                <ListItem key={pharmacy.id} divider>
                  <ListItemText
                    primary={
                      can('pharmacies.view') ? (
                        <MuiLink component={NextLink} href={`/farmacias/${pharmacy.id}`}>
                          {pharmacy.name}
                        </MuiLink>
                      ) : (
                        pharmacy.name
                      )
                    }
                  />
                </ListItem>
              ))}
            </List>
          )}
          {center.can.update && (
            <Box>
              <Button
                component={NextLink}
                href={`/centros/${center.id}/editar?paso=6`}
                variant="outlined"
                startIcon={<EditOutlined />}
              >
                {t.editPharmacies}
              </Button>
            </Box>
          )}
        </Stack>
      </CardContent>
    </Card>
  )
}
```

`web/src/components/navigation/TabPanel.tsx` (lo comparten las fichas con pestañas; sustituye la copia local de `PharmacyDetail`):

```tsx
import type { ReactNode } from 'react'

/** Props de accesibilidad de una `Tab` cuyo panel es un `TabPanel` con el mismo `idPrefix`. */
export function tabProps(idPrefix: string, value: string) {
  return { id: `${idPrefix}-tab-${value}`, 'aria-controls': `${idPrefix}-tabpanel-${value}` }
}

/** Todos los paneles existen (para que `aria-controls` apunte a algo), pero solo el activo monta su contenido. */
export function TabPanel({
  idPrefix,
  value,
  current,
  children,
}: {
  idPrefix: string
  value: string
  current: string
  children: ReactNode
}) {
  return (
    <div
      role="tabpanel"
      id={`${idPrefix}-tabpanel-${value}`}
      aria-labelledby={`${idPrefix}-tab-${value}`}
      hidden={value !== current}
    >
      {value === current && children}
    </div>
  )
}
```

En `web/src/features/pharmacies/PharmacyDetail.tsx` (mismo comportamiento y mismos ids `pharmacy-tab-*`; sus pruebas no cambian):

1. Sustituir `import { useState, type ReactNode } from 'react'` por `import { useState } from 'react'`.
2. Añadir tras `import { LoadError } from '@/components/feedback/LoadError'`:

```tsx
import { TabPanel, tabProps } from '@/components/navigation/TabPanel'
```

3. Borrar la constante local `tabProps` (`const tabProps = (value: PharmacyTab) => ({…})`) y la función local `TabPanel` con su comentario. `type PharmacyTab` se queda (la usa el estado `tab`).
4. Sustituir `{...tabProps('summary')}`, `{...tabProps('users')}` y `{...tabProps('documents')}` por `{...tabProps('pharmacy', 'summary')}`, `{...tabProps('pharmacy', 'users')}` y `{...tabProps('pharmacy', 'documents')}`, y cada `<TabPanel value=` por `<TabPanel idPrefix="pharmacy" value=`.

`web/src/features/centers/CenterDetail.tsx`:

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
import { FileList } from '@/features/files/FileList'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'

import { useCenter, useCenterOptions, useDeleteCenter, useDownloadCenterReport } from './api'
import { CenterPharmacies } from './CenterPharmacies'
import { CenterPhoto } from './CenterPhoto'
import { CenterSummary } from './CenterSummary'
import { optionLabel, STATUS_COLORS } from './options'

const t = es.centers

type CenterTab = 'summary' | 'pharmacies' | 'documents'

const places = (value: number | null) => (value === null ? es.common.empty : String(value))

export function CenterDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const [deleted, setDeleted] = useState(false)
  const { data: center, isPending, error, refetch } = useCenter(id, !deleted)
  const options = useCenterOptions()
  const remove = useDeleteCenter(id)
  const report = useDownloadCenterReport(id)
  const [tab, setTab] = useState<CenterTab>('summary')
  const [confirming, setConfirming] = useState(false)

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  if (error || !center) return <LoadError error={error} onRetry={refetch} />

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/centros')
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      setConfirming(false)
    }
  }

  const download = async () => {
    try {
      const { blob, filename } = await report.mutateAsync()
      saveBlob(blob, filename)
    } catch {
      // La respuesta de error llega como blob (no se puede leer su mensaje): aviso genérico.
      enqueueSnackbar(t.reportError, { variant: 'error' })
    }
  }

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', md: 'row' }}
        justifyContent="space-between"
        alignItems={{ md: 'center' }}
        spacing={2}
      >
        <Stack direction="row" spacing={2} alignItems="center">
          <CenterPhoto center={center} />
          <Stack spacing={0.5}>
            <Typography variant="h1">{center.nombre_centro}</Typography>
            <Stack direction="row" spacing={1} alignItems="center">
              <StatusChip
                label={optionLabel(options.data, 'estados_centro', center.status)}
                color={STATUS_COLORS[center.status]}
              />
              <Typography variant="body2" color="text.secondary">
                {t.occupancy(places(center.plazas_ocupadas), places(center.plazas_autorizadas))}
              </Typography>
            </Stack>
          </Stack>
        </Stack>
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          {center.can.update && (
            <Button component={Link} href={`/centros/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {center.can.download_report && (
            <Button
              variant="outlined"
              startIcon={<PictureAsPdfOutlined />}
              onClick={() => void download()}
              disabled={report.isPending}
            >
              {t.downloadReport}
            </Button>
          )}
          {center.can.delete && (
            <Button variant="outlined" color="error" startIcon={<DeleteOutline />} onClick={() => setConfirming(true)}>
              {es.common.delete}
            </Button>
          )}
        </Stack>
      </Stack>
      <Tabs value={tab} onChange={(_, value: CenterTab) => setTab(value)} variant="scrollable" allowScrollButtonsMobile>
        <Tab value="summary" label={t.tabs.summary} {...tabProps('center', 'summary')} />
        <Tab value="pharmacies" label={t.tabs.pharmacies} {...tabProps('center', 'pharmacies')} />
        <Tab value="documents" label={t.tabs.documents} {...tabProps('center', 'documents')} />
      </Tabs>
      <TabPanel idPrefix="center" value="summary" current={tab}>
        <CenterSummary center={center} options={options.data} />
      </TabPanel>
      <TabPanel idPrefix="center" value="pharmacies" current={tab}>
        <CenterPharmacies center={center} />
      </TabPanel>
      <TabPanel idPrefix="center" value="documents" current={tab}>
        <FileList
          endpoint={`/centers/${id}/files`}
          canUpload={center.can.manage_documents}
          canDelete={center.can.manage_documents}
        />
      </TabPanel>
      <ConfirmDialog
        open={confirming}
        title={t.deleteTitle}
        message={t.deleteConfirm(center.nombre_centro)}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void onDelete()}
        onClose={() => setConfirming(false)}
      />
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/centros/[id]/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { CenterDetail } from '@/features/centers/CenterDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.centers.detailTitle }

export default async function CenterPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('centers.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <CenterDetail id={id} />
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers src/features/pharmacies && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): ficha del centro con foto, informe, resumen, farmacias y documentos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 11: Ficha (II): pestaña «Técnicos» y diálogo de asignación

**Archivos:**
- Crear:
  - `web/src/features/centers/TechniciansDialog.tsx`
  - `web/src/features/centers/CenterTechnicians.tsx`
- Modificar:
  - `web/src/features/centers/CenterDetail.tsx` (pestaña «Técnicos», solo con `users.view`)
  - `web/src/features/centers/CenterDetail.test.tsx`
- Test:
  - `web/src/features/centers/TechniciansDialog.test.tsx`
  - `web/src/features/centers/CenterTechnicians.test.tsx`

**Interfaces:**
- Consume: `useTechnicianCandidates`, `useUpdateCenterTechnicians` (tarea 2); `fullName` (`lib/format.ts`); `LoadError`; `makeUser` (fixtures).
- Produce:
  - `<TechniciansDialog center onClose />`: se monta abierto; lista los candidatos (usuarios activos y visibles con rol limitado a centros asignados) más los técnicos actuales que ya no lo son, con buscador; guarda con `PUT /centers/{id}/technicians`. Un 422 en `user_ids.N` se pinta junto al usuario que ocupaba la posición `N` del array enviado (y como descripción accesible de su casilla); otro error (p. ej., el 403 `FORBIDDEN` del techo de privilegios, que la API comprueba antes que los 422), como aviso dentro del diálogo. Los técnicos actuales con `removable: false` salen marcados y desactivados, con `es.centers.technicians.notRemovable` como descripción accesible: la API los conserva aunque no vayan en `user_ids`, y se reenvían (siguen en la selección).
  - `<CenterTechnicians center />`: técnicos asignados (enlazados a su ficha) y «Asignar técnicos» si `center.can.update`. Solo se monta con `users.view` (lo decide `CenterDetail`).
  - Pestaña «Técnicos» en `CenterDetail`, entre «Farmacias» y «Documentos», **solo con `users.view`**: sin él la API envía `technicians: []` (la pestaña diría «sin técnicos» en falso) y los candidatos (`GET /users`) también lo exigen.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centers/TechniciansDialog.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { TenantUser } from '@/lib/api/types'
import { makeCenter, makeUser } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { TechniciansDialog } from './TechniciansDialog'

const save = vi.fn()
const onClose = vi.fn()
const enqueueSnackbar = vi.fn()
let candidates: TenantUser[] = []

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useTechnicianCandidates: () => ({ data: candidates, isPending: false, isError: false, error: null, refetch: vi.fn() }),
  useUpdateCenterTechnicians: () => ({ mutateAsync: save, isPending: false }),
}))

const t = es.centers.technicians
const eva = makeUser({ id: 3, name: 'Eva', last_name: 'Torres', email: 'eva@farmacia.com', role: 'Técnico' })
const raul = makeUser({ id: 4, name: 'Raúl', last_name: 'Mora', email: 'raul@farmacia.com', role: 'Técnico' })

describe('TechniciansDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    candidates = [eva, raul]
  })

  it('parte de los técnicos actuales y guarda la lista completa', async () => {
    save.mockResolvedValue(makeCenter())
    render(<TechniciansDialog center={makeCenter()} onClose={onClose} />)

    expect(screen.getByRole('checkbox', { name: startsWith('Eva Torres') })).toBeChecked()
    await userEvent.click(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') }))
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith([3, 4])
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.saved, { variant: 'success' })
    expect(onClose).toHaveBeenCalled()
  })

  it('muestra cada 422 (llegan todos a la vez) junto al usuario que lo provoca y no cierra', async () => {
    const sara = makeUser({ id: 6, name: 'Sara', last_name: 'Gil', email: 'sara@farmacia.com', role: 'Técnico' })
    candidates = [eva, raul, sara]
    const raulError = 'Ninguna farmacia de Raúl Mora atiende este centro.'
    const saraError = 'Ninguna farmacia de Sara Gil atiende este centro.'
    save.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos', { 'user_ids.1': [raulError], 'user_ids.2': [saraError] })
    )
    render(<TechniciansDialog center={makeCenter()} onClose={onClose} />)

    await userEvent.click(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') }))
    await userEvent.click(screen.getByRole('checkbox', { name: startsWith('Sara Gil') }))
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith([3, 4, 6])
    expect(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') })).toHaveAccessibleDescription(raulError)
    expect(screen.getByRole('checkbox', { name: startsWith('Sara Gil') })).toHaveAccessibleDescription(saraError)
    expect(screen.getByRole('checkbox', { name: startsWith('Eva Torres') })).not.toHaveAccessibleDescription()
    expect(onClose).not.toHaveBeenCalled()
  })

  it('un error sin usuario concreto se avisa dentro del diálogo', async () => {
    save.mockRejectedValue(new ApiError(403, 'FORBIDDEN', 'No puedes gestionar a un usuario con permisos que tú no tienes.'))
    render(<TechniciansDialog center={makeCenter()} onClose={onClose} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(screen.getByRole('alert')).toHaveTextContent('No puedes gestionar a un usuario con permisos que tú no tienes.')
  })

  it('busca por nombre o email y mantiene a los asignados que ya no son candidatos', async () => {
    candidates = [raul]
    render(<TechniciansDialog center={makeCenter()} onClose={onClose} />)

    expect(screen.getByRole('checkbox', { name: startsWith('Eva Torres') })).toBeChecked()

    await userEvent.type(screen.getByRole('searchbox', { name: es.common.search }), 'raul@')

    expect(screen.queryByRole('checkbox', { name: startsWith('Eva Torres') })).not.toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') })).toBeInTheDocument()
  })

  it('un técnico que quien asigna no puede gestionar no se puede quitar y se reenvía', async () => {
    save.mockResolvedValue(makeCenter())
    render(
      <TechniciansDialog
        center={makeCenter({ technicians: [{ id: 3, name: 'Eva Torres', email: 'eva@farmacia.com', removable: false }] })}
        onClose={onClose}
      />
    )

    const locked = screen.getByRole('checkbox', { name: startsWith('Eva Torres') })
    expect(locked).toBeChecked()
    expect(locked).toBeDisabled()
    expect(locked).toHaveAccessibleDescription(t.notRemovable)

    await userEvent.click(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') }))
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith([3, 4])
  })

  it('sin candidatos ni técnicos lo explica', () => {
    candidates = []
    render(<TechniciansDialog center={makeCenter({ technicians: [] })} onClose={onClose} />)

    expect(screen.getByText(t.none)).toBeInTheDocument()
  })
})
```

`web/src/features/centers/CenterTechnicians.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { makeCenter } from '@/test/fixtures'

import { CenterTechnicians } from './CenterTechnicians'

vi.mock('./TechniciansDialog', () => ({
  TechniciansDialog: ({ center }: { center: { id: number } }) => <div role="dialog">{`técnicos:${center.id}`}</div>,
}))

const t = es.centers.technicians

// Solo se monta con `users.view` (lo decide `CenterDetail`; sin él la API no envía técnicos).
describe('CenterTechnicians', () => {
  it('lista los técnicos con enlace a su ficha y abre el diálogo de asignación', async () => {
    render(<CenterTechnicians center={makeCenter()} />)

    expect(screen.getByRole('link', { name: 'Eva Torres' })).toHaveAttribute('href', '/usuarios/3')
    expect(screen.getByText('eva@farmacia.com')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.assign }))
    expect(screen.getByRole('dialog')).toHaveTextContent('técnicos:5')
  })

  it('sin poder editar el centro no deja asignar', () => {
    render(
      <CenterTechnicians
        center={makeCenter({ can: { update: false, delete: false, manage_documents: false, download_report: false } })}
      />
    )

    expect(screen.getByRole('link', { name: 'Eva Torres' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.assign })).not.toBeInTheDocument()
  })

  it('sin técnicos lo dice', () => {
    render(<CenterTechnicians center={makeCenter({ technicians: [] })} />)

    expect(screen.getByText(t.empty)).toBeInTheDocument()
  })
})
```

En `web/src/features/centers/CenterDetail.test.tsx`, añadir dentro del `describe`, tras la última prueba:

```tsx
  it('la pestaña «Técnicos» solo aparece con users.view (sin él la API no envía técnicos)', () => {
    const { unmount } = render(<CenterDetail id={5} />)
    expect(screen.queryByRole('tab', { name: t.tabs.technicians })).not.toBeInTheDocument()
    unmount()

    account = makeAccount({ permissions: ['centers.view', 'users.view'] })
    render(<CenterDetail id={5} />)
    expect(screen.getByRole('tab', { name: t.tabs.technicians })).toBeInTheDocument()
  })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/TechniciansDialog.test.tsx src/features/centers/CenterTechnicians.test.tsx src/features/centers/CenterDetail.test.tsx`
Resultado esperado: FAIL (no existen los componentes).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/TechniciansDialog.tsx`:

```tsx
'use client'

import {
  Alert,
  Button,
  Checkbox,
  CircularProgress,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  FormControlLabel,
  FormHelperText,
  List,
  ListItem,
  Stack,
  TextField,
  Typography,
} from '@mui/material'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Center } from '@/lib/api/types'
import { fullName } from '@/lib/format'

import { useTechnicianCandidates, useUpdateCenterTechnicians } from './api'

const t = es.centers.technicians

type Person = { id: number; name: string; email: string }

/** Se monta abierto: quien lo usa lo pinta solo mientras hace falta, y así cada apertura parte de lo guardado. */
export function TechniciansDialog({ center, onClose }: { center: Center; onClose: () => void }) {
  const { enqueueSnackbar } = useSnackbar()
  const candidates = useTechnicianCandidates(true)
  const save = useUpdateCenterTechnicians(center.id)
  const [selected, setSelected] = useState<number[]>(() => center.technicians.map(technician => technician.id))
  const [search, setSearch] = useState('')
  const [errors, setErrors] = useState<Record<number, string>>({})
  const [general, setGeneral] = useState<string | null>(null)
  // Técnicos que quien asigna no puede gestionar (techo de privilegios): la API los conserva aunque no vayan en
  // `user_ids`, así que no se pueden desmarcar (siguen en `selected` y se reenvían).
  const locked = new Set(center.technicians.filter(technician => !technician.removable).map(technician => technician.id))

  const fromApi: Person[] = (candidates.data ?? []).map(user => ({
    id: user.id,
    name: fullName(user),
    email: user.email,
  }))
  // Un técnico asignado que ya no es candidato (cambió de rol, se desactivó) sigue en la lista para poder quitarlo.
  const people = [
    ...fromApi,
    ...center.technicians.filter(technician => !fromApi.some(person => person.id === technician.id)),
  ]
  const term = search.trim().toLocaleLowerCase('es')
  const shown = term
    ? people.filter(person => `${person.name} ${person.email}`.toLocaleLowerCase('es').includes(term))
    : people

  const toggle = (id: number, checked: boolean) => {
    setSelected(current => (checked ? [...current, id] : current.filter(item => item !== id)))
    setErrors(current => Object.fromEntries(Object.entries(current).filter(([key]) => Number(key) !== id)))
  }

  const submit = async () => {
    setErrors({})
    setGeneral(null)

    try {
      await save.mutateAsync(selected)
      enqueueSnackbar(t.saved, { variant: 'success' })
      onClose()
    } catch (error) {
      const apiError = toApiError(error)
      const byUser: Record<number, string> = {}

      // `user_ids.N` es la posición en el array enviado: se traduce al usuario que la ocupaba.
      for (const [key, messages] of Object.entries(apiError.fieldErrors)) {
        const index = /^user_ids\.(\d+)$/.exec(key)?.[1]
        const userId = index === undefined ? undefined : selected[Number(index)]

        if (userId !== undefined && messages[0]) byUser[userId] = messages[0]
      }

      if (Object.keys(byUser).length > 0) setErrors(byUser)
      else setGeneral(apiError.fieldErrors.user_ids?.[0] ?? apiError.message)
    }
  }

  return (
    <Dialog
      open
      onClose={save.isPending ? undefined : onClose}
      maxWidth="sm"
      fullWidth
      aria-labelledby="technicians-dialog-title"
    >
      <DialogTitle id="technicians-dialog-title">{t.dialogTitle}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          <DialogContentText>{t.help}</DialogContentText>
          {general && <Alert severity="error">{general}</Alert>}
          <TextField
            type="search"
            label={es.common.search}
            value={search}
            onChange={event => setSearch(event.target.value)}
            fullWidth
          />
          {candidates.isError ? (
            <LoadError error={candidates.error} onRetry={candidates.refetch} />
          ) : candidates.isPending ? (
            <CircularProgress size={24} aria-label={es.common.loading} />
          ) : people.length === 0 ? (
            <Typography color="text.secondary">{t.none}</Typography>
          ) : (
            <List dense disablePadding>
              {shown.map(person => {
                const errorId = `technician-error-${person.id}`
                const helpId = `technician-help-${person.id}`
                const isLocked = locked.has(person.id)
                const describedBy = errors[person.id] ? errorId : isLocked ? helpId : undefined

                return (
                  <ListItem key={person.id} divider disableGutters>
                    <Stack>
                      <FormControlLabel
                        label={
                          <Stack component="span">
                            <Typography component="span" variant="body2">
                              {person.name}
                            </Typography>
                            <Typography component="span" variant="caption" color="text.secondary">
                              {person.email}
                            </Typography>
                          </Stack>
                        }
                        control={
                          <Checkbox
                            checked={selected.includes(person.id)}
                            disabled={isLocked}
                            onChange={(_, checked) => toggle(person.id, checked)}
                            slotProps={{ input: { 'aria-describedby': describedBy } }}
                          />
                        }
                      />
                      {errors[person.id] && (
                        <FormHelperText id={errorId} error>
                          {errors[person.id]}
                        </FormHelperText>
                      )}
                      {isLocked && !errors[person.id] && <FormHelperText id={helpId}>{t.notRemovable}</FormHelperText>}
                    </Stack>
                  </ListItem>
                )
              })}
            </List>
          )}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={save.isPending}>
          {es.common.cancel}
        </Button>
        <Button variant="contained" onClick={() => void submit()} disabled={save.isPending}>
          {es.common.save}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
```

`web/src/features/centers/CenterTechnicians.tsx`:

```tsx
'use client'

import PersonAddOutlined from '@mui/icons-material/PersonAddOutlined'
import {
  Box,
  Button,
  Card,
  CardContent,
  List,
  ListItem,
  ListItemText,
  Link as MuiLink,
  Stack,
  Typography,
} from '@mui/material'
import NextLink from 'next/link'
import { useState } from 'react'

import { es } from '@/i18n/es'
import type { Center } from '@/lib/api/types'

import { TechniciansDialog } from './TechniciansDialog'

const t = es.centers.technicians

/**
 * Pestaña «Técnicos». `CenterDetail` solo la monta con `users.view`: sin él la API envía `technicians: []`, y los
 * candidatos del diálogo salen de `GET /users`, que también lo exige.
 */
export function CenterTechnicians({ center }: { center: Center }) {
  const [assigning, setAssigning] = useState(false)
  const canAssign = center.can.update

  return (
    <Card>
      <CardContent>
        <Stack spacing={2}>
          {center.technicians.length === 0 ? (
            <Typography color="text.secondary">{t.empty}</Typography>
          ) : (
            <List dense disablePadding>
              {center.technicians.map(technician => (
                <ListItem key={technician.id} divider>
                  <ListItemText
                    primary={
                      <MuiLink component={NextLink} href={`/usuarios/${technician.id}`}>
                        {technician.name}
                      </MuiLink>
                    }
                    secondary={technician.email}
                  />
                </ListItem>
              ))}
            </List>
          )}
          {canAssign && (
            <Box>
              <Button variant="outlined" startIcon={<PersonAddOutlined />} onClick={() => setAssigning(true)}>
                {t.assign}
              </Button>
            </Box>
          )}
        </Stack>
      </CardContent>
      {assigning && <TechniciansDialog center={center} onClose={() => setAssigning(false)} />}
    </Card>
  )
}
```

En `web/src/features/centers/CenterDetail.tsx`:

1. Añadir el import tras `import { CenterSummary } from './CenterSummary'`:

```tsx
import { CenterTechnicians } from './CenterTechnicians'
```

tras `import { toApiError } from '@/lib/api/errors'`:

```tsx
import { usePermissions } from '@/lib/auth/usePermissions'
```

y tras `const [confirming, setConfirming] = useState(false)`:

```tsx
  const { can } = usePermissions()
```

2. Sustituir `type CenterTab = 'summary' | 'pharmacies' | 'documents'` por:

```tsx
type CenterTab = 'summary' | 'pharmacies' | 'technicians' | 'documents'
```

3. Tras `<Tab value="pharmacies" label={t.tabs.pharmacies} {...tabProps('center', 'pharmacies')} />`, añadir:

```tsx
        {/* Sin `users.view` la API envía `technicians: []` y no hay candidatos: la pestaña no existe. */}
        {can('users.view') && (
          <Tab value="technicians" label={t.tabs.technicians} {...tabProps('center', 'technicians')} />
        )}
```

4. Tras el `TabPanel` de `pharmacies`, añadir:

```tsx
      {can('users.view') && (
        <TabPanel idPrefix="center" value="technicians" current={tab}>
          <CenterTechnicians center={center} />
        </TabPanel>
      )}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde (también `CenterDetail.test.tsx`).

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): técnicos del centro con errores por usuario

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 12: Mapa y tarjeta «Ubicación» con geocodificado

**Archivos:**
- Crear:
  - `web/src/features/centers/LocationMap.tsx`
  - `web/src/features/centers/CenterLocationCard.tsx`
- Modificar:
  - `web/src/features/centers/CenterDetail.tsx` (la tarjeta va en la pestaña «Resumen»)
  - `web/src/features/centers/CenterDetail.test.tsx` (simular la tarjeta)
- Test:
  - `web/src/features/centers/LocationMap.test.tsx`
  - `web/src/features/centers/CenterLocationCard.test.tsx`

**Interfaces:**
- Consume: `useUpdateCenterLocation`, `useGeocode` (tarea 2); `react-leaflet` (`MapContainer`, `TileLayer`, `Marker`, `useMap`, `useMapEvents`) y `leaflet` (`divIcon`).
- Produce:
  - `type LatLng = { lat: number; lng: number }`, `OSM_TILES`, `OSM_ATTRIBUTION`, `DEFAULT_CENTER`.
  - `<LocationMap position editable onChange? label />`: mapa de OpenStreetMap con atribución; con `editable`, el punto se coloca con un clic y el marcador se arrastra; sigue a `position` cuando cambia. Solo se importa con `next/dynamic` y `ssr: false` (Leaflet usa `window` al cargarse).
  - `<CenterLocationCard center />`: sin ubicación, mensaje y «Añadir ubicación» (con `center.can.update`); con ella, mapa de solo lectura, coordenadas, «Cambiar ubicación» y «Quitar»; al editar, «Buscar dirección» (`GET /geocode` con la dirección del paso 1, editable y de 200 caracteres como máximo, el límite de `q`), resultados que colocan el punto, mapa editable, «Guardar ubicación» y «Cancelar». Un 503 del geocodificador muestra el mensaje de la API.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/centers/LocationMap.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { act, type ReactNode } from 'react'

import { LocationMap, OSM_ATTRIBUTION, OSM_TILES } from './LocationMap'

type ClickEvent = { latlng: { lat: number; lng: number } }

const setView = vi.fn()
const mapEvents: { click?: (event: ClickEvent) => void } = {}

vi.mock('leaflet', () => ({ divIcon: () => ({}) }))
vi.mock('react-leaflet', () => ({
  MapContainer: ({ children }: { children: ReactNode }) => <div data-testid="map">{children}</div>,
  TileLayer: ({ url, attribution }: { url: string; attribution: string }) => (
    <div data-testid="tiles" data-url={url} data-attribution={attribution} />
  ),
  Marker: ({
    draggable,
    eventHandlers,
  }: {
    draggable?: boolean
    eventHandlers?: { dragend?: (event: { target: { getLatLng: () => { lat: number; lng: number } } }) => void }
  }) => (
    <button
      type="button"
      data-draggable={String(draggable)}
      onClick={() => eventHandlers?.dragend?.({ target: { getLatLng: () => ({ lat: 39.5, lng: -0.4 }) } })}
    >
      marcador
    </button>
  ),
  useMap: () => ({ setView, getZoom: () => 6 }),
  useMapEvents: (handlers: typeof mapEvents) => {
    Object.assign(mapEvents, handlers)

    return null
  },
}))

describe('LocationMap', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    delete mapEvents.click
  })

  it('usa las teselas de OpenStreetMap con su atribución', () => {
    render(<LocationMap position={null} editable={false} label="Mapa" />)

    expect(screen.getByRole('region', { name: 'Mapa' })).toBeInTheDocument()
    expect(screen.getByTestId('tiles')).toHaveAttribute('data-url', OSM_TILES)
    expect(screen.getByTestId('tiles').getAttribute('data-attribution')).toContain('OpenStreetMap')
    expect(OSM_ATTRIBUTION).toContain('https://www.openstreetmap.org/copyright')
    expect(screen.queryByRole('button', { name: 'marcador' })).not.toBeInTheDocument()
  })

  it('al editar coloca el punto con un clic y al arrastrar el marcador', async () => {
    const onChange = vi.fn()
    render(<LocationMap position={{ lat: 39.47, lng: -0.376 }} editable onChange={onChange} label="Mapa" />)

    act(() => mapEvents.click?.({ latlng: { lat: 40, lng: -3 } }))
    expect(onChange).toHaveBeenCalledWith({ lat: 40, lng: -3 })

    expect(screen.getByRole('button', { name: 'marcador' })).toHaveAttribute('data-draggable', 'true')
    await userEvent.click(screen.getByRole('button', { name: 'marcador' }))
    expect(onChange).toHaveBeenLastCalledWith({ lat: 39.5, lng: -0.4 })
  })

  it('en solo lectura no atiende clics ni arrastres y centra el mapa en el punto', () => {
    render(<LocationMap position={{ lat: 39.47, lng: -0.376 }} editable={false} label="Mapa" />)

    expect(mapEvents.click).toBeUndefined()
    expect(screen.getByRole('button', { name: 'marcador' })).toHaveAttribute('data-draggable', 'false')
    expect(setView).toHaveBeenCalledWith([39.47, -0.376], 15)
  })
})
```

`web/src/features/centers/CenterLocationCard.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { GeocodeResult } from '@/lib/api/types'
import { makeCenter } from '@/test/fixtures'

import { CenterLocationCard } from './CenterLocationCard'

type Point = { lat: number; lng: number }

const saveLocation = vi.fn()
const enqueueSnackbar = vi.fn()
const geocode = {
  mutate: vi.fn(),
  reset: vi.fn(),
  data: undefined as GeocodeResult[] | undefined,
  isPending: false,
  isError: false,
  error: null as unknown,
}

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useUpdateCenterLocation: () => ({ mutateAsync: saveLocation, isPending: false }),
  useGeocode: () => geocode,
}))
vi.mock('next/dynamic', () => ({
  default: () =>
    function FakeMap({ position, editable, onChange }: { position: Point | null; editable: boolean; onChange?: (p: Point) => void }) {
      return (
        <div>
          <span>{position ? `punto:${position.lat},${position.lng}` : 'sin punto'}</span>
          {editable && (
            <button type="button" onClick={() => onChange?.({ lat: 39.47, lng: -0.37 })}>
              colocar
            </button>
          )}
        </div>
      )
    },
}))

const t = es.centers.location

describe('CenterLocationCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    Object.assign(geocode, { data: undefined, isPending: false, isError: false, error: null })
  })

  it('sin ubicación permite añadirla colocando el punto y guardando', async () => {
    saveLocation.mockResolvedValue(makeCenter())
    render(<CenterLocationCard center={makeCenter()} />)

    expect(screen.getByText(t.none)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.add }))

    expect(screen.getByRole('textbox', { name: t.searchLabel })).toHaveValue(
      'Calle Mayor 10, 46001, Valencia, Valencia, España'
    )
    expect(screen.getByRole('button', { name: t.save })).toBeDisabled()

    await userEvent.click(screen.getByRole('button', { name: 'colocar' }))
    await userEvent.click(screen.getByRole('button', { name: t.save }))

    expect(saveLocation).toHaveBeenCalledWith({ latitude: 39.47, longitude: -0.37 })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.saved, { variant: 'success' })
  })

  it('busca la dirección en la API y un resultado coloca el punto', async () => {
    geocode.data = [{ label: 'Calle Mayor 10, Valencia', latitude: 39.4699, longitude: -0.3763 }]
    render(<CenterLocationCard center={makeCenter()} />)

    await userEvent.click(screen.getByRole('button', { name: t.add }))
    await userEvent.click(screen.getByRole('button', { name: t.search }))
    expect(geocode.mutate).toHaveBeenCalledWith('Calle Mayor 10, 46001, Valencia, Valencia, España')

    await userEvent.click(screen.getByRole('button', { name: 'Calle Mayor 10, Valencia' }))
    expect(screen.getByText('punto:39.4699,-0.3763')).toBeInTheDocument()
  })

  it('si el geocodificador no responde, muestra el mensaje de la API', async () => {
    Object.assign(geocode, {
      isError: true,
      error: new ApiError(503, 'GEOCODER_UNAVAILABLE', 'No se ha podido buscar la dirección. Coloca el punto en el mapa.'),
    })
    render(<CenterLocationCard center={makeCenter()} />)

    await userEvent.click(screen.getByRole('button', { name: t.add }))

    expect(screen.getByRole('alert')).toHaveTextContent('No se ha podido buscar la dirección.')
  })

  it('con ubicación muestra el mapa de solo lectura y permite quitarla', async () => {
    saveLocation.mockResolvedValue(makeCenter())
    render(<CenterLocationCard center={makeCenter({ latitude: 39.4699075, longitude: -0.3762881 })} />)

    expect(screen.getByText('punto:39.4699075,-0.3762881')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'colocar' })).not.toBeInTheDocument()
    expect(screen.getByText(t.coordinates(39.4699075, -0.3762881))).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.remove }))

    expect(saveLocation).toHaveBeenCalledWith({ latitude: null, longitude: null })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.removed, { variant: 'success' })
  })

  it('sin centers.update es solo lectura', () => {
    render(
      <CenterLocationCard
        center={makeCenter({ can: { update: false, delete: false, manage_documents: false, download_report: false } })}
      />
    )

    expect(screen.getByText(t.none)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.add })).not.toBeInTheDocument()
  })
})
```

En `web/src/features/centers/CenterDetail.test.tsx`, añadir tras el `vi.mock('@/features/files/FileList', …)`:

```tsx
vi.mock('./CenterLocationCard', () => ({ CenterLocationCard: () => <div>ubicación</div> }))
```

y, en la prueba «muestra la cabecera y el resumen…», añadir al final `expect(screen.getByText('ubicación')).toBeInTheDocument()`.

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/centers/LocationMap.test.tsx src/features/centers/CenterLocationCard.test.tsx src/features/centers/CenterDetail.test.tsx`
Resultado esperado: FAIL (no existen los componentes y la ficha aún no pinta la tarjeta).

- [ ] **Paso 3: Implementar**

`web/src/features/centers/LocationMap.tsx`:

```tsx
'use client'

import 'leaflet/dist/leaflet.css'

import { Box } from '@mui/material'
import { divIcon, type LeafletEvent, type Marker as LeafletMarker } from 'leaflet'
import { useEffect } from 'react'
import { MapContainer, Marker, TileLayer, useMap, useMapEvents } from 'react-leaflet'

export type LatLng = { lat: number; lng: number }

export const OSM_TILES = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'
export const OSM_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
/** Centro de la península: punto de partida cuando el centro aún no tiene ubicación. */
export const DEFAULT_CENTER: LatLng = { lat: 40.4168, lng: -3.7038 }

// Marcador en SVG: el icono por defecto de Leaflet usa imágenes que el empaquetador no resuelve sin configuración.
const PIN = divIcon({
  className: '',
  html: '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="40" viewBox="0 0 24 30" aria-hidden="true"><path fill="#0F766E" stroke="#fff" stroke-width="1.5" d="M12 1C6.5 1 2 5.4 2 10.8 2 18 12 29 12 29s10-11 10-18.2C22 5.4 17.5 1 12 1z"/><circle cx="12" cy="11" r="3.5" fill="#fff"/></svg>',
  iconSize: [32, 40],
  iconAnchor: [16, 40],
})

function ClickToPlace({ onPlace }: { onPlace: (position: LatLng) => void }) {
  useMapEvents({ click: event => onPlace({ lat: event.latlng.lat, lng: event.latlng.lng }) })

  return null
}

/** Centra el mapa en el punto cuando cambia (resultado de la búsqueda, clic o arrastre). */
function FollowPosition({ position }: { position: LatLng | null }) {
  const map = useMap()
  const lat = position?.lat
  const lng = position?.lng

  useEffect(() => {
    if (lat !== undefined && lng !== undefined) map.setView([lat, lng], Math.max(map.getZoom(), 15))
  }, [map, lat, lng])

  return null
}

type Props = {
  position: LatLng | null
  editable: boolean
  onChange?: (position: LatLng) => void
  /** Nombre accesible de la región del mapa. */
  label: string
}

/** Mapa de OpenStreetMap. Importarlo solo con `next/dynamic` y `ssr: false`: Leaflet usa `window` al cargarse. */
export function LocationMap({ position, editable, onChange, label }: Props) {
  const start = position ?? DEFAULT_CENTER

  return (
    <Box
      role="region"
      aria-label={label}
      sx={{ height: 320, borderRadius: 2, overflow: 'hidden', border: 1, borderColor: 'divider' }}
    >
      <MapContainer
        center={[start.lat, start.lng]}
        zoom={position ? 15 : 6}
        scrollWheelZoom={false}
        style={{ height: '100%', width: '100%' }}
      >
        <TileLayer url={OSM_TILES} attribution={OSM_ATTRIBUTION} />
        <FollowPosition position={position} />
        {editable && onChange && <ClickToPlace onPlace={onChange} />}
        {position && (
          <Marker
            position={[position.lat, position.lng]}
            icon={PIN}
            draggable={editable}
            eventHandlers={{
              dragend: (event: LeafletEvent) => {
                const marker = event.target as LeafletMarker
                const point = marker.getLatLng()
                onChange?.({ lat: point.lat, lng: point.lng })
              },
            }}
          />
        )}
      </MapContainer>
    </Box>
  )
}
```

`web/src/features/centers/CenterLocationCard.tsx`:

```tsx
'use client'

import {
  Alert,
  Button,
  Card,
  CardContent,
  List,
  ListItemButton,
  ListItemText,
  Skeleton,
  Stack,
  TextField,
  Typography,
} from '@mui/material'
import dynamic from 'next/dynamic'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Center } from '@/lib/api/types'

import { useGeocode, useUpdateCenterLocation } from './api'
import type { LatLng } from './LocationMap'

const t = es.centers.location

const LocationMap = dynamic(() => import('./LocationMap').then(mod => mod.LocationMap), {
  ssr: false,
  loading: () => <Skeleton variant="rounded" height={320} />,
})

/** La columna es `decimal(10,7)`: se redondea a 7 decimales. */
const round = (value: number) => Math.round(value * 1e7) / 1e7

/** `GET /geocode` admite 200 caracteres como máximo (si no, 422 en `q`). */
const MAX_QUERY = 200

const addressOf = (center: Center) =>
  [center.direccion, center.zip, center.ciudad, center.provincia, center.pais]
    .filter(Boolean)
    .join(', ')
    .slice(0, MAX_QUERY)

export function CenterLocationCard({ center }: { center: Center }) {
  const { enqueueSnackbar } = useSnackbar()
  const save = useUpdateCenterLocation(center.id)
  const geocode = useGeocode()
  const saved: LatLng | null =
    center.latitude !== null && center.longitude !== null ? { lat: center.latitude, lng: center.longitude } : null
  const [editing, setEditing] = useState(false)
  const [draft, setDraft] = useState<LatLng | null>(saved)
  const [query, setQuery] = useState(addressOf(center))
  const canEdit = center.can.update

  const startEditing = () => {
    setDraft(saved)
    setQuery(addressOf(center))
    geocode.reset()
    setEditing(true)
  }

  const search = () => {
    const q = query.trim()
    if (q.length >= 3) geocode.mutate(q)
  }

  const persist = async (position: LatLng | null) => {
    try {
      await save.mutateAsync(
        position
          ? { latitude: round(position.lat), longitude: round(position.lng) }
          : { latitude: null, longitude: null }
      )
      setEditing(false)
      enqueueSnackbar(position ? t.saved : t.removed, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  return (
    <Card>
      <CardContent>
        <Stack spacing={2}>
          <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={2}>
            <Typography variant="h3">{t.title}</Typography>
            {!editing && canEdit && saved && (
              <Stack direction="row" spacing={1}>
                <Button size="small" onClick={startEditing}>
                  {t.change}
                </Button>
                <Button size="small" color="error" onClick={() => void persist(null)} disabled={save.isPending}>
                  {t.remove}
                </Button>
              </Stack>
            )}
          </Stack>

          {editing ? (
            <>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
                <TextField
                  label={t.searchLabel}
                  value={query}
                  slotProps={{ htmlInput: { maxLength: MAX_QUERY } }}
                  onChange={event => setQuery(event.target.value)}
                  onKeyDown={event => {
                    if (event.key === 'Enter') {
                      event.preventDefault()
                      search()
                    }
                  }}
                  fullWidth
                />
                <Button
                  variant="outlined"
                  onClick={search}
                  disabled={query.trim().length < 3 || geocode.isPending}
                  sx={{ flexShrink: 0 }}
                >
                  {t.search}
                </Button>
              </Stack>
              {geocode.isError && <Alert severity="warning">{toApiError(geocode.error).message}</Alert>}
              {geocode.data &&
                (geocode.data.length === 0 ? (
                  <Typography color="text.secondary">{t.noResults}</Typography>
                ) : (
                  <List dense aria-label={t.results}>
                    {geocode.data.map(result => (
                      <ListItemButton
                        key={`${result.latitude},${result.longitude}`}
                        onClick={() => setDraft({ lat: result.latitude, lng: result.longitude })}
                      >
                        <ListItemText primary={result.label} />
                      </ListItemButton>
                    ))}
                  </List>
                ))}
              <Typography variant="body2" color="text.secondary">
                {t.editHelp}
              </Typography>
              <LocationMap position={draft} editable onChange={setDraft} label={t.mapLabel} />
              <Stack direction="row" spacing={1} justifyContent="flex-end">
                <Button onClick={() => setEditing(false)} disabled={save.isPending}>
                  {es.common.cancel}
                </Button>
                <Button variant="contained" onClick={() => void persist(draft)} disabled={!draft || save.isPending}>
                  {t.save}
                </Button>
              </Stack>
            </>
          ) : saved ? (
            <>
              <LocationMap position={saved} editable={false} label={t.mapLabel} />
              <Typography variant="body2" color="text.secondary">
                {t.coordinates(saved.lat, saved.lng)}
              </Typography>
            </>
          ) : (
            <Stack spacing={1} alignItems="flex-start">
              <Typography color="text.secondary">{t.none}</Typography>
              {canEdit && (
                <Button variant="outlined" onClick={startEditing}>
                  {t.add}
                </Button>
              )}
            </Stack>
          )}
        </Stack>
      </CardContent>
    </Card>
  )
}
```

En `web/src/features/centers/CenterDetail.tsx`:

1. Añadir el import tras `import { CenterPhoto } from './CenterPhoto'`:

```tsx
import { CenterLocationCard } from './CenterLocationCard'
```

2. Sustituir el contenido del `TabPanel` de `summary`:

```tsx
      <TabPanel idPrefix="center" value="summary" current={tab}>
        <Stack spacing={2}>
          <CenterLocationCard center={center} />
          <CenterSummary center={center} options={options.data} />
        </Stack>
      </TabPanel>
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/centers && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

`pnpm build` confirma que Leaflet no entra en el render del servidor (si se importara `LocationMap` sin `next/dynamic`, el build fallaría con `window is not defined`).

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): ubicación del centro en un mapa de OpenStreetMap con búsqueda de dirección

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 13: Integraciones: pestaña «Centros» de la farmacia, borrado bloqueado y «Centros asignados» del usuario

**Archivos:**
- Crear:
  - `web/src/features/centers/PharmacyCentersTable.tsx`
  - `web/src/features/users/AssignedCentersField.tsx`
- Modificar:
  - `web/src/features/pharmacies/PharmacyDetail.tsx`
  - `web/src/features/users/api.ts` (invalida `centerKeys.all` si el cuerpo lleva `center_ids`)
  - `web/src/features/users/schemas.ts`
  - `web/src/features/users/UserForm.tsx`
  - `web/src/features/users/UserForm.test.tsx` (simula `@/features/centers/api`)
- Test:
  - `web/src/features/pharmacies/PharmacyDetail.centers.test.tsx`
  - `web/src/features/users/UserForm.centers.test.tsx`
  - `web/src/features/users/schemas.test.ts` (ampliar)

**Interfaces:**
- Consume: `usePharmacyCenters`, `useCenterOptions`, `useCenterChoices`, `CenterChoice` (tarea 2); `centerColumns` (tarea 9); `Role.centers_assigned_only`, `TenantUser.centers`, `UserPayload.center_ids` (tarea 1).
- Produce:
  - `<PharmacyCentersTable pharmacyId />`: los centros visibles que atiende la farmacia (`GET /pharmacies/{id}/centers`), con las columnas del listado.
  - `PharmacyDetail`: pestaña «Centros» (con `centers.view`) y, al borrar, el 409 `RESOURCE_IN_USE` como aviso persistente con el mensaje de la API.
  - `UserInput.center_ids: number[]`; `toUserPayload(values, { includeCenters? })` solo envía `center_ids` con `includeCenters`; `userToForm` lee `user.centers`.
  - `<AssignedCentersField control current choices loading />` (no consulta nada: `UserForm` llama a `useCenterChoices(restrictsCenters)` y le pasa las opciones) y su uso en `UserForm` cuando el rol elegido tiene `centers_assigned_only` y quien edita tiene `centers.view`.
  - `centerErrorMessage(error, centerIds, centers) → string | null` (en `AssignedCentersField.tsx`): los 422 `center_ids.N` llegan todos a la vez y nombran al técnico, no al centro; se pintan juntos en el campo, cada uno con el nombre de su centro delante.
  - `useCreateUser`/`useUpdateUser` invalidan `centerKeys.all` cuando el cuerpo lleva `center_ids` (la ficha del centro lista sus técnicos y el diálogo «Asignar técnicos» parte de ella). `centers/api.ts` no importa `users/api.ts` (tarea 2), así que no hay ciclo.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/pharmacies/PharmacyDetail.centers.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makePharmacy } from '@/test/fixtures'

import { PharmacyDetail } from './PharmacyDetail'

const remove = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update: vi.fn() }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  usePharmacy: () => ({ data: makePharmacy(), isPending: false, error: null, refetch: vi.fn() }),
  useDeletePharmacy: () => ({ mutateAsync: remove, isPending: false }),
}))
vi.mock('@/features/files/FileList', () => ({ FileList: () => null }))
vi.mock('@/features/users/UsersTable', () => ({ UsersTable: () => null }))
vi.mock('@/features/centers/PharmacyCentersTable', () => ({
  PharmacyCentersTable: ({ pharmacyId }: { pharmacyId: number }) => <div>{`centros:${pharmacyId}`}</div>,
}))

const t = es.pharmacies

describe('PharmacyDetail y centros', () => {
  beforeEach(() => vi.clearAllMocks())

  it('con centers.view tiene la pestaña «Centros» con los centros de la farmacia', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'centers.view'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.centers }))

    expect(screen.getByText('centros:10')).toBeInTheDocument()
  })

  it('sin centers.view no hay pestaña «Centros»', () => {
    account = makeAccount({ permissions: ['pharmacies.view'] })
    render(<PharmacyDetail id={10} />)

    expect(screen.queryByRole('tab', { name: t.tabs.centers })).not.toBeInTheDocument()
  })

  it('si atiende en exclusiva algún centro, el borrado muestra el mensaje de la API y se queda', async () => {
    const message = 'Esta farmacia atiende en exclusiva a 2 centros. Asígnales otra farmacia o bórralos antes.'
    remove.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    account = makeAccount({ permissions: ['pharmacies.view', 'pharmacies.delete'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(screen.getByRole('alert')).toHaveTextContent(message)
    expect(enqueueSnackbar).not.toHaveBeenCalled()
  })
})
```

`web/src/features/users/UserForm.centers.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeUser } from '@/test/fixtures'

import { UserForm } from './UserForm'

const create = vi.fn()
const save = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update: vi.fn() }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/roles/api', () => ({
  useRoles: () => ({
    data: [
      { id: 2, name: 'Farmacéutico', protected: false, users_count: 0, assignable: true, centers_assigned_only: false },
      { id: 4, name: 'Técnico', protected: false, users_count: 1, assignable: true, centers_assigned_only: true },
    ],
  }),
}))
vi.mock('@/features/centers/api', () => ({
  useCenterChoices: () => ({
    data: [
      { id: 5, nombre_centro: 'Residencia Los Olivos' },
      { id: 6, nombre_centro: 'Centro de Día Sol' },
    ],
    isPending: false,
  }),
}))
vi.mock('./api', () => ({
  useCreateUser: () => ({ mutateAsync: create }),
  useUpdateUser: () => ({ mutateAsync: save }),
  useUserAction: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))

const t = es.users
const label = (text: string) => new RegExp(`^${text}`)
const centersField = () => screen.queryByRole('combobox', { name: label(t.fields.centers) })

async function fill(role: string) {
  await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Eva')
  await userEvent.type(screen.getByRole('textbox', { name: t.fields.email }), 'eva@farmacia.com')
  await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.role) }))
  await userEvent.click(screen.getByRole('option', { name: role }))
}

describe('UserForm: centros asignados', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['users.create', 'users.update', 'pharmacies.access_all', 'centers.view'] })
  })

  it('con un rol limitado a centros asignados pide los centros y los envía', async () => {
    create.mockResolvedValue(makeUser({ id: 9 }))
    render(<UserForm />)

    await fill('Técnico')
    await userEvent.click(centersField() as HTMLElement)
    await userEvent.click(screen.getByRole('option', { name: 'Residencia Los Olivos' }))
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(create).toHaveBeenCalledWith(expect.objectContaining({ role: 'Técnico', center_ids: [5] }))
  })

  it('con otro rol no aparece el campo ni se envían centros', async () => {
    create.mockResolvedValue(makeUser({ id: 9 }))
    render(<UserForm />)

    await fill('Farmacéutico')
    expect(centersField()).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(create.mock.calls[0]?.[0]).not.toHaveProperty('center_ids')
  })

  it('sin centers.view no se ofrece el campo', async () => {
    account = makeAccount({ permissions: ['users.create', 'pharmacies.access_all'] })
    render(<UserForm />)

    await fill('Técnico')

    expect(centersField()).not.toBeInTheDocument()
  })

  it('al editar muestra los centros del técnico y pinta el 422 de un centro en el campo', async () => {
    const message = 'Ninguna farmacia de Eva Torres atiende este centro.'
    save.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'Datos', { 'center_ids.0': [message] }))
    render(
      <UserForm user={makeUser({ id: 9, role: 'Técnico', centers: [{ id: 5, nombre_centro: 'Residencia Los Olivos' }] })} />
    )

    expect(screen.getByText('Residencia Los Olivos')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith(expect.objectContaining({ center_ids: [5] }))
    expect(screen.getByText(`Residencia Los Olivos: ${message}`)).toBeInTheDocument()
    expect(enqueueSnackbar).not.toHaveBeenCalled()
  })

  it('si fallan varios centros (llegan todos a la vez) los muestra todos, cada uno con su nombre', async () => {
    const message = 'Ninguna farmacia de Eva Torres atiende este centro.'
    save.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos', { 'center_ids.0': [message], 'center_ids.1': [message] })
    )
    render(
      <UserForm
        user={makeUser({
          id: 9,
          role: 'Técnico',
          centers: [
            { id: 5, nombre_centro: 'Residencia Los Olivos' },
            { id: 6, nombre_centro: 'Centro de Día Sol' },
          ],
        })}
      />
    )

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(screen.getByText(`Residencia Los Olivos: ${message} Centro de Día Sol: ${message}`)).toBeInTheDocument()
  })
})
```

En `web/src/features/users/schemas.test.ts`, añadir dentro del `describe`:

```ts
  it('los centros asignados solo viajan si el rol los usa', () => {
    const form = userToForm(makeUser({ centers: [{ id: 5, nombre_centro: 'Residencia Los Olivos' }] }))

    expect(form.center_ids).toEqual([5])
    expect(toUserPayload(form)).not.toHaveProperty('center_ids')
    expect(toUserPayload(form, { includeCenters: true })).toMatchObject({ center_ids: [5] })
  })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/pharmacies src/features/users`
Resultado esperado: FAIL en los archivos nuevos y en la prueba nueva de `schemas.test.ts`.

- [ ] **Paso 3: Implementar**

`web/src/features/centers/PharmacyCentersTable.tsx`:

```tsx
'use client'

import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'

import { useCenterOptions, usePharmacyCenters } from './api'
import { centerColumns } from './columns'

/** Pestaña «Centros» de la ficha de farmacia: los centros visibles que atiende. */
export function PharmacyCentersTable({ pharmacyId }: { pharmacyId: number }) {
  const router = useRouter()
  const options = useCenterOptions()
  const list = useServerList()
  const query = usePharmacyCenters(pharmacyId, list.params)

  return (
    <DataTable
      label={es.centers.title}
      list={list}
      query={query}
      columns={centerColumns({ options: options.data })}
      onRowClick={row => router.push(`/centros/${row.id}`)}
    />
  )
}
```

En `web/src/features/pharmacies/PharmacyDetail.tsx`:

1. Sustituir la línea de imports de MUI por:

```tsx
import { Alert, Button, CircularProgress, Stack, Tab, Tabs, Typography } from '@mui/material'
```

2. Añadir tras `import { LoadError } from '@/components/feedback/LoadError'`:

```tsx
import { PharmacyCentersTable } from '@/features/centers/PharmacyCentersTable'
```

3. Sustituir `type PharmacyTab = 'summary' | 'users' | 'documents'` por:

```tsx
type PharmacyTab = 'summary' | 'users' | 'centers' | 'documents'
```

4. Tras `const [confirming, setConfirming] = useState(false)`, añadir:

```tsx
  const [inUse, setInUse] = useState<string | null>(null)
```

5. En `onDelete`, añadir `setInUse(null)` como primera línea dentro del `try` y sustituir el `catch` por:

```tsx
    } catch (e) {
      const apiError = toApiError(e)

      // 409 RESOURCE_IN_USE: atiende en exclusiva algún centro. El mensaje de la API dice cuántos y qué hacer.
      if (apiError.status === 409) setInUse(apiError.message)
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    } finally {
```

6. Entre el `Stack` de la cabecera y `<Tabs`, añadir:

```tsx
      {inUse && (
        <Alert severity="error" onClose={() => setInUse(null)}>
          {inUse}
        </Alert>
      )}
```

7. Tras la pestaña de usuarios (`{can('users.view') && <Tab value="users" … />}`), añadir:

```tsx
        {can('centers.view') && <Tab value="centers" label={t.tabs.centers} {...tabProps('pharmacy', 'centers')} />}
```

8. Tras el `TabPanel` de usuarios, añadir:

```tsx
      {can('centers.view') && (
        <TabPanel idPrefix="pharmacy" value="centers" current={tab}>
          <PharmacyCentersTable pharmacyId={id} />
        </TabPanel>
      )}
```

En `web/src/features/users/schemas.ts`:

1. En `buildUserSchema`, tras `pharmacy_ids: …,`, añadir:

```ts
    center_ids: z.array(z.number().int().positive()),
```

2. En `emptyUser`, tras `pharmacy_ids: [],`: `center_ids: [],`.
3. En `USER_FIELDS`, tras `'pharmacy_ids',`: `'center_ids',`.
4. En `userToForm`, tras `pharmacy_ids: …,`: `center_ids: (user.centers ?? []).map(center => center.id),`.
5. Sustituir `toUserPayload` por:

```ts
/**
 * `center_ids` solo se envía si el rol elegido tiene `centers.view_assigned_only` (`includeCenters`); si no, la API
 * conserva los centros asignados (quitar el rol no borra `center_user`, spec del hito 4 §3.4).
 */
export function toUserPayload(values: UserInput, { includeCenters = false }: { includeCenters?: boolean } = {}): UserPayload {
  return {
    name: values.name.trim(),
    last_name: emptyToNull(values.last_name),
    email: values.email.trim(),
    dni: emptyToNull(values.dni),
    phone: emptyToNull(values.phone),
    address: emptyToNull(values.address),
    city: emptyToNull(values.city),
    province: emptyToNull(values.province),
    zip_code: emptyToNull(values.zip_code),
    role: values.role,
    pharmacy_ids: values.pharmacy_ids,
    ...(includeCenters ? { center_ids: values.center_ids } : {}),
  }
}
```

`web/src/features/users/AssignedCentersField.tsx`:

```tsx
'use client'

import { Autocomplete, TextField } from '@mui/material'
import { Controller, type Control } from 'react-hook-form'

import type { CenterChoice } from '@/features/centers/api'
import { es } from '@/i18n/es'
import type { ApiError } from '@/lib/api/errors'

import type { UserInput } from './schemas'

/**
 * Los 422 `center_ids.N` de la API (uno por posición del array enviado, todos a la vez) en un solo texto. El mensaje
 * nombra al técnico, no al centro: se antepone el nombre del centro de esa posición. `null` si no hay ninguno.
 */
export function centerErrorMessage(
  error: ApiError,
  centerIds: readonly number[],
  centers: readonly CenterChoice[]
): string | null {
  const messages = Object.entries(error.fieldErrors).flatMap(([key, list]) => {
    const index = /^center_ids\.(\d+)$/.exec(key)?.[1]
    const message = list[0]

    if (index === undefined || !message) return []

    const name = centers.find(center => center.id === centerIds[Number(index)])?.nombre_centro

    return [name ? `${name}: ${message}` : message]
  })

  return messages.length > 0 ? messages.join(' ') : null
}

type Props = {
  control: Control<UserInput>
  /** Centros que ya tiene el usuario (`user.centers`: los que ve quien edita). */
  current: CenterChoice[]
  /** Centros elegibles (`useCenterChoices`, que pide `UserForm` para nombrarlos también en los errores). */
  choices: CenterChoice[]
  loading: boolean
}

/**
 * Centros asignados (`center_user`) de un usuario cuyo rol tiene `centers.view_assigned_only` (spec §4). Los que ya
 * tiene y no están entre los elegibles (se piden 100) se añaden a las opciones para no quitárselos sin querer; los que
 * quien edita no ve no llegan de la API, y esta los conserva al guardar.
 */
export function AssignedCentersField({ control, current, choices, loading }: Props) {
  const options = [...choices, ...current.filter(center => !choices.some(choice => choice.id === center.id))]

  return (
    <Controller
      name="center_ids"
      control={control}
      render={({ field, fieldState }) => (
        <Autocomplete
          multiple
          options={options}
          loading={loading}
          value={options.filter(option => field.value.includes(option.id))}
          onChange={(_, selected) => field.onChange(selected.map(option => option.id))}
          onBlur={field.onBlur}
          getOptionLabel={option => option.nombre_centro}
          isOptionEqualToValue={(option, value) => option.id === value.id}
          renderInput={params => (
            <TextField
              {...params}
              label={es.users.fields.centers}
              error={!!fieldState.error}
              helperText={fieldState.error?.message ?? es.users.centersHelp}
            />
          )}
        />
      )}
    />
  )
}
```

En `web/src/features/users/UserForm.tsx`:

1. Sustituir `import { Controller, useForm } from 'react-hook-form'` por `import { Controller, useForm, useWatch } from 'react-hook-form'`.
2. Tras `import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'`, añadir:

```tsx
import { useCenterChoices } from '@/features/centers/api'
```

y, en el bloque de imports locales, tras `import { useCreateUser, useUpdateUser } from './api'`:

```tsx
import { AssignedCentersField, centerErrorMessage } from './AssignedCentersField'
```

3. Tras la llamada a `useForm<UserInput>(…)`, añadir:

```tsx
  // El campo «Centros asignados» solo tiene sentido si el rol elegido limita a centros asignados (técnicos).
  const roleName = useWatch({ control, name: 'role' })
  const restrictsCenters =
    can('centers.view') && (roles.data ?? []).some(role => role.name === roleName && role.centers_assigned_only)
  // Opciones del campo y nombres de los centros para los errores `center_ids.N`.
  const centerChoices = useCenterChoices(restrictsCenters)
```

4. En `onSubmit`, sustituir `const payload = toUserPayload(values)` por:

```tsx
      const payload = toUserPayload(values, { includeCenters: restrictsCenters })
```

5. En el `catch` de `onSubmit`, sustituir:

```tsx
      else if (!applyFieldErrors(apiError, setError, USER_FIELDS))
        enqueueSnackbar(apiError.message, { variant: 'error' })
```

por:

```tsx
      else {
        const applied = applyFieldErrors(apiError, setError, USER_FIELDS)
        // Errores por centro (`center_ids.N`, todos a la vez; «Ninguna farmacia de … atiende este centro.» nombra al
        // técnico): se pintan juntos en el campo, cada uno con el nombre de su centro delante.
        const centerMessage = centerErrorMessage(apiError, values.center_ids, [
          ...(centerChoices.data ?? []),
          ...(user?.centers ?? []),
        ])

        if (centerMessage) setError('center_ids', { type: 'server', message: centerMessage })
        if (!applied && !centerMessage) enqueueSnackbar(apiError.message, { variant: 'error' })
      }
```

6. En la tarjeta «Acceso», tras el `Grid` del campo `pharmacy_ids` (antes del cierre `</Grid>` del contenedor), añadir:

```tsx
            {restrictsCenters && (
              <Grid size={{ xs: 12 }}>
                <AssignedCentersField
                  control={control}
                  current={user?.centers ?? []}
                  choices={centerChoices.data ?? []}
                  loading={centerChoices.isPending}
                />
              </Grid>
            )}
```

7. En `web/src/features/users/UserForm.test.tsx`, tras el `vi.mock('@/features/roles/api', …)`, añadir (el formulario pide ahora los centros elegibles con `useCenterChoices`, y esas pruebas no montan un `QueryClientProvider`):

```tsx
vi.mock('@/features/centers/api', () => ({ useCenterChoices: () => ({ data: [], isPending: false }) }))
```

En `web/src/features/users/api.ts` (los centros asignados de un usuario cambian `technicians` de la ficha del centro, y el diálogo «Asignar técnicos» parte de ella):

1. Añadir antes de `import { pharmacyKeys } from '@/features/pharmacies/api'`:

```ts
import { centerKeys } from '@/features/centers/api'
```

2. En `useCreateUser`, sustituir `onSuccess: () => {` por `onSuccess: (_user, payload) => {`; en `useUpdateUser`, sustituir `onSuccess: user => {` por `onSuccess: (user, payload) => {`. En los dos, añadir al final del callback:

```ts
      if (payload.center_ids) void queryClient.invalidateQueries({ queryKey: centerKeys.all })
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/pharmacies src/features/users src/features/centers && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde, también las pruebas que ya existían de `PharmacyDetail` y `UserForm`.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): centros en la ficha de farmacia y centros asignados de los técnicos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 14: Documentación, prueba en el navegador y comprobación final

**Archivos:**
- Modificar: `CLAUDE.md` (sección «Reglas de la web»), `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`

**Interfaces:**
- Consume: todo lo anterior y la API de 4A terminada (con los supuestos de «Contrato de la API consumido» ya reconciliados).
- Produce: reglas de la web actualizadas, pendientes al día y el flujo completo verificado en el navegador.

- [ ] **Paso 1: CLAUDE.md**

En «Reglas de la web», en el punto «Sesión:», sustituir «Llamar a `update()` tras guardar el perfil, crear/editar/borrar farmacias (la sesión lista las farmacias) y guardar un rol que tiene el propio usuario.» por:

```markdown
Llamar a `update()` tras guardar el perfil, crear/editar/borrar farmacias (la sesión lista las farmacias), guardar un rol que tiene el propio usuario y crear, borrar, restaurar o cambiar el estado de un centro (la sesión trae `billing.usage`; lo hacen los hooks de `features/centers/api.ts`).
```

En «Reglas de la web», sustituir el punto que empieza por «Límites del plan:» por:

```markdown
- Límites del plan: un 422 `PLAN_LIMIT_REACHED` se muestra con `PlanLimitNotice` (enlace a `/suscripcion` solo con `billing.manage`). El límite de farmacias se adelanta con `pharmacyLimitReached(account)` y el de centros activos con `centerLimitReached(account)` (`billing.usage.centers` de la sesión, que la API calcula con `PlanUsage` para todo el cliente). Los centros pendientes o inactivos no ocupan plaza: «Nuevo centro» nunca se desactiva.
```

y añadir al final de la sección:

```markdown
- Centros (`src/features/centers/`): un esquema por paso en `schemas/` (`defineStep`, que valida todo el paso a la vez y no valida lo oculto) y un componente por paso en `steps/`. Cada regla condicional del anexo vive una sola vez en `schemas/visibility.ts` y la usan los pasos, los esquemas, los cuerpos (lo oculto viaja como `null` o `[]`) y el resumen. Los *slugs* que intervienen en condiciones van en `options.ts`; las etiquetas, siempre de `GET /centers/options` (`useCenterOptions`). Los pasos no consultan nada: reciben `mode` (`internal`/`public`), `options` y `pharmacyOptions`, para que la invitación pública los reutilice.
- React Compiler (lint de `react-hooks`): nada de `watch()` de `useForm` (usar `useWatch`, con `compute` si hace falta el formulario entero, o `subscribe`) ni `setState` síncrono dentro de un `useEffect` (los efectos llaman a `setValue`/`reset` de RHF o a APIs externas).
- Mapas: `LocationMap` (react-leaflet) solo se importa con `next/dynamic` y `ssr: false`; teselas de OpenStreetMap con su atribución; el geocodificado siempre por `GET /geocode`.
- Pestañas de las fichas: `TabPanel` y `tabProps(idPrefix, value)` de `src/components/navigation/TabPanel.tsx` (farmacia y centro); no copiar paneles locales.
- Técnicos del centro: la pestaña solo existe con `users.view` (sin él la API envía `technicians: []`); un técnico con `removable: false` se muestra desactivado y se reenvía (la API lo conserva). Guardar técnicos descarta las fichas de usuario en caché, y guardar un usuario con `center_ids` invalida `centerKeys.all`, porque los dos sustituyen la lista entera.
- Descargas que exigen el token (informe PDF del centro): pedir el `blob` con `useApi()` y guardarlo con `saveBlob()` (`src/features/files/download.ts`); los documentos siguen yendo por URL firmada.
- Borradores de formularios largos en `sessionStorage` (`features/centers/draft.ts`): el componente que los lee se monta solo en el cliente (`next/dynamic` con `ssr: false`) y no pisa un borrador anterior hasta que el usuario decide. Aviso de cambios sin guardar con `useUnsavedChangesGuard`.
```

- [ ] **Paso 2: Pendientes**

En `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`, añadir al final, justo después de la sección «## Pulido tras el hito 4» que añadió 4A (hoy la última; 4C añade después la suya con el mismo formato «## Tras el hito 4 (…)»):

```markdown
## Tras el hito 4 (web)

- Candidatos a técnico (`useTechnicianCandidates`) y opciones de «Centros asignados» (`useCenterChoices`): se piden 100 como máximo. Con más, buscar en el servidor desde el propio campo.
- `useUnsavedChangesGuard` no intercepta el botón «Atrás» del navegador (no hay evento de navegación en el App Router); el borrador del asistente evita perder el alta.
- Informe PDF: si la API responde con error, el cuerpo llega como `blob` y se muestra un aviso genérico; leer el JSON del blob para enseñar el mensaje de la API.
- Pestaña activa de la ficha del centro en la URL (`?tab=`), como la de farmacias.
- Confirmar antes de quitar la ubicación o la foto del centro.
```

- [ ] **Paso 3: Prueba en el navegador del flujo completo**

Preparación (API de 4A en el puerto 8001; ver «Comandos (api/)» en CLAUDE.md):

```bash
# api/
php artisan migrate --force && php artisan gesfar:sync-permissions
php artisan db:seed --class=LocalDemoSeeder
php artisan serve --port=8001
php artisan queue:work        # en otra terminal
# web/
pnpm dev
```

Entrar como `titular@gesfar.test` y comprobar, en este orden:

1. **Menú.** Aparece «Centros» tras «Farmacias». Con un rol sin `centers.view`, no aparece y `/centros` responde 404.
2. **Alta.**
   - «Nuevo centro»: el estado empieza en «Activo» (o en «Pendiente» con el aviso del plan si no quedan plazas de centros).
   - «Continuar» sin rellenar marca los obligatorios del paso 1; tras rellenarlo, pasa al 2.
   - Paso 2: marcar «Otros» pide «Especificar»; desmarcarlo lo oculta.
   - Paso 3: con 3 plantas aparecen 4 campos de camas; bajar a 1 conserva las dos primeras; «Solo planta baja» deja una.
   - Paso 4: marcar «Médico» y poner 2 pide dos filas; bajar a 1 conserva la primera.
   - Paso 5: cada día marcado pide horas; fin anterior al inicio da error.
   - Paso 6: con una sola farmacia visible ya viene elegida; con espacio de farmacia solo se ofrecen las plantas del paso 3.
   - Recargar la pestaña en el paso 5: aparece «Tienes un centro a medio crear…»; «Recuperarlo» vuelve al paso 5 con los datos.
   - Con cambios, pulsar «Farmacias» en el menú pide confirmación; cerrar la pestaña muestra el aviso del navegador.
   - «Crear centro» en el paso 7: un único `POST /centers` (pestaña Red) con los ocultos a `null` o `[]`; se abre la ficha y el borrador desaparece.
3. **Ficha.**
   - Cabecera: subir una foto JPG, cambiarla y quitarla; un GIF se rechaza sin petición.
   - «Descargar informe» baja un PDF con sí/no reales.
   - Resumen: siete tarjetas, sin los campos ocultos; cada «Editar» abre su paso.
   - Ubicación: «Añadir ubicación», «Buscar dirección» con la dirección del paso 1, elegir un resultado, arrastrar el marcador, «Guardar ubicación»; recargar y ver el punto; «Quitar». Con el geocodificador caído (sin red en la API), aparece «No se ha podido buscar la dirección…» y el punto se puede colocar a mano. La atribución de OpenStreetMap se ve en el mapa.
   - Farmacias: enlaces a cada farmacia; «Cambiar farmacias» abre el paso 6.
   - Técnicos: crear antes un usuario con el rol Técnico de una farmacia que no atiende el centro; «Asignar técnicos» lo lista y, al guardarlo, su error aparece junto a su nombre. Con uno de una farmacia que sí lo atiende, se guarda. Entrando como un usuario sin rol Titular, con `centers.update` y `users.view`, un técnico asignado que tiene permisos que ese usuario no tiene sale marcado y desactivado con «No puedes quitarlo…», y sigue asignado tras guardar. Con un rol sin `users.view`, la ficha no tiene pestaña «Técnicos».
   - Documentos: subir, descargar y borrar un PDF.
4. **Edición por pasos.** `/centros/{id}/editar?paso=3`: cambiar camas y «Guardar paso» (solo un `PUT /steps/3`). Con cambios, pulsar otro paso pide confirmación y la URL cambia a `?paso=N`. Pasar a «Activo» sin plazas muestra el aviso del plan.
5. **Listado y papelera.** Buscar por nombre y ciudad, filtrar por estado y farmacia. Eliminar el centro desde su ficha; «Ver eliminados» lo lista sin enlace; «Restaurar» lo devuelve. Borrar antes su única farmacia (con otro centro de prueba): al restaurar se piden farmacias y se reintenta.
6. **Integraciones.**
   - La ficha de la farmacia tiene la pestaña «Centros» con sus centros.
   - Borrar una farmacia que es la única de un centro muestra el aviso «Esta farmacia atiende en exclusiva a N centros…» y no se borra.
   - En «Nuevo usuario», elegir el rol Técnico muestra «Centros asignados»; con Farmacéutico, no. Con dos centros que no atiende ninguna de sus farmacias, el error del campo nombra los dos centros. Tras asignar un técnico desde la ficha del centro, editar ese usuario muestra el centro nuevo. Al entrar como ese técnico, solo ve sus centros asignados atendidos por sus farmacias.
7. **Aislamiento.** Con un segundo cliente, abrir `/centros/{id}` y `/centros/{id}/editar` de ids del primero: error de la API (404) con «Reintentar» y ningún dato ajeno.

Si algún punto falla, se corrige antes del commit siguiendo superpowers:systematic-debugging, con una prueba que lo reproduzca en la tarea dueña del código.

- [ ] **Paso 4: Comprobación final y commit**

```bash
pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add CLAUDE.md docs web && git commit -m "docs: reglas de la web de los centros y pendientes del hito 4

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

## Cobertura de la especificación

| Spec | Tarea |
|---|---|
| §4 Menú «Centros» (`centers.view`) tras «Farmacias» | 9 |
| §4 Opciones: `useCenterOptions()` (`staleTime: Infinity`) y *slugs* de condiciones en `options.ts` | 1, 2 |
| Anexo: campos, tipos y listas de opciones; reglas condicionales 1–22 (ocultos → `null`/`[]`) | 1, 3, 4 |
| §4 Listado `/centros`: columnas, búsqueda, filtros Estado y Farmacia, «Ver eliminados» y «Restaurar» con diálogo de farmacias, «Nuevo centro» | 9 |
| §4 Asistente `/centros/nuevo`: `Stepper`, un componente y un esquema por paso, «Continuar»/«Atrás», un único `POST`, 422 al primer paso con error | 3–7 |
| §4 Borrador en `sessionStorage` y aviso de cambios sin guardar | 7 |
| §4 Estado «Activo» salvo `centerLimitReached(account)` → «Pendiente» con `PlanLimitNotice`; paso 6 con farmacia preseleccionada | 2, 3, 7 |
| §4 Edición `/centros/[id]/editar?paso=N` con navegación libre, «Guardar paso» y aviso al cambiar de paso | 8 |
| §4 Ficha: cabecera con foto, estado, ocupación, Editar, Descargar informe y Eliminar | 10 |
| §4 Pestañas Resumen (7 secciones con «Editar») y Documentos (`FileList`) | 10 |
| §4 Pestaña Farmacias | 10 |
| §4 Pestaña Técnicos con diálogo y 422 por técnico | 11 |
| §4 Mapa (`react-leaflet` con `ssr: false`, OSM con atribución, clic y arrastre, «Buscar dirección» con `/geocode`, guardar y quitar, solo lectura sin `centers.update`) | 12 |
| §4 Integraciones: pestaña «Centros» de la farmacia, «Centros asignados» del usuario, 409 al borrar farmacia | 13 |
| §4 Textos en `es.ts`; etiquetas de opciones desde la API | 1 (y todas) |
| §4 Invitaciones y página pública | Fuera de 4B (plan 4C); los pasos ya aceptan `mode="public"` y `options` inyectadas |
| §5 Web: esquemas de los 7 pasos, navegación y envío del asistente, edición por pasos, ficha según permisos, diálogo de técnicos, mapa con Leaflet simulado, aviso de límite | 3–13 |
| §5 Web: prueba en el navegador del flujo completo | 14 |
| §6 4B: opciones y esquemas; asistente; listado y papelera; ficha y pestañas; mapa; integraciones | 1–13 |

## Conciliación entre planes (2026-10-09)

- **R1 Límite de centros:** se elimina `useActiveCenterCount` (y `centerKeys.activeCount`); `SessionBilling` gana `usage`, `makeAccount()` y `banner.test.ts` lo incluyen, y `centerLimitReached(account)` = `billing.usage.centers >= billing.limits.centers` (solo con `billing`) / el recuento de `GET /centers` solo veía los centros visibles; 4A pone el uso real del cliente en la sesión.
- **R2 Técnicos:** `Role.centers_assigned_only` y `GET /users?filter[centers_assigned_only]=true` dejan de ser supuestos: los añade 4A (tarea 7) con esos nombres / 4B ya los consumía así.
- **R3 Contrato verificado con 4A:** «Contrato de la API consumido» sin supuestos; `DELETE /centers/{id}/avatar` responde 204 (`useDeleteCenterAvatar` invalida la ficha en vez de leer un `Center`); `Center` gana `consent_at` y `deleted_at` (y `makeCenter()`); CORS expone `Content-Disposition` (se quita el pendiente del nombre del informe); 409 de farmacia con singular y plural / manda 4A.
- **R5 Consentimiento:** `es.centers.validation.consentRequired` pasa a «Debes aceptar la política de privacidad para enviar la ficha.», el mismo texto que el 422 de la API de 4C / 4C usa la casilla del paso 7 en modo `public` de este plan, y web y API dicen lo mismo.
- **R8 Archivos que toca 4C:** `es.ts` (4C añade `centerInvitations` al final), `CentersTable.tsx` (4C sustituye el bloque `can('centers.create') && <Button … href="/centros/nuevo">`), `CentersTable.test.tsx`, `fixtures.ts` (import type multilínea), `CLAUDE.md` y pendientes quedan con las anclas que 4C cita / 4C se aplica encima de este plan.
- **R9 Sesión al día tras cambiar centros:** `useCreateCenter`, `useDeleteCenter`, `useRestoreCenter` y `useUpdateCenterStep` (solo en el paso 1, que lleva el estado) llaman a `useSession().update()` al terminar, con pruebas en `api.test.tsx` (`update` simulado), y el punto «Sesión» de CLAUDE.md lo recoge / así `billing.usage.centers` y `centerLimitReached` no esperan al refresco de 5 minutos.

## Rulings de la revisión previa (2026-10-09)

Contra la API real de 4A (b65dc16). Cada cambio ya está escrito en el texto de su tarea.

- **F1** `technicians[].removable`: tipo y `makeCenter` (T1), `es.centers.technicians.notRemovable` (T1), casilla marcada y desactivada con descripción accesible y reenvío en `TechniciansDialog` con su prueba (T11), comprobación en el navegador (T14).
- **F2** `technicians: []` sin `users.view`: pestaña «Técnicos» solo con `users.view` y prueba en `CenterDetail.test` (T11); `CenterTechnicians` siempre enlaza y asigna con `center.can.update` (T11); comprobación (T14).
- **F3** 422 `center_ids.N` agrupados: `centerErrorMessage` antepone el nombre de cada centro y los junta en el campo, con prueba de dos errores (T13).
- **F4** Caché entre usuarios y centros: `useUpdateCenterTechnicians` descarta las consultas de usuarios sin montar e invalida las demás (T2, con prueba); `useCreateUser`/`useUpdateUser` invalidan `centerKeys.all` con `center_ids` (T13).
- **F5** 422 sin campo visible: el error de `numero_plantas` se pinta bajo «Solo planta baja» (T5, prueba en T8); `toFormPath` lleva una lista de filas sin índice a su `cantidad_*` (T4).
- **F6** Tabla «Contrato de la API consumido» al día (`removable`, `[]` sin `users.view`, 422 agrupados, 403 con preferencia y mensajes exactos, `center_ids` ya asignados sin revalidar).
- **F7** Farmacias «ajenas» del paso 6 = sesión desfasada (la API no devuelve las no visibles y las conserva): comentarios y nombre de la prueba corregidos (T5, T8).
- **F8** `CenterWizard.test` con plazas libres en `beforeEach` y comprobación de que empieza «Activo» (T7).
- **F9** `TechniciansDialog.test` con el mensaje real del 403 y dos 422 a la vez (T11).
- **F10** Listas de `CenterFields` como `string[]` / `CenterProfessional[]` (T1), y sus usos sin `?? []` (T3 `form.ts`, T10 `summary.ts`).
- **F11** Búsqueda de dirección limitada a 200 caracteres (`maxLength` y recorte de la dirección por defecto), el límite de `q` (T12).
- **F12** `NewCenterView.tsx` en el «Mapa de archivos» (T7); los pendientes web van tras «## Pulido tras el hito 4» (T14).
- **F13** Teléfono y email de director y supervisor con etiquetas distintas (`contactSummary`) (T6).
- **F14** `TabPanel`/`tabProps` compartidos en `components/navigation/TabPanel.tsx`, creados en T10 y usados en `CenterDetail` y `PharmacyDetail` (T10), en la pestaña Técnicos (T11), en Resumen (T12) y en la pestaña Centros de la farmacia (T13); `CenterPhoto` repite el flujo de `AvatarCard` a propósito.
