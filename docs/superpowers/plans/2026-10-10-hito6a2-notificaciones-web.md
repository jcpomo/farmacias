# Hito 6A-2: Plan de implementación de las notificaciones en la web

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que cada usuario del cliente vea sus avisos en la web de Gesfar:
- campana en la barra superior (junto al avatar) con el contador de no leídos, que se consulta cada 30 segundos y al volver a la pestaña;
- panel con los 10 últimos avisos (marcar como leído al pulsar y navegar a su `url`, «Marcar todos como leídos», «Ver todos»);
- página `/notificaciones` con el filtro «Solo no leídos» y las acciones «Marcar como leído» y «Borrar»;
- sección «Avisos por email» en el perfil, con los interruptores «Albaranes» y «Facturación» (este solo para Titulares).

**Arquitectura:**
- Una feature `src/features/notifications/` con `api.ts` (TanStack Query con `useApi()` y `notificationKeys`), `url.ts` (`internalPath`: solo rutas internas), `useOpenNotification.ts` (abrir un aviso = marcarlo como leído y navegar con el router de Next), `NotificationBell.tsx` + `NotificationsPanel.tsx` (campana y `Popover`), `columns.tsx` + `NotificationsTable.tsx` (página) y `preferences.ts` + `NotificationPreferencesCard.tsx` (perfil).
- La hora relativa vive en `src/lib/relativeTime.ts` (`formatRelative`, con `Intl.RelativeTimeFormat('es')`), genérica para que la reutilice el panel de inicio (6C).
- La campana se monta en `AppShell` solo con `variant="tenant"`: el layout `(app)` está fuera de `(main)`, así que la campana funciona aunque la suscripción esté caducada (la API sirve los avisos en `tenant.billing`), que es lo que necesita el Titular para leer el aviso de cuenta bloqueada.
- Marcar como leído, marcar todos y borrar invalidan `notificationKeys.unreadCount` y `notificationKeys.lists` (que incluye el panel) al terminar, también si fallan (`onSettled`: un 404 significa que la lista estaba desfasada). Nada más se recarga al llegar avisos nuevos: el contador sube solo; el panel pide sus 10 avisos cada vez que se abre.

**Stack técnico:** Next.js 16 (App Router), React 19, MUI 7 y MUI X DataGrid 8, TanStack Query 5, NextAuth 4, notistack, Vitest y Testing Library, pnpm. Sin dependencias nuevas.

**Especificación:** `docs/superpowers/specs/2026-10-10-gesfar-hito6a-notificaciones-design.md` (§5 es la web; §4.1 y §4.2 son el contrato de la API que se consume; §6 «Web» y «Navegador», las pruebas). La API (plan 6A-1) se implementa antes que este plan; si algo difiere al ejecutar, manda 6A-1 y se ajustan los tipos y las pruebas de la tarea afectada. Las tareas 1–4 se prueban con la API simulada en Vitest; el paso de navegador de la tarea 5 necesita la API de 6A-1 terminada.

## Restricciones globales (Global Constraints)

- Se mantienen las reglas de CLAUDE.md para la web:
  - TS estricto, sin `any` ni `@ts-ignore`; `import type` para los tipos (`@typescript-eslint/consistent-type-imports`);
  - todos los textos en `src/i18n/es.ts` (bloque `notifications` y `common.justNow`);
  - TanStack Query con `useApi()` y claves de query por feature (`notificationKeys`);
  - listados con `useServerList` + `DataTable`, errores con `LoadError` (Reintentar), errores de acciones con notistack (`toApiError(error).message`);
  - sin `watch()` de `useForm` y sin `setState` síncrono dentro de un `useEffect` (React Compiler);
  - `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build` en verde al final de cada tarea.
- La página nueva va en `src/app/(app)/(main)/notificaciones` (spec §5: «en `(app)/(main)`, sin permiso específico») y llama a `requireTenantSession()`. Las páginas de servidor **nunca** pasan `component={Link}` a un componente de MUI: delegan en componentes `'use client'`.
- Contador: `refetchInterval: 30_000` y consulta al volver a la pestaña (spec §2 y §5). Nombre accesible de la campana: «Notificaciones, N sin leer». A partir de 100 el `Badge` muestra «99+».
- Panel: `GET /notifications?per_page=10`; vacío: «No tienes avisos»; botones «Marcar todos como leídos» y «Ver todos» (a `/notificaciones`).
- La `url` de un aviso solo se usa si es una ruta interna (`internalPath`): se navega con `router.push` de `next/navigation` o con `next/link`; **nunca** `window.open`, `window.location` ni un `href` externo.
- La hora relativa se calcula con `Intl.RelativeTimeFormat('es')`, sin librerías nuevas.
- Preferencias: «Facturación» solo se pinta si la API envía `billing` distinto de `null` (no se deduce de los roles de la sesión); el cuerpo del `PUT` de quien no es Titular no lleva `billing`.
- Commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Todos los comandos se ejecutan desde `web/` salvo los de git, que se lanzan desde la raíz del repositorio (`cd ..`).

## Review Focus (puntos de atención en la revisión)

1. **Un aviso con una `url` que no es una ruta interna.** Si llega `https://otro.sitio/x`, `//otro.sitio`, `javascript:alert(1)`, `/\otro.sitio` o `null` (un dato antiguo, un error de la API), al pulsarlo se marca como leído, no se navega a ningún sitio, el panel sigue abierto y en la página el título se pinta sin enlace. Lo prueban la tarea 1 (`url.test.ts`, `useOpenNotification.test.tsx`), la tarea 2 (`NotificationsPanel.test.tsx`) y la tarea 3 (`NotificationsTable.test.tsx`).
2. **El `staleTime` global de 30 s (`app/providers.tsx`) se traga las consultas.** Con `refetchOnWindowFocus: true` (el valor por defecto) volver a la pestaña antes de 30 s no pide el contador, y reabrir el panel enseña la lista en caché aunque la campana diga que hay avisos nuevos. El contador usa `refetchOnWindowFocus: 'always'` y el panel `refetchOnMount: 'always'`. Lo prueba la tarea 1 (`api.test.tsx`, con un `QueryClient` con `staleTime: 30_000`).
3. **El Super-administrador (shell de plataforma) no tiene campana.** Montarla en `AppShell variant="platform"` haría que cada 30 s se pidiera `/notifications/unread-count` sin cliente (error en bucle). Lo prueba la tarea 2 (`AppShell.test.tsx`).
4. **Borrar (o marcar como leído con «Solo no leídos») el único aviso de una página que no es la primera.** La página se quedaría vacía con «Sin filas» aunque haya avisos antes: se vuelve a la página anterior. Marcar como leído sin el filtro no mueve la página (la fila sigue ahí). Lo prueba la tarea 3 (`NotificationsTable.test.tsx`).
5. **Cambiar dos interruptores seguidos de las preferencias.** Si el segundo `PUT` sale antes de que vuelva el primero, lleva el valor viejo del otro grupo y lo pisa. Mientras se guarda, los interruptores se desactivan y muestran el valor que se está guardando; si falla, avisan y vuelven al valor guardado. Lo prueba la tarea 4 (`NotificationPreferencesCard.test.tsx`).

## Contrato de la API consumido

Spec §4.1 y §4.2. Todos los endpoints van en `tenant.billing` (sin 402 aunque la suscripción esté caducada) y solo dan acceso a los avisos propios (los de otro usuario o cliente, 404). Fechas ISO 8601 en UTC.

| Recurso | Petición | Respuesta que se asume |
|---|---|---|
| Listado | `GET /notifications?page&per_page&filter[unread]=true` | `Paginated<AppNotification>`: `{data: [{id, kind, title, body, url, actor {id, name} \| null, read_at, created_at}], meta}`, de más reciente a más antigua |
| Panel | `GET /notifications?per_page=10` | Igual; se usa `data` |
| Contador | `GET /notifications/unread-count` | `{data: {count}}` |
| Marcar uno | `POST /notifications/{id}/read` | `{data: AppNotification}`; idempotente; 404 si no es del usuario |
| Marcar todos | `POST /notifications/read-all` | `{data: {updated}}` |
| Borrar | `DELETE /notifications/{id}` | 204; 404 si no es del usuario |
| Preferencias | `GET /me/notification-preferences` | `{data: {shipments: boolean, billing: boolean \| null}}` (`billing: null` si no es Titular) |
| Guardar preferencias | `PUT /me/notification-preferences` con `{shipments, billing?}` | `{data: {shipments, billing}}` como el `GET` |

**Supuestos de este plan donde el contrato no llega** (si 6A-1 dice otra cosa, manda 6A-1):
- `id` es un uuid (`string`); se usa como `id` de fila del DataGrid y en la ruta sin más codificación.
- `url` se tipa `string | null` por prudencia (la spec dice «siempre una ruta interna»): `null` o una ruta no interna se tratan igual (sin navegación).
- `body` es `string` y puede ser `''`: entonces no se pinta su línea en el panel.
- El listado no admite búsqueda ni ordenación: la web no envía `search` ni `sort` (aunque `useServerList` lleve `-created_at`) y la tabla no tiene columnas ordenables.
- `PUT /me/notification-preferences` devuelve las preferencias guardadas con la forma del `GET`. Quien no es Titular no envía `billing` (enviar `null` podría fallar la validación «booleanas» de §4.2).
- `kind` es un `string` libre: la web no decide nada por él (título y texto llegan ya en español).

## Mapa de archivos

| Tarea | Crear | Modificar |
|---|---|---|
| 1 | `lib/relativeTime.ts`, `features/notifications/{api.ts,url.ts,useOpenNotification.ts}` | `lib/api/types.ts`, `i18n/es.ts`, `test/fixtures.ts` |
| 2 | `features/notifications/{NotificationBell.tsx,NotificationsPanel.tsx}`, `components/layout/AppShell.test.tsx` | `components/layout/AppShell.tsx` |
| 3 | `features/notifications/{columns.tsx,NotificationsTable.tsx}`, `app/(app)/(main)/notificaciones/page.tsx` | — |
| 4 | `features/notifications/{preferences.ts,NotificationPreferencesCard.tsx}` | `features/profile/ProfileView.tsx` |
| 5 | — | `CLAUDE.md` |

(Todas las rutas de código son relativas a `web/src/`. Cada archivo nuevo lleva su prueba `*.test.ts(x)` al lado.)

---

### Tarea 1: Tipos, textos, hora relativa, rutas internas y API de avisos

**Archivos:**
- Crear:
  - `web/src/lib/relativeTime.ts`
  - `web/src/features/notifications/url.ts`
  - `web/src/features/notifications/api.ts`
  - `web/src/features/notifications/useOpenNotification.ts`
- Modificar:
  - `web/src/lib/api/types.ts` (`AppNotification`, `NotificationPreferences`, `NotificationPreferencesPayload`)
  - `web/src/i18n/es.ts` (`common.justNow`, bloque `notifications`)
  - `web/src/test/fixtures.ts` (`makeNotification`)
- Test:
  - `web/src/lib/relativeTime.test.ts`
  - `web/src/features/notifications/url.test.ts`
  - `web/src/features/notifications/api.test.tsx`
  - `web/src/features/notifications/useOpenNotification.test.tsx`

**Interfaces:**
- Consume: `NamedRef`, `Paginated` (`@/lib/api/types`), `ListParams`, `toListQuery` (`@/lib/api/list`), `useApi` (`@/lib/api/useApi`), `safeCallbackUrl` (`@/lib/auth/safeCallbackUrl`), `formatDate` (`@/lib/format`).
- Produce:
  - Tipos en `@/lib/api/types`: `AppNotification = {id: string; kind: string; title: string; body: string; url: string | null; actor: NamedRef | null; read_at: string | null; created_at: string}`, `NotificationPreferences = {shipments: boolean; billing: boolean | null}`, `NotificationPreferencesPayload = {shipments: boolean; billing?: boolean}`.
  - `formatRelative(iso: string | null | undefined, now?: Date): string` en `@/lib/relativeTime`.
  - `internalPath(url: string | null | undefined): string | null` en `features/notifications/url.ts`.
  - En `features/notifications/api.ts`: `type NotificationFilters = { unread: '' | 'true' }`, `type NotificationListParams = ListParams<NotificationFilters>`, `EMPTY_NOTIFICATION_FILTERS`, `UNREAD_COUNT_INTERVAL_MS = 30_000`, `PANEL_SIZE = 10`, `notificationKeys` (`all`, `unreadCount`, `lists`, `list(params)`, `latest`, `preferences`), `useUnreadCount()` (query de `number`), `useNotifications(params)` (query de `Paginated<AppNotification>`), `useLatestNotifications()` (query de `AppNotification[]`), `useMarkNotificationRead()` (mutación `(id: string) => AppNotification`), `useMarkAllNotificationsRead()` (mutación `() => number`), `useDeleteNotification()` (mutación `(id: string) => void`), `useNotificationPreferences()` (query de `NotificationPreferences`), `useUpdateNotificationPreferences()` (mutación `(payload: NotificationPreferencesPayload) => NotificationPreferences`).
  - `useOpenNotification(): (notification: AppNotification) => boolean` (devuelve si ha navegado).
  - `es.notifications.*` y `es.common.justNow`.
  - `makeNotification(overrides?)` en `@/test/fixtures`.

- [ ] **Paso 1: Tipos de la API**

Añadir al final de `web/src/lib/api/types.ts`:

```ts
/**
 * Aviso de la campana (hito 6A, spec §4.2). `id` es un uuid. `url` es una ruta interna de la web; aun así se comprueba
 * con `internalPath` antes de navegar. Título y texto llegan ya en español.
 */
export type AppNotification = {
  id: string
  kind: string
  title: string
  body: string
  url: string | null
  actor: NamedRef | null
  read_at: string | null
  created_at: string
}

/** Grupos de email (spec §2). `billing` es `null` si quien consulta no es Titular (no aplica). */
export type NotificationPreferences = { shipments: boolean; billing: boolean | null }

/** Cuerpo de `PUT /me/notification-preferences`: `billing` solo lo envía un Titular. */
export type NotificationPreferencesPayload = { shipments: boolean; billing?: boolean }
```

- [ ] **Paso 2: Textos**

En `web/src/i18n/es.ts`, dentro de `common`, añadir tras `idRef`:

```ts
    justNow: 'ahora',
```

Y añadir un bloque `notifications` justo antes del cierre final `} as const` (después del bloque `shipments`):

```ts
  notifications: {
    title: 'Notificaciones',
    bellAria: (count: number) => `Notificaciones, ${count} sin leer`,
    markAllRead: 'Marcar todos como leídos',
    seeAll: 'Ver todos',
    empty: 'No tienes avisos',
    unread: 'Sin leer',
    read: 'Leído',
    onlyUnread: 'Solo no leídos',
    markRead: 'Marcar como leído',
    markReadAria: (title: string) => `Marcar como leído: ${title}`,
    delete: 'Borrar',
    deleteAria: (title: string) => `Borrar: ${title}`,
    deleted: 'Aviso borrado.',
    columns: { title: 'Aviso', body: 'Detalle', date: 'Fecha' },
    email: {
      title: 'Avisos por email',
      help: 'La campana de la aplicación recibe siempre todos tus avisos; aquí eliges cuáles te llegan también por email. Los emails de seguridad (crear o restablecer la contraseña e invitaciones) se envían siempre.',
      shipments: 'Albaranes',
      billing: 'Facturación',
      saved: 'Preferencias guardadas.',
    },
  },
```

- [ ] **Paso 3: Datos de prueba**

En `web/src/test/fixtures.ts`, añadir `AppNotification` a la importación de tipos de `@/lib/api/types` (orden alfabético, delante de `Center`) y al final del archivo:

```ts
export function makeNotification(overrides: Partial<AppNotification> = {}): AppNotification {
  return {
    id: '9f1c2b7e-1d2a-4c3b-8e4f-000000000001',
    kind: 'shipment.failed',
    title: 'Entrega fallida',
    body: 'ALB-2026-0007 · Residencia Los Olivos',
    url: '/albaranes/12',
    actor: { id: 3, name: 'Luis Gómez' },
    read_at: null,
    created_at: '2026-10-10T08:55:00Z',
    ...overrides,
  }
}
```

- [ ] **Paso 4: Prueba de la hora relativa (falla)**

Crear `web/src/lib/relativeTime.test.ts`:

```ts
import { formatRelative } from './relativeTime'

const NOW = new Date('2026-10-10T09:00:00Z')
const ago = (ms: number) => new Date(NOW.getTime() - ms).toISOString()
const MIN = 60_000
const HOUR = 60 * MIN
const DAY = 24 * HOUR

describe('formatRelative', () => {
  it.each([
    [ago(0), 'ahora'],
    [ago(59_000), 'ahora'],
    [ago(MIN), 'hace 1 min'],
    [ago(5 * MIN), 'hace 5 min'],
    [ago(59 * MIN), 'hace 59 min'],
    [ago(3 * HOUR), 'hace 3 h'],
    [ago(DAY), 'hace 1 día'],
    [ago(6 * DAY), 'hace 6 días'],
  ])('%s -> %s', (iso, expected) => {
    expect(formatRelative(iso, NOW)).toBe(expected)
  })

  it('a partir de una semana pinta la fecha', () => {
    expect(formatRelative('2026-10-01T10:00:00Z', NOW)).toBe('01/10/2026')
  })

  it('una fecha futura (reloj del navegador atrasado) cuenta como «ahora»', () => {
    expect(formatRelative('2026-10-10T09:03:00Z', NOW)).toBe('ahora')
  })

  it('sin fecha o con una fecha inválida pinta el guion', () => {
    expect(formatRelative(null, NOW)).toBe('—')
    expect(formatRelative('no-es-fecha', NOW)).toBe('—')
  })
})
```

Run: `pnpm test src/lib/relativeTime.test.ts`
Expected: FAIL («Failed to resolve import "./relativeTime"»).

- [ ] **Paso 5: Hora relativa**

Crear `web/src/lib/relativeTime.ts`:

```ts
import { es } from '@/i18n/es'
import { formatDate } from '@/lib/format'

const MINUTE = 60_000
const HOUR = 60 * MINUTE
const DAY = 24 * HOUR
const WEEK = 7 * DAY

// «hace 5 min», «hace 3 h»; los días en largo («hace 1 día»: el corto sería «hace 1 d»).
const short = new Intl.RelativeTimeFormat('es', { numeric: 'always', style: 'short' })
const long = new Intl.RelativeTimeFormat('es', { numeric: 'always', style: 'long' })

/**
 * Hora relativa en español: «ahora» (menos de un minuto o fecha futura), «hace 5 min», «hace 3 h», «hace 2 días»; a
 * partir de una semana, la fecha (`formatDate`). Sin fecha o con una inválida, el guion de `es.common.empty`.
 */
export function formatRelative(iso: string | null | undefined, now: Date = new Date()): string {
  if (!iso) return es.common.empty

  const time = new Date(iso).getTime()

  if (Number.isNaN(time)) return es.common.empty

  const elapsed = now.getTime() - time

  if (elapsed < MINUTE) return es.common.justNow
  if (elapsed < HOUR) return short.format(-Math.floor(elapsed / MINUTE), 'minute')
  if (elapsed < DAY) return short.format(-Math.floor(elapsed / HOUR), 'hour')
  if (elapsed < WEEK) return long.format(-Math.floor(elapsed / DAY), 'day')

  return formatDate(iso)
}
```

Run: `pnpm test src/lib/relativeTime.test.ts`
Expected: PASS. (Node 26 con ICU completo da «hace 5 min», «hace 3 h», «hace 1 día»; si la versión de ICU separa con un espacio duro, ajustar la prueba a la salida real de `Intl`, nunca el formato a mano.)

- [ ] **Paso 6: Prueba de las rutas internas (falla)**

Crear `web/src/features/notifications/url.test.ts`:

```ts
import { internalPath } from './url'

describe('internalPath', () => {
  it.each([
    ['/albaranes/12', '/albaranes/12'],
    ['/suscripcion', '/suscripcion'],
    ['/albaranes/12?tab=temperaturas#x', '/albaranes/12?tab=temperaturas#x'],
    ['/', '/'],
  ])('%s es una ruta interna', (url, expected) => {
    expect(internalPath(url)).toBe(expected)
  })

  it.each([
    'https://otro.sitio/x',
    '//otro.sitio/x',
    '/\\otro.sitio',
    'javascript:alert(1)',
    'albaranes/12',
    '/\t/otro.sitio',
    '',
    null,
    undefined,
  ])('%j no lo es', url => {
    expect(internalPath(url)).toBeNull()
  })
})
```

Run: `pnpm test src/features/notifications/url.test.ts`
Expected: FAIL («Failed to resolve import "./url"»).

- [ ] **Paso 7: Rutas internas**

Crear `web/src/features/notifications/url.ts`:

```ts
import { safeCallbackUrl } from '@/lib/auth/safeCallbackUrl'

/**
 * `url` de un aviso → la misma ruta si es interna de la web, o `null` (externa, `//host`, `javascript:`, relativa sin
 * `/`, vacía…). Reutiliza la comprobación de `callbackUrl` del login. Nunca se abre una URL externa desde un aviso.
 */
export function internalPath(url: string | null | undefined): string | null {
  return typeof url === 'string' && safeCallbackUrl(url) === url ? url : null
}
```

Run: `pnpm test src/features/notifications/url.test.ts`
Expected: PASS.

- [ ] **Paso 8: Pruebas de la API (fallan)**

Crear `web/src/features/notifications/api.test.tsx`:

```tsx
import { focusManager, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { ApiError } from '@/lib/api/errors'
import { makeNotification } from '@/test/fixtures'

import {
  EMPTY_NOTIFICATION_FILTERS,
  notificationKeys,
  useDeleteNotification,
  useLatestNotifications,
  useMarkAllNotificationsRead,
  useMarkNotificationRead,
  useNotificationPreferences,
  useNotifications,
  useUnreadCount,
  useUpdateNotificationPreferences,
} from './api'

const get = vi.fn()
const post = vi.fn()
const put = vi.fn()
const del = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, post, put, delete: del }) }))

const page = <T,>(data: T[]) => ({ data, meta: { current_page: 1, per_page: 10, total: data.length, last_page: 1 } })

/** `staleTime` como el de `app/providers.tsx` (30 s) cuando la prueba depende de él. */
function setup(staleTime = 0) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('API de notificaciones', () => {
  beforeEach(() => vi.clearAllMocks())

  afterEach(() => {
    vi.useRealTimers()
    focusManager.setFocused(undefined)
  })

  it('el contador devuelve el número y se vuelve a pedir cada 30 segundos', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    get.mockResolvedValue({ data: { data: { count: 3 } } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useUnreadCount(), { wrapper })

    await waitFor(() => expect(result.current.data).toBe(3))
    expect(get).toHaveBeenCalledWith('/notifications/unread-count')
    expect(get).toHaveBeenCalledTimes(1)

    await act(() => vi.advanceTimersByTimeAsync(30_000))

    expect(get).toHaveBeenCalledTimes(2)
  })

  it('al volver a la pestaña pide el contador aunque el staleTime global sea de 30 s', async () => {
    get.mockResolvedValue({ data: { data: { count: 1 } } })
    const { wrapper } = setup(30_000)

    const { result } = renderHook(() => useUnreadCount(), { wrapper })
    await waitFor(() => expect(result.current.isSuccess).toBe(true))

    act(() => focusManager.setFocused(false))
    act(() => focusManager.setFocused(true))

    await waitFor(() => expect(get).toHaveBeenCalledTimes(2))
  })

  it('el listado envía página y filtro, pero ni búsqueda ni orden', async () => {
    get.mockResolvedValue({ data: page([makeNotification()]) })
    const { wrapper } = setup()

    const { result } = renderHook(
      () =>
        useNotifications({
          page: 2,
          perPage: 25,
          search: '',
          sort: '-created_at',
          filters: { ...EMPTY_NOTIFICATION_FILTERS, unread: 'true' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    const [url, config] = get.mock.calls[0] as [string, { params: Record<string, unknown> }]
    expect(url).toBe('/notifications')
    expect(config.params).toMatchObject({ page: 2, per_page: 25, 'filter[unread]': 'true' })
    expect(config.params.sort).toBeUndefined()
    expect(config.params.search).toBeUndefined()
  })

  it('el panel pide los 10 últimos y los vuelve a pedir cada vez que se abre (aunque estén en caché)', async () => {
    get.mockResolvedValue({ data: page([makeNotification()]) })
    const { wrapper } = setup(30_000)

    const first = renderHook(() => useLatestNotifications(), { wrapper })
    await waitFor(() => expect(first.result.current.data).toEqual([makeNotification()]))
    expect(get).toHaveBeenCalledWith('/notifications', { params: { per_page: 10 } })
    first.unmount()

    renderHook(() => useLatestNotifications(), { wrapper })

    await waitFor(() => expect(get).toHaveBeenCalledTimes(2))
  })

  it('marcar uno como leído invalida el contador y los listados (no las preferencias)', async () => {
    post.mockResolvedValue({ data: { data: makeNotification({ read_at: '2026-10-10T09:00:00Z' }) } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useMarkNotificationRead(), { wrapper })
    await act(() => result.current.mutateAsync('abc'))

    expect(post).toHaveBeenCalledWith('/notifications/abc/read')
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.unreadCount })
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.lists })
    expect(invalidate).not.toHaveBeenCalledWith({ queryKey: notificationKeys.preferences })
  })

  it('marcar todos devuelve cuántos ha marcado e invalida', async () => {
    post.mockResolvedValue({ data: { data: { updated: 4 } } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useMarkAllNotificationsRead(), { wrapper })
    let updated = 0
    await act(async () => {
      updated = await result.current.mutateAsync()
    })

    expect(post).toHaveBeenCalledWith('/notifications/read-all')
    expect(updated).toBe(4)
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.unreadCount })
  })

  it('borrar un aviso que ya no existe (404) también invalida, porque la lista estaba desfasada', async () => {
    del.mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'No encontrado.'))
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useDeleteNotification(), { wrapper })
    await act(() => result.current.mutateAsync('abc').catch(() => undefined))

    expect(del).toHaveBeenCalledWith('/notifications/abc')
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.lists })
  })

  it('las preferencias se leen y, al guardarlas, la caché queda con la respuesta', async () => {
    get.mockResolvedValue({ data: { data: { shipments: true, billing: null } } })
    put.mockResolvedValue({ data: { data: { shipments: false, billing: null } } })
    const { client, wrapper } = setup()

    const { result } = renderHook(
      () => ({ preferences: useNotificationPreferences(), update: useUpdateNotificationPreferences() }),
      { wrapper }
    )
    await waitFor(() => expect(result.current.preferences.data).toEqual({ shipments: true, billing: null }))
    expect(get).toHaveBeenCalledWith('/me/notification-preferences')

    await act(() => result.current.update.mutateAsync({ shipments: false }))

    expect(put).toHaveBeenCalledWith('/me/notification-preferences', { shipments: false })
    expect(client.getQueryData(notificationKeys.preferences)).toEqual({ shipments: false, billing: null })
  })
})
```

Run: `pnpm test src/features/notifications/api.test.tsx`
Expected: FAIL («Failed to resolve import "./api"»).

- [ ] **Paso 9: API**

Crear `web/src/features/notifications/api.ts`:

```ts
'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  AppNotification,
  NotificationPreferences,
  NotificationPreferencesPayload,
  Paginated,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

/** Claves de `filter[...]` de `GET /notifications`. */
export type NotificationFilters = { unread: '' | 'true' }
export type NotificationListParams = ListParams<NotificationFilters>

export const EMPTY_NOTIFICATION_FILTERS: NotificationFilters = { unread: '' }

/** Spec §2: la web consulta el contador cada 30 segundos (sin websockets). */
export const UNREAD_COUNT_INTERVAL_MS = 30_000
/** Avisos del panel de la campana (spec §5). */
export const PANEL_SIZE = 10

export const notificationKeys = {
  all: ['notifications'] as const,
  unreadCount: ['notifications', 'unread-count'] as const,
  /** Página `/notificaciones` y panel: lo que se invalida al marcar o borrar. */
  lists: ['notifications', 'list'] as const,
  list: (params: NotificationListParams) => [...notificationKeys.lists, params] as const,
  latest: ['notifications', 'list', 'latest'] as const,
  preferences: ['notifications', 'preferences'] as const,
}

export function useUnreadCount() {
  const api = useApi()

  return useQuery({
    queryKey: notificationKeys.unreadCount,
    queryFn: async () =>
      (await api.get<{ data: { count: number } }>('/notifications/unread-count')).data.data.count,
    refetchInterval: UNREAD_COUNT_INTERVAL_MS,
    // `'always'`: con el staleTime global de 30 s, `true` no pediría nada al volver a la pestaña antes de ese tiempo.
    refetchOnWindowFocus: 'always',
  })
}

/** Página `/notificaciones`. La API ordena siempre de más reciente a más antiguo y no busca: no se envían. */
export function useNotifications(params: NotificationListParams) {
  const api = useApi()

  return useQuery({
    queryKey: notificationKeys.list(params),
    queryFn: async () =>
      (
        await api.get<Paginated<AppNotification>>('/notifications', {
          params: { ...toListQuery(params), search: undefined, sort: undefined },
        })
      ).data,
    placeholderData: keepPreviousData,
  })
}

/** Panel de la campana: se monta al abrirlo y pide siempre la lista (la campana puede anunciar avisos nuevos). */
export function useLatestNotifications() {
  const api = useApi()

  return useQuery({
    queryKey: notificationKeys.latest,
    queryFn: async () =>
      (await api.get<Paginated<AppNotification>>('/notifications', { params: { per_page: PANEL_SIZE } })).data.data,
    refetchOnMount: 'always',
  })
}

/** Contador y listados (también el panel). Va en `onSettled`: un 404 significa que la lista estaba desfasada. */
function useInvalidateNotifications() {
  const queryClient = useQueryClient()

  return () => {
    void queryClient.invalidateQueries({ queryKey: notificationKeys.unreadCount })
    void queryClient.invalidateQueries({ queryKey: notificationKeys.lists })
  }
}

export function useMarkNotificationRead() {
  const api = useApi()
  const invalidate = useInvalidateNotifications()

  return useMutation({
    mutationFn: async (id: string) =>
      (await api.post<{ data: AppNotification }>(`/notifications/${id}/read`)).data.data,
    onSettled: invalidate,
  })
}

export function useMarkAllNotificationsRead() {
  const api = useApi()
  const invalidate = useInvalidateNotifications()

  return useMutation({
    mutationFn: async () =>
      (await api.post<{ data: { updated: number } }>('/notifications/read-all')).data.data.updated,
    onSettled: invalidate,
  })
}

export function useDeleteNotification() {
  const api = useApi()
  const invalidate = useInvalidateNotifications()

  return useMutation({
    mutationFn: async (id: string) => {
      await api.delete(`/notifications/${id}`)
    },
    onSettled: invalidate,
  })
}

export function useNotificationPreferences() {
  const api = useApi()

  return useQuery({
    queryKey: notificationKeys.preferences,
    queryFn: async () =>
      (await api.get<{ data: NotificationPreferences }>('/me/notification-preferences')).data.data,
  })
}

export function useUpdateNotificationPreferences() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: NotificationPreferencesPayload) =>
      (await api.put<{ data: NotificationPreferences }>('/me/notification-preferences', payload)).data.data,
    onSuccess: preferences => queryClient.setQueryData(notificationKeys.preferences, preferences),
  })
}
```

Run: `pnpm test src/features/notifications/api.test.tsx`
Expected: PASS (8 pruebas).

- [ ] **Paso 10: Prueba de abrir un aviso (falla)**

Crear `web/src/features/notifications/useOpenNotification.test.tsx`:

```tsx
import { renderHook } from '@testing-library/react'

import { makeNotification } from '@/test/fixtures'

import { useOpenNotification } from './useOpenNotification'

const push = vi.fn()
const mutate = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('./api', () => ({ useMarkNotificationRead: () => ({ mutate }) }))

describe('useOpenNotification', () => {
  beforeEach(() => vi.clearAllMocks())

  it('un aviso sin leer se marca como leído y se navega a su ruta', () => {
    const { result } = renderHook(() => useOpenNotification())

    const navigated = result.current(makeNotification({ id: 'abc', url: '/albaranes/12' }))

    expect(mutate).toHaveBeenCalledWith('abc')
    expect(push).toHaveBeenCalledWith('/albaranes/12')
    expect(navigated).toBe(true)
  })

  it('uno ya leído no se vuelve a marcar', () => {
    const { result } = renderHook(() => useOpenNotification())

    result.current(makeNotification({ read_at: '2026-10-10T09:00:00Z' }))

    expect(mutate).not.toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/albaranes/12')
  })

  it.each(['https://otro.sitio/x', '//otro.sitio', 'javascript:alert(1)', null])(
    'con url %j se marca como leído pero no se navega',
    url => {
      const { result } = renderHook(() => useOpenNotification())

      const navigated = result.current(makeNotification({ id: 'abc', url }))

      expect(mutate).toHaveBeenCalledWith('abc')
      expect(push).not.toHaveBeenCalled()
      expect(navigated).toBe(false)
    }
  )
})
```

Run: `pnpm test src/features/notifications/useOpenNotification.test.tsx`
Expected: FAIL («Failed to resolve import "./useOpenNotification"»).

- [ ] **Paso 11: Abrir un aviso**

Crear `web/src/features/notifications/useOpenNotification.ts`:

```ts
'use client'

import { useRouter } from 'next/navigation'

import type { AppNotification } from '@/lib/api/types'

import { useMarkNotificationRead } from './api'
import { internalPath } from './url'

/**
 * Abre un aviso (panel y fila de `/notificaciones`): lo marca como leído si no lo estaba, sin esperar ni avisar si
 * falla (seguirá sin leer), y navega con el router de Next solo si su `url` es una ruta interna. Devuelve si ha
 * navegado: quien lo llama decide si cierra el panel.
 */
export function useOpenNotification(): (notification: AppNotification) => boolean {
  const router = useRouter()
  const markRead = useMarkNotificationRead()

  return notification => {
    if (notification.read_at === null) markRead.mutate(notification.id)

    const path = internalPath(notification.url)

    if (path === null) return false

    router.push(path)

    return true
  }
}
```

Run: `pnpm test src/features/notifications`
Expected: PASS.

- [ ] **Paso 12: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test`
Expected: todo en verde.

```bash
cd ..
git add web/src/lib/api/types.ts web/src/i18n/es.ts web/src/test/fixtures.ts web/src/lib/relativeTime.ts web/src/lib/relativeTime.test.ts web/src/features/notifications
git commit -m "$(cat <<'EOF'
feat(web): API de notificaciones, hora relativa y rutas internas de los avisos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Tarea 2: Campana y panel en la barra superior

**Archivos:**
- Crear:
  - `web/src/features/notifications/NotificationBell.tsx`
  - `web/src/features/notifications/NotificationsPanel.tsx`
- Modificar:
  - `web/src/components/layout/AppShell.tsx`
- Test:
  - `web/src/features/notifications/NotificationBell.test.tsx`
  - `web/src/features/notifications/NotificationsPanel.test.tsx`
  - `web/src/components/layout/AppShell.test.tsx`

**Interfaces:**
- Consume: `useUnreadCount`, `useLatestNotifications`, `useMarkAllNotificationsRead` (`./api`), `useOpenNotification` (`./useOpenNotification`), `formatRelative` (`@/lib/relativeTime`), `formatDateTime` (`@/lib/format`), `LoadError`, `es.notifications`, `makeNotification`, `makeAccount`.
- Produce: `NotificationBell()` (sin props) y `NotificationsPanel({ unreadCount: number; onClose: () => void })`. `AppShell` pinta `<NotificationBell />` antes de `<UserMenu />` solo con `variant === 'tenant'`.

- [ ] **Paso 1: Prueba del panel (falla)**

Crear `web/src/features/notifications/NotificationsPanel.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeNotification } from '@/test/fixtures'

import { NotificationsPanel } from './NotificationsPanel'

const useLatestNotifications = vi.fn()
const markAll = vi.fn()
const openNotification = vi.fn()
const enqueueSnackbar = vi.fn()
const onClose = vi.fn()
const refetch = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useLatestNotifications: () => useLatestNotifications(),
  useMarkAllNotificationsRead: () => ({ mutateAsync: markAll, isPending: false }),
}))
vi.mock('./useOpenNotification', () => ({ useOpenNotification: () => openNotification }))

const t = es.notifications
const loaded = (data: unknown[]) => ({ data, isPending: false, isError: false, error: null, refetch })

describe('NotificationsPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    // Solo se congela la fecha: userEvent sigue con temporizadores reales.
    vi.useFakeTimers({ now: new Date('2026-10-10T09:00:00Z'), toFake: ['Date'] })
    useLatestNotifications.mockReturnValue(
      loaded([
        makeNotification(),
        makeNotification({
          id: 'leido',
          title: 'Albarán entregado',
          body: 'ALB-2026-0003 · Clínica Sur',
          read_at: '2026-10-09T10:00:00Z',
          created_at: '2026-10-09T09:00:00Z',
        }),
      ])
    )
  })

  afterEach(() => vi.useRealTimers())

  it('pinta título, texto y hora relativa; los no leídos se anuncian como «Sin leer»', () => {
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    expect(screen.getByRole('button', { name: /^Sin leer: Entrega fallida/ })).toBeInTheDocument()
    expect(screen.getByText('ALB-2026-0007 · Residencia Los Olivos')).toBeInTheDocument()
    expect(screen.getByText('hace 5 min')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^Albarán entregado/ })).toBeInTheDocument()
    expect(screen.getByText('hace 1 día')).toBeInTheDocument()
  })

  it('al pulsar un aviso lo abre y, si ha navegado, cierra el panel', async () => {
    openNotification.mockReturnValue(true)
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    await userEvent.click(screen.getByRole('button', { name: /Entrega fallida/ }))

    expect(openNotification).toHaveBeenCalledWith(makeNotification())
    expect(onClose).toHaveBeenCalled()
  })

  it('si la url no era una ruta interna (no navega), el panel sigue abierto', async () => {
    openNotification.mockReturnValue(false)
    useLatestNotifications.mockReturnValue(loaded([makeNotification({ url: 'https://otro.sitio/x' })]))
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    await userEvent.click(screen.getByRole('button', { name: /Entrega fallida/ }))

    expect(openNotification).toHaveBeenCalled()
    expect(onClose).not.toHaveBeenCalled()
  })

  it('con el teclado: Tab hasta el aviso y Enter lo abre', async () => {
    openNotification.mockReturnValue(true)
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    screen.getByRole('button', { name: t.markAllRead }).focus()
    await userEvent.tab()
    expect(screen.getByRole('button', { name: /Entrega fallida/ })).toHaveFocus()
    await userEvent.keyboard('{Enter}')

    expect(openNotification).toHaveBeenCalledWith(makeNotification())
  })

  it('«Marcar todos como leídos» llama a la API; si falla, avisa con el mensaje', async () => {
    markAll.mockRejectedValueOnce(new ApiError(0, 'NETWORK_ERROR', 'No hay conexión.'))
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    await userEvent.click(screen.getByRole('button', { name: t.markAllRead }))

    expect(markAll).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith('No hay conexión.', { variant: 'error' })
  })

  it('«Marcar todos como leídos» se desactiva si no hay nada sin leer', () => {
    useLatestNotifications.mockReturnValue(loaded([makeNotification({ read_at: '2026-10-10T08:58:00Z' })]))
    render(<NotificationsPanel unreadCount={0} onClose={onClose} />)

    expect(screen.getByRole('button', { name: t.markAllRead })).toBeDisabled()
  })

  it('«Ver todos» lleva a /notificaciones', () => {
    render(<NotificationsPanel unreadCount={1} onClose={onClose} />)

    expect(screen.getByRole('link', { name: t.seeAll })).toHaveAttribute('href', '/notificaciones')
  })

  it('sin avisos dice «No tienes avisos»', () => {
    useLatestNotifications.mockReturnValue(loaded([]))
    render(<NotificationsPanel unreadCount={0} onClose={onClose} />)

    expect(screen.getByText(t.empty)).toBeInTheDocument()
  })

  it('si falla la carga muestra el error con «Reintentar»', async () => {
    useLatestNotifications.mockReturnValue({
      data: undefined,
      isPending: false,
      isError: true,
      error: new ApiError(500, 'HTTP_ERROR', 'Error del servidor.'),
      refetch,
    })
    render(<NotificationsPanel unreadCount={0} onClose={onClose} />)

    expect(screen.getByText('Error del servidor.')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.retry }))
    expect(refetch).toHaveBeenCalled()
  })
})
```

Run: `pnpm test src/features/notifications/NotificationsPanel.test.tsx`
Expected: FAIL («Failed to resolve import "./NotificationsPanel"»).

- [ ] **Paso 2: Panel**

Crear `web/src/features/notifications/NotificationsPanel.tsx`:

```tsx
'use client'

import {
  Box,
  Button,
  CircularProgress,
  Divider,
  List,
  ListItemButton,
  ListItemText,
  Stack,
  Typography,
} from '@mui/material'
import Link from 'next/link'
import { useSnackbar } from 'notistack'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { AppNotification } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'
import { formatRelative } from '@/lib/relativeTime'

import { useLatestNotifications, useMarkAllNotificationsRead } from './api'
import { useOpenNotification } from './useOpenNotification'

const t = es.notifications

/** Texto solo para lectores de pantalla («Sin leer: …»): el resaltado de color no basta. */
const SCREEN_READER_ONLY = {
  position: 'absolute',
  width: 1,
  height: 1,
  overflow: 'hidden',
  clip: 'rect(0 0 0 0)',
  whiteSpace: 'nowrap',
} as const

type Props = {
  /** Contador de la campana: decide si «Marcar todos» tiene algo que hacer aunque no esté entre los 10 últimos. */
  unreadCount: number
  onClose: () => void
}

/** Contenido del `Popover` de la campana: se monta al abrirlo (y entonces pide los 10 últimos avisos). */
export function NotificationsPanel({ unreadCount, onClose }: Props) {
  const { enqueueSnackbar } = useSnackbar()
  const latest = useLatestNotifications()
  const markAll = useMarkAllNotificationsRead()
  const openNotification = useOpenNotification()
  const items = latest.data ?? []
  const hasUnread = unreadCount > 0 || items.some(item => item.read_at === null)

  const open = (notification: AppNotification) => {
    if (openNotification(notification)) onClose()
  }

  const runMarkAll = async () => {
    try {
      await markAll.mutateAsync()
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  return (
    <>
      <Stack direction="row" alignItems="center" justifyContent="space-between" spacing={1} px={2} py={1.5}>
        <Typography variant="h3" component="h2">
          {t.title}
        </Typography>
        <Button size="small" onClick={() => void runMarkAll()} disabled={!hasUnread || markAll.isPending}>
          {t.markAllRead}
        </Button>
      </Stack>
      <Divider />
      {latest.isError ? (
        <Box p={2}>
          <LoadError error={latest.error} onRetry={latest.refetch} />
        </Box>
      ) : latest.isPending ? (
        <Box p={3} display="flex" justifyContent="center">
          <CircularProgress size={28} aria-label={es.common.loading} />
        </Box>
      ) : items.length === 0 ? (
        <Typography p={3} color="text.secondary" textAlign="center">
          {t.empty}
        </Typography>
      ) : (
        <List disablePadding sx={{ maxHeight: 420, overflowY: 'auto' }}>
          {items.map(item => {
            const unread = item.read_at === null

            return (
              <ListItemButton
                key={item.id}
                onClick={() => open(item)}
                alignItems="flex-start"
                divider
                sx={{ bgcolor: unread ? 'action.hover' : undefined }}
              >
                <ListItemText
                  primary={
                    <>
                      {unread && <Box component="span" sx={SCREEN_READER_ONLY}>{`${t.unread}: `}</Box>}
                      {item.title}
                    </>
                  }
                  secondary={
                    <>
                      {item.body && (
                        <Box component="span" display="block">
                          {item.body}
                        </Box>
                      )}
                      <Box component="span" display="block" title={formatDateTime(item.created_at)}>
                        {formatRelative(item.created_at)}
                      </Box>
                    </>
                  }
                  slotProps={{ primary: { sx: { fontWeight: unread ? 600 : 400 } } }}
                />
              </ListItemButton>
            )
          })}
        </List>
      )}
      <Divider />
      <Box p={1} textAlign="center">
        <Button component={Link} href="/notificaciones" onClick={onClose}>
          {t.seeAll}
        </Button>
      </Box>
    </>
  )
}
```

Run: `pnpm test src/features/notifications/NotificationsPanel.test.tsx`
Expected: PASS.

- [ ] **Paso 3: Prueba de la campana (falla)**

Crear `web/src/features/notifications/NotificationBell.test.tsx`:

```tsx
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { NotificationBell } from './NotificationBell'

const useUnreadCount = vi.fn()

vi.mock('./api', () => ({ useUnreadCount: () => useUnreadCount() }))
vi.mock('./NotificationsPanel', () => ({
  NotificationsPanel: ({ unreadCount, onClose }: { unreadCount: number; onClose: () => void }) => (
    <div>
      <p>{`Panel con ${unreadCount}`}</p>
      <button onClick={onClose}>Cerrar panel</button>
    </div>
  ),
}))

const t = es.notifications

describe('NotificationBell', () => {
  beforeEach(() => vi.clearAllMocks())

  it('se anuncia con el número de avisos sin leer y lo pinta en el badge', () => {
    useUnreadCount.mockReturnValue({ data: 3 })
    render(<NotificationBell />)

    const bell = screen.getByRole('button', { name: 'Notificaciones, 3 sin leer' })
    expect(within(bell).getByText('3')).toBeInTheDocument()
  })

  it('a partir de 100 el badge pinta «99+», pero el nombre accesible dice el número real', () => {
    useUnreadCount.mockReturnValue({ data: 150 })
    render(<NotificationBell />)

    const bell = screen.getByRole('button', { name: t.bellAria(150) })
    expect(within(bell).getByText('99+')).toBeInTheDocument()
  })

  it('mientras carga (o si falla) cuenta 0 y no pinta badge', () => {
    useUnreadCount.mockReturnValue({ data: undefined })
    render(<NotificationBell />)

    const bell = screen.getByRole('button', { name: t.bellAria(0) })
    expect(within(bell).queryByText('0')).not.toBeInTheDocument()
  })

  it('abre el panel como diálogo «Notificaciones», se cierra con Escape y devuelve el foco a la campana', async () => {
    useUnreadCount.mockReturnValue({ data: 2 })
    render(<NotificationBell />)
    const bell = screen.getByRole('button', { name: t.bellAria(2) })

    await userEvent.click(bell)

    const dialog = screen.getByRole('dialog', { name: t.title })
    expect(within(dialog).getByText('Panel con 2')).toBeInTheDocument()
    expect(bell).toHaveAttribute('aria-expanded', 'true')

    await userEvent.keyboard('{Escape}')

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(bell).toHaveFocus()
  })

  it('el panel puede cerrarse a sí mismo (al navegar)', async () => {
    useUnreadCount.mockReturnValue({ data: 1 })
    render(<NotificationBell />)

    await userEvent.click(screen.getByRole('button', { name: t.bellAria(1) }))
    await userEvent.click(screen.getByRole('button', { name: 'Cerrar panel' }))

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })
})
```

Run: `pnpm test src/features/notifications/NotificationBell.test.tsx`
Expected: FAIL («Failed to resolve import "./NotificationBell"»).

- [ ] **Paso 4: Campana**

Crear `web/src/features/notifications/NotificationBell.tsx`:

```tsx
'use client'

import NotificationsOutlined from '@mui/icons-material/NotificationsOutlined'
import { Badge, IconButton, Popover } from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'

import { useUnreadCount } from './api'
import { NotificationsPanel } from './NotificationsPanel'

const t = es.notifications
const PANEL_ID = 'notifications-panel'

/** Campana de la barra superior (solo cliente): contador cada 30 s y panel con los últimos avisos. */
export function NotificationBell() {
  const [anchor, setAnchor] = useState<HTMLElement | null>(null)
  const unread = useUnreadCount()
  // Mientras carga o si falla la consulta se cuenta 0: la barra no muestra errores del sondeo.
  const count = unread.data ?? 0
  const open = anchor !== null
  const close = () => setAnchor(null)

  return (
    <>
      <IconButton
        onClick={event => setAnchor(event.currentTarget)}
        aria-label={t.bellAria(count)}
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-controls={open ? PANEL_ID : undefined}
        sx={{ mr: 1 }}
      >
        <Badge badgeContent={count} max={99} color="error">
          <NotificationsOutlined />
        </Badge>
      </IconButton>
      <Popover
        open={open}
        anchorEl={anchor}
        onClose={close}
        anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}
        transformOrigin={{ vertical: 'top', horizontal: 'right' }}
        slotProps={{
          paper: {
            id: PANEL_ID,
            role: 'dialog',
            'aria-label': t.title,
            sx: { width: 380, maxWidth: 'calc(100vw - 32px)' },
          },
        }}
      >
        <NotificationsPanel unreadCount={count} onClose={close} />
      </Popover>
    </>
  )
}
```

Run: `pnpm test src/features/notifications`
Expected: PASS.

- [ ] **Paso 5: Prueba del shell (falla)**

Crear `web/src/components/layout/AppShell.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'

import { makeAccount } from '@/test/fixtures'

import { AppShell } from './AppShell'

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account: makeAccount() } }) }))
vi.mock('next/navigation', () => ({ usePathname: () => '/' }))
vi.mock('@/features/billing/BillingBanner', () => ({ BillingBanner: () => null }))
vi.mock('./UserMenu', () => ({ UserMenu: () => null }))
vi.mock('@/features/notifications/NotificationBell', () => ({
  NotificationBell: () => <button>Campana de prueba</button>,
}))

describe('AppShell', () => {
  it('el shell del cliente lleva la campana', () => {
    render(<AppShell variant="tenant">contenido</AppShell>)

    expect(screen.getByRole('button', { name: 'Campana de prueba' })).toBeInTheDocument()
  })

  it('el de plataforma no (el Super-administrador no tiene avisos y el sondeo fallaría cada 30 s)', () => {
    render(<AppShell variant="platform">contenido</AppShell>)

    expect(screen.queryByRole('button', { name: 'Campana de prueba' })).not.toBeInTheDocument()
  })
})
```

Run: `pnpm test src/components/layout/AppShell.test.tsx`
Expected: FAIL en la primera prueba (no hay campana).

- [ ] **Paso 6: Campana en el shell**

En `web/src/components/layout/AppShell.tsx`, añadir la importación (tras la de `BillingBanner`):

```tsx
import { NotificationBell } from '@/features/notifications/NotificationBell'
```

y sustituir:

```tsx
          <UserMenu />
```

por:

```tsx
          {variant === 'tenant' && <NotificationBell />}
          <UserMenu />
```

Run: `pnpm test src/components/layout src/features/notifications`
Expected: PASS.

- [ ] **Paso 7: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build`
Expected: todo en verde.

```bash
cd ..
git add web/src/features/notifications web/src/components/layout/AppShell.tsx web/src/components/layout/AppShell.test.tsx
git commit -m "$(cat <<'EOF'
feat(web): campana de notificaciones con contador y panel de últimos avisos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Tarea 3: Página `/notificaciones`

**Archivos:**
- Crear:
  - `web/src/features/notifications/columns.tsx`
  - `web/src/features/notifications/NotificationsTable.tsx`
  - `web/src/app/(app)/(main)/notificaciones/page.tsx`
- Test:
  - `web/src/features/notifications/NotificationsTable.test.tsx`

**Interfaces:**
- Consume: `useNotifications`, `useMarkNotificationRead`, `useDeleteNotification`, `EMPTY_NOTIFICATION_FILTERS`, `type NotificationFilters`, `type NotificationListParams` (`./api`), `useOpenNotification`, `internalPath`, `useServerList`, `DataTable`, `StatusChip`, `formatDateTime`, `requireTenantSession`.
- Produce: `notificationColumns({ onVisit, onMarkRead, onDelete, busy }): GridColDef<AppNotification>[]`, `NotificationsTable()` y la página `/notificaciones`.

- [ ] **Paso 1: Prueba de la tabla (falla)**

Crear `web/src/features/notifications/NotificationsTable.test.tsx`:

```tsx
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { AppNotification } from '@/lib/api/types'
import { makeNotification } from '@/test/fixtures'

import type * as ApiModule from './api'
import type { NotificationListParams } from './api'
import { NotificationsTable } from './NotificationsTable'

const useNotifications = vi.fn()
const markRead = vi.fn()
const markReadSilently = vi.fn()
const remove = vi.fn()
const openNotification = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./useOpenNotification', () => ({ useOpenNotification: () => openNotification }))
vi.mock('./api', async importOriginal => ({
  EMPTY_NOTIFICATION_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_NOTIFICATION_FILTERS,
  useNotifications: (params: NotificationListParams) => useNotifications(params),
  useMarkNotificationRead: () => ({ mutateAsync: markRead, mutate: markReadSilently, isPending: false }),
  useDeleteNotification: () => ({ mutateAsync: remove, isPending: false }),
}))

const t = es.notifications
const lastParams = () => useNotifications.mock.calls.at(-1)?.[0] as NotificationListParams

function pageOf(rows: AppNotification[], total = rows.length) {
  return {
    data: { data: rows, meta: { current_page: 1, per_page: 25, total, last_page: Math.max(1, Math.ceil(total / 25)) } },
    isFetching: false,
    error: null,
    refetch: vi.fn(),
  }
}

const READ = makeNotification({
  id: 'leido',
  title: 'Albarán entregado',
  body: 'ALB-2026-0003 · Clínica Sur',
  url: '/albaranes/3',
  read_at: '2026-10-10T08:00:00Z',
})

describe('NotificationsTable', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useNotifications.mockReturnValue(pageOf([makeNotification(), READ]))
    markRead.mockResolvedValue(makeNotification({ read_at: '2026-10-10T09:00:00Z' }))
    remove.mockResolvedValue(undefined)
  })

  it('pinta cada aviso con enlace a su ruta, texto, estado y acciones; empieza sin filtro', () => {
    render(<NotificationsTable />)

    expect(screen.getByRole('heading', { level: 1, name: t.title })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Entrega fallida' })).toHaveAttribute('href', '/albaranes/12')
    expect(screen.getByText('ALB-2026-0007 · Residencia Los Olivos')).toBeInTheDocument()
    expect(screen.getByText(t.unread)).toBeInTheDocument()
    expect(screen.getByText(t.read)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.markReadAria('Entrega fallida') })).toBeInTheDocument()
    // Uno ya leído no ofrece «Marcar como leído».
    expect(screen.queryByRole('button', { name: t.markReadAria('Albarán entregado') })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.deleteAria('Albarán entregado') })).toBeInTheDocument()
    expect(lastParams()).toMatchObject({ page: 1, filters: { unread: '' } })
  })

  it('«Solo no leídos» filtra y vuelve a la primera página', async () => {
    render(<NotificationsTable />)

    await userEvent.click(screen.getByRole('switch', { name: t.onlyUnread }))

    expect(lastParams()).toMatchObject({ page: 1, filters: { unread: 'true' } })
  })

  it('una url que no es interna se pinta sin enlace', () => {
    useNotifications.mockReturnValue(pageOf([makeNotification({ url: 'https://otro.sitio/x' })]))
    render(<NotificationsTable />)

    expect(screen.getByText('Entrega fallida')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Entrega fallida' })).not.toBeInTheDocument()
  })

  it('el enlace del título marca como leído un aviso sin leer', () => {
    render(<NotificationsTable />)

    fireEvent.click(screen.getByRole('link', { name: 'Entrega fallida' }))

    expect(markReadSilently).toHaveBeenCalledWith(makeNotification().id)
  })

  it('el clic en la fila abre el aviso', async () => {
    render(<NotificationsTable />)

    await userEvent.click(screen.getByText('ALB-2026-0007 · Residencia Los Olivos'))

    expect(openNotification).toHaveBeenCalledWith(makeNotification())
  })

  it('«Marcar como leído» llama a la API sin abrir el aviso', async () => {
    render(<NotificationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.markReadAria('Entrega fallida') }))

    expect(markRead).toHaveBeenCalledWith(makeNotification().id)
    expect(openNotification).not.toHaveBeenCalled()
  })

  it('«Borrar» borra y lo confirma; si la API falla, avisa con su mensaje', async () => {
    render(<NotificationsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('Albarán entregado') }))
    expect(remove).toHaveBeenCalledWith('leido')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted, { variant: 'success' })

    remove.mockRejectedValueOnce(new ApiError(404, 'NOT_FOUND', 'No encontrado.'))
    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('Entrega fallida') }))
    expect(enqueueSnackbar).toHaveBeenCalledWith('No encontrado.', { variant: 'error' })
  })

  it('borrar el único aviso de la página 2 vuelve a la página 1', async () => {
    useNotifications.mockReturnValue(pageOf([makeNotification(), READ], 26))
    render(<NotificationsTable />)
    await userEvent.click(screen.getByRole('button', { name: 'Go to next page' }))
    expect(lastParams().page).toBe(2)

    useNotifications.mockReturnValue(pageOf([READ], 26))
    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('Albarán entregado') }))

    await waitFor(() => expect(lastParams().page).toBe(1))
  })

  it('con «Solo no leídos», marcar como leído el único de la página 2 vuelve a la 1; sin el filtro, no', async () => {
    useNotifications.mockReturnValue(pageOf([makeNotification(), READ], 26))
    render(<NotificationsTable />)
    await userEvent.click(screen.getByRole('button', { name: 'Go to next page' }))

    useNotifications.mockReturnValue(pageOf([makeNotification()], 26))
    await userEvent.click(screen.getByRole('button', { name: t.markReadAria('Entrega fallida') }))
    expect(lastParams().page).toBe(2)

    await userEvent.click(screen.getByRole('switch', { name: t.onlyUnread }))
    await userEvent.click(screen.getByRole('button', { name: 'Go to next page' }))
    expect(lastParams()).toMatchObject({ page: 2, filters: { unread: 'true' } })

    await userEvent.click(screen.getByRole('button', { name: t.markReadAria('Entrega fallida') }))

    await waitFor(() => expect(lastParams().page).toBe(1))
  })
})
```

(Las pruebas montan el componente sin el tema, así que el DataGrid usa sus textos en inglés: «Go to next page».)

Run: `pnpm test src/features/notifications/NotificationsTable.test.tsx`
Expected: FAIL («Failed to resolve import "./NotificationsTable"»).

- [ ] **Paso 2: Columnas**

Crear `web/src/features/notifications/columns.tsx`:

```tsx
'use client'

import { Button, Link as MuiLink, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import NextLink from 'next/link'

import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { AppNotification } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { internalPath } from './url'

const t = es.notifications

type ColumnOptions = {
  /** Clic en el enlace del título: la navegación la hace el enlace; esto solo marca el aviso como leído. */
  onVisit: (row: AppNotification) => void
  onMarkRead: (row: AppNotification) => void
  onDelete: (row: AppNotification) => void
  busy: boolean
}

/** Columnas de `/notificaciones`. Ninguna es ordenable: la API ordena siempre de más reciente a más antiguo. */
export function notificationColumns({
  onVisit,
  onMarkRead,
  onDelete,
  busy,
}: ColumnOptions): GridColDef<AppNotification>[] {
  return [
    {
      field: 'title',
      headerName: t.columns.title,
      flex: 1.2,
      minWidth: 200,
      sortable: false,
      renderCell: ({ row }) => {
        const path = internalPath(row.url)
        const sx = { fontWeight: row.read_at === null ? 600 : 400 }

        // Sin ruta interna no hay enlace (nunca se abre una URL externa).
        return path ? (
          <MuiLink
            component={NextLink}
            href={path}
            sx={sx}
            onClick={event => {
              event.stopPropagation()
              onVisit(row)
            }}
          >
            {row.title}
          </MuiLink>
        ) : (
          <Typography variant="body2" component="span" sx={sx}>
            {row.title}
          </Typography>
        )
      },
    },
    { field: 'body', headerName: t.columns.body, flex: 2, minWidth: 220, sortable: false },
    {
      field: 'read_at',
      headerName: es.common.status,
      width: 120,
      sortable: false,
      renderCell: ({ row }) =>
        row.read_at === null ? (
          <StatusChip label={t.unread} color="info" />
        ) : (
          <StatusChip label={t.read} color="default" />
        ),
    },
    {
      field: 'created_at',
      headerName: t.columns.date,
      width: 170,
      sortable: false,
      valueFormatter: (value: string) => formatDateTime(value),
    },
    {
      field: 'actions',
      headerName: es.common.actions,
      width: 280,
      sortable: false,
      renderCell: ({ row }) => (
        <Stack direction="row" spacing={1} alignItems="center" sx={{ height: '100%' }}>
          {row.read_at === null && (
            <Button
              size="small"
              aria-label={t.markReadAria(row.title)}
              disabled={busy}
              onClick={event => {
                event.stopPropagation()
                onMarkRead(row)
              }}
            >
              {t.markRead}
            </Button>
          )}
          <Button
            size="small"
            color="error"
            aria-label={t.deleteAria(row.title)}
            disabled={busy}
            onClick={event => {
              event.stopPropagation()
              onDelete(row)
            }}
          >
            {t.delete}
          </Button>
        </Stack>
      ),
    },
  ]
}
```

- [ ] **Paso 3: Tabla**

Crear `web/src/features/notifications/NotificationsTable.tsx`:

```tsx
'use client'

import { FormControlLabel, Stack, Switch, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'

import { DataTable } from '@/components/data/DataTable'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { AppNotification } from '@/lib/api/types'

import {
  EMPTY_NOTIFICATION_FILTERS,
  useDeleteNotification,
  useMarkNotificationRead,
  useNotifications,
  type NotificationFilters,
} from './api'
import { notificationColumns } from './columns'
import { useOpenNotification } from './useOpenNotification'

const t = es.notifications

/** Página `/notificaciones` (spec §5): todos los avisos del usuario, con «Solo no leídos» y acciones por fila. */
export function NotificationsTable() {
  const { enqueueSnackbar } = useSnackbar()
  const list = useServerList<NotificationFilters>({ filters: EMPTY_NOTIFICATION_FILTERS })
  const query = useNotifications(list.params)
  const markRead = useMarkNotificationRead()
  const remove = useDeleteNotification()
  const openNotification = useOpenNotification()
  const rows = query.data?.data ?? []
  const onlyUnread = list.filters.unread === 'true'

  /** La fila que se va era la única de una página que no es la primera: sin esto quedaría una página vacía. */
  const leaveIfEmptied = () => {
    if (rows.length === 1 && list.pagination.page > 0)
      list.setPagination({ ...list.pagination, page: list.pagination.page - 1 })
  }

  const runMarkRead = async (row: AppNotification) => {
    try {
      await markRead.mutateAsync(row.id)
      // Con «Solo no leídos» la fila desaparece del listado; sin el filtro sigue ahí.
      if (onlyUnread) leaveIfEmptied()
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const runDelete = async (row: AppNotification) => {
    try {
      await remove.mutateAsync(row.id)
      leaveIfEmptied()
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const columns = notificationColumns({
    onVisit: row => {
      if (row.read_at === null) markRead.mutate(row.id)
    },
    onMarkRead: row => void runMarkRead(row),
    onDelete: row => void runDelete(row),
    busy: markRead.isPending || remove.isPending,
  })

  return (
    <Stack spacing={2}>
      <Typography variant="h1">{t.title}</Typography>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        searchable={false}
        onRowClick={row => void openNotification(row)}
        toolbar={
          <FormControlLabel
            label={t.onlyUnread}
            control={
              <Switch
                checked={onlyUnread}
                onChange={(_, checked) => list.setFilter('unread', checked ? 'true' : '')}
              />
            }
          />
        }
      />
    </Stack>
  )
}
```

Run: `pnpm test src/features/notifications/NotificationsTable.test.tsx`
Expected: PASS.

- [ ] **Paso 4: Página**

Crear `web/src/app/(app)/(main)/notificaciones/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { NotificationsTable } from '@/features/notifications/NotificationsTable'
import { es } from '@/i18n/es'
import { requireTenantSession } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.notifications.title }

/** Sin permiso específico (spec §5): cada usuario ve solo sus avisos. No tiene entrada en el menú: se llega desde la campana. */
export default async function NotificationsPage() {
  await requireTenantSession()

  return <NotificationsTable />
}
```

- [ ] **Paso 5: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build`
Expected: todo en verde; `pnpm build` lista la ruta `/notificaciones`.

```bash
cd ..
git add web/src/features/notifications "web/src/app/(app)/(main)/notificaciones"
git commit -m "$(cat <<'EOF'
feat(web): página de notificaciones con filtro de no leídos y acciones por fila

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Tarea 4: «Avisos por email» en el perfil

**Archivos:**
- Crear:
  - `web/src/features/notifications/preferences.ts`
  - `web/src/features/notifications/NotificationPreferencesCard.tsx`
- Modificar:
  - `web/src/features/profile/ProfileView.tsx`
- Test:
  - `web/src/features/notifications/preferences.test.ts`
  - `web/src/features/notifications/NotificationPreferencesCard.test.tsx`

**Interfaces:**
- Consume: `useNotificationPreferences`, `useUpdateNotificationPreferences` (`./api`), `NotificationPreferences`, `NotificationPreferencesPayload`, `LoadError`, `es.notifications.email`.
- Produce: `type PreferenceGroup = 'shipments' | 'billing'`, `toPreferencesPayload(current: NotificationPreferences, group: PreferenceGroup, value: boolean): NotificationPreferencesPayload`, `NotificationPreferencesCard()` (sin props), montada en `ProfileView` tras `PasswordChangeForm`.

- [ ] **Paso 1: Prueba del cuerpo (falla)**

Crear `web/src/features/notifications/preferences.test.ts`:

```ts
import { toPreferencesPayload } from './preferences'

describe('toPreferencesPayload', () => {
  it('un Titular envía los dos grupos con el cambio aplicado', () => {
    expect(toPreferencesPayload({ shipments: true, billing: true }, 'billing', false)).toStrictEqual({
      shipments: true,
      billing: false,
    })
  })

  it('quien no es Titular (billing null) no envía billing', () => {
    expect(toPreferencesPayload({ shipments: true, billing: null }, 'shipments', false)).toStrictEqual({
      shipments: false,
    })
  })
})
```

Run: `pnpm test src/features/notifications/preferences.test.ts`
Expected: FAIL («Failed to resolve import "./preferences"»).

- [ ] **Paso 2: Cuerpo**

Crear `web/src/features/notifications/preferences.ts`:

```ts
import type { NotificationPreferences, NotificationPreferencesPayload } from '@/lib/api/types'

export type PreferenceGroup = 'shipments' | 'billing'

/**
 * Cuerpo completo de `PUT /me/notification-preferences` con un grupo cambiado. `billing: null` (no es Titular) no se
 * envía: la API lo ignoraría y `null` no es un booleano válido.
 */
export function toPreferencesPayload(
  current: NotificationPreferences,
  group: PreferenceGroup,
  value: boolean
): NotificationPreferencesPayload {
  const shipments = group === 'shipments' ? value : current.shipments
  const billing = group === 'billing' ? value : current.billing

  return billing === null ? { shipments } : { shipments, billing }
}
```

Run: `pnpm test src/features/notifications/preferences.test.ts`
Expected: PASS.

- [ ] **Paso 3: Prueba de la tarjeta (falla)**

Crear `web/src/features/notifications/NotificationPreferencesCard.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { NotificationPreferences, NotificationPreferencesPayload } from '@/lib/api/types'

import { NotificationPreferencesCard } from './NotificationPreferencesCard'

const mutateAsync = vi.fn()
const refetch = vi.fn()
const enqueueSnackbar = vi.fn()

type PreferencesQuery = {
  data: NotificationPreferences | undefined
  isPending: boolean
  isError: boolean
  error: unknown
  refetch: () => unknown
}
type UpdateMutation = { mutateAsync: typeof mutateAsync; isPending: boolean; variables?: NotificationPreferencesPayload }

let preferences: PreferencesQuery
let update: UpdateMutation

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useNotificationPreferences: () => preferences,
  useUpdateNotificationPreferences: () => update,
}))

const t = es.notifications.email
const loaded = (data: NotificationPreferences): PreferencesQuery => ({
  data,
  isPending: false,
  isError: false,
  error: null,
  refetch,
})

describe('NotificationPreferencesCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    preferences = loaded({ shipments: true, billing: true })
    update = { mutateAsync, isPending: false }
    mutateAsync.mockResolvedValue({ shipments: true, billing: false })
  })

  it('un Titular ve «Albaranes» y «Facturación», y el texto de la campana y los emails de seguridad', () => {
    render(<NotificationPreferencesCard />)

    expect(screen.getByRole('heading', { name: t.title })).toBeInTheDocument()
    expect(screen.getByText(t.help)).toBeInTheDocument()
    expect(screen.getByRole('switch', { name: t.shipments })).toBeChecked()
    expect(screen.getByRole('switch', { name: t.billing })).toBeChecked()
  })

  it('quien no es Titular (billing null) no ve «Facturación» y su cambio no envía billing', async () => {
    preferences = loaded({ shipments: true, billing: null })
    render(<NotificationPreferencesCard />)

    expect(screen.queryByRole('switch', { name: t.billing })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('switch', { name: t.shipments }))

    expect(mutateAsync.mock.calls[0]?.[0]).toStrictEqual({ shipments: false })
  })

  it('se guarda al cambiar y lo confirma', async () => {
    render(<NotificationPreferencesCard />)

    await userEvent.click(screen.getByRole('switch', { name: t.billing }))

    expect(mutateAsync).toHaveBeenCalledWith({ shipments: true, billing: false })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.saved, { variant: 'success' })
  })

  it('si falla, avisa con el mensaje y el interruptor sigue con el valor guardado', async () => {
    mutateAsync.mockRejectedValueOnce(new ApiError(0, 'NETWORK_ERROR', 'No hay conexión.'))
    render(<NotificationPreferencesCard />)

    await userEvent.click(screen.getByRole('switch', { name: t.shipments }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('No hay conexión.', { variant: 'error' })
    expect(screen.getByRole('switch', { name: t.shipments })).toBeChecked()
  })

  it('mientras se guarda, los interruptores se desactivan y muestran el valor que se está guardando', () => {
    update = { mutateAsync, isPending: true, variables: { shipments: false, billing: true } }
    render(<NotificationPreferencesCard />)

    const shipments = screen.getByRole('switch', { name: t.shipments })
    expect(shipments).not.toBeChecked()
    expect(shipments).toBeDisabled()
    expect(screen.getByRole('switch', { name: t.billing })).toBeDisabled()
  })

  it('si no se pueden cargar, muestra el error con «Reintentar»', async () => {
    preferences = {
      data: undefined,
      isPending: false,
      isError: true,
      error: new ApiError(500, 'HTTP_ERROR', 'Error del servidor.'),
      refetch,
    }
    render(<NotificationPreferencesCard />)

    expect(screen.getByText('Error del servidor.')).toBeInTheDocument()
    expect(screen.queryByRole('switch')).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.retry }))
    expect(refetch).toHaveBeenCalled()
  })
})
```

Run: `pnpm test src/features/notifications/NotificationPreferencesCard.test.tsx`
Expected: FAIL («Failed to resolve import "./NotificationPreferencesCard"»).

- [ ] **Paso 4: Tarjeta**

Crear `web/src/features/notifications/NotificationPreferencesCard.tsx`:

```tsx
'use client'

import { Card, CardContent, CircularProgress, FormControlLabel, FormGroup, Switch, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { NotificationPreferences } from '@/lib/api/types'

import { useNotificationPreferences, useUpdateNotificationPreferences } from './api'
import { toPreferencesPayload, type PreferenceGroup } from './preferences'

const t = es.notifications.email
const TITLE_ID = 'email-preferences-title'

/**
 * «Avisos por email» del perfil (spec §5): se guarda al cambiar. Mientras se guarda, los interruptores se desactivan
 * y muestran lo que se está guardando; así un segundo cambio no sale con el valor viejo del otro grupo.
 */
export function NotificationPreferencesCard() {
  const { enqueueSnackbar } = useSnackbar()
  const preferences = useNotificationPreferences()
  const update = useUpdateNotificationPreferences()

  const change = async (current: NotificationPreferences, group: PreferenceGroup, value: boolean) => {
    try {
      await update.mutateAsync(toPreferencesPayload(current, group, value))
      enqueueSnackbar(t.saved, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const body = () => {
    if (preferences.isError) return <LoadError error={preferences.error} onRetry={preferences.refetch} />
    if (preferences.isPending || !preferences.data) return <CircularProgress size={24} aria-label={es.common.loading} />

    const saved = preferences.data
    const shown: NotificationPreferences =
      update.isPending && update.variables ? { ...saved, ...update.variables } : saved

    return (
      <FormGroup>
        <FormControlLabel
          label={t.shipments}
          control={
            <Switch
              checked={shown.shipments}
              disabled={update.isPending}
              onChange={(_, checked) => void change(saved, 'shipments', checked)}
            />
          }
        />
        {/* `billing: null`: no es Titular (la API decide; no se deduce de los roles de la sesión). */}
        {shown.billing !== null && (
          <FormControlLabel
            label={t.billing}
            control={
              <Switch
                checked={shown.billing}
                disabled={update.isPending}
                onChange={(_, checked) => void change(saved, 'billing', checked)}
              />
            }
          />
        )}
      </FormGroup>
    )
  }

  return (
    <Card component="section" aria-labelledby={TITLE_ID}>
      <CardContent>
        <Typography id={TITLE_ID} variant="h3" component="h2" mb={1}>
          {t.title}
        </Typography>
        <Typography variant="body2" color="text.secondary" mb={2}>
          {t.help}
        </Typography>
        {body()}
      </CardContent>
    </Card>
  )
}
```

Nota: `body` es una función local que se llama en el render (no un componente), así que React Compiler no la trata como componente anidado.

Run: `pnpm test src/features/notifications`
Expected: PASS.

- [ ] **Paso 5: Montarla en el perfil**

En `web/src/features/profile/ProfileView.tsx`, añadir la importación (antes de las relativas, tras `@/i18n/es`):

```tsx
import { NotificationPreferencesCard } from '@/features/notifications/NotificationPreferencesCard'
```

y sustituir:

```tsx
          <PasswordChangeForm />
```

por:

```tsx
          <PasswordChangeForm />
          <NotificationPreferencesCard />
```

- [ ] **Paso 6: Comprobaciones y commit**

Run: `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build`
Expected: todo en verde.

```bash
cd ..
git add web/src/features/notifications web/src/features/profile/ProfileView.tsx
git commit -m "$(cat <<'EOF'
feat(web): avisos por email en el perfil, por grupos y guardados al cambiar

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Tarea 5: Reglas en CLAUDE.md, comprobaciones completas y prueba en el navegador

**Archivos:**
- Modificar: `CLAUDE.md` (sección «Reglas de la web»)

**Interfaces:**
- Consume: todo lo anterior y la API de 6A-1 en marcha.
- Produce: documentación; ningún código nuevo salvo las correcciones que destape la prueba en el navegador (cada una con su prueba de Vitest y su commit `fix(web): …`).

- [ ] **Paso 1: Reglas de la web en CLAUDE.md**

Añadir al final de «## Reglas de la web» de `CLAUDE.md`:

```markdown
- Notificaciones (`src/features/notifications/`): la campana (`NotificationBell`) va en `AppShell` solo con `variant="tenant"` (fuera de `(main)`, así funciona con la suscripción caducada). El contador (`useUnreadCount`) se pide cada 30 s y con `refetchOnWindowFocus: 'always'`; el panel pide los 10 últimos cada vez que se abre (`refetchOnMount: 'always'`): el `staleTime` global de 30 s se tragaría las dos cosas. Marcar o borrar invalida `notificationKeys.unreadCount` y `notificationKeys.lists` en `onSettled` (nunca las preferencias); nada más se recarga al llegar avisos nuevos.
- Abrir un aviso es siempre `useOpenNotification()`: lo marca como leído y navega con el router de Next solo si `internalPath(url)` es una ruta interna. Nunca `window.open`, `window.location` ni un `href` externo con la `url` de un aviso. `/notificaciones` no tiene entrada en el menú: se llega desde la campana («Ver todos»).
- Hora relativa («hace 5 min»): `formatRelative` (`src/lib/relativeTime.ts`, `Intl.RelativeTimeFormat('es')`); a partir de una semana, la fecha.
- «Avisos por email» del perfil (`NotificationPreferencesCard`): se guarda al cambiar; «Facturación» solo si la API envía `billing` distinto de `null` (no se deduce de los roles) y entonces el cuerpo lo lleva; si no, no. Los interruptores se desactivan mientras se guarda.
```

- [ ] **Paso 2: Comprobaciones completas**

Run (desde `web/`): `pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build`
Expected: todo en verde.

- [ ] **Paso 3: Commit**

```bash
cd ..
git add CLAUDE.md
git commit -m "$(cat <<'EOF'
docs: reglas de la web de las notificaciones

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

- [ ] **Paso 4: Prueba en el navegador (spec §6 «Navegador»)**

Preparación (API de 6A-1 en el puerto 8001; ver «Comandos (api/)» en CLAUDE.md). Nada destructivo contra la base `gesfar`: solo `migrate` hacia delante y el seeder de demo.

```bash
# api/
php artisan migrate --force && php artisan gesfar:sync-permissions
php artisan db:seed --class=LocalDemoSeeder
php artisan serve --port=8001
php artisan queue:work        # en otra terminal: sin worker no sale ni la campana ni el email (van en cola)
# web/
pnpm dev
```

Con dos navegadores (o una ventana privada): el titular (`titular@gesfar.test`) y un conductor de su farmacia (créalo antes si el seeder no lo trae). Comprobar, en este orden:

1. **Campana.** Ambos ven la campana junto al avatar, sin badge; el lector de pantalla (o el inspector de accesibilidad) la anuncia «Notificaciones, 0 sin leer». En `/platform` (Super-administrador) no hay campana.
2. **Asignación.** El titular publica un albarán con el conductor. En menos de 30 s (o al volver a su pestaña) la campana del conductor muestra «1». Llega el email «nuevo albarán asignado» a Mailtrap (o al log de correo, según `MAIL_MAILER`). La campana del titular no cambia (no se avisa a quien hace la acción).
3. **Panel.** El conductor abre la campana: el aviso aparece resaltado, con «ALB-… · {centro}» y «hace N min». Con el teclado: Tab hasta el aviso y Enter; se marca como leído, se cierra el panel y se abre la ficha del albarán; el badge desaparece. Escape cierra el panel y devuelve el foco a la campana.
4. **Entrega fallida.** El conductor registra la salida y luego «Marcar entrega fallida». La campana del titular sube y llega el email al titular. «Marcar todos como leídos» deja el badge a 0.
5. **Página.** «Ver todos» lleva a `/notificaciones`; «Solo no leídos» filtra; «Marcar como leído» y «Borrar» funcionan y el contador de la campana se actualiza sin recargar.
6. **Preferencias.** En «Mi perfil», el titular ve «Albaranes» y «Facturación»; el conductor solo «Albaranes». El conductor desactiva «Albaranes» («Preferencias guardadas.»), recarga la página y sigue desactivado. El titular le reasigna otro albarán pendiente: al conductor le llega la campana pero ningún email.
7. **Suscripción caducada.** Si el entorno permite caducar la prueba del cliente de demo (`gesfar:expire-trials` con la fecha de fin pasada), el titular ve la pantalla de bloqueo, pero la campana sigue funcionando y lista el aviso de cuenta bloqueada.

Si algo falla, corregirlo con su prueba de Vitest (o señalarlo a 6A-1 si es de la API), volver a pasar el paso 2 y hacer commit `fix(web): …`.

---

## Auto-revisión (hecha al escribir el plan)

- **Cobertura de la spec §5:** campana con `Badge` y «99+» (T2), `useUnreadCount` con 30 s y al volver a la pestaña (T1), nombre accesible (T2), panel con 10 últimos, resaltado, título, texto y hora relativa (T2), pulsar = `POST read` + navegar (T1 `useOpenNotification`, T2), «Marcar todos como leídos» y «Ver todos» (T2), «No tienes avisos» (T2), `/notificaciones` en `(app)/(main)` sin permiso con `useServerList` + `DataTable`, «Solo no leídos», «Marcar como leído» y «Borrar» (T3), perfil con «Albaranes»/«Facturación» solo Titular, guardado al cambiar y el texto de campana y seguridad (T4), invalidación del contador y los listados (T1), organización en `src/features/notifications/`, textos en `es.ts`, `Intl.RelativeTimeFormat('es')` (T1). §6 «Web»: pruebas de T1–T4; «Navegador»: T5.
- **Sin marcadores pendientes:** cada paso de código lleva el código completo.
- **Nombres consistentes:** `notificationKeys.{unreadCount,lists,latest,preferences}`, `useMarkNotificationRead` (con `mutate` en `useOpenNotification`/`onVisit` y `mutateAsync` en la tabla), `NotificationsPanel({ unreadCount, onClose })`, `notificationColumns({ onVisit, onMarkRead, onDelete, busy })`, `toPreferencesPayload(current, group, value)`, `es.notifications.email.*` coinciden entre tareas y pruebas.
- **Review Focus:** las cinco líneas tienen su prueba en la tarea dueña (T1 `url.test.ts`/`useOpenNotification.test.tsx`/`api.test.tsx`, T2 `NotificationsPanel.test.tsx`/`AppShell.test.tsx`, T3 `NotificationsTable.test.tsx`, T4 `NotificationPreferencesCard.test.tsx`).
