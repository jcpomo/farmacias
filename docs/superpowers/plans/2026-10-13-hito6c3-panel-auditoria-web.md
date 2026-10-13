# Hito 6C-3: Plan de implementación del panel de inicio y la auditoría en la web

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo (Goal):** que cada usuario vea en `/` un panel con lo que le afecta (albaranes de hoy y de la semana, en ruta, incidencias pendientes y el tamaño de su cliente), con un clic hasta cada listado ya filtrado, y que quien tenga `audit.view` consulte en `/auditoria` quién hizo qué y cuándo, con el detalle de los cambios desplegable en la fila.

**Arquitectura (Architecture):**
- Los listados de albaranes, incidencias, centros y usuarios **no leen hoy ningún filtro de la URL** (comprobado: `useServerList` arranca de `options.filters` y las cuatro páginas no reciben `searchParams`). Este plan lo añade en las páginas de servidor: `filtersFromSearchParams()` (`src/lib/api/urlFilters.ts`) valida cada valor (estado del catálogo, farmacia de la sesión, fecha real) y la página pasa `initialFilters` a la tabla, con `key` para volver a montarla si cambian. Así los enlaces del panel solo usan filtros que los listados leen.
- Una feature `src/features/dashboard/`: `api.ts` (`useDashboard(pharmacyId)`, cada 60 s y al volver a la pestaña), `links.ts` (enlaces a los listados con las claves de `filter[...]` de cada uno, rangos «Hoy» y «Esta semana» de Madrid, `?farmacia=` validado), tarjetas (`StatCard`) y tres bloques (`ShipmentsBlock`, `IncidentsBlock`, `SummaryBlock`) que monta `DashboardView`. La página `/` sigue siendo de servidor: sin `dashboard.view` muestra el saludo y el aviso.
- Una feature `src/features/audit/`: `api.ts` (`useAuditLogs`, `useAuditActors`), `labels.ts` (tipos de ficha, enlace a la ficha, formato de cada cambio), `AuditDetail` (botón que despliega en la fila los cambios y la IP; el `DataTable` gana `autoRowHeight`), `columns.tsx` y `AuditTable`, con página `/auditoria` y entrada «Auditoría» en el menú.

**Stack técnico (Tech Stack):** Next.js 16 (App Router), React 19 con React Compiler, MUI 7 y MUI X DataGrid 8 (MIT), TanStack Query 5, NextAuth 4, Vitest + Testing Library (jsdom), pnpm. Sin dependencias nuevas.

**Especificación (Spec):** `docs/superpowers/specs/2026-10-13-gesfar-hito6c-panel-auditoria-design.md` (§5 es la web; contratos en §3.4 y §4; pruebas web y navegador en §6). Este plan se ejecuta **después** de 6C-1 (API de auditoría) y 6C-2 (API del panel): las tareas 1–6 se prueban con la API simulada; la prueba en el navegador (tarea 7) necesita las dos APIs terminadas.

## Desviaciones del contrato

Ninguna en rutas ni campos: los tipos copian la spec §3.4 y §4 con las concreciones de los planes 6C-1 (`actor` nunca `null`) y 6C-2 que nos ha pasado el coordinador. Concreciones de la web donde la spec no llega:
- **Concreciones de 6C-2 aplicadas:** `counts` es siempre un objeto (cada recuento puede ser `null`); `shipments.upcoming[].center` puede ser `null` (se muestra «Sin centro»); el 422 del filtro va en `errors.pharmacy_id` (la web no llega a enviarlo: valida `?farmacia=` contra las farmacias de la sesión; si una farmacia desaparece entre medias, el 422 se muestra con `LoadError` y el selector sigue disponible para elegir «Todas las farmacias»).
- **Claves de la URL de los listados = claves de `filter[...]` de cada API:** `/albaranes?status=&pharmacy_id=&date_from=&date_to=`, `/incidencias?status=&pharmacy_id=`, `/centros?status=&pharmacy=`, `/usuarios?active=&pharmacy=`. El panel usa `?farmacia=` (spec §5.1). Un valor no válido se ignora (no 404): la farmacia debe estar en la sesión, el estado en el catálogo y la fecha existir; un «desde» posterior al «hasta» suelta el «hasta», como en la tabla. Solo se leen esos filtros (los que usan los enlaces del panel).
- **Enlaces del panel:** «En ruta ahora» → `status=in_transit` sin fechas; cada estado → ese estado con el rango del periodo elegido; «Ver todos» de «Albaranes de hoy» → el rango de hoy sin estado; «Abiertas»/«En curso» → su estado; «Ver todas» de incidencias → sin estado (el listado no tiene filtro «sin resolver»); «Centros activos» → `status=active`; «Usuarios activos» → `active=true`; «Farmacias» → `/farmacias` sin filtro (su recuento no cambia con la farmacia, spec §4). Todos llevan la farmacia elegida salvo «Farmacias».
- **Rango de los enlaces:** «Hoy» y «Esta semana» (lunes a domingo) se calculan en Europe/Madrid (`todayDate`, nuevo `weekRange`) con el momento en que se pidió el panel (`dataUpdatedAt`), para que el enlace cuente lo mismo que la tarjeta aunque la pestaña cruce la medianoche.
- **«Albaranes de hoy»** muestra código (enlace), hora, centro, conductor («Sin conductor») y estado; las incidencias pendientes, código (enlace), título, centro, fecha de alta y estado.
- **Un refresco fallido del panel** conserva el último panel y pinta encima el `LoadError` (TanStack conserva `data`); sin datos, solo el `LoadError`.
- **Auditoría:** `actor` sigue el plan 6C-1, que manda: siempre `{id: number | null, name: string}` (sin usuario, `id: null` y «Invitación pública» o «Desconocido»), y la web muestra siempre `actor.name`. Los eventos `auth.*` llevan `subject.type = 'auth'` con el id y el nombre del usuario (sin enlace). `old`/`new` se muestran tal cual llegan (la web no traduce valores: si la API envía un *slug*, se ve el *slug*); `null` y `''` → «(vacío)», booleanos → «Sí»/«No». Ninguna columna se ordena desde la cabecera: la API solo ordena por `-created_at`, que es el orden por defecto de `useServerList` y se sigue enviando. El filtro `subject_id` no se expone (no hay pestaña «Historial» en las fichas, spec §1). `GET /audit-logs/actors` se lee como `{data: AuditActor[]}`.
- **Fila con detalle:** el DataGrid MIT no tiene paneles de detalle; el botón «Ver detalle» (con `aria-expanded`/`aria-controls`) despliega la lista dentro de la celda y `DataTable` acepta `autoRowHeight` (`getRowHeight={() => 'auto'}`).

## Global Constraints (restricciones globales)

- Se mantienen las reglas de la web de `CLAUDE.md`: TS estricto sin `any` ni `@ts-ignore`; `import type` para los tipos; textos en `src/i18n/es.ts`; TanStack Query con `useApi()` y claves por feature (`dashboardKeys`, `auditKeys`); listados con `useServerList` + `DataTable` + `FilterSelect`; React Compiler (nada de `watch()`, ni `setState` síncrono en un `useEffect`, ni `new Date()`/`Date.now()` sin argumentos durante el render: el panel usa `new Date(query.dataUpdatedAt)`); páginas de servidor finas con `requireTenantPermission(...)`/`requireTenantSession()`; nunca `component={Link}` de `next/link` en un componente de MUI dentro de una página de servidor (lo hacen los componentes `'use client'`).
- Toda página nueva de cliente va en `src/app/(app)/(main)`; `/auditoria` con `requireTenantPermission('audit.view')` (404 sin él). `/` no es 404 sin `dashboard.view`: saludo y «No tienes acceso al panel.».
- Panel: `useDashboard(pharmacyId)` con `refetchInterval: 60_000` y `refetchOnWindowFocus: 'always'`; la farmacia forma parte de la clave; sin gráficos.
- Chips: los de `features/shipments/labels.ts` y `features/incidents/labels.ts` (`STATUS_COLORS`, `statusLabel`).
- **Sin dependencias nuevas** (ni pnpm ni composer). Este plan no toca la API.
- **Ningún comando destructivo contra la base de desarrollo `gesfar`** (ni `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, `DROP` ni seeders que vacían tablas). La prueba en el navegador usa `gesfar` tal cual, solo con acciones por la interfaz y, si hace falta un cliente, `php artisan db:seed --class=LocalDemoSeeder` (solo añade).
- `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test` en verde al final de cada tarea; `pnpm build` además en la tarea 7.
- Commits convencionales en español (`feat(web): …`, `docs: …`) con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Los comandos de `pnpm` se lanzan desde `web/`; los de git, desde la raíz (`cd ..`).

## Review Focus (puntos de atención en la revisión)

1. **Una URL de listado con valores que la tabla no puede mostrar** (estado inventado, farmacia de otro cliente o que ya no se ve, `2026-02-31`, `?status=a&status=b`, rango al revés): se ignoran en silencio y la tabla arranca sin ese filtro; nunca un `FilterSelect` con un valor fuera de sus opciones (MUI avisa «out-of-range») ni una petición que la API rechace. Centros: mientras llegan las opciones, el desplegable de estado se muestra vacío aunque el filtro ya se aplique. Lo prueban la tarea 1 (`urlFilters.test.ts`) y la 2 (pruebas de las cuatro tablas con `initialFilters`).
2. **Bordes de «Hoy» y «Esta semana»** con el navegador en otra zona o a las 23:30 del domingo en Madrid: el enlace usa el mismo día y la misma semana (lunes a domingo, Europe/Madrid) que contó la API, calculados con el momento de la respuesta. Lo prueban la tarea 1 (`dateTime.test.ts`, `weekRange`) y la 3 (`links.test.ts`) y la 4 (`DashboardView.test.tsx`, rangos de los enlaces con `dataUpdatedAt`).
3. **Lo que la API no envía:** un bloque `null`, un recuento `null`, todos los recuentos `null` (sin «Resumen»), listas vacías, un albarán de hoy sin centro ni conductor. Ninguno rompe el panel ni deja una cabecera vacía. Lo prueba la tarea 4 (`DashboardView.test.tsx`).
4. **El panel que falla:** sin datos, `LoadError` con «Reintentar»; con datos y un refresco fallido (cada minuto, sin red), se conserva el panel y se avisa encima; `?farmacia=` con `abc`, una farmacia ajena o una sola farmacia en la sesión → panel de todas, sin 422. Lo prueban la tarea 3 (`links.test.ts`, `pharmacyFromQuery`) y la 4 (`DashboardView.test.tsx`).
5. **Filas de auditoría sin enlace ni detalle:** un login fallido (`auth`, `actor: {id: null, name: 'Desconocido'}`, sin cambios), un registro con IP y sin cambios, campos sensibles (`redacted`) y listas (`added`/`removed`): ficha sin enlace, el nombre que envía la API («Desconocido»), sin botón cuando no hay nada que desplegar, «Sin cambios registrados» con la IP, «Email: cambiado» y «Permisos: +X, −Y». Lo prueban la tarea 5 (`labels.test.ts`) y la 6 (`AuditTable.test.tsx`).

## Mapa de archivos

| Tarea | Crear | Modificar |
|---|---|---|
| 1 | `lib/api/{urlFilters.ts,urlFilters.test.ts}` | `lib/dateTime.ts`, `lib/dateTime.test.ts`, `lib/format.ts`, `lib/format.test.ts` |
| 2 | — | `features/shipments/{ShipmentsTable.tsx,ShipmentsTable.test.tsx}`, `features/incidents/{IncidentsTable.tsx,IncidentsTable.test.tsx}`, `features/centers/{api.ts,CentersTable.tsx,CentersTable.test.tsx}`, `features/users/{api.ts,UsersTable.tsx,UsersTable.test.tsx}`, `app/(app)/(main)/{albaranes,incidencias,centros,usuarios}/page.tsx` |
| 3 | `features/dashboard/{api.ts,api.test.tsx,links.ts,links.test.ts}` | `lib/api/types.ts`, `i18n/es.ts`, `test/fixtures.ts` |
| 4 | `features/dashboard/{StatCard.tsx,ShipmentsBlock.tsx,IncidentsBlock.tsx,SummaryBlock.tsx,DashboardView.tsx,DashboardView.test.tsx}` | `app/(app)/(main)/page.tsx`, `i18n/es.ts` |
| 5 | `features/audit/{api.ts,api.test.tsx,labels.ts,labels.test.ts}` | `lib/api/types.ts`, `i18n/es.ts`, `test/fixtures.ts` |
| 6 | `features/audit/{AuditDetail.tsx,columns.tsx,AuditTable.tsx,AuditTable.test.tsx}`, `app/(app)/(main)/auditoria/page.tsx` | `components/data/DataTable.tsx`, `features/navigation/{nav.ts,nav.test.ts}`, `i18n/es.ts` |
| 7 | — | `CLAUDE.md` |

(Rutas relativas a `web/src/`, salvo `CLAUDE.md`, en la raíz.)

Todo el código de este plan se escribió y se ejecutó sobre una copia de `web/` antes de escribir el plan: `tsc` (tras `next typegen`), `eslint`, `prettier --check` y las 864 pruebas de Vitest en verde. `pnpm build` no se pudo probar en la copia (Turbopack no admite `node_modules` enlazado fuera de la raíz): se ejecuta en la tarea 7.

---

### Task 1: Utilidades de URL, semana de Madrid y hora

**Files:**
- Create: `web/src/lib/api/urlFilters.ts`
- Test: `web/src/lib/api/urlFilters.test.ts`
- Modify: `web/src/lib/dateTime.ts`, `web/src/lib/dateTime.test.ts`
- Modify: `web/src/lib/format.ts`, `web/src/lib/format.test.ts`

**Interfaces:**
- Consumes: `ListFilters` (`@/lib/api/list`), `todayDate(now?)` (`@/lib/dateTime`), `es.common.empty`.
- Produces:
  - `PageSearchParams = Record<string, string | string[] | undefined>`; `UrlFilterRule = 'date' | readonly string[]`;
  - `filtersFromSearchParams<F extends ListFilters>(searchParams: PageSearchParams, rules: {[K in keyof F]?: UrlFilterRule}, range?: [keyof F & string, keyof F & string]): Partial<F>`;
  - `hrefWithQuery(path: string, query: Record<string, string | number | null | undefined>): string` (omite vacíos);
  - `weekRange(now?: Date): {from: string; to: string}` (lunes a domingo, `YYYY-MM-DD`, Madrid);
  - `formatTime(iso: string | null | undefined): string` (`HH:mm`, Madrid; `—` sin fecha).

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `web/src/lib/api/urlFilters.test.ts`:

```ts
import { filtersFromSearchParams, hrefWithQuery } from './urlFilters'

type Filters = { status: string; pharmacy_id: string; date_from: string; date_to: string; trashed: string }

const rules = {
  status: ['pending', 'in_transit'],
  pharmacy_id: ['10', '11'],
  date_from: 'date',
  date_to: 'date',
} as const

describe('filtersFromSearchParams', () => {
  it('lee solo las claves con regla y los valores válidos', () => {
    expect(
      filtersFromSearchParams<Filters>(
        { status: 'pending', pharmacy_id: '11', date_from: '2026-10-12', date_to: '2026-10-18', trashed: 'only' },
        rules
      )
    ).toEqual({ status: 'pending', pharmacy_id: '11', date_from: '2026-10-12', date_to: '2026-10-18' })
  })

  it('ignora valores fuera de la lista, fechas imposibles, repetidos y vacíos', () => {
    expect(
      filtersFromSearchParams<Filters>(
        { status: 'borrado', pharmacy_id: ['10', '11'], date_from: '2026-02-31', date_to: '' },
        rules
      )
    ).toEqual({})
    expect(filtersFromSearchParams<Filters>({ pharmacy_id: '99', date_from: '12/10/2026' }, rules)).toEqual({})
  })

  it('un rango al revés suelta el «hasta»', () => {
    expect(
      filtersFromSearchParams<Filters>({ date_from: '2026-10-18', date_to: '2026-10-12' }, rules, [
        'date_from',
        'date_to',
      ])
    ).toEqual({ date_from: '2026-10-18' })
  })
})

describe('hrefWithQuery', () => {
  it('omite las claves vacías y codifica los valores', () => {
    expect(hrefWithQuery('/albaranes', { status: 'pending', pharmacy_id: 10, date_from: null, date_to: '' })).toBe(
      '/albaranes?status=pending&pharmacy_id=10'
    )
    expect(hrefWithQuery('/', { farmacia: undefined })).toBe('/')
    expect(hrefWithQuery('/auditoria', { search: 'a&b' })).toBe('/auditoria?search=a%26b')
  })
})
```

En `web/src/lib/dateTime.test.ts`, cambiar la primera línea por:

```ts
import { fromDateTimeLocal, toDateTimeLocal, todayDate, weekRange } from './dateTime'
```

y añadir al final:

```ts
describe('weekRange', () => {
  it('va de lunes a domingo en Madrid', () => {
    // Martes 13 de octubre de 2026.
    expect(weekRange(new Date('2026-10-13T10:00:00Z'))).toEqual({ from: '2026-10-12', to: '2026-10-18' })
    // Lunes y domingo son de su propia semana.
    expect(weekRange(new Date('2026-10-12T08:00:00Z'))).toEqual({ from: '2026-10-12', to: '2026-10-18' })
    expect(weekRange(new Date('2026-10-18T20:00:00Z'))).toEqual({ from: '2026-10-12', to: '2026-10-18' })
  })

  it('el domingo a las 23:30 de Madrid (21:30 UTC) sigue en esa semana; a las 00:30 del lunes, en la siguiente', () => {
    expect(weekRange(new Date('2026-10-18T21:30:00Z'))).toEqual({ from: '2026-10-12', to: '2026-10-18' })
    expect(weekRange(new Date('2026-10-18T22:30:00Z'))).toEqual({ from: '2026-10-19', to: '2026-10-25' })
  })

  it('cruza meses y el cambio de hora', () => {
    expect(weekRange(new Date('2026-10-29T12:00:00Z'))).toEqual({ from: '2026-10-26', to: '2026-11-01' })
    expect(weekRange(new Date('2026-10-25T12:00:00Z'))).toEqual({ from: '2026-10-19', to: '2026-10-25' })
  })
})
```

En `web/src/lib/format.test.ts`, importar también `formatTime` (`import { formatBytes, formatDate, formatDateTime, formatMoney, formatTime, fullName } from './format'`), añadir al final de «formatea en horario de Madrid»:

```ts
    expect(formatTime('2026-10-13T07:05:00Z')).toBe('09:05')
```

y al final de «devuelve un guion si no hay fecha»:

```ts
    expect(formatTime(null)).toBe('—')
```

- [ ] **Step 2: Comprobar que fallan**

Run: `pnpm test src/lib`
Expected: FAIL — `Failed to resolve import "./urlFilters"`, `weekRange is not a function` y `formatTime is not a function`.

- [ ] **Step 3: Implementar**

Crear `web/src/lib/api/urlFilters.ts`:

```ts
import type { ListFilters } from './list'

/** `searchParams` de una página de Next (ya resuelto). */
export type PageSearchParams = Record<string, string | string[] | undefined>

/** `'date'`: `YYYY-MM-DD` que existe; una lista: solo esos valores. */
export type UrlFilterRule = 'date' | readonly string[]

const DATE_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/

function isDate(value: string): boolean {
  const match = DATE_PATTERN.exec(value)

  if (!match) return false

  const [, year, month, day] = match
  const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)))

  // `Date.UTC` corrige los desbordes (31 de febrero → 3 de marzo): se rechazan.
  return date.getUTCMonth() === Number(month) - 1 && date.getUTCDate() === Number(day)
}

/**
 * Filtros iniciales de un listado desde la URL (`/albaranes?status=pending&date_from=…`; las claves son las de
 * `filter[...]` de la API). Solo se leen las claves con regla y solo valores válidos: lo demás se ignora (un valor fuera
 * de las opciones de un `FilterSelect` haría avisar a MUI y pediría a la API algo que rechaza). Con `range`, un «desde»
 * posterior al «hasta» suelta el «hasta», como al elegirlo en la tabla.
 */
export function filtersFromSearchParams<F extends ListFilters>(
  searchParams: PageSearchParams,
  rules: { readonly [K in keyof F]?: UrlFilterRule },
  range?: readonly [keyof F & string, keyof F & string]
): Partial<F> {
  const filters: Record<string, string> = {}

  for (const [key, rule] of Object.entries(rules) as [string, UrlFilterRule][]) {
    const raw = searchParams[key]

    if (typeof raw !== 'string' || raw === '') continue

    const valid = rule === 'date' ? isDate(raw) : rule.includes(raw)

    if (valid) filters[key] = raw
  }

  if (range) {
    const [fromKey, toKey] = range
    const from = filters[fromKey]
    const to = filters[toKey]

    if (from !== undefined && to !== undefined && from > to) delete filters[toKey]
  }

  return filters as Partial<F>
}

/** `path?clave=valor&…` sin las claves vacías (`null`, `undefined` o `''`). */
export function hrefWithQuery(path: string, query: Record<string, string | number | null | undefined>): string {
  const params = new URLSearchParams()

  for (const [key, value] of Object.entries(query)) {
    if (value !== null && value !== undefined && value !== '') params.set(key, String(value))
  }

  const search = params.toString()

  return search ? `${path}?${search}` : path
}
```

Añadir al final de `web/src/lib/dateTime.ts`:

```ts

const isoDay = (date: Date) => date.toISOString().slice(0, 10)

/**
 * Semana actual (lunes a domingo, `YYYY-MM-DD`) en Europe/Madrid, como «esta semana» del panel en la API (spec 6C §2).
 */
export function weekRange(now: Date = new Date()): { from: string; to: string } {
  const [year, month, day] = todayDate(now).split('-').map(Number)
  const today = new Date(Date.UTC(year, month - 1, day))
  // getUTCDay: 0 = domingo; se cuenta desde el lunes.
  const monday = new Date(today.getTime() - ((today.getUTCDay() + 6) % 7) * 86_400_000)
  const sunday = new Date(monday.getTime() + 6 * 86_400_000)

  return { from: isoDay(monday), to: isoDay(sunday) }
}
```

En `web/src/lib/format.ts`, justo antes de `export function formatDateTime(`, añadir:

```ts
const timeFormatter = new Intl.DateTimeFormat('es-ES', { timeZone: TIME_ZONE, hour: '2-digit', minute: '2-digit' })

/** Solo la hora (`HH:mm`, Madrid): listas del día, como «Albaranes de hoy» del panel. */
export function formatTime(iso: string | null | undefined): string {
  return iso ? timeFormatter.format(new Date(iso)) : es.common.empty
}

```

- [ ] **Step 4: Comprobar que pasan**

Run: `pnpm test src/lib`
Expected: PASS (todas las de `src/lib`, incluidas las nuevas de `urlFilters`, `weekRange` y `formatTime`).

- [ ] **Step 5: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/src/lib/api/urlFilters.ts web/src/lib/api/urlFilters.test.ts web/src/lib/dateTime.ts web/src/lib/dateTime.test.ts web/src/lib/format.ts web/src/lib/format.test.ts
git commit -m "$(cat <<'MSG'
feat(web): filtros desde la URL, semana de Madrid y formato de hora

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 2: Los listados leen sus filtros de la URL

**Files:**
- Modify: `web/src/features/shipments/ShipmentsTable.tsx`, `web/src/features/shipments/ShipmentsTable.test.tsx`
- Modify: `web/src/features/incidents/IncidentsTable.tsx`, `web/src/features/incidents/IncidentsTable.test.tsx`
- Modify: `web/src/features/centers/api.ts`, `web/src/features/centers/CentersTable.tsx`, `web/src/features/centers/CentersTable.test.tsx`
- Modify: `web/src/features/users/api.ts`, `web/src/features/users/UsersTable.tsx`, `web/src/features/users/UsersTable.test.tsx`
- Modify: `web/src/app/(app)/(main)/albaranes/page.tsx`, `web/src/app/(app)/(main)/incidencias/page.tsx`, `web/src/app/(app)/(main)/centros/page.tsx`, `web/src/app/(app)/(main)/usuarios/page.tsx`

**Interfaces:**
- Consumes: `filtersFromSearchParams`, `PageSearchParams` (tarea 1); `SHIPMENT_STATUSES` (`features/shipments/labels`), `INCIDENT_STATUSES` (`features/incidents/labels`), `CENTER_STATUSES` (`features/centers/options`); `ShipmentFilters`, `IncidentFilters`, `CenterFilters`, `UserFilters`.
- Produces:
  - `ShipmentsTable({fixed?, initialFilters?: Partial<ShipmentFilters>})`, `IncidentsTable({centerId?, initialFilters?: Partial<IncidentFilters>})`, `CentersTable({initialFilters?: Partial<CenterFilters>})`, `UsersTable({pharmacyId?, initialFilters?: Partial<UserFilters>})`: el filtro fijo de una pestaña (`fixed`, `centerId`, `pharmacyId`) manda sobre el de la URL.
  - `EMPTY_CENTER_FILTERS` (`features/centers/api.ts`) y `EMPTY_USER_FILTERS` (`features/users/api.ts`).
  - Las páginas leen: albaranes `status`, `pharmacy_id`, `date_from`, `date_to`; incidencias `status`, `pharmacy_id`; centros `status`, `pharmacy`; usuarios `active`, `pharmacy`.

- [ ] **Step 1: Escribir las pruebas que fallan**

En `web/src/features/shipments/ShipmentsTable.test.tsx`, añadir al final del `describe('ShipmentsTable', …)`:

```tsx

  it('arranca con los filtros de la URL (enlaces del panel): estado, farmacia y rango de fechas', () => {
    render(
      <ShipmentsTable
        initialFilters={{ status: 'pending', pharmacy_id: '10', date_from: '2026-10-12', date_to: '2026-10-18' }}
      />
    )

    expect(lastParams()).toMatchObject({
      page: 1,
      filters: { status: 'pending', pharmacy_id: '10', date_from: '2026-10-12', date_to: '2026-10-18', trashed: '' },
    })
    expect(screen.getByRole('combobox', { name: startsWith(es.common.status) })).toHaveTextContent(t.statuses.pending)
    expect(screen.getByLabelText(t.filters.dateFrom)).toHaveValue('2026-10-12')
    expect(screen.getByLabelText(t.filters.dateTo)).toHaveValue('2026-10-18')
  })

  it('como pestaña, el filtro fijo manda sobre el de la URL', () => {
    render(<ShipmentsTable fixed={{ centerId: 5 }} initialFilters={{ center_id: '6', status: 'in_transit' }} />)

    expect(lastParams().filters).toMatchObject({ center_id: '5', status: 'in_transit' })
  })
```

En `web/src/features/incidents/IncidentsTable.test.tsx`, añadir al final del `describe('IncidentsTable', …)`:

```tsx

  it('arranca con los filtros de la URL (enlaces del panel): estado y farmacia', () => {
    render(<IncidentsTable initialFilters={{ status: 'open', pharmacy_id: '10' }} />)

    expect(lastParams()).toMatchObject({ page: 1, filters: { status: 'open', pharmacy_id: '10', center_id: '' } })
    expect(screen.getByRole('combobox', { name: startsWith(es.common.status) })).toHaveTextContent(t.statuses.open)
    expect(screen.getByRole('combobox', { name: startsWith(t.filters.pharmacy) })).toHaveTextContent('Farmacia Centro')
  })

  it('en la ficha del centro, su centro manda sobre el de la URL', () => {
    render(<IncidentsTable centerId={4} initialFilters={{ center_id: '9', status: 'in_progress' }} />)

    expect(lastParams().filters).toMatchObject({ center_id: '4', status: 'in_progress' })
  })
```

En `web/src/features/centers/CentersTable.test.tsx`, añadir tras `import { makeAccount, makeCenterListItem, makeCenterOptions } from '@/test/fixtures'` y la línea en blanco:

```tsx
import type * as ApiModule from './api'
```

sustituir `vi.mock('./api', () => ({` por:

```tsx
vi.mock('./api', async importOriginal => ({
  EMPTY_CENTER_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_CENTER_FILTERS,
```

(el resto del objeto del mock se queda igual) y añadir al final del `describe('CentersTable', …)`:

```tsx

  it('arranca con los filtros de la URL (enlace «Centros activos» del panel)', () => {
    render(<CentersTable initialFilters={{ status: 'active', pharmacy: '10' }} />)

    expect(lastParams()).toMatchObject({ page: 1, filters: { status: 'active', pharmacy: '10', trashed: '' } })
    expect(screen.getByRole('combobox', { name: /^Estado/ })).toHaveTextContent('Activo')
    expect(screen.getByRole('combobox', { name: new RegExp(`^${t.filterPharmacy}`) })).toHaveTextContent(
      'Farmacia Centro'
    )
  })
```

En `web/src/features/users/UsersTable.test.tsx`, añadir `import type * as ApiModule from './api'` antes de `import type { UserListParams } from './api'`, sustituir `vi.mock('./api', () => ({ useUsers: (params: UserListParams) => useUsers(params) }))` por:

```tsx
vi.mock('./api', async importOriginal => ({
  EMPTY_USER_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_USER_FILTERS,
  useUsers: (params: UserListParams) => useUsers(params),
}))
```

y añadir al final del `describe('UsersTable', …)`:

```tsx

  it('arranca con los filtros de la URL (enlace «Usuarios activos» del panel)', () => {
    render(<UsersTable initialFilters={{ active: 'true', pharmacy: '10' }} />)

    expect(lastParams().filters).toEqual({ role: '', pharmacy: '10', active: 'true' })
    expect(screen.getByRole('combobox', { name: label(es.common.status) })).toHaveTextContent(t.activeFilter.active)
  })

  it('dentro de una farmacia, su filtro fijo manda sobre el de la URL', () => {
    render(<UsersTable pharmacyId={10} initialFilters={{ pharmacy: '11', active: 'true' }} />)

    expect(lastParams().filters).toEqual({ role: '', pharmacy: '10', active: 'true' })
  })
```

- [ ] **Step 2: Comprobar que fallan**

Run: `pnpm test src/features/shipments/ShipmentsTable.test.tsx src/features/incidents/IncidentsTable.test.tsx src/features/centers/CentersTable.test.tsx src/features/users/UsersTable.test.tsx`
Expected: FAIL — las pruebas nuevas reciben los filtros vacíos (p. ej. `expected '' to be 'pending'`) y las de centros y usuarios fallan además porque `EMPTY_CENTER_FILTERS`/`EMPTY_USER_FILTERS` no existen en `./api`.

- [ ] **Step 3: Constantes de filtros vacíos**

En `web/src/features/centers/api.ts`, tras `export type CenterFilters = { status: string; pharmacy: string; trashed: '' | 'only' }`, añadir:

```ts
export const EMPTY_CENTER_FILTERS: CenterFilters = { status: '', pharmacy: '', trashed: '' }
```

En `web/src/features/users/api.ts`, tras `export type UserFilters = { role: string; pharmacy: string; active: '' | 'true' | 'false' }`, añadir:

```ts
export const EMPTY_USER_FILTERS: UserFilters = { role: '', pharmacy: '', active: '' }
```

- [ ] **Step 4: Las tablas aceptan `initialFilters`**

`web/src/features/shipments/ShipmentsTable.tsx`: sustituir el comentario y la firma

```tsx
/**
 * Listado de albaranes. Con `fixed` es la pestaña «Albaranes» de una farmacia o un centro: sin título, alta ni
 * papelera, y sin el filtro que queda fijo (spec §4).
 */
export function ShipmentsTable({ fixed }: { fixed?: FixedShipmentFilter }) {
```

por

```tsx
/**
 * Listado de albaranes. Con `fixed` es la pestaña «Albaranes» de una farmacia o un centro: sin título, alta ni
 * papelera, y sin el filtro que queda fijo (spec §4). `initialFilters` llega de la URL (enlaces del panel, spec 6C §5.1).
 */
export function ShipmentsTable({
  fixed,
  initialFilters,
}: {
  fixed?: FixedShipmentFilter
  initialFilters?: Partial<ShipmentFilters>
}) {
```

y, en `useServerList`, sustituir

```tsx
      pharmacy_id: fixed?.pharmacyId === undefined ? '' : String(fixed.pharmacyId),
      center_id: fixed?.centerId === undefined ? '' : String(fixed.centerId),
```

por

```tsx
      ...initialFilters,
      ...(fixed?.pharmacyId === undefined ? {} : { pharmacy_id: String(fixed.pharmacyId) }),
      ...(fixed?.centerId === undefined ? {} : { center_id: String(fixed.centerId) }),
```

`web/src/features/incidents/IncidentsTable.tsx`: sustituir

```tsx
 * título ni filtro de centro, y «Nueva incidencia» llega al alta con ese centro elegido.
 */
export function IncidentsTable({ centerId }: { centerId?: number }) {
```

por

```tsx
 * título ni filtro de centro, y «Nueva incidencia» llega al alta con ese centro elegido. `initialFilters` llega de la
 * URL (enlaces del panel, spec 6C §5.1).
 */
export function IncidentsTable({
  centerId,
  initialFilters,
}: {
  centerId?: number
  initialFilters?: Partial<IncidentFilters>
}) {
```

y `filters: { ...EMPTY_INCIDENT_FILTERS, center_id: embedded ? String(centerId) : '' },` por:

```tsx
    filters: { ...EMPTY_INCIDENT_FILTERS, ...initialFilters, ...(embedded ? { center_id: String(centerId) } : {}) },
```

`web/src/features/centers/CentersTable.tsx`: el import de `./api` pasa a

```tsx
import { EMPTY_CENTER_FILTERS, useCenterOptions, useCenters, useRestoreCenter, type CenterFilters } from './api'
```

`export function CentersTable() {` pasa a

```tsx
/** `initialFilters` llega de la URL (enlace «Centros activos» del panel, spec 6C §5.1). */
export function CentersTable({ initialFilters }: { initialFilters?: Partial<CenterFilters> }) {
```

`const list = useServerList<CenterFilters>({ filters: { status: '', pharmacy: '', trashed: '' } })` pasa a

```tsx
  const list = useServerList<CenterFilters>({ filters: { ...EMPTY_CENTER_FILTERS, ...initialFilters } })
```

y en el `FilterSelect` de estado, `value={list.filters.status}` pasa a

```tsx
              // Sin las opciones aún cargadas, un estado de la URL quedaría fuera de la lista (aviso de MUI).
              value={options.data ? list.filters.status : ''}
```

`web/src/features/users/UsersTable.tsx`: el import de `./api` pasa a `import { EMPTY_USER_FILTERS, useUsers, type UserFilters } from './api'`; sustituir

```tsx
/** Listado de usuarios. Con `pharmacyId` es la pestaña «Usuarios» de una farmacia: sin título ni filtro de farmacia. */
export function UsersTable({ pharmacyId }: { pharmacyId?: number }) {
```

por

```tsx
/**
 * Listado de usuarios. Con `pharmacyId` es la pestaña «Usuarios» de una farmacia: sin título ni filtro de farmacia.
 * `initialFilters` llega de la URL (enlace «Usuarios activos» del panel, spec 6C §5.1).
 */
export function UsersTable({
  pharmacyId,
  initialFilters,
}: {
  pharmacyId?: number
  initialFilters?: Partial<UserFilters>
}) {
```

y `filters: { role: '', pharmacy: embedded ? String(pharmacyId) : '', active: '' },` por:

```tsx
    filters: { ...EMPTY_USER_FILTERS, ...initialFilters, ...(embedded ? { pharmacy: String(pharmacyId) } : {}) },
```

- [ ] **Step 5: Comprobar que pasan**

Run: `pnpm test src/features/shipments/ShipmentsTable.test.tsx src/features/incidents/IncidentsTable.test.tsx src/features/centers/CentersTable.test.tsx src/features/users/UsersTable.test.tsx`
Expected: PASS (35 pruebas).

- [ ] **Step 6: Las páginas leen la URL**

Sustituir `web/src/app/(app)/(main)/albaranes/page.tsx` por:

```tsx
import type { Metadata } from 'next'

import type { ShipmentFilters } from '@/features/shipments/api'
import { SHIPMENT_STATUSES } from '@/features/shipments/labels'
import { ShipmentsTable } from '@/features/shipments/ShipmentsTable'
import { es } from '@/i18n/es'
import { filtersFromSearchParams, type PageSearchParams } from '@/lib/api/urlFilters'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.shipments.title }

/** `?status=&pharmacy_id=&date_from=&date_to=` llegan de los enlaces del panel (spec 6C §5.1). */
export default async function ShipmentsPage({ searchParams }: { searchParams: Promise<PageSearchParams> }) {
  const { account } = await requireTenantPermission('shipments.view')
  const initialFilters = filtersFromSearchParams<ShipmentFilters>(
    await searchParams,
    {
      status: SHIPMENT_STATUSES,
      pharmacy_id: account.pharmacies.map(pharmacy => String(pharmacy.id)),
      date_from: 'date',
      date_to: 'date',
    },
    ['date_from', 'date_to']
  )

  // `key`: otro enlace con filtros distintos a la misma ruta vuelve a montar la tabla con ellos.
  return <ShipmentsTable key={JSON.stringify(initialFilters)} initialFilters={initialFilters} />
}
```

Sustituir `web/src/app/(app)/(main)/incidencias/page.tsx` por:

```tsx
import type { Metadata } from 'next'

import type { IncidentFilters } from '@/features/incidents/api'
import { IncidentsTable } from '@/features/incidents/IncidentsTable'
import { INCIDENT_STATUSES } from '@/features/incidents/labels'
import { es } from '@/i18n/es'
import { filtersFromSearchParams, type PageSearchParams } from '@/lib/api/urlFilters'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.incidents.title }

/** `?status=&pharmacy_id=` llegan de los enlaces del panel (spec 6C §5.1). */
export default async function IncidentsPage({ searchParams }: { searchParams: Promise<PageSearchParams> }) {
  const { account } = await requireTenantPermission('incidents.view')
  const initialFilters = filtersFromSearchParams<IncidentFilters>(await searchParams, {
    status: INCIDENT_STATUSES,
    pharmacy_id: account.pharmacies.map(pharmacy => String(pharmacy.id)),
  })

  return <IncidentsTable key={JSON.stringify(initialFilters)} initialFilters={initialFilters} />
}
```

Sustituir `web/src/app/(app)/(main)/centros/page.tsx` por:

```tsx
import type { Metadata } from 'next'

import type { CenterFilters } from '@/features/centers/api'
import { CentersTable } from '@/features/centers/CentersTable'
import { CENTER_STATUSES } from '@/features/centers/options'
import { es } from '@/i18n/es'
import { filtersFromSearchParams, type PageSearchParams } from '@/lib/api/urlFilters'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.centers.title }

/** `?status=&pharmacy=` llegan del enlace «Centros activos» del panel (spec 6C §5.1). */
export default async function CentersPage({ searchParams }: { searchParams: Promise<PageSearchParams> }) {
  const { account } = await requireTenantPermission('centers.view')
  const initialFilters = filtersFromSearchParams<CenterFilters>(await searchParams, {
    status: CENTER_STATUSES,
    pharmacy: account.pharmacies.map(pharmacy => String(pharmacy.id)),
  })

  return <CentersTable key={JSON.stringify(initialFilters)} initialFilters={initialFilters} />
}
```

Sustituir `web/src/app/(app)/(main)/usuarios/page.tsx` por:

```tsx
import type { Metadata } from 'next'

import type { UserFilters } from '@/features/users/api'
import { UsersTable } from '@/features/users/UsersTable'
import { es } from '@/i18n/es'
import { filtersFromSearchParams, type PageSearchParams } from '@/lib/api/urlFilters'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.users.title }

/** `?active=&pharmacy=` llegan del enlace «Usuarios activos» del panel (spec 6C §5.1). */
export default async function UsersPage({ searchParams }: { searchParams: Promise<PageSearchParams> }) {
  const { account } = await requireTenantPermission('users.view')
  const initialFilters = filtersFromSearchParams<UserFilters>(await searchParams, {
    active: ['true', 'false'],
    pharmacy: account.pharmacies.map(pharmacy => String(pharmacy.id)),
  })

  return <UsersTable key={JSON.stringify(initialFilters)} initialFilters={initialFilters} />
}
```

(Las páginas de servidor no tienen pruebas de Vitest en este proyecto: la validación vive en `filtersFromSearchParams`, probada en la tarea 1, y `pnpm typecheck` —que corre `next typegen`— comprueba la firma de `searchParams`.)

- [ ] **Step 7: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/src/features/shipments web/src/features/incidents/IncidentsTable.tsx web/src/features/incidents/IncidentsTable.test.tsx web/src/features/centers/api.ts web/src/features/centers/CentersTable.tsx web/src/features/centers/CentersTable.test.tsx web/src/features/users/api.ts web/src/features/users/UsersTable.tsx web/src/features/users/UsersTable.test.tsx 'web/src/app/(app)/(main)/albaranes/page.tsx' 'web/src/app/(app)/(main)/incidencias/page.tsx' 'web/src/app/(app)/(main)/centros/page.tsx' 'web/src/app/(app)/(main)/usuarios/page.tsx'
git commit -m "$(cat <<'MSG'
feat(web): los listados de albaranes, incidencias, centros y usuarios leen sus filtros de la URL

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 3: Tipos, textos, fixture, API y enlaces del panel

**Files:**
- Modify: `web/src/lib/api/types.ts` (tipos de `GET /dashboard`)
- Modify: `web/src/i18n/es.ts` (bloque `dashboard`)
- Modify: `web/src/test/fixtures.ts` (`makeDashboard`)
- Create: `web/src/features/dashboard/api.ts`, `web/src/features/dashboard/links.ts`
- Test: `web/src/features/dashboard/api.test.tsx`, `web/src/features/dashboard/links.test.ts`

**Interfaces:**
- Consumes: `useApi`; `ShipmentStatus`, `IncidentStatus`, `NamedRef`; `hrefWithQuery`, `todayDate`, `weekRange`, `parseId` (`@/lib/routeParams`).
- Produces:
  - Tipos: `ShipmentStatusCounts = Record<ShipmentStatus, number>`, `DashboardShipment` (`center: NamedRef | null`, `driver: NamedRef | null`), `DashboardShipments`, `DashboardIncident`, `DashboardIncidents`, `DashboardCounts` (cada uno `number | null`), `Dashboard = {shipments: DashboardShipments | null; incidents: DashboardIncidents | null; counts: DashboardCounts}`.
  - `features/dashboard/api.ts`: `DASHBOARD_REFRESH_MS = 60_000`, `dashboardKeys` (`all`, `summary(pharmacyId)`), `useDashboard(pharmacyId: number | null)`.
  - `features/dashboard/links.ts`: `DashboardPeriod = 'today' | 'week'`, `periodRange(period, now?)`, `shipmentsHref({pharmacyId, status?, range?})`, `incidentsHref({pharmacyId, status?})`, `activeCentersHref(pharmacyId)`, `activeUsersHref(pharmacyId)`, `pharmacyFromQuery(raw, pharmacies): number | null`.
  - `es.dashboard.*`; fixture `makeDashboard(overrides?)`.

- [ ] **Step 1: Tipos**

Añadir al final de `web/src/lib/api/types.ts`:

```ts
/** Recuento por estado de `GET /dashboard` (spec 6C §4): todas las claves, también las que valen 0. */
export type ShipmentStatusCounts = Record<ShipmentStatus, number>

/** Albarán de «Albaranes de hoy»: pendiente o en ruta con `scheduled_at` hoy. `center` es `null` si ya no existe. */
export type DashboardShipment = {
  id: number
  code: string
  status: ShipmentStatus
  center: NamedRef | null
  scheduled_at: string
  driver: NamedRef | null
}

export type DashboardShipments = {
  today: ShipmentStatusCounts
  week: ShipmentStatusCounts
  in_transit_now: number
  /** Hasta 5, por hora ascendente. */
  upcoming: DashboardShipment[]
}

export type DashboardIncident = {
  id: number
  code: string
  title: string
  status: IncidentStatus
  center: NamedRef
  created_at: string
}

export type DashboardIncidents = {
  open: number
  in_progress: number
  /** Hasta 5 sin resolver, de la más antigua a la más nueva. */
  pending: DashboardIncident[]
}

/** Cada recuento es `null` sin el permiso de ver ese listado. */
export type DashboardCounts = { centers: number | null; pharmacies: number | null; users: number | null }

/** `GET /dashboard` (spec 6C §4 y plan 6C-2): `shipments` e `incidents` son `null` sin su permiso; `counts` nunca. */
export type Dashboard = {
  shipments: DashboardShipments | null
  incidents: DashboardIncidents | null
  counts: DashboardCounts
}
```

- [ ] **Step 2: Textos**

En `web/src/i18n/es.ts`, justo después del bloque `home: { … },` añadir:

```ts
  dashboard: {
    pharmacy: 'Farmacia',
    allPharmacies: 'Todas las farmacias',
    statAria: (label: string, value: number) => `${label}: ${value}`,
    shipments: {
      title: 'Albaranes',
      inTransitNow: 'En ruta ahora',
      period: 'Periodo',
      today: 'Hoy',
      week: 'Esta semana',
      todayList: 'Albaranes de hoy',
      emptyToday: 'No hay albaranes para hoy',
      noDriver: 'Sin conductor',
      noCenter: 'Sin centro',
      seeAll: 'Ver todos',
    },
    incidents: {
      title: 'Incidencias',
      open: 'Abiertas',
      inProgress: 'En curso',
      pending: 'Incidencias pendientes',
      emptyPending: 'No hay incidencias pendientes',
      seeAll: 'Ver todas',
    },
    summary: {
      title: 'Resumen',
      centers: 'Centros activos',
      pharmacies: 'Farmacias',
      users: 'Usuarios activos',
    },
  },
```

- [ ] **Step 3: Fixture**

En `web/src/test/fixtures.ts`, añadir `Dashboard,` a la lista de `import type { … } from '@/lib/api/types'` (tras `CenterOptions,`) y al final del archivo:

```ts
const NO_SHIPMENTS = { draft: 0, pending: 0, in_transit: 0, delivered: 0, failed: 0, returned: 0, cancelled: 0 }

/** `GET /dashboard` del Titular: todos los bloques, con un albarán de hoy y una incidencia pendiente. */
export function makeDashboard(overrides: Partial<Dashboard> = {}): Dashboard {
  return {
    shipments: {
      today: { ...NO_SHIPMENTS, pending: 2, in_transit: 1, delivered: 3 },
      week: { ...NO_SHIPMENTS, draft: 1, pending: 5, in_transit: 1, delivered: 9, failed: 1 },
      in_transit_now: 1,
      upcoming: [
        {
          id: 12,
          code: 'ALB-2026-0007',
          status: 'pending',
          center: { id: 5, name: 'Residencia Los Olivos' },
          scheduled_at: '2026-10-13T08:30:00+00:00',
          driver: { id: 7, name: 'Ana Ruiz' },
        },
      ],
    },
    incidents: {
      open: 2,
      in_progress: 1,
      pending: [
        {
          id: 12,
          code: 'INC-2026-0003',
          title: 'Nevera de la planta 2 sin frío',
          status: 'open',
          center: { id: 4, name: 'Residencia Los Pinos' },
          created_at: '2026-10-12T10:00:00+00:00',
        },
      ],
    },
    counts: { centers: 4, pharmacies: 2, users: 6 },
    ...overrides,
  }
}
```

- [ ] **Step 4: Escribir las pruebas que fallan**

Crear `web/src/features/dashboard/links.test.ts`:

```ts
import {
  activeCentersHref,
  activeUsersHref,
  incidentsHref,
  periodRange,
  pharmacyFromQuery,
  shipmentsHref,
} from './links'

// Martes 13 de octubre de 2026, 23:30 en Madrid (21:30 UTC).
const now = new Date('2026-10-13T21:30:00Z')

describe('enlaces del panel', () => {
  it('«Hoy» y «Esta semana» son fechas de Madrid, de lunes a domingo', () => {
    expect(periodRange('today', now)).toEqual({ from: '2026-10-13', to: '2026-10-13' })
    expect(periodRange('week', now)).toEqual({ from: '2026-10-12', to: '2026-10-18' })
  })

  it('albaranes con estado, farmacia y rango; sin farmacia ni rango, solo el estado', () => {
    expect(shipmentsHref({ pharmacyId: 10, status: 'pending', range: periodRange('week', now) })).toBe(
      '/albaranes?status=pending&pharmacy_id=10&date_from=2026-10-12&date_to=2026-10-18'
    )
    expect(shipmentsHref({ pharmacyId: null, status: 'in_transit' })).toBe('/albaranes?status=in_transit')
    expect(shipmentsHref({ pharmacyId: null, range: periodRange('today', now) })).toBe(
      '/albaranes?date_from=2026-10-13&date_to=2026-10-13'
    )
  })

  it('incidencias, centros y usuarios con las claves de filtro de cada listado', () => {
    expect(incidentsHref({ pharmacyId: 10, status: 'open' })).toBe('/incidencias?status=open&pharmacy_id=10')
    expect(incidentsHref({ pharmacyId: null })).toBe('/incidencias')
    expect(activeCentersHref(10)).toBe('/centros?status=active&pharmacy=10')
    expect(activeCentersHref(null)).toBe('/centros?status=active')
    expect(activeUsersHref(10)).toBe('/usuarios?active=true&pharmacy=10')
  })

  it('?farmacia= solo vale si es una de las farmacias de la sesión y hay más de una', () => {
    const two = [{ id: 10 }, { id: 11 }]

    expect(pharmacyFromQuery('11', two)).toBe(11)
    expect(pharmacyFromQuery('12', two)).toBeNull()
    expect(pharmacyFromQuery('abc', two)).toBeNull()
    expect(pharmacyFromQuery(['10', '11'], two)).toBeNull()
    expect(pharmacyFromQuery(undefined, two)).toBeNull()
    expect(pharmacyFromQuery('10', [{ id: 10 }])).toBeNull()
  })
})
```

Crear `web/src/features/dashboard/api.test.tsx`:

```tsx
import { focusManager, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeDashboard } from '@/test/fixtures'

import { dashboardKeys, useDashboard } from './api'

const get = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get }) }))

/** `staleTime` de 30 s, como el de `app/providers.tsx`. */
function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 30_000 } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('useDashboard', () => {
  beforeEach(() => vi.clearAllMocks())

  afterEach(() => {
    vi.useRealTimers()
    focusManager.setFocused(undefined)
  })

  it('pide el panel sin filtro o con la farmacia, y la farmacia forma parte de la clave', async () => {
    get.mockResolvedValue({ data: { data: makeDashboard() } })
    const { client, wrapper } = setup()

    const all = renderHook(() => useDashboard(null), { wrapper })
    await waitFor(() => expect(all.result.current.data).toEqual(makeDashboard()))
    expect(get).toHaveBeenLastCalledWith('/dashboard', { params: {} })

    const one = renderHook(() => useDashboard(10), { wrapper })
    await waitFor(() => expect(one.result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenLastCalledWith('/dashboard', { params: { 'filter[pharmacy_id]': 10 } })
    expect(client.getQueryData(dashboardKeys.summary(10))).toEqual(makeDashboard())
  })

  it('se vuelve a pedir cada minuto y al volver a la pestaña aunque no hayan pasado 30 s', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    get.mockResolvedValue({ data: { data: makeDashboard() } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useDashboard(null), { wrapper })
    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledTimes(1)

    await act(() => vi.advanceTimersByTimeAsync(60_000))
    await waitFor(() => expect(get).toHaveBeenCalledTimes(2))

    act(() => {
      focusManager.setFocused(false)
      focusManager.setFocused(true)
    })
    await waitFor(() => expect(get).toHaveBeenCalledTimes(3))
  })
})
```

- [ ] **Step 5: Comprobar que fallan**

Run: `pnpm test src/features/dashboard`
Expected: FAIL — `Failed to resolve import "./links"` y `Failed to resolve import "./api"`.

- [ ] **Step 6: Implementar**

Crear `web/src/features/dashboard/api.ts`:

```ts
'use client'

import { useQuery } from '@tanstack/react-query'

import type { Dashboard } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

/** Spec 6C §5.1: el panel se vuelve a pedir cada minuto y al volver a la pestaña. */
export const DASHBOARD_REFRESH_MS = 60_000

export const dashboardKeys = {
  all: ['dashboard'] as const,
  /** `null` = todas las farmacias. */
  summary: (pharmacyId: number | null) => ['dashboard', pharmacyId] as const,
}

export function useDashboard(pharmacyId: number | null) {
  const api = useApi()

  return useQuery({
    queryKey: dashboardKeys.summary(pharmacyId),
    queryFn: async () =>
      (
        await api.get<{ data: Dashboard }>('/dashboard', {
          params: pharmacyId === null ? {} : { 'filter[pharmacy_id]': pharmacyId },
        })
      ).data.data,
    refetchInterval: DASHBOARD_REFRESH_MS,
    // `'always'`: con el staleTime global de 30 s, `true` no pediría nada al volver a la pestaña antes de ese tiempo.
    refetchOnWindowFocus: 'always',
  })
}
```

Crear `web/src/features/dashboard/links.ts`:

```ts
import type { IncidentStatus, ShipmentStatus } from '@/lib/api/types'
import { hrefWithQuery } from '@/lib/api/urlFilters'
import { todayDate, weekRange } from '@/lib/dateTime'
import { parseId } from '@/lib/routeParams'

export type DashboardPeriod = 'today' | 'week'

/** Rango `YYYY-MM-DD` del periodo en Europe/Madrid, el mismo que cuenta la API (spec 6C §2). */
export function periodRange(period: DashboardPeriod, now: Date = new Date()): { from: string; to: string } {
  if (period === 'week') return weekRange(now)

  const today = todayDate(now)

  return { from: today, to: today }
}

/**
 * Enlaces del panel a los listados, solo con filtros que esos listados leen de la URL (sus páginas, con
 * `filtersFromSearchParams`). Las claves son las de `filter[...]` de cada listado: `pharmacy_id` en albaranes e
 * incidencias, `pharmacy` en centros y usuarios.
 */
export function shipmentsHref(options: {
  pharmacyId: number | null
  status?: ShipmentStatus
  range?: { from: string; to: string }
}): string {
  return hrefWithQuery('/albaranes', {
    status: options.status,
    pharmacy_id: options.pharmacyId,
    date_from: options.range?.from,
    date_to: options.range?.to,
  })
}

export function incidentsHref(options: { pharmacyId: number | null; status?: IncidentStatus }): string {
  return hrefWithQuery('/incidencias', { status: options.status, pharmacy_id: options.pharmacyId })
}

export function activeCentersHref(pharmacyId: number | null): string {
  return hrefWithQuery('/centros', { status: 'active', pharmacy: pharmacyId })
}

export function activeUsersHref(pharmacyId: number | null): string {
  return hrefWithQuery('/usuarios', { active: 'true', pharmacy: pharmacyId })
}

/**
 * Farmacia del panel desde `?farmacia=`: solo una de la sesión (las visibles) y solo si hay más de una (con una sola no
 * hay selector y el filtro no cambiaría nada). Cualquier otro valor (`abc`, otra farmacia, repetido) → `null` (todas).
 */
export function pharmacyFromQuery(
  raw: string | string[] | undefined,
  pharmacies: readonly { id: number }[]
): number | null {
  const id = typeof raw === 'string' ? parseId(raw) : null

  return pharmacies.length > 1 && pharmacies.some(pharmacy => pharmacy.id === id) ? id : null
}
```

- [ ] **Step 7: Comprobar que pasan**

Run: `pnpm test src/features/dashboard`
Expected: PASS (6 pruebas).

- [ ] **Step 8: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/src/lib/api/types.ts web/src/i18n/es.ts web/src/test/fixtures.ts web/src/features/dashboard
git commit -m "$(cat <<'MSG'
feat(web): tipos, API y enlaces del panel de inicio

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 4: Panel de inicio en `/`

**Files:**
- Create: `web/src/features/dashboard/StatCard.tsx`, `ShipmentsBlock.tsx`, `IncidentsBlock.tsx`, `SummaryBlock.tsx`, `DashboardView.tsx`
- Test: `web/src/features/dashboard/DashboardView.test.tsx`
- Modify: `web/src/app/(app)/(main)/page.tsx`
- Modify: `web/src/i18n/es.ts` (bloque `home`)

**Interfaces:**
- Consumes: `useDashboard`, `periodRange`, `shipmentsHref`, `incidentsHref`, `activeCentersHref`, `activeUsersHref`, `pharmacyFromQuery` (tarea 3); `hrefWithQuery` (tarea 1); `formatTime` (tarea 1), `formatDate`; `FilterSelect`, `LoadError`, `StatusChip`; `SHIPMENT_STATUSES`, `STATUS_COLORS`, `statusLabel` de albaranes e incidencias; `hasAny`, `requireTenantSession`; `makeDashboard` (tarea 3).
- Produces: `StatCard({label, value, href, highlight?})`; `ShipmentsBlock({data, pharmacyId, now})`; `IncidentsBlock({data, pharmacyId})`; `SummaryBlock({counts, pharmacyId})`; `DashboardView({greeting, pharmacies, pharmacyId})`; `es.home.noAccess`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `web/src/features/dashboard/DashboardView.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeDashboard } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { DashboardView } from './DashboardView'

const useDashboard = vi.fn()
const replace = vi.fn()
const refetch = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ replace }) }))
vi.mock('./api', () => ({ useDashboard: (pharmacyId: number | null) => useDashboard(pharmacyId) }))

const t = es.dashboard
// Martes 13 de octubre de 2026 a las 12:00 de Madrid: el momento en que se pidió el panel.
const FETCHED_AT = new Date('2026-10-13T10:00:00Z').getTime()
const ONE = [{ id: 10, name: 'Farmacia Centro' }]
const TWO = [...ONE, { id: 11, name: 'Farmacia Norte' }]

function loaded(data = makeDashboard(), error: unknown = null) {
  useDashboard.mockReturnValue({ data, error, dataUpdatedAt: FETCHED_AT, refetch })
}

const view = (pharmacyId: number | null = null, pharmacies = TWO) =>
  render(<DashboardView greeting="Hola, Ana" pharmacies={pharmacies} pharmacyId={pharmacyId} />)

const link = (label: string, value: number) => screen.getByRole('link', { name: t.statAria(label, value) })

describe('DashboardView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    loaded()
  })

  it('pinta los tres bloques con sus recuentos de hoy y enlaces a los listados filtrados', () => {
    view()

    expect(screen.getByRole('heading', { level: 1, name: 'Hola, Ana' })).toBeInTheDocument()
    expect(link(t.shipments.inTransitNow, 1)).toHaveAttribute('href', '/albaranes?status=in_transit')
    expect(link(es.shipments.statuses.pending, 2)).toHaveAttribute(
      'href',
      '/albaranes?status=pending&date_from=2026-10-13&date_to=2026-10-13'
    )
    expect(link(es.shipments.statuses.draft, 0)).toBeInTheDocument()
    expect(link(t.incidents.open, 2)).toHaveAttribute('href', '/incidencias?status=open')
    expect(link(t.incidents.inProgress, 1)).toHaveAttribute('href', '/incidencias?status=in_progress')
    expect(link(t.summary.centers, 4)).toHaveAttribute('href', '/centros?status=active')
    expect(link(t.summary.pharmacies, 2)).toHaveAttribute('href', '/farmacias')
    expect(link(t.summary.users, 6)).toHaveAttribute('href', '/usuarios?active=true')
  })

  it('«Esta semana» cambia los recuentos y el rango de lunes a domingo', async () => {
    view()

    await userEvent.click(screen.getByRole('button', { name: t.shipments.week }))

    expect(link(es.shipments.statuses.pending, 5)).toHaveAttribute(
      'href',
      '/albaranes?status=pending&date_from=2026-10-12&date_to=2026-10-18'
    )
    expect(link(es.shipments.statuses.draft, 1)).toBeInTheDocument()
    // «En ruta ahora» no depende del periodo.
    expect(link(t.shipments.inTransitNow, 1)).toBeInTheDocument()
  })

  it('las listas enlazan a cada ficha y «Ver todos» a los listados', () => {
    view()

    const shipments = screen.getByRole('list', { name: t.shipments.todayList })
    expect(within(shipments).getByRole('link', { name: 'ALB-2026-0007' })).toHaveAttribute('href', '/albaranes/12')
    expect(within(shipments).getByText('10:30 · Residencia Los Olivos · Ana Ruiz')).toBeInTheDocument()
    expect(within(shipments).getByText(es.shipments.statuses.pending)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.shipments.seeAll })).toHaveAttribute(
      'href',
      '/albaranes?date_from=2026-10-13&date_to=2026-10-13'
    )

    const incidents = screen.getByRole('list', { name: t.incidents.pending })
    expect(within(incidents).getByRole('link', { name: 'INC-2026-0003' })).toHaveAttribute('href', '/incidencias/12')
    expect(within(incidents).getByText('Residencia Los Pinos · 12/10/2026')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.incidents.seeAll })).toHaveAttribute('href', '/incidencias')
  })

  it('un albarán de hoy sin centro ni conductor lo dice', () => {
    const base = makeDashboard()
    const [first] = base.shipments?.upcoming ?? []
    loaded(
      makeDashboard({
        shipments: base.shipments && { ...base.shipments, upcoming: [{ ...first, center: null, driver: null }] },
      })
    )
    view()

    expect(screen.getByText(`10:30 · ${t.shipments.noCenter} · ${t.shipments.noDriver}`)).toBeInTheDocument()
  })

  it('sin un bloque (null) no lo pinta; sin ningún recuento no hay «Resumen»', () => {
    loaded(
      makeDashboard({ shipments: null, incidents: null, counts: { centers: null, pharmacies: null, users: null } })
    )
    view()

    expect(screen.queryByRole('heading', { name: t.shipments.title })).not.toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: t.incidents.title })).not.toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: t.summary.title })).not.toBeInTheDocument()
  })

  it('un recuento null se omite y los demás se pintan', () => {
    loaded(makeDashboard({ counts: { centers: 3, pharmacies: null, users: null } }))
    view()

    expect(link(t.summary.centers, 3)).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: startsWith(t.summary.pharmacies) })).not.toBeInTheDocument()
  })

  it('listas vacías con su texto', () => {
    const base = makeDashboard()
    loaded(
      makeDashboard({
        shipments: base.shipments && { ...base.shipments, upcoming: [] },
        incidents: base.incidents && { ...base.incidents, pending: [] },
      })
    )
    view()

    expect(screen.getByText(t.shipments.emptyToday)).toBeInTheDocument()
    expect(screen.getByText(t.incidents.emptyPending)).toBeInTheDocument()
  })

  it('mientras carga muestra el esqueleto; un error sin datos, el mensaje con «Reintentar»', async () => {
    useDashboard.mockReturnValue({ data: undefined, error: null, dataUpdatedAt: 0, refetch })
    const { unmount } = view()
    expect(screen.getByLabelText(es.common.loading)).toHaveAttribute('aria-busy', 'true')
    unmount()

    useDashboard.mockReturnValue({
      data: undefined,
      error: new ApiError(500, 'SERVER_ERROR', 'Error del servidor'),
      dataUpdatedAt: 0,
      refetch,
    })
    view()
    expect(screen.getByText('Error del servidor')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.retry }))
    expect(refetch).toHaveBeenCalled()
  })

  it('un refresco fallido conserva el último panel y avisa', () => {
    loaded(makeDashboard(), new ApiError(0, 'NETWORK_ERROR', 'Sin conexión'))
    view()

    expect(screen.getByText('Sin conexión')).toBeInTheDocument()
    expect(link(t.shipments.inTransitNow, 1)).toBeInTheDocument()
  })

  it('con varias farmacias, el selector lleva la elegida a la URL y los enlaces la incluyen', async () => {
    view(11)

    expect(useDashboard).toHaveBeenCalledWith(11)
    expect(screen.getByRole('combobox', { name: startsWith(t.pharmacy) })).toHaveTextContent('Farmacia Norte')
    expect(link(t.shipments.inTransitNow, 1)).toHaveAttribute('href', '/albaranes?status=in_transit&pharmacy_id=11')
    expect(link(t.incidents.open, 2)).toHaveAttribute('href', '/incidencias?status=open&pharmacy_id=11')
    expect(link(t.summary.centers, 4)).toHaveAttribute('href', '/centros?status=active&pharmacy=11')
    expect(link(t.summary.users, 6)).toHaveAttribute('href', '/usuarios?active=true&pharmacy=11')

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.pharmacy) }))
    await userEvent.click(screen.getByRole('option', { name: 'Farmacia Centro' }))
    expect(replace).toHaveBeenLastCalledWith('/?farmacia=10')

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.pharmacy) }))
    await userEvent.click(screen.getByRole('option', { name: t.allPharmacies }))
    expect(replace).toHaveBeenLastCalledWith('/')
  })

  it('con una sola farmacia no hay selector', () => {
    view(null, ONE)

    expect(screen.queryByRole('combobox', { name: startsWith(t.pharmacy) })).not.toBeInTheDocument()
  })
})
```

- [ ] **Step 2: Comprobar que falla**

Run: `pnpm test src/features/dashboard/DashboardView.test.tsx`
Expected: FAIL — `Failed to resolve import "./DashboardView"`.

- [ ] **Step 3: Tarjeta y bloques**

Crear `web/src/features/dashboard/StatCard.tsx`:

```tsx
'use client'

import { Card, CardActionArea, Typography } from '@mui/material'
import Link from 'next/link'

import { es } from '@/i18n/es'

/** Recuento del panel que enlaza al listado filtrado. `highlight`: tarjeta destacada («En ruta ahora»). */
export function StatCard({
  label,
  value,
  href,
  highlight = false,
}: {
  label: string
  value: number
  href: string
  highlight?: boolean
}) {
  return (
    <Card
      variant="outlined"
      sx={
        highlight ? { bgcolor: 'primary.main', color: 'primary.contrastText', borderColor: 'primary.main' } : undefined
      }
    >
      <CardActionArea
        component={Link}
        href={href}
        aria-label={es.dashboard.statAria(label, value)}
        sx={{ p: 2, height: '100%' }}
      >
        <Typography variant={highlight ? 'h1' : 'h2'} component="p">
          {value}
        </Typography>
        <Typography color={highlight ? 'inherit' : 'text.secondary'}>{label}</Typography>
      </CardActionArea>
    </Card>
  )
}
```

Crear `web/src/features/dashboard/ShipmentsBlock.tsx`:

```tsx
'use client'

import {
  Box,
  Button,
  Card,
  CardContent,
  Link as MuiLink,
  List,
  ListItem,
  ListItemText,
  Stack,
  ToggleButton,
  ToggleButtonGroup,
  Typography,
} from '@mui/material'
import Link from 'next/link'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { SHIPMENT_STATUSES, STATUS_COLORS, statusLabel } from '@/features/shipments/labels'
import { es } from '@/i18n/es'
import type { DashboardShipments } from '@/lib/api/types'
import { formatTime } from '@/lib/format'

import { periodRange, shipmentsHref, type DashboardPeriod } from './links'
import { StatCard } from './StatCard'

const t = es.dashboard.shipments

/**
 * Bloque «Albaranes» del panel (spec 6C §5.1). `now` es el momento en que se pidió el panel: los enlaces usan el mismo
 * día y la misma semana que contó la API.
 */
export function ShipmentsBlock({
  data,
  pharmacyId,
  now,
}: {
  data: DashboardShipments
  pharmacyId: number | null
  now: Date
}) {
  const [period, setPeriod] = useState<DashboardPeriod>('today')
  const counts = period === 'today' ? data.today : data.week
  const range = periodRange(period, now)

  return (
    <Stack spacing={2} component="section" aria-labelledby="dashboard-shipments">
      <Typography variant="h2" id="dashboard-shipments">
        {t.title}
      </Typography>
      <Box display="grid" gap={2} gridTemplateColumns={{ xs: '1fr', md: 'minmax(200px, 1fr) 3fr' }}>
        <StatCard
          highlight
          label={t.inTransitNow}
          value={data.in_transit_now}
          href={shipmentsHref({ pharmacyId, status: 'in_transit' })}
        />
        <Stack spacing={1}>
          <ToggleButtonGroup
            exclusive
            size="small"
            value={period}
            aria-label={t.period}
            onChange={(_, value: DashboardPeriod | null) => {
              // Pulsar el botón ya elegido devuelve `null`: se queda como estaba.
              if (value) setPeriod(value)
            }}
          >
            <ToggleButton value="today">{t.today}</ToggleButton>
            <ToggleButton value="week">{t.week}</ToggleButton>
          </ToggleButtonGroup>
          <Box display="grid" gap={1} gridTemplateColumns="repeat(auto-fill, minmax(130px, 1fr))">
            {SHIPMENT_STATUSES.map(status => (
              <StatCard
                key={status}
                label={statusLabel(status)}
                value={counts[status]}
                href={shipmentsHref({ pharmacyId, status, range })}
              />
            ))}
          </Box>
        </Stack>
      </Box>
      <Card>
        <CardContent>
          <Typography variant="h3" gutterBottom>
            {t.todayList}
          </Typography>
          {data.upcoming.length === 0 ? (
            <Typography color="text.secondary">{t.emptyToday}</Typography>
          ) : (
            <List dense aria-label={t.todayList}>
              {data.upcoming.map(shipment => (
                <ListItem
                  key={shipment.id}
                  divider
                  secondaryAction={
                    <StatusChip label={statusLabel(shipment.status)} color={STATUS_COLORS[shipment.status]} />
                  }
                >
                  <ListItemText
                    primary={
                      <MuiLink component={Link} href={`/albaranes/${shipment.id}`}>
                        {shipment.code}
                      </MuiLink>
                    }
                    secondary={`${formatTime(shipment.scheduled_at)} · ${shipment.center?.name ?? t.noCenter} · ${
                      shipment.driver?.name ?? t.noDriver
                    }`}
                  />
                </ListItem>
              ))}
            </List>
          )}
          <Button
            component={Link}
            href={shipmentsHref({ pharmacyId, range: periodRange('today', now) })}
            sx={{ mt: 1 }}
          >
            {t.seeAll}
          </Button>
        </CardContent>
      </Card>
    </Stack>
  )
}
```

Crear `web/src/features/dashboard/IncidentsBlock.tsx`:

```tsx
'use client'

import {
  Box,
  Button,
  Card,
  CardContent,
  Link as MuiLink,
  List,
  ListItem,
  ListItemText,
  Stack,
  Typography,
} from '@mui/material'
import Link from 'next/link'

import { StatusChip } from '@/components/data/StatusChip'
import { STATUS_COLORS, statusLabel } from '@/features/incidents/labels'
import { es } from '@/i18n/es'
import type { DashboardIncidents } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { incidentsHref } from './links'
import { StatCard } from './StatCard'

const t = es.dashboard.incidents

/** Bloque «Incidencias» del panel (spec 6C §5.1): abiertas, en curso y las 5 pendientes más antiguas. */
export function IncidentsBlock({ data, pharmacyId }: { data: DashboardIncidents; pharmacyId: number | null }) {
  return (
    <Stack spacing={2} component="section" aria-labelledby="dashboard-incidents">
      <Typography variant="h2" id="dashboard-incidents">
        {t.title}
      </Typography>
      <Box display="grid" gap={2} gridTemplateColumns="repeat(auto-fill, minmax(160px, 1fr))">
        <StatCard label={t.open} value={data.open} href={incidentsHref({ pharmacyId, status: 'open' })} />
        <StatCard
          label={t.inProgress}
          value={data.in_progress}
          href={incidentsHref({ pharmacyId, status: 'in_progress' })}
        />
      </Box>
      <Card>
        <CardContent>
          <Typography variant="h3" gutterBottom>
            {t.pending}
          </Typography>
          {data.pending.length === 0 ? (
            <Typography color="text.secondary">{t.emptyPending}</Typography>
          ) : (
            <List dense aria-label={t.pending}>
              {data.pending.map(incident => (
                <ListItem
                  key={incident.id}
                  divider
                  secondaryAction={
                    <StatusChip label={statusLabel(incident.status)} color={STATUS_COLORS[incident.status]} />
                  }
                >
                  <ListItemText
                    primary={
                      <>
                        <MuiLink component={Link} href={`/incidencias/${incident.id}`}>
                          {incident.code}
                        </MuiLink>{' '}
                        {incident.title}
                      </>
                    }
                    secondary={`${incident.center.name} · ${formatDate(incident.created_at)}`}
                  />
                </ListItem>
              ))}
            </List>
          )}
          <Button component={Link} href={incidentsHref({ pharmacyId })} sx={{ mt: 1 }}>
            {t.seeAll}
          </Button>
        </CardContent>
      </Card>
    </Stack>
  )
}
```

Crear `web/src/features/dashboard/SummaryBlock.tsx`:

```tsx
'use client'

import { Box, Stack, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { DashboardCounts } from '@/lib/api/types'

import { activeCentersHref, activeUsersHref } from './links'
import { StatCard } from './StatCard'

const t = es.dashboard.summary

/** Bloque «Resumen» (spec 6C §5.1): cada recuento solo si la API lo envía; sin ninguno, no se pinta. */
export function SummaryBlock({ counts, pharmacyId }: { counts: DashboardCounts; pharmacyId: number | null }) {
  const items = [
    { key: 'centers', label: t.centers, value: counts.centers, href: activeCentersHref(pharmacyId) },
    // El número de farmacias no cambia con el filtro (spec 6C §4): el enlace tampoco lo lleva.
    { key: 'pharmacies', label: t.pharmacies, value: counts.pharmacies, href: '/farmacias' },
    { key: 'users', label: t.users, value: counts.users, href: activeUsersHref(pharmacyId) },
  ].filter((item): item is typeof item & { value: number } => item.value !== null)

  if (items.length === 0) return null

  return (
    <Stack spacing={2} component="section" aria-labelledby="dashboard-summary">
      <Typography variant="h2" id="dashboard-summary">
        {t.title}
      </Typography>
      <Box display="grid" gap={2} gridTemplateColumns="repeat(auto-fill, minmax(160px, 1fr))">
        {items.map(item => (
          <StatCard key={item.key} label={item.label} value={item.value} href={item.href} />
        ))}
      </Box>
    </Stack>
  )
}
```

- [ ] **Step 4: Vista del panel**

Crear `web/src/features/dashboard/DashboardView.tsx`:

```tsx
'use client'

import { Box, Skeleton, Stack, Typography } from '@mui/material'
import { useRouter } from 'next/navigation'

import { FilterSelect } from '@/components/data/FilterSelect'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { hrefWithQuery } from '@/lib/api/urlFilters'

import { useDashboard } from './api'
import { IncidentsBlock } from './IncidentsBlock'
import { ShipmentsBlock } from './ShipmentsBlock'
import { SummaryBlock } from './SummaryBlock'

const t = es.dashboard

/**
 * Panel de inicio (spec 6C §5.1). La farmacia elegida va en la URL (`?farmacia=`; la página la valida contra las de la
 * sesión) y forma parte de la clave de la query. Cada bloque sale solo si la API no lo envía `null`.
 */
export function DashboardView({
  greeting,
  pharmacies,
  pharmacyId,
}: {
  greeting: string
  pharmacies: readonly { id: number; name: string }[]
  pharmacyId: number | null
}) {
  const router = useRouter()
  const query = useDashboard(pharmacyId)
  const data = query.data

  return (
    <Stack spacing={3}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{greeting}</Typography>
        {pharmacies.length > 1 && (
          <FilterSelect
            label={t.pharmacy}
            allLabel={t.allPharmacies}
            value={pharmacyId === null ? '' : String(pharmacyId)}
            options={pharmacies.map(pharmacy => ({ value: String(pharmacy.id), label: pharmacy.name }))}
            onChange={value => router.replace(hrefWithQuery('/', { farmacia: value }))}
          />
        )}
      </Stack>
      {data === undefined ? (
        query.error ? (
          <LoadError error={query.error} onRetry={query.refetch} />
        ) : (
          <Box aria-busy="true" aria-label={es.common.loading} display="grid" gap={2}>
            <Skeleton variant="rounded" height={160} />
            <Skeleton variant="rounded" height={160} />
            <Skeleton variant="rounded" height={120} />
          </Box>
        )
      ) : (
        <>
          {/* Un refresco fallido conserva el último panel (TanStack guarda `data`) y lo avisa encima. */}
          {query.error ? <LoadError error={query.error} onRetry={query.refetch} /> : null}
          {data.shipments && (
            <ShipmentsBlock data={data.shipments} pharmacyId={pharmacyId} now={new Date(query.dataUpdatedAt)} />
          )}
          {data.incidents && <IncidentsBlock data={data.incidents} pharmacyId={pharmacyId} />}
          <SummaryBlock counts={data.counts} pharmacyId={pharmacyId} />
        </>
      )}
    </Stack>
  )
}
```

- [ ] **Step 5: Comprobar que pasa**

Run: `pnpm test src/features/dashboard`
Expected: PASS (17 pruebas: 11 de `DashboardView`, 4 de `links` y 2 de `api`).

- [ ] **Step 6: Portada y textos**

En `web/src/i18n/es.ts`, sustituir el bloque

```ts
  home: {
    greeting: (name: string) => `Hola, ${name}`,
    pharmacies: 'Tus farmacias',
    noPharmacies: 'Todavía no tienes farmacias asignadas.',
  },
```

por

```ts
  home: {
    greeting: (name: string) => `Hola, ${name}`,
    noAccess: 'No tienes acceso al panel.',
  },
```

(`home.pharmacies` y `home.noPharmacies` solo los usaba la portada antigua; la lista de farmacias desaparece: el selector del panel ya las muestra.)

Sustituir `web/src/app/(app)/(main)/page.tsx` por:

```tsx
import { Stack, Typography } from '@mui/material'

import { DashboardView } from '@/features/dashboard/DashboardView'
import { pharmacyFromQuery } from '@/features/dashboard/links'
import { es } from '@/i18n/es'
import { hasAny } from '@/lib/auth/permissions'
import { requireTenantSession } from '@/lib/auth/session'

/**
 * Portada (spec 6C §5.1). Sin `dashboard.view` no es un 404: se ve el saludo y el aviso. `?farmacia=` solo vale si es
 * una farmacia de la sesión (las visibles) y hay más de una; si no, se ignora y el panel es de todas.
 */
export default async function HomePage({ searchParams }: { searchParams: Promise<{ farmacia?: string | string[] }> }) {
  const { account } = await requireTenantSession()
  const greeting = es.home.greeting(account.user.name)

  if (!hasAny(account.permissions, 'dashboard.view')) {
    return (
      <Stack spacing={3}>
        <Typography variant="h1">{greeting}</Typography>
        <Typography color="text.secondary">{es.home.noAccess}</Typography>
      </Stack>
    )
  }

  const pharmacyId = pharmacyFromQuery((await searchParams).farmacia, account.pharmacies)

  return <DashboardView greeting={greeting} pharmacies={account.pharmacies} pharmacyId={pharmacyId} />
}
```

- [ ] **Step 7: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde (si `pnpm typecheck` se queja de `es.home.pharmacies`, queda algún uso: `grep -rn "home\.\(pharmacies\|noPharmacies\)" src` debe salir vacío).

```bash
cd .. && git add web/src/features/dashboard 'web/src/app/(app)/(main)/page.tsx' web/src/i18n/es.ts
git commit -m "$(cat <<'MSG'
feat(web): panel de inicio con albaranes, incidencias y resumen

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 5: Tipos, textos, fixture, API y etiquetas de la auditoría

**Files:**
- Modify: `web/src/lib/api/types.ts` (tipos de `GET /audit-logs`)
- Modify: `web/src/i18n/es.ts` (bloque `audit`)
- Modify: `web/src/test/fixtures.ts` (`makeAuditLog`)
- Create: `web/src/features/audit/api.ts`, `web/src/features/audit/labels.ts`
- Test: `web/src/features/audit/api.test.tsx`, `web/src/features/audit/labels.test.ts`

**Interfaces:**
- Consumes: `useApi`, `toListQuery`, `ListParams`, `Paginated`, `NamedRef`, `FilterOption`.
- Produces:
  - Tipos: `AuditSubjectType`, `AuditValue = string | number | boolean | null`, `AuditChange` (unión `{field, label, old, new}` | `{field, label, redacted: true}` | `{field, label, added: string[], removed: string[]}`), `AuditLog` (`actor: {id: number | null; name: string}`, nunca `null`), `AuditActor = {id; name; deleted}`.
  - `features/audit/api.ts`: `AuditFilters = {actor_id; subject_type: '' | AuditSubjectType; from; to}`, `AuditListParams`, `EMPTY_AUDIT_FILTERS`, `auditKeys` (`all`, `lists`, `list(params)`, `actors`), `useAuditLogs(params)`, `useAuditActors()`.
  - `features/audit/labels.ts`: `AUDIT_SUBJECT_TYPES`, `subjectTypeLabel(type)`, `SUBJECT_TYPE_OPTIONS`, `subjectHref(subject): string | null`, `actorOptions(actors)`, `formatChange(change): string`.
  - `es.audit.*`; fixture `makeAuditLog(overrides?)`.

- [ ] **Step 1: Tipos**

Añadir al final de `web/src/lib/api/types.ts`:

```ts
/** Tipos de ficha de la auditoría (spec 6C §3.1). `auth`: accesos (logins). */
export type AuditSubjectType = 'pharmacy' | 'user' | 'role' | 'center' | 'shipment' | 'incident' | 'auth'

export type AuditValue = string | number | boolean | null

/**
 * Cambio de un registro (spec 6C §3.4): valor anterior y nuevo; un campo sensible que cambió (`redacted`, sin valor); o
 * una lista con lo añadido y lo quitado (nombres).
 */
export type AuditChange =
  | { field: string; label: string; old: AuditValue; new: AuditValue }
  | { field: string; label: string; redacted: true }
  | { field: string; label: string; added: string[]; removed: string[] }

/**
 * Elemento de `GET /audit-logs` (plan 6C-1). `actor` siempre llega: sin usuario, `id: null` y `name` «Invitación
 * pública» o «Desconocido». Los eventos `auth.*` llevan `subject.type = 'auth'` con el id y el nombre del usuario.
 */
export type AuditLog = {
  id: number
  event: string
  event_label: string
  actor: { id: number | null; name: string }
  subject: { type: AuditSubjectType; id: number | null; label: string }
  changes: AuditChange[]
  ip: string | null
  created_at: string
}

/** Elemento de `GET /audit-logs/actors`: autores del cliente, también los borrados. */
export type AuditActor = { id: number; name: string; deleted: boolean }
```

- [ ] **Step 2: Textos**

En `web/src/i18n/es.ts`, justo antes del bloque `notifications: {` (el último), añadir:

```ts
  audit: {
    title: 'Auditoría',
    columns: { date: 'Fecha', actor: 'Usuario', event: 'Acción', subject: 'Ficha', detail: 'Detalle' },
    filters: { actor: 'Usuario', subjectType: 'Tipo de ficha', dateFrom: 'Desde', dateTo: 'Hasta' },
    subjectTypes: {
      pharmacy: 'Farmacia',
      user: 'Usuario',
      role: 'Rol',
      center: 'Centro',
      shipment: 'Albarán',
      incident: 'Incidencia',
      auth: 'Acceso',
    },
    deletedActor: (name: string) => `${name} (eliminado)`,
    showDetail: 'Ver detalle',
    hideDetail: 'Ocultar detalle',
    detailAria: (event: string, subject: string) => `Detalle: ${event}, ${subject}`,
    changed: 'cambiado',
    emptyValue: '(vacío)',
    noChanges: 'Sin cambios registrados',
    ip: (ip: string) => `IP: ${ip}`,
  },
```

- [ ] **Step 3: Fixture**

En `web/src/test/fixtures.ts`, añadir `AuditLog,` a la lista de `import type { … } from '@/lib/api/types'` (tras `AppNotification,`) y al final del archivo:

```ts
/** Registro de auditoría: un albarán que pasa de pendiente a en ruta, hecho por Ana Ruiz. */
export function makeAuditLog(overrides: Partial<AuditLog> = {}): AuditLog {
  return {
    id: 30,
    event: 'shipment.departed',
    event_label: 'Albarán en ruta',
    actor: { id: 7, name: 'Ana Ruiz' },
    subject: { type: 'shipment', id: 12, label: 'ALB-2026-0007' },
    changes: [{ field: 'status', label: 'Estado', old: 'Pendiente', new: 'En ruta' }],
    ip: '203.0.113.5',
    created_at: '2026-10-13T08:15:00+00:00',
    ...overrides,
  }
}
```

- [ ] **Step 4: Escribir las pruebas que fallan**

Crear `web/src/features/audit/labels.test.ts`:

```ts
import { es } from '@/i18n/es'

import { actorOptions, formatChange, SUBJECT_TYPE_OPTIONS, subjectHref } from './labels'

describe('etiquetas de la auditoría', () => {
  it('formatea cada forma de cambio', () => {
    expect(formatChange({ field: 'status', label: 'Estado', old: 'Pendiente', new: 'En ruta' })).toBe(
      'Estado: Pendiente → En ruta'
    )
    expect(formatChange({ field: 'email', label: 'Email', redacted: true })).toBe('Email: cambiado')
    expect(
      formatChange({ field: 'permissions', label: 'Permisos', added: ['Ver albaranes'], removed: ['Ver centros'] })
    ).toBe('Permisos: +Ver albaranes, −Ver centros')
    expect(formatChange({ field: 'pharmacies', label: 'Farmacias', added: [], removed: ['Farmacia Norte'] })).toBe(
      'Farmacias: −Farmacia Norte'
    )
  })

  it('valores vacíos, booleanos y números', () => {
    expect(formatChange({ field: 'phone', label: 'Nombre', old: null, new: 'Ana' })).toBe('Nombre: (vacío) → Ana')
    expect(formatChange({ field: 'x', label: 'Robot', old: true, new: false })).toBe('Robot: Sí → No')
    expect(formatChange({ field: 'beds', label: 'Plazas', old: 40, new: '' })).toBe('Plazas: 40 → (vacío)')
  })

  it('enlace a la ficha solo si el tipo tiene página y hay id', () => {
    expect(subjectHref({ type: 'shipment', id: 12, label: 'ALB-2026-0007' })).toBe('/albaranes/12')
    expect(subjectHref({ type: 'role', id: 3, label: 'Técnico' })).toBe('/roles/3')
    expect(subjectHref({ type: 'auth', id: 7, label: 'Ana Ruiz' })).toBeNull()
    expect(subjectHref({ type: 'center', id: null, label: 'Residencia' })).toBeNull()
  })

  it('los autores borrados llevan «(eliminado)» y los tipos de ficha, su etiqueta', () => {
    expect(
      actorOptions([
        { id: 7, name: 'Ana Ruiz', deleted: false },
        { id: 8, name: 'Luis Pérez', deleted: true },
      ])
    ).toEqual([
      { value: '7', label: 'Ana Ruiz' },
      { value: '8', label: 'Luis Pérez (eliminado)' },
    ])
    expect(SUBJECT_TYPE_OPTIONS.map(option => option.label)).toEqual(Object.values(es.audit.subjectTypes))
  })
})
```

Crear `web/src/features/audit/api.test.tsx`:

```tsx
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeAuditLog } from '@/test/fixtures'

import { EMPTY_AUDIT_FILTERS, useAuditActors, useAuditLogs } from './api'

const get = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get }) }))

function wrapper({ children }: { children: ReactNode }) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })

  return <QueryClientProvider client={client}>{children}</QueryClientProvider>
}

describe('API de auditoría', () => {
  beforeEach(() => vi.clearAllMocks())

  it('el listado envía página, búsqueda, orden y filtros como filter[...]', async () => {
    const page = { data: [makeAuditLog()], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } }
    get.mockResolvedValue({ data: page })

    const { result } = renderHook(
      () =>
        useAuditLogs({
          page: 2,
          perPage: 25,
          search: 'ALB',
          sort: '-created_at',
          filters: { ...EMPTY_AUDIT_FILTERS, actor_id: '7', subject_type: 'shipment', from: '2026-10-01' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.data).toEqual(page))
    expect(get).toHaveBeenCalledWith('/audit-logs', {
      params: {
        page: 2,
        per_page: 25,
        search: 'ALB',
        sort: '-created_at',
        'filter[actor_id]': '7',
        'filter[subject_type]': 'shipment',
        'filter[from]': '2026-10-01',
        'filter[to]': undefined,
      },
    })
  })

  it('los autores salen de /audit-logs/actors', async () => {
    get.mockResolvedValue({ data: { data: [{ id: 7, name: 'Ana Ruiz', deleted: false }] } })

    const { result } = renderHook(() => useAuditActors(), { wrapper })

    await waitFor(() => expect(result.current.data).toEqual([{ id: 7, name: 'Ana Ruiz', deleted: false }]))
    expect(get).toHaveBeenCalledWith('/audit-logs/actors')
  })
})
```

- [ ] **Step 5: Comprobar que fallan**

Run: `pnpm test src/features/audit`
Expected: FAIL — `Failed to resolve import "./labels"` y `Failed to resolve import "./api"`.

- [ ] **Step 6: Implementar**

Crear `web/src/features/audit/api.ts`:

```ts
'use client'

import { keepPreviousData, useQuery } from '@tanstack/react-query'

import { toListQuery, type ListParams } from '@/lib/api/list'
import type { AuditActor, AuditLog, AuditSubjectType, Paginated } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

/** Claves de `filter[...]` de `GET /audit-logs` que usa la web (spec 6C §3.4 y §5.2). */
export type AuditFilters = { actor_id: string; subject_type: '' | AuditSubjectType; from: string; to: string }
export type AuditListParams = ListParams<AuditFilters>

export const EMPTY_AUDIT_FILTERS: AuditFilters = { actor_id: '', subject_type: '', from: '', to: '' }

export const auditKeys = {
  all: ['audit'] as const,
  lists: ['audit', 'list'] as const,
  list: (params: AuditListParams) => [...auditKeys.lists, params] as const,
  actors: ['audit', 'actors'] as const,
}

/** La API ordena siempre por `-created_at` (su única ordenación): el `sort` de la tabla es ese. */
export function useAuditLogs(params: AuditListParams) {
  const api = useApi()

  return useQuery({
    queryKey: auditKeys.list(params),
    queryFn: async () => (await api.get<Paginated<AuditLog>>('/audit-logs', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/** Autores para el filtro «Usuario» (ordenados por nombre en la API; los borrados con `deleted: true`). */
export function useAuditActors() {
  const api = useApi()

  return useQuery({
    queryKey: auditKeys.actors,
    queryFn: async () => (await api.get<{ data: AuditActor[] }>('/audit-logs/actors')).data.data,
  })
}
```

Crear `web/src/features/audit/labels.ts`:

```ts
import type { FilterOption } from '@/components/data/FilterSelect'
import { es } from '@/i18n/es'
import type { AuditActor, AuditChange, AuditLog, AuditSubjectType, AuditValue } from '@/lib/api/types'

const t = es.audit

export const AUDIT_SUBJECT_TYPES: readonly AuditSubjectType[] = [
  'pharmacy',
  'user',
  'role',
  'center',
  'shipment',
  'incident',
  'auth',
]

export const subjectTypeLabel = (type: AuditSubjectType): string => t.subjectTypes[type]

export const SUBJECT_TYPE_OPTIONS: FilterOption<AuditSubjectType>[] = AUDIT_SUBJECT_TYPES.map(value => ({
  value,
  label: subjectTypeLabel(value),
}))

/** Página de cada tipo de ficha; `auth` no tiene. */
const SUBJECT_PATHS: Record<Exclude<AuditSubjectType, 'auth'>, string> = {
  pharmacy: '/farmacias',
  user: '/usuarios',
  role: '/roles',
  center: '/centros',
  shipment: '/albaranes',
  incident: '/incidencias',
}

/** Enlace a la ficha, o `null` si el tipo no tiene página o no hay id. Si la ficha ya no existe, su página da 404. */
export function subjectHref(subject: AuditLog['subject']): string | null {
  if (subject.type === 'auth' || subject.id === null) return null

  return `${SUBJECT_PATHS[subject.type]}/${subject.id}`
}

export function actorOptions(actors: readonly AuditActor[]): FilterOption<string>[] {
  return actors.map(actor => ({
    value: String(actor.id),
    label: actor.deleted ? t.deletedActor(actor.name) : actor.name,
  }))
}

function formatValue(value: AuditValue): string {
  if (value === null || value === '') return t.emptyValue
  if (typeof value === 'boolean') return value ? es.common.yes : es.common.no

  return String(value)
}

/**
 * Un cambio en una línea (spec 6C §5.2): «Estado: Pendiente → En ruta», «Permisos: +X, −Y», «Email: cambiado». Los
 * valores se muestran tal como los envía la API.
 */
export function formatChange(change: AuditChange): string {
  if ('redacted' in change) return `${change.label}: ${t.changed}`

  if ('added' in change) {
    const parts = [...change.added.map(name => `+${name}`), ...change.removed.map(name => `−${name}`)]

    return `${change.label}: ${parts.join(', ')}`
  }

  return `${change.label}: ${formatValue(change.old)} → ${formatValue(change.new)}`
}
```

- [ ] **Step 7: Comprobar que pasan**

Run: `pnpm test src/features/audit`
Expected: PASS (6 pruebas).

- [ ] **Step 8: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/src/lib/api/types.ts web/src/i18n/es.ts web/src/test/fixtures.ts web/src/features/audit
git commit -m "$(cat <<'MSG'
feat(web): tipos, API y formato de cambios de la auditoría

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 6: Página `/auditoria` y entrada en el menú

**Files:**
- Modify: `web/src/components/data/DataTable.tsx` (`autoRowHeight`)
- Create: `web/src/features/audit/AuditDetail.tsx`, `web/src/features/audit/columns.tsx`, `web/src/features/audit/AuditTable.tsx`
- Test: `web/src/features/audit/AuditTable.test.tsx`
- Create: `web/src/app/(app)/(main)/auditoria/page.tsx`
- Modify: `web/src/features/navigation/nav.ts`, `web/src/features/navigation/nav.test.ts`, `web/src/i18n/es.ts` (`nav.audit`)

**Interfaces:**
- Consumes: `useAuditLogs`, `useAuditActors`, `EMPTY_AUDIT_FILTERS`, `AuditFilters`, `formatChange`, `subjectHref`, `subjectTypeLabel`, `actorOptions`, `SUBJECT_TYPE_OPTIONS` (tarea 5); `DataTable`, `FilterSelect`, `LinkCell`, `useServerList`; `formatDateTime`; `makeAuditLog` (tarea 5).
- Produces: `DataTable` acepta `autoRowHeight?: boolean`; `AuditDetail({log, expanded, onToggle})`; `auditColumns({expanded, onToggle}): GridColDef<AuditLog>[]`; `AuditTable()`; `es.nav.audit`; entrada `{href: '/auditoria', permission: 'audit.view'}` en `tenantNav` (tras «Roles»).

- [ ] **Step 1: Escribir las pruebas que fallan**

Crear `web/src/features/audit/AuditTable.test.tsx`:

```tsx
import { fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { AuditLog } from '@/lib/api/types'
import { makeAuditLog } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import type * as ApiModule from './api'
import type { AuditListParams } from './api'
import { AuditTable } from './AuditTable'

const useAuditLogs = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('./api', async importOriginal => ({
  EMPTY_AUDIT_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_AUDIT_FILTERS,
  useAuditLogs: (params: AuditListParams) => useAuditLogs(params),
  useAuditActors: () => ({
    data: [
      { id: 7, name: 'Ana Ruiz', deleted: false },
      { id: 8, name: 'Luis Pérez', deleted: true },
    ],
  }),
}))

const t = es.audit
const lastParams = () => useAuditLogs.mock.calls.at(-1)?.[0] as AuditListParams

function rows(data: AuditLog[]) {
  useAuditLogs.mockReturnValue({
    data: { data, meta: { current_page: 1, per_page: 25, total: data.length, last_page: 1 } },
    isFetching: false,
    error: null,
    refetch: vi.fn(),
  })
}

describe('AuditTable', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    rows([makeAuditLog()])
  })

  it('pinta fecha, usuario, acción y ficha enlazada; siempre de la más reciente a la más antigua', () => {
    render(<AuditTable />)

    expect(screen.getByRole('heading', { level: 1, name: t.title })).toBeInTheDocument()
    expect(screen.getByText('13/10/2026, 10:15')).toBeInTheDocument()
    expect(screen.getByText('Ana Ruiz')).toBeInTheDocument()
    expect(screen.getByText('Albarán en ruta')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'ALB-2026-0007' })).toHaveAttribute('href', '/albaranes/12')
    expect(screen.getByText(t.subjectTypes.shipment)).toBeInTheDocument()
    expect(lastParams().sort).toBe('-created_at')
    expect(
      screen
        .getAllByRole('columnheader')
        .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
    ).toHaveLength(0)
  })

  it('«Ver detalle» despliega en la fila los cambios y la IP, y se vuelve a plegar', async () => {
    rows([
      makeAuditLog({
        changes: [
          { field: 'status', label: 'Estado', old: 'Pendiente', new: 'En ruta' },
          { field: 'phone', label: 'Teléfono', redacted: true },
          { field: 'permissions', label: 'Permisos', added: ['Ver albaranes'], removed: ['Ver centros'] },
        ],
      }),
    ])
    render(<AuditTable />)

    const button = screen.getByRole('button', { name: t.showDetail })
    expect(button).toHaveAttribute('aria-expanded', 'false')
    expect(screen.queryByText('Estado: Pendiente → En ruta')).not.toBeInTheDocument()

    await userEvent.click(button)

    expect(screen.getByRole('button', { name: t.hideDetail })).toHaveAttribute('aria-expanded', 'true')
    const detail = screen.getByRole('list')
    expect(within(detail).getByText('Estado: Pendiente → En ruta')).toBeInTheDocument()
    expect(within(detail).getByText('Teléfono: cambiado')).toBeInTheDocument()
    expect(within(detail).getByText('Permisos: +Ver albaranes, −Ver centros')).toBeInTheDocument()
    expect(within(detail).getByText('IP: 203.0.113.5')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.hideDetail }))
    expect(screen.queryByText('Estado: Pendiente → En ruta')).not.toBeInTheDocument()
  })

  it('un acceso no enlaza; sin usuario muestra el nombre que envía la API; sin cambios ni IP no hay detalle', () => {
    rows([
      makeAuditLog({
        id: 31,
        event: 'auth.login_failed',
        event_label: 'Inicio de sesión fallido',
        actor: { id: null, name: 'Desconocido' },
        subject: { type: 'auth', id: 7, label: 'Ana Ruiz' },
        changes: [],
        ip: null,
      }),
    ])
    render(<AuditTable />)

    expect(screen.queryByRole('link', { name: 'Ana Ruiz' })).not.toBeInTheDocument()
    expect(screen.getByText('Ana Ruiz')).toBeInTheDocument()
    expect(screen.getByText('Desconocido')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.showDetail })).not.toBeInTheDocument()
  })

  it('un login con IP y sin cambios despliega «Sin cambios registrados» y la IP', async () => {
    rows([makeAuditLog({ subject: { type: 'auth', id: 7, label: 'Ana Ruiz' }, changes: [] })])
    render(<AuditTable />)

    await userEvent.click(screen.getByRole('button', { name: t.showDetail }))

    expect(screen.getByText(t.noChanges)).toBeInTheDocument()
    expect(screen.getByText('IP: 203.0.113.5')).toBeInTheDocument()
  })

  it('filtra por usuario (los borrados con «(eliminado)»), tipo de ficha y fechas, y vuelve a la primera página', async () => {
    render(<AuditTable />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.filters.actor) }))
    expect(screen.getByRole('option', { name: 'Luis Pérez (eliminado)' })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('option', { name: 'Luis Pérez (eliminado)' }))
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.filters.subjectType) }))
    await userEvent.click(screen.getByRole('option', { name: t.subjectTypes.role }))
    fireEvent.change(screen.getByLabelText(t.filters.dateFrom), { target: { value: '2026-10-01' } })
    fireEvent.change(screen.getByLabelText(t.filters.dateTo), { target: { value: '2026-10-31' } })

    expect(lastParams()).toMatchObject({
      page: 1,
      filters: { actor_id: '8', subject_type: 'role', from: '2026-10-01', to: '2026-10-31' },
    })
  })

  it('una fecha «desde» posterior al «hasta» suelta el «hasta»', () => {
    render(<AuditTable />)

    fireEvent.change(screen.getByLabelText(t.filters.dateTo), { target: { value: '2026-10-05' } })
    fireEvent.change(screen.getByLabelText(t.filters.dateFrom), { target: { value: '2026-10-10' } })

    expect(lastParams().filters).toMatchObject({ from: '2026-10-10', to: '' })
  })
})
```

En `web/src/features/navigation/nav.test.ts`, en «el menú de cliente enseña cada módulo solo con su permiso», sustituir

```ts
        'roles.manage',
        'billing.manage',
      ]).map(i => i.href)
    ).toEqual(['/', '/farmacias', '/centros', '/albaranes', '/incidencias', '/usuarios', '/roles', '/suscripcion'])
```

por

```ts
        'roles.manage',
        'audit.view',
        'billing.manage',
      ]).map(i => i.href)
    ).toEqual([
      '/',
      '/farmacias',
      '/centros',
      '/albaranes',
      '/incidencias',
      '/usuarios',
      '/roles',
      '/auditoria',
      '/suscripcion',
    ])
    expect(filterNav(tenantNav, ['audit.view']).map(i => i.href)).toEqual(['/', '/auditoria'])
```

- [ ] **Step 2: Comprobar que fallan**

Run: `pnpm test src/features/audit/AuditTable.test.tsx src/features/navigation`
Expected: FAIL — `Failed to resolve import "./AuditTable"` y en `nav.test.ts` falta `'/auditoria'`.

- [ ] **Step 3: `DataTable` con altura automática**

En `web/src/components/data/DataTable.tsx`: en `Props`, tras `hiddenFields?: string[]`, añadir

```tsx
  /** Filas con la altura de su contenido (detalle desplegable en la fila, como la auditoría). */
  autoRowHeight?: boolean
```

en la desestructuración, tras `hiddenFields,`, añadir `autoRowHeight = false,`; y en el `<DataGrid>`, tras `disableRowSelectionOnClick`, añadir

```tsx
        getRowHeight={autoRowHeight ? () => 'auto' : undefined}
```

- [ ] **Step 4: Detalle, columnas y tabla**

Crear `web/src/features/audit/AuditDetail.tsx`:

```tsx
'use client'

import { Box, Button, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { AuditLog } from '@/lib/api/types'

import { formatChange } from './labels'

const t = es.audit

/**
 * Celda «Detalle» (spec 6C §5.2): un botón que despliega en la propia fila los cambios y la IP. Sin cambios ni IP no
 * hay nada que desplegar.
 */
export function AuditDetail({ log, expanded, onToggle }: { log: AuditLog; expanded: boolean; onToggle: () => void }) {
  if (log.changes.length === 0 && log.ip === null) return <>{es.common.empty}</>

  const panelId = `audit-detail-${log.id}`

  return (
    <Box py={1}>
      <Button
        size="small"
        aria-expanded={expanded}
        aria-controls={panelId}
        onClick={event => {
          // El clic no llega a la fila (el DataGrid seleccionaría la celda y movería el foco).
          event.stopPropagation()
          onToggle()
        }}
      >
        {expanded ? t.hideDetail : t.showDetail}
      </Button>
      {expanded && (
        <Box id={panelId} component="ul" sx={{ m: 0, pl: 2.5 }}>
          {log.changes.length === 0 ? (
            <Typography component="li" variant="body2" color="text.secondary">
              {t.noChanges}
            </Typography>
          ) : (
            log.changes.map(change => (
              <Typography component="li" variant="body2" key={change.field}>
                {formatChange(change)}
              </Typography>
            ))
          )}
          {log.ip !== null && (
            <Typography component="li" variant="body2" color="text.secondary">
              {t.ip(log.ip)}
            </Typography>
          )}
        </Box>
      )}
    </Box>
  )
}
```

Crear `web/src/features/audit/columns.tsx`:

```tsx
'use client'

import { Box, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'

import { LinkCell } from '@/components/data/LinkCell'
import { es } from '@/i18n/es'
import type { AuditLog } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { AuditDetail } from './AuditDetail'
import { subjectHref, subjectTypeLabel } from './labels'

const t = es.audit

type ColumnOptions = { expanded: ReadonlySet<number>; onToggle: (id: number) => void }

/**
 * Columnas de la auditoría (spec 6C §5.2). Ninguna se ordena desde la cabecera: la API solo ordena por `-created_at`,
 * que es la ordenación por defecto de `useServerList` (la columna `created_at` la conserva).
 */
export function auditColumns({ expanded, onToggle }: ColumnOptions): GridColDef<AuditLog>[] {
  return [
    {
      field: 'created_at',
      headerName: t.columns.date,
      width: 160,
      sortable: false,
      valueFormatter: (value: string) => formatDateTime(value),
    },
    {
      field: 'actor',
      headerName: t.columns.actor,
      flex: 1,
      minWidth: 160,
      sortable: false,
      valueGetter: (_value, row) => row.actor.name,
    },
    { field: 'event_label', headerName: t.columns.event, flex: 1, minWidth: 180, sortable: false },
    {
      field: 'subject',
      headerName: t.columns.subject,
      flex: 1.2,
      minWidth: 200,
      sortable: false,
      renderCell: ({ row }) => {
        const href = subjectHref(row.subject)

        return (
          <Box py={1}>
            {href ? <LinkCell href={href}>{row.subject.label}</LinkCell> : row.subject.label}
            <Typography variant="caption" color="text.secondary" display="block">
              {subjectTypeLabel(row.subject.type)}
            </Typography>
          </Box>
        )
      },
    },
    {
      field: 'detail',
      headerName: t.columns.detail,
      flex: 1.6,
      minWidth: 260,
      sortable: false,
      renderCell: ({ row }) => (
        <AuditDetail log={row} expanded={expanded.has(row.id)} onToggle={() => onToggle(row.id)} />
      ),
    },
  ]
}
```

Crear `web/src/features/audit/AuditTable.tsx`:

```tsx
'use client'

import { Stack, TextField, Typography } from '@mui/material'
import { useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'

import { EMPTY_AUDIT_FILTERS, useAuditActors, useAuditLogs, type AuditFilters } from './api'
import { auditColumns } from './columns'
import { actorOptions, SUBJECT_TYPE_OPTIONS } from './labels'

const t = es.audit

/** Página `/auditoria` (spec 6C §5.2): solo lectura, de la más reciente a la más antigua. */
export function AuditTable() {
  const list = useServerList<AuditFilters>({ filters: EMPTY_AUDIT_FILTERS })
  const query = useAuditLogs(list.params)
  const actors = useAuditActors()
  const [expanded, setExpanded] = useState<ReadonlySet<number>>(() => new Set())

  const toggle = (id: number) =>
    setExpanded(current => {
      const next = new Set(current)

      if (next.has(id)) next.delete(id)
      else next.add(id)

      return next
    })

  const setFrom = (value: string) => {
    list.setFilter('from', value)
    // Un rango al revés no devolvería nada: se suelta el otro extremo.
    if (value && list.filters.to && list.filters.to < value) list.setFilter('to', '')
  }

  const setTo = (value: string) => {
    list.setFilter('to', value)
    if (value && list.filters.from && list.filters.from > value) list.setFilter('from', '')
  }

  return (
    <Stack spacing={2}>
      <Typography variant="h1">{t.title}</Typography>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={auditColumns({ expanded, onToggle: toggle })}
        autoRowHeight
        toolbar={
          <>
            <FilterSelect
              label={t.filters.actor}
              value={list.filters.actor_id}
              options={actorOptions(actors.data ?? [])}
              onChange={value => list.setFilter('actor_id', value)}
            />
            <FilterSelect
              label={t.filters.subjectType}
              value={list.filters.subject_type}
              options={SUBJECT_TYPE_OPTIONS}
              onChange={value => list.setFilter('subject_type', value)}
            />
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
          </>
        }
      />
    </Stack>
  )
}
```

- [ ] **Step 5: Página, menú y texto**

Crear `web/src/app/(app)/(main)/auditoria/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { AuditTable } from '@/features/audit/AuditTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.audit.title }

/** Spec 6C §5.2: solo con `audit.view` (404 sin él, como la API). */
export default async function AuditPage() {
  await requireTenantPermission('audit.view')

  return <AuditTable />
}
```

En `web/src/i18n/es.ts`, en `nav`, tras `roles: 'Roles',` añadir:

```ts
    audit: 'Auditoría',
```

En `web/src/features/navigation/nav.ts`, añadir el import (tras el de `HomeOutlined`):

```ts
import HistoryOutlined from '@mui/icons-material/HistoryOutlined'
```

y en `tenantNav`, tras la entrada de `/roles`:

```ts
  { label: es.nav.audit, href: '/auditoria', icon: HistoryOutlined, permission: 'audit.view' },
```

- [ ] **Step 6: Comprobar que pasan**

Run: `pnpm test src/features/audit src/features/navigation src/components`
Expected: PASS (incluidas las 6 de `AuditTable` y las de `DataTable`, que no cambian).

- [ ] **Step 7: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd .. && git add web/src/components/data/DataTable.tsx web/src/features/audit 'web/src/app/(app)/(main)/auditoria' web/src/features/navigation web/src/i18n/es.ts
git commit -m "$(cat <<'MSG'
feat(web): página de auditoría con filtros y detalle de cambios

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

---

### Task 7: CLAUDE.md, comprobaciones completas y prueba en el navegador

**Files:**
- Modify: `CLAUDE.md` (raíz)

**Interfaces:**
- Consumes: todo lo anterior y las APIs de 6C-1 y 6C-2 terminadas.
- Produces: reglas de la web del panel y la auditoría documentadas.

- [ ] **Step 1: Actualizar `CLAUDE.md`**

En «Reglas de la web», en la línea «Pruebas: datos de ejemplo en `src/test/fixtures.ts` (…)», añadir `makeDashboard` y `makeAuditLog` a la lista entre paréntesis (tras `makeAttachment`). En la línea «Listados: `useServerList` + `DataTable` (…)», añadir al final:

```markdown
 Los filtros que llegan por la URL los lee la página de servidor con `filtersFromSearchParams()` (`src/lib/api/urlFilters.ts`: valores del catálogo, farmacias de la sesión, fechas reales; lo demás se ignora) y los pasa como `initialFilters` a la tabla, con `key` para volver a montarla; el filtro fijo de una pestaña manda sobre el de la URL. Hoy los leen albaranes (`status`, `pharmacy_id`, `date_from`, `date_to`), incidencias (`status`, `pharmacy_id`), centros (`status`, `pharmacy`) y usuarios (`active`, `pharmacy`).
```

Y añadir al final de «Reglas de la web»:

```markdown
- Panel de inicio (`src/features/dashboard/`, página `/`): sin `dashboard.view` muestra el saludo y «No tienes acceso al panel» (no es 404). `?farmacia=` lo valida `pharmacyFromQuery` (farmacia de la sesión y más de una) y forma parte de la clave de `useDashboard` (cada 60 s y `refetchOnWindowFocus: 'always'`). Cada bloque sale solo si la API no lo envía `null` (`counts` siempre llega; cada recuento puede ser `null`). Los enlaces salen de `links.ts` y solo usan filtros que los listados leen de la URL; «Hoy» y «Esta semana» (lunes a domingo, Madrid) se calculan con `new Date(query.dataUpdatedAt)` (nunca `new Date()` en el render). Un refresco fallido conserva el panel y avisa con `LoadError`.
- Auditoría (`src/features/audit/`, página `/auditoria` con `audit.view`, entrada en `tenantNav`): solo lectura y siempre `-created_at` (ninguna columna ordenable). El detalle se despliega en la fila (`AuditDetail`, `aria-expanded`; `DataTable` con `autoRowHeight`). Los cambios se formatean solo con `formatChange` («Estado: A → B», «Email: cambiado», «Permisos: +X, −Y»); los valores se muestran tal como llegan. La ficha enlaza con `subjectHref` (no `auth` ni sin id). Autores del filtro de `GET /audit-logs/actors`, los borrados con «(eliminado)».
```

- [ ] **Step 2: Comprobaciones completas**

Run (desde `web/`): `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build`
Expected: todo en verde; `pnpm build` lista `/` y `/auditoria` (dinámicas) junto a las demás. Después, `pnpm audit --prod` → sin vulnerabilidades nuevas (este plan no añade dependencias).

- [ ] **Step 3: Commit**

```bash
cd .. && git add CLAUDE.md
git commit -m "$(cat <<'MSG'
docs: reglas de la web del panel y la auditoría del hito 6C en CLAUDE.md

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
MSG
)"
```

Si `pnpm format` cambió archivos de tareas anteriores, añadirlos antes en un commit `style(web): formato de Prettier` con el mismo trailer.

- [ ] **Step 4: Prueba en el navegador (spec §6 «Navegador») — la hace el controlador**

Requisitos: APIs de 6C-1 y 6C-2 en `http://localhost:8001` (`php artisan serve --port=8001`), `php artisan queue:work` en otra terminal y la web con `pnpm dev`. **No ejecutar ningún comando destructivo contra `gesfar`**: comprobar en `api/.env` que `DB_DATABASE=gesfar` es la de desarrollo y limitarse a acciones por la interfaz. Los permisos nuevos ya están en el catálogo (`dashboard.view`, `audit.view`); si el Titular no los ve, `php artisan gesfar:sync-permissions` (no borra datos). Si hace falta un cliente, `php artisan db:seed --class=LocalDemoSeeder` (solo añade). En el cliente deben existir un Titular con dos farmacias, una técnica asignada a un centro y un conductor con albaranes de hoy.

1. **Paneles (spec §6):**
   - Titular: en `/` salen «Albaranes» (con «En ruta ahora» destacado), «Incidencias» y «Resumen». «Esta semana» cambia los recuentos. Pulsar «Pendiente» lleva a `/albaranes?status=pending&date_from=…&date_to=…` con el estado y las fechas ya puestos en los filtros; volver, elegir una farmacia en el selector: la URL pasa a `/?farmacia=N`, los números cambian y los enlaces llevan `pharmacy_id=N` (o `pharmacy=N` en centros y usuarios), y la farmacia sale elegida en el filtro del listado. «Farmacias» no cambia con el selector.
   - Conductor: solo el bloque de albaranes con los suyos (borradores a 0), sin selector si tiene una farmacia; sin «Incidencias» ni «Resumen» si no tiene esos permisos.
   - Técnica: incidencias de su centro; un rol sin `dashboard.view` ve «No tienes acceso al panel.».
   - `/?farmacia=abc` y `/?farmacia=99999` muestran el panel de todas las farmacias sin error; `/albaranes?status=borrado&date_from=2026-02-31` abre el listado sin filtros.
   - Con la red cortada (DevTools → Offline) un minuto, el panel sigue visible con el aviso de error; al volver la red, «Reintentar» lo actualiza.
2. **Auditoría:** como Titular, crear un albarán y ponerlo en ruta, cambiar el teléfono de una farmacia, quitar un permiso a un rol y cerrar sesión; intentar entrar con la contraseña mal. En `/auditoria` (menú «Auditoría»): las acciones salen de la más reciente a la más antigua; «Ver detalle» del albarán en ruta muestra «Estado: … → …» y la IP; el de la farmacia, «Teléfono: cambiado» (sin valor); el del rol, «Permisos: −…»; el login fallido sale con «Desconocido» como usuario, el usuario como ficha (tipo «Acceso», sin enlace) y la IP; un centro creado por invitación pública, con «Invitación pública». Filtrar por usuario, por tipo «Rol», por fechas y buscar por código. Un usuario sin `audit.view` no tiene la entrada del menú y `/auditoria` le da 404.
3. **Detalles de la interfaz:** con la consola abierta no hay errores de hidratación ni avisos de MUI («out-of-range value»), tampoco al abrir `/centros?status=active` antes de que carguen las opciones; las filas desplegadas de la auditoría crecen sin cortar el texto; el panel se ve bien a 375 px de ancho.

---

## Cobertura de §5 y §6 (web)

| Spec | Tarea y prueba |
|---|---|
| §5.1 Página de `(app)/(main)`, saludo y «No tienes acceso al panel» sin `dashboard.view` | Tarea 4 (página `/`; `DashboardView.test.tsx` para el saludo) |
| §5.1 Selector de farmacia con más de una, `?farmacia=` en la URL y en la clave | Tareas 3 (`links.test.ts`, `api.test.tsx`) y 4 (`DashboardView.test.tsx`) |
| §5.1 Albaranes: «En ruta ahora», recuentos con «Hoy / Esta semana», enlaces con estado, farmacia y fechas, «Albaranes de hoy» y «Ver todos» | Tareas 3 (`links.test.ts`) y 4 (`DashboardView.test.tsx`) |
| §5.1 Incidencias: «Abiertas», «En curso», «Incidencias pendientes», «Ver todas» | Tarea 4 (`DashboardView.test.tsx`) |
| §5.1 Resumen con enlace a cada listado | Tarea 4 (`DashboardView.test.tsx`) |
| §5.1 Bloques `null`, vacíos, `Skeleton`, `LoadError` | Tarea 4 (`DashboardView.test.tsx`) |
| §5.1 `useDashboard` con `refetchInterval: 60_000` y `refetchOnWindowFocus: 'always'` | Tarea 3 (`api.test.tsx`) |
| §5.1 Los listados leen sus filtros de la URL | Tareas 1 (`urlFilters.test.ts`) y 2 (pruebas de las cuatro tablas) |
| §5.2 `/auditoria` con `audit.view`, entrada en `tenantNav` | Tarea 6 (página, `nav.test.ts`) |
| §5.2 Columnas, ficha enlazada (no `auth`), detalle desplegable con cambios e IP | Tareas 5 (`labels.test.ts`) y 6 (`AuditTable.test.tsx`) |
| §5.2 Filtros: usuario (borrados «(eliminado)»), tipo de ficha, fechas, buscador; solo orden por fecha | Tareas 5 (`api.test.tsx`, `labels.test.ts`) y 6 (`AuditTable.test.tsx`; el buscador es el de `DataTable`) |
| §6 Navegador | Tarea 7, paso 4 |

## Autorrevisión

1. **Cobertura de la especificación:** §5.1 → tareas 1–4; §5.2 → tareas 5 y 6; §6 «Web» → tabla anterior; §6 «Navegador» → tarea 7. §7 «6C-3, web: panel y página de auditoría» → este plan.
2. **Marcadores:** ningún «TBD», «TODO» ni «como en la tarea N»; todo paso de código lleva el código completo, copiado de una copia de `web/` donde pasaron `tsc`, `eslint`, `prettier --check` y las 864 pruebas.
3. **Coherencia de nombres y firmas:** `filtersFromSearchParams`/`hrefWithQuery`/`PageSearchParams` (tarea 1) iguales en las páginas (tarea 2), `links.ts` (tarea 3) y `DashboardView` (tarea 4); `initialFilters` en las cuatro tablas; `periodRange`, `shipmentsHref`, `incidentsHref`, `activeCentersHref`, `activeUsersHref`, `pharmacyFromQuery` iguales en `links.ts`, los bloques, la página y las pruebas; `useDashboard(pharmacyId)` y `dashboardKeys.summary`; `AuditFilters` con `actor_id`, `subject_type`, `from`, `to`; `auditColumns({expanded, onToggle})` y `AuditDetail({log, expanded, onToggle})`; `autoRowHeight` en `DataTable` y `AuditTable`.
4. **Review Focus:** las cinco líneas tienen prueba en su tarea (1 y 2; 1, 3 y 4; 4; 3 y 4; 5 y 6).
