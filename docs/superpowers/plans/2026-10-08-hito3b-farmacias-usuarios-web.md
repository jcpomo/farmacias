# Hito 3B: Plan de implementación de farmacias, usuarios, roles y perfil en la web

> **Para agentes que ejecuten este plan:** usad obligatoriamente la sub-skill superpowers:subagent-driven-development (recomendada) o superpowers:executing-plans para ir tarea por tarea. Los pasos usan casillas (`- [ ]`) para el seguimiento.

**Objetivo:** que el cliente gestione su organización desde la web de Gesfar:
- sus farmacias, con ficha por pestañas y documentos;
- su personal, con rol, farmacias, activación, invitación, reactivación y documentos privados;
- sus roles, con una matriz de permisos;
- su propio perfil, con avatar y cambio de contraseña.

Todo respeta los permisos de la sesión, la visibilidad que decide la API y los límites del plan.

**Arquitectura:**
- Un hook `useServerList` y un componente `DataTable` (en `src/components/data/`) concentran el patrón de listados: paginación y ordenación en servidor, búsqueda con debounce real, filtros que vuelven a la página 0, `Alert` con «Reintentar» y `sortingOrder={['asc','desc']}`. Los listados de plataforma migran a ellos y los nuevos (farmacias y usuarios) nacen con ellos.
- Un `FileList` reutilizable (en `src/features/files/`) sube, lista, descarga por URL firmada y borra documentos de cualquier ficha a partir de su endpoint.
- Cada módulo es una feature (`src/features/{pharmacies,users,roles,profile}`) con `api.ts` (TanStack Query con `useApi()` y claves por feature), `schemas.ts` (Zod 4 + RHF) y componentes cliente. Las páginas son finas, viven en `src/app/(app)/(main)` y comprueban el permiso en el servidor con `requireTenantPermission()`.
- La sesión se refresca con `useSession().update()` cuando cambian datos que viven en ella: el perfil, las farmacias (lista de la sesión) y los permisos de un rol propio.

**Stack técnico:** Next.js 16 (App Router), React 19, MUI 7 y MUI X DataGrid 8, TanStack Query 5, NextAuth 4, React Hook Form, Zod 4, Vitest y Testing Library, pnpm.

**Especificación:** `docs/superpowers/specs/2026-10-08-gesfar-hito3-farmacias-usuarios-design.md` (§4, la parte web de §5 y §6 «3B»; §3 es el contrato de la API que se consume). La API es `docs/superpowers/plans/2026-10-08-hito3a-farmacias-usuarios-api.md`. Las tareas 1–9 se prueban con la API simulada en Vitest; la tarea 10 necesita la API de 3A terminada.

## Restricciones globales

- Se mantienen las reglas de CLAUDE.md para la web:
  - TS estricto, sin `any` ni `@ts-ignore`;
  - todos los textos en `src/i18n/es.ts`;
  - TanStack Query con `useApi()` y claves de query por feature (`pharmacyKeys`, `userKeys`, `roleKeys`, `fileKeys`, `profileKeys`);
  - formularios con RHF y Zod, con `Controller` para los `select`, `Switch`, `Autocomplete` y casillas de MUI;
  - los 422 se pintan con `applyFieldErrors(error, setError, FIELDS)`; si no corresponden a ningún campo, aviso con notistack;
  - `pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build` en verde al final de cada tarea.
- Todas las páginas nuevas de cliente van en `src/app/(app)/(main)` (spec §4, «Grupo de rutas») y llaman a `requireTenantPermission(permiso)` (o a `requireTenantSession()` en `/perfil`).
- Las páginas de servidor **nunca** pasan `component={Link}` a un componente de MUI: usan `RouterLink` o delegan en un componente `'use client'`.
- Listados: `useServerList` + `DataTable`; `sort` siempre por `toSortParam` (dentro de `useServerList`); solo son ordenables las columnas que admite la API (spec §3):
  - farmacias: `name`, `city`, `created_at`;
  - usuarios: `name`, `email`, `created_at`, `last_login_at`.
- Límites del plan: un `PLAN_LIMIT_REACHED` siempre se muestra con `PlanLimitNotice`, que enlaza a «Mi suscripción» (`/suscripcion`) si el usuario tiene `billing.manage`, y si no pide avisar al titular.
- Archivos: tipos PDF, JPG, PNG, WEBP, DOC/DOCX, XLS/XLSX y ODT/ODS; máximo 10 MB (spec §3.4, `config('gesfar.files.max_kb')` = 10240). Avatar: imagen de 2 MB como máximo (spec §3.5).
- `useSession().update()` tras guardar el perfil o el avatar, tras crear, editar o borrar una farmacia, y tras guardar un rol que tiene el propio usuario.
- Commits convencionales en español con el trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Todos los comandos se ejecutan desde `web/` salvo los de git, que se lanzan desde la raíz del repositorio (`cd ..`).

## Contrato de la API asumido

Sale de la spec §3 y está contrastado con la sección «Contrato de la API para el plan 3B» de 3A, que manda si algo difiere (el `FileItem` de 3A es aquí `StoredFile` y su `User` es `TenantUser`). Este plan se ejecuta con 3A ya fusionado.

| Recurso | Petición | Respuesta que se asume |
|---|---|---|
| Listados | `?page&per_page&search&sort&filter[x]` | `{data: T[], meta: {current_page, per_page, total, last_page}}` |
| Farmacias | `GET /pharmacies` (orden `name\|city\|created_at`) | `Paginated<Pharmacy>`; cada fila con `users_count` |
| | `GET /pharmacies/{id}` | `{data: Pharmacy}` (con `users_count`) |
| | `POST /pharmacies`, `PUT /pharmacies/{id}` con `PharmacyPayload` (vacíos como `null`, números como número, `pharmacy_systems: string[]`) | `{data: Pharmacy}` |
| | `DELETE /pharmacies/{id}` | 204; 422 `LAST_PHARMACY` |
| Usuarios | `GET /users` con `filter[role]=<nombre del rol>`, `filter[pharmacy]=<id>`, `filter[active]=true\|false`; `sort` `name\|email\|created_at\|last_login_at` | `Paginated<TenantUser>` (sin borrados); los `pharmacies` de cada usuario son solo las que ve quien consulta |
| | `GET /users/{id}` | `{data: TenantUser}` |
| | `POST /users`, `PUT /users/{id}` con `UserPayload` (`role` = nombre, `pharmacy_ids: number[]`) | `{data: TenantUser}`; 409 `USER_EXISTS_INACTIVE` con `errors: {user_id: number, name: string}`; 422 `PLAN_LIMIT_REACHED`; 403 `FORBIDDEN` |
| | `POST /users/{id}/activate`, `POST /users/{id}/deactivate` | 200 `{data: TenantUser}`; activar: 422 `PLAN_LIMIT_REACHED`; desactivar: 422 si es uno mismo y 422 `LAST_OWNER` |
| | `POST /users/{id}/resend-invite` | 200 `{data: {message}}` (la web ignora el cuerpo); 422 si ya tiene contraseña o está desactivado; 429 `TOO_MANY_REQUESTS` (más de 3 por hora) |
| | `DELETE /users/{id}` | 204; 422 si es uno mismo; 422 `LAST_OWNER` |
| Roles | `GET /roles` | `{data: Role[]}` con el Titular primero y el resto por nombre, **sin paginar**; sin la clave `permissions` si quien pide no tiene `roles.manage`; `assignable` dice si quien pide puede dar ese rol a un usuario (rol Titular y techo de privilegios) |
| | `GET /roles/{id}` | `{data: Role}` con `permissions` (el Titular, con todas) |
| | `POST /roles`, `PUT /roles/{id}` con `{name, permissions: string[]}` | `{data: Role}`; 403 `ROLE_PROTECTED` |
| | `DELETE /roles/{id}` | 204; 409 `RESOURCE_IN_USE` |
| | `GET /permissions` (constante `PERMISSIONS_PATH` en `roles/api.ts`) | `{data: PermissionModule[]}` = `[{module, label, permissions: [{name, label, restriction}]}]`, en el orden de `config/gesfar/permissions.php`; sin `roles.manage`, 403 |
| Archivos | `GET /pharmacies/{id}/files`, `GET /users/{id}/files` | `{data: StoredFile[]}`, más reciente primero, **sin paginar**. Los de un usuario los ve él mismo o quien tiene `users.update` |
| | `POST` a esas rutas, `multipart/form-data` con el campo `file` | 201 `{data: StoredFile}`; 422 en `file` |
| | `GET /files/{id}/url` | `{data: {url, expires_at}}`; la URL sirve el fichero (preferiblemente con `Content-Disposition: attachment`) |
| | `DELETE /files/{id}` | 204 |
| Perfil | `GET /me`, `PUT /me` (`ProfilePayload`) | `{data: TenantUser}` |
| | `POST /me/avatar` (`multipart`, campo `avatar`), `DELETE /me/avatar` | 200 `{data: TenantUser}` en ambos; 422 en `avatar` (solo JPG, PNG o WEBP, 2 MB) |
| | `PUT /me/password` con `{current_password, password, password_confirmation}` | 200 `{data: {message}}`; 422 en `current_password`/`password`; 429 |
| Sesión | `/auth/login` y `/auth/me` | **sin cambios**: `roles` son nombres y `pharmacies` son las farmacias visibles (todas con `pharmacies.access_all`) |

Tipos (se crean en `src/lib/api/types.ts` en las tareas indicadas):

```ts
type StoredFile = { id: number; category: 'document' | 'avatar'; original_name: string; mime: string; size: number; uploaded_by: { id: number; name: string } | null; created_at: string }
type Pharmacy = { id; name; nif; pharmacy_number; address; city; province; zip_code; country; phone; website; iban; owner_name; owner_last_name; professional_college; collegiate_number; owner_phone; owner_email; order_manager(_2)(_phone|_email); robot_manager(_2)(_phone|_email); has_robot; has_robot_space; robot_space_area: number | null; num_technicians; num_pharmacists; has_spd_experience; num_spd_patients; current_system; pharmacy_systems: string[]; has_center_management_experience; users_count: number; created_at; updated_at }
type TenantUser = { id; name; last_name; email; dni; phone; address; city; province; zip_code; role: string | null; pharmacies: { id: number; name: string }[]; active: boolean; last_login_at: string | null; avatar_url: string | null; has_password: boolean; created_at: string }
type Role = { id: number; name: string; protected: boolean; users_count: number; assignable: boolean; permissions?: string[] }
type PermissionModule = { module: string; label: string; permissions: { name: string; label: string; restriction: boolean }[] }
```

Límite de farmacias sin endpoint nuevo: la sesión ya trae `billing.limits` y, para quien tiene `pharmacies.access_all`, `pharmacies` son todas las farmacias de la cuenta. Con eso se desactiva el botón antes de tiempo; en cualquier otro caso decide la API con su 422.

## Puntos de atención en la revisión

1. **Teclear deprisa en el buscador.** Solo se pide a la API el último término, recortado, pasados 300 ms, y la tabla vuelve a la página 1; si se desmonta la página antes, no se aplica nada. Lo prueba la tarea 1 (`useServerList.test.ts`).
2. **Arrastrar un archivo no permitido o de más de 10 MB.** Se rechaza en el navegador con un aviso que nombra el archivo y no se hace ninguna petición; los válidos del mismo lote sí se suben. Lo prueba la tarea 2 (`FileList.test.tsx`).
3. **Llegar al límite de farmacias sin ser titular.** El botón «Nueva farmacia» queda desactivado y el aviso pide hablar con el titular, sin un enlace a una página que no puede abrir. Lo prueba la tarea 3 (`PharmaciesTable.test.tsx`).
4. **Editar, sin `pharmacies.access_all`, a un compañero que además está en una farmacia que no gestiono.** La API no la devuelve (solo lista las farmacias que ve quien consulta) y la conserva al guardar (3A, tarea 9), así que no se le quita en silencio. Si la sesión está desfasada y llega una farmacia del usuario que no está en la sesión, aparece desactivada y se reenvía, cosa que 3A acepta. Lo prueba la tarea 5 (`UserForm.test.tsx`).
5. **Quitar un permiso al propio rol.** La sesión se refresca al guardar y el menú cambia sin cerrar sesión; editar un rol ajeno no la refresca. Lo prueba la tarea 7 (`RoleForm.test.tsx`).

## Mapa de archivos

| Tarea | Crear | Modificar |
|---|---|---|
| 1 | `lib/api/list.ts`, `components/data/{useServerList.ts,DataTable.tsx,FilterSelect.tsx,LinkCell.tsx}`, `components/feedback/LoadError.tsx` | `features/platform/tenants/{api.ts,TenantsTable.tsx}`, `features/platform/demo-requests/{api.ts,DemoRequestsTable.tsx}` y sus pruebas |
| 2 | `features/files/{api.ts,rules.ts,openUrl.ts,FileList.tsx}` | `lib/api/types.ts`, `lib/format.ts`, `i18n/es.ts` |
| 3 | `test/fixtures.ts`, `features/billing/{limits.ts,PlanLimitNotice.tsx}`, `features/pharmacies/{api.ts,PharmaciesTable.tsx}`, `app/(app)/(main)/farmacias/page.tsx` | `lib/api/types.ts`, `lib/auth/session.ts`, `features/navigation/nav.ts`, `i18n/es.ts` |
| 4 | `lib/forms/fields.ts`, `lib/routeParams.ts`, `features/pharmacies/{schemas.ts,sections.ts,PharmacyForm.tsx,PharmacySummary.tsx,PharmacyDetail.tsx,PharmacyEditView.tsx}`, páginas `farmacias/nueva`, `farmacias/[id]`, `farmacias/[id]/editar` | `i18n/es.ts` |
| 5 | `lib/auth/roles.ts`, `features/roles/api.ts`, `features/users/{api.ts,format.ts,inactive.ts,schemas.ts,UsersTable.tsx,UserForm.tsx,ReactivateDialog.tsx}`, páginas `usuarios`, `usuarios/nuevo` | `lib/api/{errors.ts,types.ts}`, `test/fixtures.ts`, `nav.ts`, `i18n/es.ts` |
| 6 | `features/users/{UserDetail.tsx,UserEditView.tsx}`, páginas `usuarios/[id]`, `usuarios/[id]/editar` | `features/pharmacies/PharmacyDetail.tsx` |
| 7 | `features/roles/{matrix.ts,schemas.ts,PermissionMatrix.tsx,RolesTable.tsx,RoleForm.tsx,RoleEditor.tsx}`, páginas `roles`, `roles/nuevo`, `roles/[id]` | `features/roles/api.ts`, `lib/api/types.ts`, `nav.ts`, `i18n/es.ts` |
| 8 | `features/profile/{api.ts,schemas.ts,AvatarCard.tsx,ProfileForm.tsx,PasswordChangeForm.tsx,ProfileView.tsx}`, página `perfil` | `features/auth/schemas.ts`, `components/layout/UserMenu.tsx`, `lib/api/types.ts`, `i18n/es.ts` |
| 9 | `lib/api/retry.ts` | `lib/api/{errors.ts,client.test.ts}`, `app/providers.tsx`, esquemas de `auth`, `platform/tenants` y `signup`, `TenantForm.tsx` |
| 10 | — | `CLAUDE.md`, `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md` |

(Todas las rutas de código son relativas a `web/src/`.)

---

### Tarea 1: `useServerList` y `DataTable`, con la migración de los listados de plataforma

**Archivos:**
- Crear:
  - `web/src/lib/api/list.ts`
  - `web/src/components/data/useServerList.ts`, `web/src/components/data/DataTable.tsx`
  - `web/src/components/data/FilterSelect.tsx`, `web/src/components/data/LinkCell.tsx`
  - `web/src/components/feedback/LoadError.tsx`
- Modificar:
  - `web/src/features/platform/tenants/api.ts`, `web/src/features/platform/tenants/TenantsTable.tsx`
  - `web/src/features/platform/demo-requests/api.ts`, `web/src/features/platform/demo-requests/DemoRequestsTable.tsx`
- Test:
  - `web/src/lib/api/list.test.ts`, `web/src/components/data/useServerList.test.ts`, `web/src/components/data/DataTable.test.tsx`
  - `web/src/features/platform/tenants/TenantsTable.test.tsx`, `web/src/features/platform/tenants/api.test.tsx` (adaptar)

**Interfaces:**
- Consume: `toSortParam(model)`, `DEFAULT_SORT_MODEL` (`lib/api/sort.ts`), `Paginated<T>`, `toApiError`.
- Produce:
  - `type ListFilters = Record<string, string>`, `type NoFilters = Record<string, never>`.
  - `type ListParams<F extends ListFilters = NoFilters> = { page: number; perPage: number; search: string; sort: string | undefined; filters: F }` (página en base 1; `search` ya con debounce y recortado; las claves de `filters` son los nombres de filtro de la API).
  - `toListQuery(params: ListParams<F>): Record<string, string | number | undefined>` → `{page, per_page, search, sort, 'filter[clave]'}`, sin los vacíos.
  - `SEARCH_DEBOUNCE_MS = 300`, `PAGE_SIZE_OPTIONS = [10, 25, 50, 100]`.
  - `useServerList<F>(options?: { filters?: F; sort?: GridSortModel; pageSize?: number; debounceMs?: number }): ServerList<F>`, con `ServerList<F> = { params; search; setSearch(value); filters; setFilter(key, value); pagination; setPagination(model); sortModel; setSortModel(model) }`.
  - `type ListQueryResult<R> = { data: Paginated<R> | undefined; isFetching: boolean; error: unknown; refetch: () => unknown }` (lo cumple cualquier `useQuery` de listado).
  - `<DataTable label list query columns searchable? toolbar? onRowClick? />`.
  - `<FilterSelect label value options onChange allLabel? />` con `options: readonly {value, label}[]`.
  - `<LinkCell href>{children}</LinkCell>`: enlace de MUI con `next/link` que no propaga el clic a la fila.
  - `<LoadError error onRetry />`: `Alert` de error con «Reintentar».
  - `TenantListParams = ListParams<TenantFilters>` con `TenantFilters = { status: TenantStatus | ''; billing_status: BillingStatus | '' }`.
  - `DemoRequestListParams = ListParams<DemoRequestFilters>` con `DemoRequestFilters = { status: DemoRequestStatus | '' }`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/lib/api/list.test.ts`:

```ts
import { toListQuery } from './list'

describe('toListQuery', () => {
  it('traduce los parámetros al formato de la API y omite los vacíos', () => {
    expect(
      toListQuery({
        page: 2,
        perPage: 25,
        search: '',
        sort: '-created_at',
        filters: { status: 'active', billing_status: '' },
      })
    ).toEqual({
      page: 2,
      per_page: 25,
      search: undefined,
      sort: '-created_at',
      'filter[status]': 'active',
      'filter[billing_status]': undefined,
    })
  })

  it('envía la búsqueda cuando la hay', () => {
    expect(toListQuery({ page: 1, perPage: 10, search: 'ana', sort: undefined, filters: {} })).toEqual({
      page: 1,
      per_page: 10,
      search: 'ana',
      sort: undefined,
    })
  })
})
```

`web/src/components/data/useServerList.test.ts`:

```ts
import { act, renderHook } from '@testing-library/react'

import { SEARCH_DEBOUNCE_MS, useServerList } from './useServerList'

describe('useServerList', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  it('empieza en la página 1, con 25 por página y por fecha de alta descendente', () => {
    const { result } = renderHook(() => useServerList({ filters: { status: '' } }))

    expect(result.current.params).toEqual({
      page: 1,
      perPage: 25,
      search: '',
      sort: '-created_at',
      filters: { status: '' },
    })
  })

  it('aplica la búsqueda recortada tras el debounce y vuelve a la primera página', () => {
    const { result } = renderHook(() => useServerList())

    act(() => result.current.setPagination({ page: 3, pageSize: 25 }))
    act(() => result.current.setSearch('  ana '))

    expect(result.current.search).toBe('  ana ')
    expect(result.current.params).toMatchObject({ search: '', page: 4 })

    act(() => vi.advanceTimersByTime(SEARCH_DEBOUNCE_MS - 1))
    expect(result.current.params.search).toBe('')

    act(() => vi.advanceTimersByTime(1))
    expect(result.current.params).toMatchObject({ search: 'ana', page: 1 })
  })

  it('si se teclea seguido solo aplica el último término', () => {
    const { result } = renderHook(() => useServerList())

    act(() => result.current.setSearch('a'))
    act(() => vi.advanceTimersByTime(100))
    act(() => result.current.setSearch('an'))
    act(() => vi.advanceTimersByTime(SEARCH_DEBOUNCE_MS))

    expect(result.current.params.search).toBe('an')
  })

  it('cambiar un filtro o la ordenación vuelve a la primera página', () => {
    const { result } = renderHook(() => useServerList({ filters: { status: '' } }))

    act(() => result.current.setPagination({ page: 2, pageSize: 25 }))
    act(() => result.current.setFilter('status', 'active'))
    expect(result.current.params).toMatchObject({ page: 1, filters: { status: 'active' } })

    act(() => result.current.setPagination({ page: 2, pageSize: 25 }))
    act(() => result.current.setSortModel([{ field: 'name', sort: 'asc' }]))
    expect(result.current.params).toMatchObject({ page: 1, sort: 'name' })
  })

  it('no deja temporizadores pendientes al desmontar', () => {
    const { result, unmount } = renderHook(() => useServerList())

    act(() => result.current.setSearch('ana'))
    unmount()

    expect(vi.getTimerCount()).toBe(0)
  })
})
```

`web/src/components/data/DataTable.test.tsx`:

```tsx
import type { GridColDef } from '@mui/x-data-grid'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { ListParams } from '@/lib/api/list'

import { DataTable, type ListQueryResult } from './DataTable'
import { FilterSelect } from './FilterSelect'
import { LinkCell } from './LinkCell'
import { useServerList } from './useServerList'

type Row = { id: number; name: string; created_at: string }
type Filters = { status: '' | 'active' }

const columns: GridColDef<Row>[] = [
  {
    field: 'name',
    headerName: 'Nombre',
    flex: 1,
    renderCell: ({ row }) => <LinkCell href={`/cosas/${row.id}`}>{row.name}</LinkCell>,
  },
  { field: 'created_at', headerName: 'Alta', width: 140 },
  { field: 'extra', headerName: 'Extra', sortable: false },
]

const seen: ListParams<Filters>[] = []
const onRowClick = vi.fn()
const last = () => seen.at(-1) as ListParams<Filters>

function Harness({ query }: { query: ListQueryResult<Row> }) {
  const list = useServerList<Filters>({ filters: { status: '' } })
  seen.push(list.params)

  return (
    <DataTable
      label="Cosas"
      list={list}
      query={query}
      columns={columns}
      onRowClick={onRowClick}
      toolbar={
        <FilterSelect
          label="Estado"
          value={list.filters.status}
          options={[{ value: 'active', label: 'Activo' }]}
          onChange={value => list.setFilter('status', value)}
        />
      }
    />
  )
}

const ok: ListQueryResult<Row> = {
  data: {
    data: [{ id: 1, name: 'Uno', created_at: '2026-10-01' }],
    meta: { current_page: 1, per_page: 25, total: 60, last_page: 3 },
  },
  isFetching: false,
  error: null,
  refetch: vi.fn(),
}

describe('DataTable', () => {
  beforeEach(() => {
    seen.length = 0
    onRowClick.mockReset()
  })

  it('muestra el error con un botón para reintentar', async () => {
    const refetch = vi.fn()
    render(<Harness query={{ ...ok, data: undefined, error: new ApiError(500, 'SERVER_ERROR', 'Fallo'), refetch }} />)

    expect(screen.getByText('Fallo')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.retry }))
    expect(refetch).toHaveBeenCalledTimes(1)
  })

  it('ordena en el servidor alternando ascendente y descendente, nunca sin orden', async () => {
    render(<Harness query={ok} />)
    const header = () => within(screen.getByRole('columnheader', { name: 'Alta' })).getByText('Alta')

    expect(last().sort).toBe('-created_at')
    await userEvent.click(header())
    expect(last().sort).toBe('created_at')
    await userEvent.click(header())
    expect(last().sort).toBe('-created_at')
    await userEvent.click(header())
    expect(last().sort).toBe('created_at')
  })

  it('filtrar vuelve a la primera página', async () => {
    render(<Harness query={ok} />)

    await userEvent.click(screen.getByRole('button', { name: /next page/i }))
    expect(last().page).toBe(2)

    await userEvent.click(screen.getByRole('combobox', { name: /^Estado/ }))
    await userEvent.click(screen.getByRole('option', { name: 'Activo' }))

    expect(last()).toMatchObject({ page: 1, filters: { status: 'active' } })
  })

  it('busca con debounce desde la caja de búsqueda', async () => {
    render(<Harness query={ok} />)

    await userEvent.type(screen.getByRole('searchbox', { name: es.common.search }), 'uno')

    expect(last().search).toBe('')
    await waitFor(() => expect(last().search).toBe('uno'))
  })

  it('la fila tiene un enlace para el teclado y el clic de ratón abre la fila', async () => {
    render(<Harness query={ok} />)

    expect(screen.getByRole('link', { name: 'Uno' })).toHaveAttribute('href', '/cosas/1')
    await userEvent.click(screen.getByText('2026-10-01'))
    expect(onRowClick).toHaveBeenCalledWith(expect.objectContaining({ id: 1 }))
  })
})
```

En `web/src/features/platform/tenants/TenantsTable.test.tsx`, añadir dentro del `describe`:

```tsx
  it('filtra por estado de cobro en el servidor y vuelve a la página 1', async () => {
    render(<TenantsTable />)

    await userEvent.click(screen.getByRole('combobox', { name: new RegExp(`^${es.platform.tenants.billingStatus}`) }))
    await userEvent.click(screen.getByRole('option', { name: es.billing.status.past_due }))

    expect(lastParams()).toMatchObject({ page: 1, filters: { status: '', billing_status: 'past_due' } })
  })
```

En `web/src/features/platform/tenants/api.test.tsx`, sustituir la construcción de `listKey` por:

```ts
    const listKey = tenantKeys.list({
      page: 1,
      perPage: 25,
      search: '',
      sort: undefined,
      filters: { status: '', billing_status: '' },
    })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/lib/api/list.test.ts src/components/data src/features/platform`
Resultado esperado: FAIL con `Failed to resolve import "./list"` y `Failed to resolve import "./useServerList"`; la prueba nueva de `TenantsTable` falla porque los parámetros no tienen `filters`.

- [ ] **Paso 3: Implementar**

`web/src/lib/api/list.ts`:

```ts
export type ListFilters = Record<string, string>
export type NoFilters = Record<string, never>

/**
 * Parámetros de un listado de la API. `page` empieza en 1, `search` llega ya con debounce y recortado,
 * `sort` es `campo` o `-campo` y las claves de `filters` son los nombres de filtro de la API (`filter[clave]`).
 */
export type ListParams<F extends ListFilters = NoFilters> = {
  page: number
  perPage: number
  search: string
  sort: string | undefined
  filters: F
}

export type ListQuery = Record<string, string | number | undefined>

export function toListQuery<F extends ListFilters>(params: ListParams<F>): ListQuery {
  const query: ListQuery = {
    page: params.page,
    per_page: params.perPage,
    search: params.search || undefined,
    sort: params.sort,
  }

  for (const [key, value] of Object.entries(params.filters)) {
    query[`filter[${key}]`] = value === '' ? undefined : value
  }

  return query
}
```

`web/src/components/data/useServerList.ts`:

```ts
'use client'

import type { GridPaginationModel, GridSortModel } from '@mui/x-data-grid'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'

import type { ListFilters, ListParams, NoFilters } from '@/lib/api/list'
import { DEFAULT_SORT_MODEL, toSortParam } from '@/lib/api/sort'

export const SEARCH_DEBOUNCE_MS = 300
export const PAGE_SIZE_OPTIONS = [10, 25, 50, 100]

export type ServerListOptions<F extends ListFilters> = {
  filters?: F
  sort?: GridSortModel
  pageSize?: number
  debounceMs?: number
}

export type ServerList<F extends ListFilters = NoFilters> = {
  params: ListParams<F>
  search: string
  setSearch: (value: string) => void
  filters: F
  setFilter: <K extends keyof F>(key: K, value: F[K]) => void
  pagination: GridPaginationModel
  setPagination: (model: GridPaginationModel) => void
  sortModel: GridSortModel
  setSortModel: (model: GridSortModel) => void
}

const firstPage = (model: GridPaginationModel): GridPaginationModel => (model.page === 0 ? model : { ...model, page: 0 })

/**
 * Estado de un listado con paginación y ordenación en servidor. La búsqueda se aplica tras un debounce real
 * (no `useDeferredValue`) y, como los filtros y la ordenación, vuelve a la primera página.
 */
export function useServerList<F extends ListFilters = NoFilters>(options: ServerListOptions<F> = {}): ServerList<F> {
  const debounceMs = options.debounceMs ?? SEARCH_DEBOUNCE_MS
  const [pagination, setPagination] = useState<GridPaginationModel>({ page: 0, pageSize: options.pageSize ?? 25 })
  const [search, setSearchInput] = useState('')
  const [appliedSearch, setAppliedSearch] = useState('')
  const [filters, setFilters] = useState<F>(() => options.filters ?? ({} as F))
  const [sortModel, setSortState] = useState<GridSortModel>(options.sort ?? DEFAULT_SORT_MODEL)
  const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)

  useEffect(() => {
    const pending = timer

    return () => clearTimeout(pending.current)
  }, [])

  const setSearch = useCallback(
    (value: string) => {
      setSearchInput(value)
      clearTimeout(timer.current)
      timer.current = setTimeout(() => {
        setAppliedSearch(value.trim())
        setPagination(firstPage)
      }, debounceMs)
    },
    [debounceMs]
  )

  const setFilter = useCallback(<K extends keyof F>(key: K, value: F[K]) => {
    setFilters(current => ({ ...current, [key]: value }))
    setPagination(firstPage)
  }, [])

  const setSortModel = useCallback((model: GridSortModel) => {
    setSortState(model)
    setPagination(firstPage)
  }, [])

  const params = useMemo<ListParams<F>>(
    () => ({
      page: pagination.page + 1,
      perPage: pagination.pageSize,
      search: appliedSearch,
      sort: toSortParam(sortModel),
      filters,
    }),
    [pagination, appliedSearch, sortModel, filters]
  )

  return { params, search, setSearch, filters, setFilter, pagination, setPagination, sortModel, setSortModel }
}
```

`web/src/components/feedback/LoadError.tsx`:

```tsx
'use client'

import { Alert, Button } from '@mui/material'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'

export function LoadError({ error, onRetry }: { error: unknown; onRetry: () => unknown }) {
  return (
    <Alert
      severity="error"
      action={
        <Button color="inherit" size="small" onClick={() => void onRetry()}>
          {es.common.retry}
        </Button>
      }
    >
      {toApiError(error).message}
    </Alert>
  )
}
```

`web/src/components/data/LinkCell.tsx`:

```tsx
'use client'

import { Link as MuiLink } from '@mui/material'
import NextLink from 'next/link'
import type { ReactNode } from 'react'

/** Enlace a la ficha dentro de una celda: se alcanza con el teclado y no dispara además el clic de la fila. */
export function LinkCell({ href, children }: { href: string; children: ReactNode }) {
  return (
    <MuiLink component={NextLink} href={href} onClick={event => event.stopPropagation()}>
      {children}
    </MuiLink>
  )
}
```

`web/src/components/data/FilterSelect.tsx`:

```tsx
'use client'

import { MenuItem, TextField } from '@mui/material'

import { es } from '@/i18n/es'

export type FilterOption<V extends string> = { value: V; label: string }

type Props<V extends string> = {
  label: string
  value: V | ''
  options: readonly FilterOption<V>[]
  onChange: (value: V | '') => void
  allLabel?: string
}

export function FilterSelect<V extends string>({ label, value, options, onChange, allLabel = es.common.all }: Props<V>) {
  return (
    <TextField
      select
      label={label}
      value={value}
      onChange={event => onChange(event.target.value as V | '')}
      sx={{ maxWidth: 220 }}
    >
      <MenuItem value="">{allLabel}</MenuItem>
      {options.map(option => (
        <MenuItem key={option.value} value={option.value}>
          {option.label}
        </MenuItem>
      ))}
    </TextField>
  )
}
```

`web/src/components/data/DataTable.tsx`:

```tsx
'use client'

import { Box, Card, Stack, TextField } from '@mui/material'
import { DataGrid, type GridColDef, type GridValidRowModel } from '@mui/x-data-grid'
import type { ReactNode } from 'react'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import type { ListFilters } from '@/lib/api/list'
import type { Paginated } from '@/lib/api/types'

import { PAGE_SIZE_OPTIONS, type ServerList } from './useServerList'

export type ListQueryResult<R> = {
  data: Paginated<R> | undefined
  isFetching: boolean
  error: unknown
  refetch: () => unknown
}

type Props<R extends GridValidRowModel, F extends ListFilters> = {
  /** Nombre accesible de la tabla. */
  label: string
  list: ServerList<F>
  query: ListQueryResult<R>
  columns: GridColDef<R>[]
  searchable?: boolean
  /** Filtros (normalmente `FilterSelect`) que se pintan junto al buscador. */
  toolbar?: ReactNode
  onRowClick?: (row: R) => void
}

export function DataTable<R extends GridValidRowModel, F extends ListFilters>({
  label,
  list,
  query,
  columns,
  searchable = true,
  toolbar,
  onRowClick,
}: Props<R, F>) {
  const { data, isFetching, error, refetch } = query

  return (
    <Card sx={{ p: 2 }}>
      {(searchable || toolbar) && (
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} mb={2}>
          {searchable && (
            <TextField
              type="search"
              label={es.common.search}
              value={list.search}
              onChange={event => list.setSearch(event.target.value)}
              sx={{ maxWidth: 360 }}
            />
          )}
          {toolbar}
        </Stack>
      )}
      {error ? (
        <Box mb={2}>
          <LoadError error={error} onRetry={refetch} />
        </Box>
      ) : null}
      <DataGrid<R>
        aria-label={label}
        autoHeight
        rows={data?.data ?? []}
        columns={columns}
        loading={isFetching}
        rowCount={data?.meta.total ?? 0}
        paginationMode="server"
        paginationModel={list.pagination}
        onPaginationModelChange={list.setPagination}
        sortingMode="server"
        sortingOrder={['asc', 'desc']}
        sortModel={list.sortModel}
        onSortModelChange={list.setSortModel}
        pageSizeOptions={PAGE_SIZE_OPTIONS}
        disableColumnFilter
        disableRowSelectionOnClick
        onRowClick={onRowClick ? ({ row }) => onRowClick(row) : undefined}
        sx={{ border: 0, '& .MuiDataGrid-row': { cursor: onRowClick ? 'pointer' : 'default' } }}
      />
    </Card>
  )
}
```

En `web/src/features/platform/tenants/api.ts`:
- sustituir el tipo `TenantListParams` por:

```ts
export type TenantFilters = { status: TenantStatus | ''; billing_status: BillingStatus | '' }
export type TenantListParams = ListParams<TenantFilters>
```

- añadir `import { toListQuery, type ListParams } from '@/lib/api/list'`;
- en `useTenants`, sustituir el objeto `params` de `api.get` por `{ params: toListQuery(params) }`.

`web/src/features/platform/tenants/TenantsTable.tsx` (completo):

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'
import type { BillingStatus, Tenant, TenantStatus } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { useTenants, type TenantFilters } from './api'
import { BILLING_STATUS_COLOR, TENANT_STATUS_COLOR } from './status'

const t = es.platform.tenants

const STATUS_OPTIONS = (Object.keys(t.status) as TenantStatus[]).map(value => ({ value, label: t.status[value] }))
const BILLING_OPTIONS = (Object.keys(es.billing.status) as BillingStatus[]).map(value => ({
  value,
  label: es.billing.status[value],
}))

const columns: GridColDef<Tenant>[] = [
  {
    field: 'name',
    headerName: t.name,
    flex: 1.5,
    minWidth: 180,
    renderCell: ({ row }) => <LinkCell href={`/platform/tenants/${row.id}`}>{row.name}</LinkCell>,
  },
  { field: 'cif', headerName: t.cif, width: 120, sortable: false },
  { field: 'contact_email', headerName: t.contactEmail, flex: 1, minWidth: 180, sortable: false },
  {
    field: 'status',
    headerName: es.common.status,
    width: 130,
    renderCell: ({ row }) => <StatusChip label={t.status[row.status]} color={TENANT_STATUS_COLOR[row.status]} />,
  },
  {
    field: 'billing_status',
    headerName: t.billingStatus,
    width: 150,
    sortable: false,
    renderCell: ({ row }) => (
      <StatusChip label={es.billing.status[row.billing_status]} color={BILLING_STATUS_COLOR[row.billing_status]} />
    ),
  },
  {
    field: 'trial_ends_at',
    headerName: t.trialEnds,
    width: 140,
    valueFormatter: (value: string | null) => (value ? formatDate(value) : ''),
  },
  { field: 'pharmacies_count', headerName: t.pharmacies, width: 100, type: 'number', sortable: false },
  { field: 'users_count', headerName: t.users, width: 100, type: 'number', sortable: false },
  {
    field: 'created_at',
    headerName: es.common.createdAt,
    width: 130,
    valueFormatter: (value: string) => formatDate(value),
  },
]

export function TenantsTable() {
  const router = useRouter()
  const list = useServerList<TenantFilters>({ filters: { status: '', billing_status: '' } })
  const query = useTenants(list.params)

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        <Button component={Link} href="/platform/tenants/new" variant="contained" startIcon={<AddOutlined />}>
          {t.new}
        </Button>
      </Stack>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        onRowClick={row => router.push(`/platform/tenants/${row.id}`)}
        toolbar={
          <>
            <FilterSelect
              label={es.common.status}
              value={list.filters.status}
              options={STATUS_OPTIONS}
              onChange={value => list.setFilter('status', value)}
            />
            <FilterSelect
              label={t.billingStatus}
              value={list.filters.billing_status}
              options={BILLING_OPTIONS}
              onChange={value => list.setFilter('billing_status', value)}
            />
          </>
        }
      />
    </Stack>
  )
}
```

En `web/src/features/platform/demo-requests/api.ts`:
- sustituir `DemoRequestListParams` por:

```ts
export type DemoRequestFilters = { status: DemoRequestStatus | '' }
export type DemoRequestListParams = ListParams<DemoRequestFilters>
```

- añadir `import { toListQuery, type ListParams } from '@/lib/api/list'`;
- en `useDemoRequests`, usar `{ params: toListQuery(params) }`.

`web/src/features/platform/demo-requests/DemoRequestsTable.tsx` (completo; `STATUS_COLOR` y `buildColumns` no cambian):

```tsx
'use client'

import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import { useMemo, useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { StatusChip, type ChipColor } from '@/components/data/StatusChip'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'
import type { DemoRequest, DemoRequestStatus } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { useDemoRequests, type DemoRequestFilters } from './api'
import { DemoRequestDrawer } from './DemoRequestDrawer'

const t = es.platform.demoRequests

const STATUS_OPTIONS = (Object.keys(t.status) as DemoRequestStatus[]).map(value => ({ value, label: t.status[value] }))

const STATUS_COLOR: Record<DemoRequestStatus, ChipColor> = {
  new: 'info',
  contacted: 'warning',
  converted: 'success',
  discarded: 'default',
}

function buildColumns(onView: (demo: DemoRequest) => void): GridColDef<DemoRequest>[] {
  return [
    {
      field: 'created_at',
      headerName: es.common.createdAt,
      width: 160,
      valueFormatter: (value: string) => formatDateTime(value),
    },
    { field: 'pharmacy_name', headerName: t.pharmacyName, flex: 1, minWidth: 160 },
    { field: 'contact_name', headerName: t.contactName, flex: 1, minWidth: 140, sortable: false },
    { field: 'email', headerName: t.email, flex: 1, minWidth: 180, sortable: false },
    { field: 'phone', headerName: t.phone, width: 130, sortable: false },
    { field: 'province', headerName: t.province, width: 130, sortable: false },
    {
      field: 'status',
      headerName: es.common.status,
      width: 130,
      renderCell: ({ row }) => <StatusChip label={t.status[row.status]} color={STATUS_COLOR[row.status]} />,
    },
    {
      field: 'actions',
      headerName: es.common.actions,
      width: 100,
      sortable: false,
      disableColumnMenu: true,
      renderCell: ({ row }) => (
        <Button
          size="small"
          aria-label={t.viewAria(row.pharmacy_name)}
          onClick={e => {
            e.stopPropagation()
            onView(row)
          }}
        >
          {t.view}
        </Button>
      ),
    },
  ]
}

export function DemoRequestsTable() {
  const [selected, setSelected] = useState<DemoRequest | null>(null)
  const columns = useMemo(() => buildColumns(setSelected), [])
  const list = useServerList<DemoRequestFilters>({ filters: { status: '' } })
  const query = useDemoRequests(list.params)

  return (
    <Stack spacing={2}>
      <Typography variant="h1">{t.title}</Typography>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        onRowClick={setSelected}
        toolbar={
          <FilterSelect
            label={es.common.status}
            value={list.filters.status}
            options={STATUS_OPTIONS}
            onChange={value => list.setFilter('status', value)}
          />
        }
      />
      {selected && <DemoRequestDrawer key={selected.id} demo={selected} onClose={() => setSelected(null)} />}
    </Stack>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde, incluidas las pruebas existentes de `TenantsTable` y `DemoRequestsTable` (siguen leyendo `sort` y `page`, que no cambian de sitio).

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): DataTable y useServerList compartidos; listados de plataforma migrados

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 2: `FileList` reutilizable

**Archivos:**
- Crear:
  - `web/src/features/files/api.ts`, `web/src/features/files/rules.ts`, `web/src/features/files/openUrl.ts`
  - `web/src/features/files/FileList.tsx`
- Modificar: `web/src/lib/api/types.ts` (`StoredFile`), `web/src/lib/format.ts` (`formatBytes`), `web/src/i18n/es.ts` (`common.delete`, `files`)
- Test: `web/src/features/files/FileList.test.tsx`, `web/src/features/files/rules.test.ts`, `web/src/lib/format.test.ts`

**Interfaces:**
- Consume: `useApi()`, `toApiError`, `ConfirmDialog`, `LoadError` (tarea 1), `formatDateTime`.
- Produce:
  - Tipo `StoredFile = { id: number; category: 'document' | 'avatar'; original_name: string; mime: string; size: number; uploaded_by: { id: number; name: string } | null; created_at: string }`.
  - `formatBytes(bytes: number): string` (`'500 B'`, `'1,5 KB'`, `'10 MB'`).
  - `MAX_FILE_BYTES = 10 * 1024 * 1024`, `ACCEPTED_EXTENSIONS`, `ACCEPT_ATTRIBUTE`, `checkFile(file: {name, size}): 'type' | 'size' | null`.
  - `openUrl(url: string): void` (abre en una pestaña nueva con `noopener`).
  - `fileKeys = { all: ['files'], list: (endpoint) => ['files', endpoint] }`; `useFiles(endpoint)`, `useUploadFile(endpoint)` (`mutateAsync(file: File)`), `useDeleteFile(endpoint)` (`mutateAsync(id: number)`), `useFileUrl()` (`mutateAsync(id) → url`).
  - `<FileList endpoint canUpload canDelete title? />`: `endpoint` es la ruta de la colección (`/pharmacies/5/files`, `/users/7/files`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

Añadir a `web/src/lib/format.test.ts`:

```ts
import { formatBytes } from './format'

describe('formatBytes', () => {
  it('muestra bytes, KB y MB con coma decimal', () => {
    expect(formatBytes(500)).toBe('500 B')
    expect(formatBytes(1536)).toBe('1,5 KB')
    expect(formatBytes(10 * 1024 * 1024)).toBe('10 MB')
  })
})
```

(Si el archivo ya importa de `./format`, añadir `formatBytes` a ese import en lugar de repetirlo.)

`web/src/features/files/rules.test.ts`:

```ts
import { checkFile, MAX_FILE_BYTES } from './rules'

describe('checkFile', () => {
  it('acepta los tipos permitidos sin importar mayúsculas', () => {
    expect(checkFile({ name: 'receta.PDF', size: 10 })).toBeNull()
    expect(checkFile({ name: 'foto.webp', size: 10 })).toBeNull()
    expect(checkFile({ name: 'hoja.ods', size: 10 })).toBeNull()
  })

  it('rechaza otros tipos y los archivos sin extensión', () => {
    expect(checkFile({ name: 'virus.exe', size: 10 })).toBe('type')
    expect(checkFile({ name: 'LEEME', size: 10 })).toBe('type')
  })

  it('rechaza los que superan 10 MB', () => {
    expect(checkFile({ name: 'grande.pdf', size: MAX_FILE_BYTES })).toBeNull()
    expect(checkFile({ name: 'grande.pdf', size: MAX_FILE_BYTES + 1 })).toBe('size')
  })
})
```

`web/src/features/files/FileList.test.tsx`:

```tsx
import { fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { StoredFile } from '@/lib/api/types'

import { FileList } from './FileList'
import { MAX_FILE_BYTES } from './rules'

const filesState = vi.fn()
const upload = vi.fn()
const remove = vi.fn()
const getUrl = vi.fn()
const openUrl = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./openUrl', () => ({ openUrl: (url: string) => openUrl(url) }))
vi.mock('./api', () => ({
  useFiles: () => filesState(),
  useUploadFile: () => ({ mutateAsync: upload, isPending: false }),
  useDeleteFile: () => ({ mutateAsync: remove, isPending: false }),
  useFileUrl: () => ({ mutateAsync: getUrl, isPending: false }),
}))

const t = es.files

const stored: StoredFile = {
  id: 4,
  category: 'document',
  original_name: 'contrato.pdf',
  mime: 'application/pdf',
  size: 1536,
  uploaded_by: { id: 1, name: 'Ana López' },
  created_at: '2026-10-08T10:00:00Z',
}

const pdf = (name = 'receta.pdf') => new File(['%PDF'], name, { type: 'application/pdf' })

describe('FileList', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    filesState.mockReturnValue({ isPending: false, isError: false, error: null, data: [stored], refetch: vi.fn() })
  })

  it('lista nombre, tamaño, fecha y quién lo subió', () => {
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    expect(screen.getByText('contrato.pdf')).toBeInTheDocument()
    expect(screen.getByText(/1,5 KB/)).toHaveTextContent('Ana López')
  })

  it('descarga pidiendo la URL firmada y abriéndola', async () => {
    getUrl.mockResolvedValue('https://files.test/firmada')
    render(<FileList endpoint="/pharmacies/5/files" canUpload={false} canDelete={false} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadAria('contrato.pdf') }))

    expect(getUrl).toHaveBeenCalledWith(4)
    expect(openUrl).toHaveBeenCalledWith('https://files.test/firmada')
  })

  it('sube el archivo elegido y avisa del éxito', async () => {
    upload.mockResolvedValue({ ...stored, id: 5, original_name: 'receta.pdf' })
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    const file = pdf()
    await userEvent.upload(screen.getByLabelText(t.choose), file)

    expect(upload).toHaveBeenCalledWith(file)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.uploaded('receta.pdf'), { variant: 'success' })
  })

  it('al soltar varios archivos rechaza en el navegador los no permitidos y sube los válidos', () => {
    upload.mockResolvedValue(stored)
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    const big = pdf('grande.pdf')
    Object.defineProperty(big, 'size', { value: MAX_FILE_BYTES + 1 })
    const exe = new File(['x'], 'virus.exe')
    const ok = pdf('bueno.pdf')

    fireEvent.drop(screen.getByRole('region', { name: t.dropZone }), { dataTransfer: { files: [exe, big, ok] } })

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.invalidType('virus.exe'), { variant: 'error' })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.tooLarge('grande.pdf'), { variant: 'error' })
    expect(upload).toHaveBeenCalledTimes(1)
    expect(upload).toHaveBeenCalledWith(ok)
  })

  it('muestra el error de la API al subir (tipo real no permitido)', async () => {
    upload.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { file: ['El tipo de archivo no está permitido.'] }))
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    await userEvent.upload(screen.getByLabelText(t.choose), pdf())

    expect(enqueueSnackbar).toHaveBeenCalledWith('El tipo de archivo no está permitido.', { variant: 'error' })
  })

  it('borra tras confirmar', async () => {
    remove.mockResolvedValue(undefined)
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('contrato.pdf') }))
    const dialog = screen.getByRole('dialog')
    expect(dialog).toHaveTextContent(t.deleteConfirm('contrato.pdf'))
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    expect(remove).toHaveBeenCalledWith(4)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted, { variant: 'success' })
  })

  it('sin permisos solo deja descargar', () => {
    render(<FileList endpoint="/pharmacies/5/files" canUpload={false} canDelete={false} />)

    expect(screen.queryByLabelText(t.choose)).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.deleteAria('contrato.pdf') })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.downloadAria('contrato.pdf') })).toBeInTheDocument()
  })

  it('si falla el listado ofrece reintentar', () => {
    filesState.mockReturnValue({
      isPending: false,
      isError: true,
      error: new ApiError(500, 'SERVER_ERROR', 'Fallo'),
      data: undefined,
      refetch: vi.fn(),
    })
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    expect(screen.getByText('Fallo')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/files src/lib/format.test.ts`
Resultado esperado: FAIL con `Failed to resolve import "./FileList"` y `formatBytes is not a function`.

- [ ] **Paso 3: Implementar**

En `web/src/lib/api/types.ts` añadir:

```ts
export type StoredFile = {
  id: number
  category: 'document' | 'avatar'
  original_name: string
  mime: string
  size: number
  uploaded_by: { id: number; name: string } | null
  created_at: string
}
```

En `web/src/lib/format.ts` añadir:

```ts
const bytesFormatter = new Intl.NumberFormat('es-ES', { maximumFractionDigits: 1 })

export function formatBytes(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${bytesFormatter.format(bytes / 1024)} KB`

  return `${bytesFormatter.format(bytes / (1024 * 1024))} MB`
}
```

En `web/src/i18n/es.ts`:
- en `common`, añadir `delete: 'Eliminar',`;
- tras `platform`, añadir:

```ts
  files: {
    title: 'Documentos',
    dropZone: 'Zona para subir documentos',
    dropHint: 'Arrastra aquí los archivos o',
    choose: 'Elegir archivo',
    rules: 'PDF, imágenes (JPG, PNG o WEBP), Word, Excel u OpenDocument. Máximo 10 MB por archivo.',
    uploading: 'Subiendo archivo',
    uploaded: (name: string) => `«${name}» subido.`,
    invalidType: (name: string) => `«${name}» no es de un tipo permitido.`,
    tooLarge: (name: string) => `«${name}» supera los 10 MB.`,
    empty: 'Todavía no hay documentos.',
    downloadAria: (name: string) => `Descargar ${name}`,
    deleteAria: (name: string) => `Eliminar ${name}`,
    deleteTitle: 'Eliminar documento',
    deleteConfirm: (name: string) => `Se eliminará «${name}» y no se podrá recuperar. ¿Continuar?`,
    deleted: 'Documento eliminado.',
    meta: (size: string, date: string, by: string) => `${size} · ${date} · Subido por ${by}`,
    unknownUploader: 'un usuario eliminado',
  },
```

`web/src/features/files/rules.ts`:

```ts
/** Igual que `config('gesfar.files.max_kb')` de la API (10240). La API vuelve a comprobarlo con el contenido real. */
export const MAX_FILE_BYTES = 10 * 1024 * 1024

export const ACCEPTED_EXTENSIONS = [
  '.pdf',
  '.jpg',
  '.jpeg',
  '.png',
  '.webp',
  '.doc',
  '.docx',
  '.xls',
  '.xlsx',
  '.odt',
  '.ods',
] as const

export const ACCEPT_ATTRIBUTE = ACCEPTED_EXTENSIONS.join(',')

export type FileProblem = 'type' | 'size' | null

export function checkFile(file: { name: string; size: number }, maxBytes: number = MAX_FILE_BYTES): FileProblem {
  const dot = file.name.lastIndexOf('.')
  const extension = dot >= 0 ? file.name.slice(dot).toLowerCase() : ''

  if (!(ACCEPTED_EXTENSIONS as readonly string[]).includes(extension)) return 'type'
  if (file.size > maxBytes) return 'size'

  return null
}
```

`web/src/features/files/openUrl.ts`:

```ts
/** Abre una URL (firmada, de un solo uso en el tiempo) en una pestaña nueva sin dar acceso a `window.opener`. */
export function openUrl(url: string): void {
  const link = document.createElement('a')
  link.href = url
  link.target = '_blank'
  link.rel = 'noopener noreferrer'
  document.body.appendChild(link)
  link.click()
  link.remove()
}
```

`web/src/features/files/api.ts`:

```ts
'use client'

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { StoredFile } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export const fileKeys = {
  all: ['files'] as const,
  list: (endpoint: string) => ['files', endpoint] as const,
}

export function useFiles(endpoint: string) {
  const api = useApi()

  return useQuery({
    queryKey: fileKeys.list(endpoint),
    queryFn: async () => (await api.get<{ data: StoredFile[] }>(endpoint)).data.data,
  })
}

export function useUploadFile(endpoint: string) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (file: File) => {
      const body = new FormData()
      body.append('file', file)

      // Un archivo de 10 MB con mala conexión tarda más que el timeout general de 20 s.
      return (await api.post<{ data: StoredFile }>(endpoint, body, { timeout: 120_000 })).data.data
    },
    onSettled: () => queryClient.invalidateQueries({ queryKey: fileKeys.list(endpoint) }),
  })
}

export function useDeleteFile(endpoint: string) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (id: number) => {
      await api.delete(`/files/${id}`)
    },
    onSuccess: () => queryClient.invalidateQueries({ queryKey: fileKeys.list(endpoint) }),
  })
}

export function useFileUrl() {
  const api = useApi()

  return useMutation({
    mutationFn: async (id: number) =>
      (await api.get<{ data: { url: string; expires_at: string } }>(`/files/${id}/url`)).data.data.url,
  })
}
```

`web/src/features/files/FileList.tsx`:

```tsx
'use client'

import CloudUploadOutlined from '@mui/icons-material/CloudUploadOutlined'
import DeleteOutline from '@mui/icons-material/DeleteOutline'
import DownloadOutlined from '@mui/icons-material/DownloadOutlined'
import InsertDriveFileOutlined from '@mui/icons-material/InsertDriveFileOutlined'
import {
  Box,
  Button,
  Card,
  CardContent,
  CircularProgress,
  IconButton,
  LinearProgress,
  List,
  ListItem,
  ListItemIcon,
  ListItemText,
  Stack,
  Typography,
} from '@mui/material'
import { useSnackbar } from 'notistack'
import { useState, type DragEvent } from 'react'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { StoredFile } from '@/lib/api/types'
import { formatBytes, formatDateTime } from '@/lib/format'

import { useDeleteFile, useFiles, useFileUrl, useUploadFile } from './api'
import { openUrl } from './openUrl'
import { ACCEPT_ATTRIBUTE, checkFile } from './rules'

const t = es.files

type Props = { endpoint: string; canUpload: boolean; canDelete: boolean; title?: string }

export function FileList({ endpoint, canUpload, canDelete, title = t.title }: Props) {
  const { enqueueSnackbar } = useSnackbar()
  const files = useFiles(endpoint)
  const upload = useUploadFile(endpoint)
  const remove = useDeleteFile(endpoint)
  const fileUrl = useFileUrl()
  const [dragging, setDragging] = useState(false)
  const [toDelete, setToDelete] = useState<StoredFile | null>(null)

  const uploadFiles = async (selected: File[]) => {
    for (const file of selected) {
      const problem = checkFile(file)

      if (problem) {
        enqueueSnackbar(problem === 'type' ? t.invalidType(file.name) : t.tooLarge(file.name), { variant: 'error' })
        continue
      }

      try {
        await upload.mutateAsync(file)
        enqueueSnackbar(t.uploaded(file.name), { variant: 'success' })
      } catch (error) {
        const apiError = toApiError(error)
        enqueueSnackbar(apiError.fieldErrors.file?.[0] ?? apiError.message, { variant: 'error' })
      }
    }
  }

  const onDrop = (event: DragEvent<HTMLElement>) => {
    event.preventDefault()
    setDragging(false)
    if (!upload.isPending) void uploadFiles(Array.from(event.dataTransfer.files))
  }

  const download = async (file: StoredFile) => {
    try {
      openUrl(await fileUrl.mutateAsync(file.id))
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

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

  return (
    <Card>
      <CardContent>
        <Stack spacing={2}>
          <Typography variant="h3">{title}</Typography>
          {canUpload && (
            <Box
              role="region"
              aria-label={t.dropZone}
              onDragOver={event => {
                event.preventDefault()
                setDragging(true)
              }}
              onDragLeave={() => setDragging(false)}
              onDrop={onDrop}
              sx={{
                border: 2,
                borderStyle: 'dashed',
                borderColor: dragging ? 'primary.main' : 'divider',
                bgcolor: dragging ? 'action.hover' : undefined,
                borderRadius: 2,
                p: 3,
                textAlign: 'center',
              }}
            >
              <Stack spacing={1} alignItems="center">
                <CloudUploadOutlined color="action" />
                <Typography color="text.secondary">{t.dropHint}</Typography>
                <Button component="label" variant="outlined" disabled={upload.isPending}>
                  {t.choose}
                  <input
                    hidden
                    type="file"
                    multiple
                    accept={ACCEPT_ATTRIBUTE}
                    onChange={event => {
                      const selected = Array.from(event.target.files ?? [])
                      event.target.value = ''
                      void uploadFiles(selected)
                    }}
                  />
                </Button>
                <Typography variant="body2" color="text.secondary">
                  {t.rules}
                </Typography>
              </Stack>
              {upload.isPending && <LinearProgress sx={{ mt: 2 }} aria-label={t.uploading} />}
            </Box>
          )}
          {files.isError ? (
            <LoadError error={files.error} onRetry={files.refetch} />
          ) : files.isPending ? (
            <CircularProgress size={24} />
          ) : files.data.length === 0 ? (
            <Typography color="text.secondary">{t.empty}</Typography>
          ) : (
            <List dense disablePadding>
              {files.data.map(file => (
                <ListItem
                  key={file.id}
                  divider
                  secondaryAction={
                    <Stack direction="row" spacing={0.5}>
                      <IconButton
                        aria-label={t.downloadAria(file.original_name)}
                        onClick={() => void download(file)}
                        disabled={fileUrl.isPending}
                      >
                        <DownloadOutlined />
                      </IconButton>
                      {canDelete && (
                        <IconButton aria-label={t.deleteAria(file.original_name)} onClick={() => setToDelete(file)}>
                          <DeleteOutline />
                        </IconButton>
                      )}
                    </Stack>
                  }
                >
                  <ListItemIcon>
                    <InsertDriveFileOutlined />
                  </ListItemIcon>
                  <ListItemText
                    primary={file.original_name}
                    secondary={t.meta(
                      formatBytes(file.size),
                      formatDateTime(file.created_at),
                      file.uploaded_by?.name ?? t.unknownUploader
                    )}
                  />
                </ListItem>
              ))}
            </List>
          )}
        </Stack>
      </CardContent>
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
    </Card>
  )
}
```

**Nota:** `fireEvent.drop` dispara `uploadFiles` sin esperar; la prueba de soltar varios archivos comprueba las llamadas síncronas (avisos de rechazo y la primera subida, que empieza antes del primer `await`). Si la prueba resulta inestable, envolver las comprobaciones de `upload` en `await waitFor(...)`.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test src/features/files src/lib/format.test.ts && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): FileList para subir, descargar y borrar documentos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 3: Farmacias (I): tipos, API, listado, menú y límite del plan

**Archivos:**
- Crear:
  - `web/src/test/fixtures.ts`
  - `web/src/features/billing/limits.ts`, `web/src/features/billing/PlanLimitNotice.tsx`
  - `web/src/features/pharmacies/api.ts`, `web/src/features/pharmacies/PharmaciesTable.tsx`
  - `web/src/app/(app)/(main)/farmacias/page.tsx`
- Modificar:
  - `web/src/lib/api/types.ts` (`Pharmacy`, `PharmacyPayload`)
  - `web/src/lib/auth/session.ts` (`requireTenantPermission`)
  - `web/src/features/navigation/nav.ts`
  - `web/src/i18n/es.ts` (`common`, `nav.pharmacies`, `plan`, `pharmacies`)
- Test:
  - `web/src/lib/auth/session.test.ts`, `web/src/features/billing/limits.test.ts`
  - `web/src/features/pharmacies/PharmaciesTable.test.tsx`, `web/src/features/navigation/nav.test.ts`

**Interfaces:**
- Consume: `useServerList`, `DataTable`, `LinkCell` (tarea 1); `usePermissions().can`; `hasAny`; `requireTenantSession`.
- Produce:
  - Tipos `Pharmacy` (todos los campos de §5.1 de fase 1, `pharmacy_systems: string[]`, `robot_space_area: number | null`, `users_count`, `created_at`, `updated_at`) y `PharmacyPayload` (lo que se envía: sin `id`, `users_count` ni fechas).
  - `requireTenantPermission(required: string | readonly string[]): Promise<AuthenticatedSession>`: sesión de cliente con el permiso o `notFound()`.
  - `pharmacyLimitReached(account: SessionData | undefined): boolean`.
  - `<PlanLimitNotice message />`: aviso con enlace «Ampliar plan» a `/suscripcion` (con `billing.manage`) o «Pide al titular…» (sin él).
  - `pharmacyKeys = { all, lists, list(params), detail(id) }`; `usePharmacies(params: ListParams)`, `usePharmacy(id)`, `useCreatePharmacy()` (`mutateAsync(payload) → Pharmacy`), `useUpdatePharmacy(id)`, `useDeletePharmacy(id)` (`mutateAsync()`).
  - `makeAccount(overrides?)`, `makePharmacy(overrides?)` en `@/test/fixtures` para las pruebas.
  - Textos: `es.common.{edit,yes,no}`, `es.nav.pharmacies`, `es.plan.{pharmaciesReached,goToSubscription,askOwner}`, `es.pharmacies.*` (incluido `fields`, con una etiqueta por campo).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/test/fixtures.ts` (datos de prueba compartidos; no es un archivo de pruebas):

```ts
import type { Pharmacy, SessionData } from '@/lib/api/types'

export function makeAccount(overrides: Partial<SessionData> = {}): SessionData {
  return {
    user: { id: 1, name: 'Ana', last_name: 'López', email: 'ana@farmacia.com', is_superadmin: false },
    tenant: { id: 1, name: 'Farmacia Demo', status: 'active' },
    roles: ['Titular'],
    permissions: [],
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    billing: {
      status: 'active',
      trial_ends_at: null,
      purge_scheduled_at: null,
      limits: { pharmacies: 2, centers: 0, users: 5 },
    },
    ...overrides,
  }
}

export function makePharmacy(overrides: Partial<Pharmacy> = {}): Pharmacy {
  return {
    id: 10,
    name: 'Farmacia Centro',
    nif: 'B12345678',
    pharmacy_number: null,
    address: 'Calle Mayor 1',
    city: 'Valencia',
    province: 'Valencia',
    zip_code: '46001',
    country: 'España',
    phone: '960000000',
    website: null,
    iban: null,
    owner_name: 'Ana',
    owner_last_name: 'López',
    professional_college: null,
    collegiate_number: null,
    owner_phone: null,
    owner_email: null,
    order_manager: null,
    order_manager_phone: null,
    order_manager_email: null,
    order_manager_2: null,
    order_manager_2_phone: null,
    order_manager_2_email: null,
    robot_manager: null,
    robot_manager_phone: null,
    robot_manager_email: null,
    robot_manager_2: null,
    robot_manager_2_phone: null,
    robot_manager_2_email: null,
    has_robot: true,
    has_robot_space: false,
    robot_space_area: 12.5,
    num_technicians: 2,
    num_pharmacists: null,
    has_spd_experience: false,
    num_spd_patients: null,
    current_system: null,
    pharmacy_systems: ['Nixfarma'],
    has_center_management_experience: false,
    users_count: 3,
    created_at: '2026-10-01T10:00:00Z',
    updated_at: '2026-10-01T10:00:00Z',
    ...overrides,
  }
}
```

`web/src/lib/auth/session.test.ts`:

```ts
import { getServerSession } from 'next-auth'
import type * as ReactModule from 'react'

import { makeAccount } from '@/test/fixtures'

import { requireTenantPermission } from './session'

vi.mock('server-only', () => ({}))
vi.mock('react', async importOriginal => ({
  ...(await importOriginal<typeof ReactModule>()),
  cache: <T>(fn: T) => fn,
}))
vi.mock('next-auth', () => ({ getServerSession: vi.fn() }))
vi.mock('./options', () => ({ authOptions: {} }))
vi.mock('next/navigation', () => ({
  redirect: (url: string) => {
    throw new Error(`REDIRECT:${url}`)
  },
  notFound: () => {
    throw new Error('NOT_FOUND')
  },
}))

const serverSession = vi.mocked(getServerSession)

describe('requireTenantPermission', () => {
  it('devuelve la sesión si tiene alguno de los permisos pedidos', async () => {
    const account = makeAccount({ permissions: ['users.update'] })
    serverSession.mockResolvedValue({ accessToken: 't', account, expires: 'x' } as never)

    await expect(requireTenantPermission(['users.create', 'users.update'])).resolves.toMatchObject({ account })
  })

  it('responde 404 si no tiene el permiso', async () => {
    serverSession.mockResolvedValue({ accessToken: 't', account: makeAccount(), expires: 'x' } as never)

    await expect(requireTenantPermission('pharmacies.view')).rejects.toThrow('NOT_FOUND')
  })

  it('manda al login sin sesión y a la plataforma al Super-administrador', async () => {
    serverSession.mockResolvedValue(null as never)
    await expect(requireTenantPermission('pharmacies.view')).rejects.toThrow('REDIRECT:/login')

    const admin = makeAccount({ user: { ...makeAccount().user, is_superadmin: true }, tenant: null })
    serverSession.mockResolvedValue({ accessToken: 't', account: admin, expires: 'x' } as never)
    await expect(requireTenantPermission('pharmacies.view')).rejects.toThrow('REDIRECT:/platform')
  })
})
```

`web/src/features/billing/limits.test.ts`:

```ts
import { makeAccount } from '@/test/fixtures'

import { pharmacyLimitReached } from './limits'

const twoPharmacies = [
  { id: 10, name: 'Farmacia Centro' },
  { id: 11, name: 'Farmacia Norte' },
]

describe('pharmacyLimitReached', () => {
  it('con pharmacies.access_all compara las farmacias de la sesión con el límite', () => {
    const permissions = ['pharmacies.access_all']

    expect(pharmacyLimitReached(makeAccount({ permissions }))).toBe(false)
    expect(pharmacyLimitReached(makeAccount({ permissions, pharmacies: twoPharmacies }))).toBe(true)
  })

  it('sin pharmacies.access_all no lo sabe y deja decidir a la API', () => {
    expect(pharmacyLimitReached(makeAccount({ pharmacies: twoPharmacies }))).toBe(false)
  })

  it('sin sesión o sin datos de cobro no bloquea', () => {
    expect(pharmacyLimitReached(undefined)).toBe(false)
    expect(pharmacyLimitReached(makeAccount({ permissions: ['pharmacies.access_all'], billing: null }))).toBe(false)
  })
})
```

`web/src/features/pharmacies/PharmaciesTable.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { ListParams } from '@/lib/api/list'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makePharmacy } from '@/test/fixtures'

import { PharmaciesTable } from './PharmaciesTable'

const usePharmacies = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update: vi.fn() }) }))
vi.mock('./api', () => ({ usePharmacies: (params: ListParams) => usePharmacies(params) }))

const t = es.pharmacies
const lastParams = () => usePharmacies.mock.calls.at(-1)?.[0] as ListParams
const full = [
  { id: 10, name: 'Farmacia Centro' },
  { id: 11, name: 'Farmacia Norte' },
]

describe('PharmaciesTable', () => {
  beforeEach(() => {
    usePharmacies.mockReset()
    usePharmacies.mockReturnValue({
      data: { data: [makePharmacy()], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
    account = makeAccount({ permissions: ['pharmacies.view', 'pharmacies.create', 'pharmacies.access_all'] })
  })

  it('enlaza cada farmacia a su ficha y ordena en el servidor', async () => {
    render(<PharmaciesTable />)

    expect(screen.getByRole('link', { name: 'Farmacia Centro' })).toHaveAttribute('href', '/farmacias/10')
    expect(lastParams().sort).toBe('-created_at')

    await userEvent.click(within(screen.getByRole('columnheader', { name: t.columns.name })).getByText(t.columns.name))
    expect(lastParams()).toMatchObject({ sort: 'name', page: 1 })
  })

  it('solo permite ordenar por las columnas que admite la API', () => {
    render(<PharmaciesTable />)

    const sortable = screen
      .getAllByRole('columnheader')
      .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
      .map(header => header.getAttribute('data-field'))

    expect(sortable).toEqual(['name', 'city', 'created_at'])
  })

  it('sin pharmacies.create no ofrece crear', () => {
    account = makeAccount({ permissions: ['pharmacies.view'] })
    render(<PharmaciesTable />)

    expect(screen.queryByRole('link', { name: t.new })).not.toBeInTheDocument()
  })

  it('en el límite del plan desactiva el botón y el titular ve el enlace a Mi suscripción', () => {
    account = makeAccount({
      permissions: ['pharmacies.view', 'pharmacies.create', 'pharmacies.access_all', 'billing.manage'],
      pharmacies: full,
    })
    render(<PharmaciesTable />)

    expect(screen.getByRole('link', { name: t.new })).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getByText(es.plan.pharmaciesReached)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
  })

  it('en el límite, quien no es titular ve que debe avisar al titular y ningún enlace', () => {
    account = makeAccount({
      roles: ['Farmacéutico'],
      permissions: ['pharmacies.view', 'pharmacies.create', 'pharmacies.access_all'],
      pharmacies: full,
    })
    render(<PharmaciesTable />)

    expect(screen.getByRole('link', { name: t.new })).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getByText(`${es.plan.pharmaciesReached} ${es.plan.askOwner}`)).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: es.plan.goToSubscription })).not.toBeInTheDocument()
  })
})
```

En `web/src/features/navigation/nav.test.ts`:
- cambiar el import a `import { filterNav, isActive, platformNav, tenantNav, type NavItem } from './nav'`;
- añadir dentro del `describe`:

```ts
  it('el menú de cliente enseña cada módulo solo con su permiso', () => {
    expect(filterNav(tenantNav, []).map(i => i.href)).toEqual(['/'])
    expect(filterNav(tenantNav, ['pharmacies.view', 'billing.manage']).map(i => i.href)).toEqual([
      '/',
      '/farmacias',
      '/suscripcion',
    ])
  })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/lib/auth/session.test.ts src/features/billing/limits.test.ts src/features/pharmacies src/features/navigation`
Resultado esperado: FAIL con `requireTenantPermission is not a function`, `Failed to resolve import "./limits"` y `Failed to resolve import "./PharmaciesTable"`; la prueba del menú falla porque falta `/farmacias`.

- [ ] **Paso 3: Implementar**

En `web/src/lib/api/types.ts` añadir:

```ts
export type Pharmacy = {
  id: number
  name: string
  nif: string | null
  pharmacy_number: string | null
  address: string | null
  city: string | null
  province: string | null
  zip_code: string | null
  country: string | null
  phone: string | null
  website: string | null
  iban: string | null
  owner_name: string | null
  owner_last_name: string | null
  professional_college: string | null
  collegiate_number: string | null
  owner_phone: string | null
  owner_email: string | null
  order_manager: string | null
  order_manager_phone: string | null
  order_manager_email: string | null
  order_manager_2: string | null
  order_manager_2_phone: string | null
  order_manager_2_email: string | null
  robot_manager: string | null
  robot_manager_phone: string | null
  robot_manager_email: string | null
  robot_manager_2: string | null
  robot_manager_2_phone: string | null
  robot_manager_2_email: string | null
  has_robot: boolean
  has_robot_space: boolean
  /** La API lo envía como número (`12.5`). */
  robot_space_area: number | null
  num_technicians: number | null
  num_pharmacists: number | null
  has_spd_experience: boolean
  num_spd_patients: number | null
  current_system: string | null
  pharmacy_systems: string[]
  has_center_management_experience: boolean
  users_count: number
  created_at: string
  updated_at: string
}

export type PharmacyPayload = Omit<Pharmacy, 'id' | 'users_count' | 'created_at' | 'updated_at'>
```

En `web/src/lib/auth/session.ts`:
- añadir los imports `import { notFound, redirect } from 'next/navigation'` (sustituye al de `redirect`) e `import { hasAny } from './permissions'`;
- añadir al final:

```ts
/** Página de cliente que exige un permiso (o cualquiera de una lista). Sin él responde 404, como la API. */
export async function requireTenantPermission(required: string | readonly string[]): Promise<AuthenticatedSession> {
  const session = await requireTenantSession()

  if (!hasAny(session.account.permissions, required)) notFound()

  return session
}
```

En `web/src/i18n/es.ts`:
- en `common`, añadir `edit: 'Editar',`, `yes: 'Sí',` y `no: 'No',`;
- en `nav`, añadir `pharmacies: 'Farmacias',`;
- tras `files`, añadir:

```ts
  plan: {
    pharmaciesReached: 'Has alcanzado el máximo de farmacias de tu plan.',
    goToSubscription: 'Ampliar plan',
    askOwner: 'Pide al titular de la cuenta que amplíe el plan.',
  },
  pharmacies: {
    title: 'Farmacias',
    detailTitle: 'Farmacia',
    new: 'Nueva farmacia',
    edit: 'Editar farmacia',
    columns: { name: 'Nombre', users: 'Usuarios' },
    sections: {
      general: 'Datos generales',
      owner: 'Titular',
      managers: 'Responsables',
      robot: 'Robot',
      experience: 'Experiencia',
    },
    fields: {
      name: 'Nombre de la farmacia',
      nif: 'NIF',
      pharmacy_number: 'Número de farmacia',
      address: 'Dirección',
      city: 'Ciudad',
      province: 'Provincia',
      zip_code: 'Código postal',
      country: 'País',
      phone: 'Teléfono',
      website: 'Web',
      iban: 'IBAN',
      owner_name: 'Nombre del titular',
      owner_last_name: 'Apellidos del titular',
      professional_college: 'Colegio profesional',
      collegiate_number: 'Número de colegiado',
      owner_phone: 'Teléfono del titular',
      owner_email: 'Email del titular',
      order_manager: 'Responsable de pedidos 1',
      order_manager_phone: 'Teléfono (pedidos 1)',
      order_manager_email: 'Email (pedidos 1)',
      order_manager_2: 'Responsable de pedidos 2',
      order_manager_2_phone: 'Teléfono (pedidos 2)',
      order_manager_2_email: 'Email (pedidos 2)',
      robot_manager: 'Responsable del robot 1',
      robot_manager_phone: 'Teléfono (robot 1)',
      robot_manager_email: 'Email (robot 1)',
      robot_manager_2: 'Responsable del robot 2',
      robot_manager_2_phone: 'Teléfono (robot 2)',
      robot_manager_2_email: 'Email (robot 2)',
      has_robot: 'Tiene robot',
      has_robot_space: 'Tiene espacio para un robot',
      robot_space_area: 'Superficie para el robot (m²)',
      num_technicians: 'Nº de técnicos',
      num_pharmacists: 'Nº de farmacéuticos',
      has_spd_experience: 'Tiene experiencia en SPD',
      num_spd_patients: 'Nº de pacientes de SPD',
      current_system: 'Sistema actual',
      pharmacy_systems: 'Sistemas de la farmacia',
      has_center_management_experience: 'Tiene experiencia gestionando centros',
    },
    systemsHelp: 'Escribe cada sistema y pulsa Intro.',
    tabs: { summary: 'Resumen', users: 'Usuarios', documents: 'Documentos' },
    created: 'Farmacia creada.',
    updated: 'Farmacia guardada.',
    deleteTitle: 'Eliminar farmacia',
    deleteConfirm: (name: string) =>
      `Se eliminará ${name} y sus usuarios dejarán de tenerla asignada. ¿Continuar?`,
    deleted: 'Farmacia eliminada.',
  },
```

`web/src/features/billing/limits.ts`:

```ts
import type { SessionData } from '@/lib/api/types'

/**
 * Solo quien ve todas las farmacias (`pharmacies.access_all`) tiene en la sesión el uso real de farmacias:
 * `account.pharmacies` son todas las de la cuenta. Para el resto no se adelanta nada y decide la API
 * con un 422 `PLAN_LIMIT_REACHED`.
 */
export function pharmacyLimitReached(account: SessionData | undefined): boolean {
  if (!account?.billing || !account.permissions.includes('pharmacies.access_all')) return false

  return account.pharmacies.length >= account.billing.limits.pharmacies
}
```

`web/src/features/billing/PlanLimitNotice.tsx`:

```tsx
'use client'

import { Alert, Button } from '@mui/material'
import Link from 'next/link'

import { es } from '@/i18n/es'
import { usePermissions } from '@/lib/auth/usePermissions'

/** Aviso de límite del plan. Solo quien gestiona la suscripción recibe el enlace a «Mi suscripción». */
export function PlanLimitNotice({ message }: { message: string }) {
  const { can } = usePermissions()
  const owner = can('billing.manage')

  return (
    <Alert
      severity="warning"
      action={
        owner ? (
          <Button component={Link} href="/suscripcion" color="inherit" size="small">
            {es.plan.goToSubscription}
          </Button>
        ) : undefined
      }
    >
      {owner ? message : `${message} ${es.plan.askOwner}`}
    </Alert>
  )
}
```

`web/src/features/pharmacies/api.ts`:

```ts
'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { toListQuery, type ListParams } from '@/lib/api/list'
import type { Paginated, Pharmacy, PharmacyPayload } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export const pharmacyKeys = {
  all: ['pharmacies'] as const,
  lists: ['pharmacies', 'list'] as const,
  list: (params: ListParams) => [...pharmacyKeys.lists, params] as const,
  detail: (id: number) => ['pharmacies', 'detail', id] as const,
}

export function usePharmacies(params: ListParams) {
  const api = useApi()

  return useQuery({
    queryKey: pharmacyKeys.list(params),
    queryFn: async () => (await api.get<Paginated<Pharmacy>>('/pharmacies', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

export function usePharmacy(id: number) {
  const api = useApi()

  return useQuery({
    queryKey: pharmacyKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Pharmacy }>(`/pharmacies/${id}`)).data.data,
  })
}

export function useCreatePharmacy() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: PharmacyPayload) =>
      (await api.post<{ data: Pharmacy }>('/pharmacies', payload)).data.data,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: pharmacyKeys.lists }),
  })
}

export function useUpdatePharmacy(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: PharmacyPayload) =>
      (await api.put<{ data: Pharmacy }>(`/pharmacies/${id}`, payload)).data.data,
    onSuccess: pharmacy => {
      queryClient.setQueryData(pharmacyKeys.detail(id), pharmacy)
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.lists })
    },
  })
}

export function useDeletePharmacy(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/pharmacies/${id}`)
    },
    onSuccess: () => {
      queryClient.removeQueries({ queryKey: pharmacyKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.lists })
    },
  })
}
```

`web/src/features/pharmacies/PharmaciesTable.tsx`:

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { LinkCell } from '@/components/data/LinkCell'
import { useServerList } from '@/components/data/useServerList'
import { pharmacyLimitReached } from '@/features/billing/limits'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import type { Pharmacy } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'
import { formatDate } from '@/lib/format'

import { usePharmacies } from './api'

const t = es.pharmacies

const columns: GridColDef<Pharmacy>[] = [
  {
    field: 'name',
    headerName: t.columns.name,
    flex: 1.5,
    minWidth: 180,
    renderCell: ({ row }) => <LinkCell href={`/farmacias/${row.id}`}>{row.name}</LinkCell>,
  },
  { field: 'city', headerName: t.fields.city, flex: 1, minWidth: 120 },
  { field: 'province', headerName: t.fields.province, width: 140, sortable: false },
  { field: 'phone', headerName: t.fields.phone, width: 130, sortable: false },
  { field: 'users_count', headerName: t.columns.users, width: 110, type: 'number', sortable: false },
  {
    field: 'created_at',
    headerName: es.common.createdAt,
    width: 130,
    valueFormatter: (value: string) => formatDate(value),
  },
]

export function PharmaciesTable() {
  const router = useRouter()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const list = useServerList()
  const query = usePharmacies(list.params)
  const canCreate = can('pharmacies.create')
  const limitReached = canCreate && pharmacyLimitReached(session?.account)

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {canCreate && (
          <Button
            component={Link}
            href="/farmacias/nueva"
            variant="contained"
            startIcon={<AddOutlined />}
            disabled={limitReached}
          >
            {t.new}
          </Button>
        )}
      </Stack>
      {limitReached && <PlanLimitNotice message={es.plan.pharmaciesReached} />}
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        onRowClick={row => router.push(`/farmacias/${row.id}`)}
      />
    </Stack>
  )
}
```

En `web/src/features/navigation/nav.ts`:
- añadir `import LocalPharmacyOutlined from '@mui/icons-material/LocalPharmacyOutlined'`;
- en `tenantNav`, entre Inicio y Mi suscripción:

```ts
  { label: es.nav.pharmacies, href: '/farmacias', icon: LocalPharmacyOutlined, permission: 'pharmacies.view' },
```

`web/src/app/(app)/(main)/farmacias/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { PharmaciesTable } from '@/features/pharmacies/PharmaciesTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.pharmacies.title }

export default async function PharmaciesPage() {
  await requireTenantPermission('pharmacies.view')

  return <PharmaciesTable />
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): listado de farmacias con límite del plan y entrada en el menú

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 4: Farmacias (II): formulario por secciones y ficha con pestañas

**Archivos:**
- Crear:
  - `web/src/lib/forms/fields.ts`, `web/src/lib/routeParams.ts`
  - `web/src/features/pharmacies/schemas.ts`, `web/src/features/pharmacies/sections.ts`
  - `web/src/features/pharmacies/PharmacyForm.tsx`, `web/src/features/pharmacies/PharmacySummary.tsx`
  - `web/src/features/pharmacies/PharmacyDetail.tsx`, `web/src/features/pharmacies/PharmacyEditView.tsx`
  - `web/src/app/(app)/(main)/farmacias/nueva/page.tsx`
  - `web/src/app/(app)/(main)/farmacias/[id]/page.tsx`, `web/src/app/(app)/(main)/farmacias/[id]/editar/page.tsx`
- Modificar: `web/src/i18n/es.ts` (`validation.integer`, `validation.decimal`)
- Test:
  - `web/src/lib/forms/fields.test.ts`, `web/src/lib/routeParams.test.ts`
  - `web/src/features/pharmacies/schemas.test.ts`, `web/src/features/pharmacies/PharmacyForm.test.tsx`, `web/src/features/pharmacies/PharmacyDetail.test.tsx`

**Interfaces:**
- Consume: `Pharmacy`, `PharmacyPayload`, `usePharmacy`, `useCreatePharmacy`, `useUpdatePharmacy`, `useDeletePharmacy`, `PlanLimitNotice`, `requireTenantPermission`, `makeAccount`, `makePharmacy` (tarea 3); `FileList` (tarea 2); `LoadError` (tarea 1).
- Produce:
  - `lib/forms/fields.ts`: `requiredString(max = 255)`, `optionalString(max = 255)`, `requiredEmail` y `optionalEmail` (con `z.email()`), `integerString`, `decimalString`, `emptyToNull(value: string): string | null`, `toNumberOrNull(value: string): number | null`, `fieldError(errors: object, path: string): string | undefined`.
  - `parseId(value: string): number | null`.
  - `pharmacySchema`, `type PharmacyInput`, `PharmacyBooleanField`, `PharmacyTextField`, `emptyPharmacy`, `PHARMACY_FIELDS`, `toPharmacyPayload(values): PharmacyPayload`, `pharmacyToForm(pharmacy): PharmacyInput`.
  - `PHARMACY_SECTIONS: PharmacySection[]` (`{title, fields: {name, md, type?, inputMode?}[], switches?, systems?}`), compartido por el formulario y el resumen.
  - `<PharmacyForm defaultValues pharmacyId? />`, `<PharmacySummary pharmacy />`, `<PharmacyDetail id />` (pestañas `summary` y `documents`; la tarea 6 añade `users`), `<PharmacyEditView id />`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/lib/forms/fields.test.ts`:

```ts
import { es } from '@/i18n/es'

import {
  decimalString,
  emptyToNull,
  fieldError,
  integerString,
  optionalEmail,
  requiredEmail,
  toNumberOrNull,
} from './fields'

describe('campos de formulario', () => {
  it('requiredEmail recorta, exige valor y valida el formato', () => {
    expect(requiredEmail.parse('  ana@farmacia.com ')).toBe('ana@farmacia.com')
    expect(requiredEmail.safeParse('').error?.issues[0]?.message).toBe(es.validation.required)
    expect(requiredEmail.safeParse('ana@').error?.issues[0]?.message).toBe(es.validation.email)
  })

  it('optionalEmail admite vacío pero no un email mal escrito', () => {
    expect(optionalEmail.parse('   ')).toBe('')
    expect(optionalEmail.safeParse('ana').error?.issues[0]?.message).toBe(es.validation.email)
  })

  it('integerString y decimalString aceptan vacío y números', () => {
    expect(integerString.safeParse('').success).toBe(true)
    expect(integerString.safeParse('12').success).toBe(true)
    expect(integerString.safeParse('1.5').error?.issues[0]?.message).toBe(es.validation.integer)
    expect(decimalString.safeParse('12,5').success).toBe(true)
    expect(decimalString.safeParse('12.50').success).toBe(true)
    expect(decimalString.safeParse('12.505').error?.issues[0]?.message).toBe(es.validation.decimal)
  })

  it('convierte los vacíos en null y los números con coma', () => {
    expect(emptyToNull('   ')).toBeNull()
    expect(emptyToNull(' Valencia ')).toBe('Valencia')
    expect(toNumberOrNull('')).toBeNull()
    expect(toNumberOrNull('12,5')).toBe(12.5)
    expect(toNumberOrNull('3')).toBe(3)
  })

  it('fieldError lee rutas con puntos de los errores de RHF', () => {
    expect(fieldError({ owner: { email: { message: 'Mal' } } }, 'owner.email')).toBe('Mal')
    expect(fieldError({}, 'owner.email')).toBeUndefined()
  })
})
```

`web/src/lib/routeParams.test.ts`:

```ts
import { parseId } from './routeParams'

describe('parseId', () => {
  it.each([
    ['12', 12],
    ['0', null],
    ['012', null],
    ['abc', null],
    ['1e3', null],
    ['-4', null],
  ])('%s → %s', (value, expected) => {
    expect(parseId(value)).toBe(expected)
  })
})
```

`web/src/features/pharmacies/schemas.test.ts`:

```ts
import { es } from '@/i18n/es'
import { makePharmacy } from '@/test/fixtures'

import { emptyPharmacy, pharmacySchema, pharmacyToForm, toPharmacyPayload } from './schemas'

describe('esquema de farmacia', () => {
  it('con solo el nombre envía null en los vacíos y números de verdad', () => {
    const values = pharmacySchema.parse({
      ...emptyPharmacy,
      name: ' Farmacia Norte ',
      num_technicians: '3',
      robot_space_area: '12,5',
      pharmacy_systems: ['Nixfarma'],
    })

    expect(toPharmacyPayload(values)).toMatchObject({
      name: 'Farmacia Norte',
      nif: null,
      owner_email: null,
      num_technicians: 3,
      num_pharmacists: null,
      robot_space_area: 12.5,
      has_robot: false,
      pharmacy_systems: ['Nixfarma'],
    })
  })

  it('exige el nombre y valida emails y números', () => {
    const result = pharmacySchema.safeParse({
      ...emptyPharmacy,
      owner_email: 'no-es-email',
      num_pharmacists: 'dos',
    })

    expect(result.success).toBe(false)
    const messages = Object.fromEntries((result.error?.issues ?? []).map(issue => [issue.path.join('.'), issue.message]))
    expect(messages).toMatchObject({
      name: es.validation.required,
      owner_email: es.validation.email,
      num_pharmacists: es.validation.integer,
    })
  })

  it('convierte la respuesta de la API en valores válidos del formulario', () => {
    const form = pharmacyToForm(makePharmacy({ pharmacy_systems: [] }))

    expect(form).toMatchObject({
      name: 'Farmacia Centro',
      website: '',
      num_technicians: '2',
      robot_space_area: '12.5',
      has_robot: true,
      pharmacy_systems: [],
    })
    expect(pharmacySchema.safeParse(form).success).toBe(true)
  })
})
```

`web/src/features/pharmacies/PharmacyForm.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makePharmacy } from '@/test/fixtures'

import { PharmacyForm } from './PharmacyForm'
import { emptyPharmacy, pharmacyToForm } from './schemas'

const create = vi.fn()
const save = vi.fn()
const push = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCreatePharmacy: () => ({ mutateAsync: create }),
  useUpdatePharmacy: () => ({ mutateAsync: save }),
}))

const t = es.pharmacies
const submit = () => userEvent.click(screen.getByRole('button', { name: es.common.save }))

describe('PharmacyForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['pharmacies.create', 'pharmacies.update', 'billing.manage'] })
  })

  it('crea la farmacia, refresca la sesión y abre la ficha', async () => {
    create.mockResolvedValue(makePharmacy({ id: 12 }))
    render(<PharmacyForm defaultValues={emptyPharmacy} />)

    await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Farmacia Norte')
    await userEvent.click(screen.getByLabelText(t.fields.has_robot))
    await userEvent.type(screen.getByRole('textbox', { name: t.fields.num_technicians }), '3')
    await userEvent.type(screen.getByRole('combobox', { name: t.fields.pharmacy_systems }), 'Nixfarma{Enter}')
    await submit()

    expect(create).toHaveBeenCalledWith(
      expect.objectContaining({
        name: 'Farmacia Norte',
        nif: null,
        has_robot: true,
        num_technicians: 3,
        pharmacy_systems: ['Nixfarma'],
      })
    )
    expect(update).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.created, { variant: 'success' })
    expect(push).toHaveBeenCalledWith('/farmacias/12')
  })

  it('no envía sin nombre', async () => {
    render(<PharmacyForm defaultValues={emptyPharmacy} />)

    await submit()

    expect(await screen.findByText(es.validation.required)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('pinta en su campo los errores 422 de la API', async () => {
    create.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { nif: ['Este NIF ya existe en tu cuenta.'] }))
    render(<PharmacyForm defaultValues={emptyPharmacy} />)

    await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Farmacia Norte')
    await submit()

    expect(await screen.findByText('Este NIF ya existe en tu cuenta.')).toBeInTheDocument()
  })

  it('si la API responde que se ha llegado al límite, enlaza a Mi suscripción', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'PLAN_LIMIT_REACHED', 'Has alcanzado el máximo de farmacias de tu plan.')
    )
    render(<PharmacyForm defaultValues={emptyPharmacy} />)

    await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Farmacia Norte')
    await submit()

    expect(await screen.findByText('Has alcanzado el máximo de farmacias de tu plan.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
  })

  it('al editar parte de los datos actuales y guarda con PUT', async () => {
    save.mockResolvedValue(makePharmacy())
    render(<PharmacyForm pharmacyId={10} defaultValues={pharmacyToForm(makePharmacy())} />)

    expect(screen.getByRole('textbox', { name: t.fields.name })).toHaveValue('Farmacia Centro')
    await submit()

    expect(save).toHaveBeenCalledWith(expect.objectContaining({ name: 'Farmacia Centro', robot_space_area: 12.5 }))
    expect(create).not.toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/farmacias/10')
  })
})
```

`web/src/features/pharmacies/PharmacyDetail.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makePharmacy } from '@/test/fixtures'

import { PharmacyDetail } from './PharmacyDetail'

const usePharmacy = vi.fn()
const remove = vi.fn()
const push = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  usePharmacy: () => usePharmacy(),
  useDeletePharmacy: () => ({ mutateAsync: remove, isPending: false }),
}))
vi.mock('@/features/files/FileList', () => ({
  FileList: ({ endpoint, canUpload }: { endpoint: string; canUpload: boolean }) => (
    <div>{`files:${endpoint}:${canUpload ? 'rw' : 'r'}`}</div>
  ),
}))

const t = es.pharmacies

describe('PharmacyDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    usePharmacy.mockReturnValue({ data: makePharmacy(), isPending: false, error: null, refetch: vi.fn() })
    account = makeAccount({ permissions: ['pharmacies.view'] })
  })

  it('muestra el resumen por secciones', () => {
    render(<PharmacyDetail id={10} />)

    expect(screen.getByRole('heading', { name: 'Farmacia Centro' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: t.sections.robot })).toBeInTheDocument()
    expect(screen.getByText('B12345678')).toBeInTheDocument()
    expect(screen.getByText('12.5')).toBeInTheDocument()
    expect(screen.getByText('Nixfarma')).toBeInTheDocument()
  })

  it('sin permisos no ofrece editar ni eliminar y los documentos son de solo lectura', async () => {
    render(<PharmacyDetail id={10} />)

    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.documents }))
    expect(screen.getByText('files:/pharmacies/10/files:r')).toBeInTheDocument()
  })

  it('eliminar pide confirmación, refresca la sesión y vuelve al listado', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'pharmacies.update', 'pharmacies.delete'] })
    remove.mockResolvedValue(undefined)
    render(<PharmacyDetail id={10} />)

    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/farmacias/10/editar')
    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(remove).toHaveBeenCalled()
    expect(update).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/farmacias')
  })

  it('la última farmacia no se elimina: muestra el aviso de la API y se queda', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'pharmacies.delete'] })
    remove.mockRejectedValue(
      new ApiError(422, 'LAST_PHARMACY', 'No puedes eliminar la última farmacia de tu cuenta.')
    )
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('No puedes eliminar la última farmacia de tu cuenta.', {
      variant: 'error',
    })
    expect(push).not.toHaveBeenCalled()
  })

  it('si la farmacia no existe o no es visible muestra el error con reintentar', () => {
    usePharmacy.mockReturnValue({
      data: undefined,
      isPending: false,
      error: new ApiError(404, 'NOT_FOUND', 'No encontrado.'),
      refetch: vi.fn(),
    })
    render(<PharmacyDetail id={99} />)

    expect(screen.getByText('No encontrado.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/lib/forms src/lib/routeParams.test.ts src/features/pharmacies`
Resultado esperado: FAIL con `Failed to resolve import "./fields"`, `"./routeParams"`, `"./schemas"`, `"./PharmacyForm"` y `"./PharmacyDetail"`.

- [ ] **Paso 3: Implementar**

En `web/src/i18n/es.ts`, en `validation`, añadir:

```ts
    integer: 'Introduce un número entero.',
    decimal: 'Introduce un número con 2 decimales como máximo.',
```

`web/src/lib/forms/fields.ts`:

```ts
import { z } from 'zod'

import { es } from '@/i18n/es'

export const requiredString = (max = 255) =>
  z.string().trim().min(1, es.validation.required).max(max, es.validation.max(max))

export const optionalString = (max = 255) => z.string().trim().max(max, es.validation.max(max))

/** Email obligatorio con `z.email()` de Zod 4 (no el `z.string().email()` obsoleto), tras recortar espacios. */
export const requiredEmail = requiredString().pipe(z.email(es.validation.email))

const emailFormat = z.email()

/** Vacío o email válido. Con `refine` (no `z.union`) para que el mensaje sea el nuestro y no «Invalid input». */
export const optionalEmail = optionalString().refine(
  value => value === '' || emailFormat.safeParse(value).success,
  es.validation.email
)

/** Número entero escrito en un campo de texto; vacío permitido. */
export const integerString = z.string().trim().regex(/^\d{0,6}$/, es.validation.integer)

/** Decimal con punto o coma y hasta 2 decimales; vacío permitido. */
export const decimalString = z
  .string()
  .trim()
  .regex(/^(\d{1,6}([.,]\d{1,2})?)?$/, es.validation.decimal)

export function emptyToNull(value: string): string | null {
  const trimmed = value.trim()

  return trimmed === '' ? null : trimmed
}

export function toNumberOrNull(value: string): number | null {
  const trimmed = value.trim().replace(',', '.')

  return trimmed === '' ? null : Number(trimmed)
}

/** Mensaje de error de React Hook Form en una ruta con puntos (`owner.email`). */
export function fieldError(errors: object, path: string): string | undefined {
  const value = path
    .split('.')
    .reduce<unknown>(
      (acc, key) => (acc && typeof acc === 'object' ? (acc as Record<string, unknown>)[key] : undefined),
      errors
    )

  return value && typeof value === 'object' && 'message' in value && typeof value.message === 'string'
    ? value.message
    : undefined
}
```

`web/src/lib/routeParams.ts`:

```ts
/** Id numérico de un segmento dinámico (`[id]`), o null si no lo es (la página responde 404). */
export function parseId(value: string): number | null {
  return /^[1-9]\d{0,9}$/.test(value) ? Number(value) : null
}
```

`web/src/features/pharmacies/schemas.ts`:

```ts
import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { Pharmacy, PharmacyPayload } from '@/lib/api/types'
import {
  decimalString,
  emptyToNull,
  integerString,
  optionalEmail,
  optionalString,
  requiredString,
  toNumberOrNull,
} from '@/lib/forms/fields'

export const pharmacySchema = z.object({
  name: requiredString(),
  nif: optionalString(20),
  pharmacy_number: optionalString(50),
  address: optionalString(),
  city: optionalString(100),
  province: optionalString(100),
  zip_code: optionalString(10),
  country: optionalString(100),
  phone: optionalString(30),
  website: optionalString(),
  iban: optionalString(34),
  owner_name: optionalString(),
  owner_last_name: optionalString(),
  professional_college: optionalString(),
  collegiate_number: optionalString(50),
  owner_phone: optionalString(30),
  owner_email: optionalEmail,
  order_manager: optionalString(),
  order_manager_phone: optionalString(30),
  order_manager_email: optionalEmail,
  order_manager_2: optionalString(),
  order_manager_2_phone: optionalString(30),
  order_manager_2_email: optionalEmail,
  robot_manager: optionalString(),
  robot_manager_phone: optionalString(30),
  robot_manager_email: optionalEmail,
  robot_manager_2: optionalString(),
  robot_manager_2_phone: optionalString(30),
  robot_manager_2_email: optionalEmail,
  has_robot: z.boolean(),
  has_robot_space: z.boolean(),
  robot_space_area: decimalString,
  num_technicians: integerString,
  num_pharmacists: integerString,
  has_spd_experience: z.boolean(),
  num_spd_patients: integerString,
  current_system: optionalString(),
  pharmacy_systems: z.array(z.string().trim().min(1).max(100, es.validation.max(100))).max(20),
  has_center_management_experience: z.boolean(),
})
export type PharmacyInput = z.infer<typeof pharmacySchema>

export type PharmacyBooleanField =
  | 'has_robot'
  | 'has_robot_space'
  | 'has_spd_experience'
  | 'has_center_management_experience'
export type PharmacyTextField = Exclude<keyof PharmacyInput, PharmacyBooleanField | 'pharmacy_systems'>

export const emptyPharmacy: PharmacyInput = {
  name: '',
  nif: '',
  pharmacy_number: '',
  address: '',
  city: '',
  province: '',
  zip_code: '',
  country: 'España',
  phone: '',
  website: '',
  iban: '',
  owner_name: '',
  owner_last_name: '',
  professional_college: '',
  collegiate_number: '',
  owner_phone: '',
  owner_email: '',
  order_manager: '',
  order_manager_phone: '',
  order_manager_email: '',
  order_manager_2: '',
  order_manager_2_phone: '',
  order_manager_2_email: '',
  robot_manager: '',
  robot_manager_phone: '',
  robot_manager_email: '',
  robot_manager_2: '',
  robot_manager_2_phone: '',
  robot_manager_2_email: '',
  has_robot: false,
  has_robot_space: false,
  robot_space_area: '',
  num_technicians: '',
  num_pharmacists: '',
  has_spd_experience: false,
  num_spd_patients: '',
  current_system: '',
  pharmacy_systems: [],
  has_center_management_experience: false,
}

export const PHARMACY_FIELDS = Object.keys(emptyPharmacy) as Path<PharmacyInput>[]

const NUMBER_FIELDS = new Set<string>(['robot_space_area', 'num_technicians', 'num_pharmacists', 'num_spd_patients'])

export function toPharmacyPayload(values: PharmacyInput): PharmacyPayload {
  const payload: Record<string, unknown> = {}

  for (const [key, value] of Object.entries(values)) {
    if (typeof value === 'boolean' || Array.isArray(value)) payload[key] = value
    else if (NUMBER_FIELDS.has(key)) payload[key] = toNumberOrNull(value)
    else payload[key] = emptyToNull(value)
  }

  return payload as PharmacyPayload
}

export function pharmacyToForm(pharmacy: Pharmacy): PharmacyInput {
  const source: Record<string, unknown> = pharmacy
  const form: Record<string, unknown> = {}

  for (const [key, empty] of Object.entries(emptyPharmacy)) {
    const value = source[key]

    if (typeof empty === 'boolean') form[key] = value === true
    else if (Array.isArray(empty))
      form[key] = Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : []
    else form[key] = value === null || value === undefined ? '' : String(value)
  }

  return form as PharmacyInput
}
```

`web/src/features/pharmacies/sections.ts`:

```ts
import { es } from '@/i18n/es'

import type { PharmacyBooleanField, PharmacyTextField } from './schemas'

const t = es.pharmacies

export type PharmacyFieldDef = {
  name: PharmacyTextField
  md: number
  type?: 'email' | 'url'
  inputMode?: 'numeric' | 'decimal'
}

export type PharmacySection = {
  title: string
  fields: PharmacyFieldDef[]
  switches?: PharmacyBooleanField[]
  /** La sección incluye la lista libre `pharmacy_systems`. */
  systems?: boolean
}

type ManagerPrefix = 'order_manager' | 'order_manager_2' | 'robot_manager' | 'robot_manager_2'

const manager = (prefix: ManagerPrefix): PharmacyFieldDef[] => [
  { name: prefix, md: 4 },
  { name: `${prefix}_phone` as const, md: 4 },
  { name: `${prefix}_email` as const, md: 4, type: 'email' },
]

/** Secciones de la spec §4: generales, titular, responsables, robot y experiencia. */
export const PHARMACY_SECTIONS: PharmacySection[] = [
  {
    title: t.sections.general,
    fields: [
      { name: 'name', md: 6 },
      { name: 'nif', md: 3 },
      { name: 'pharmacy_number', md: 3 },
      { name: 'address', md: 12 },
      { name: 'city', md: 4 },
      { name: 'province', md: 4 },
      { name: 'zip_code', md: 2 },
      { name: 'country', md: 2 },
      { name: 'phone', md: 4 },
      { name: 'website', md: 4, type: 'url' },
      { name: 'iban', md: 4 },
    ],
  },
  {
    title: t.sections.owner,
    fields: [
      { name: 'owner_name', md: 6 },
      { name: 'owner_last_name', md: 6 },
      { name: 'professional_college', md: 6 },
      { name: 'collegiate_number', md: 6 },
      { name: 'owner_phone', md: 6 },
      { name: 'owner_email', md: 6, type: 'email' },
    ],
  },
  {
    title: t.sections.managers,
    fields: [
      ...manager('order_manager'),
      ...manager('order_manager_2'),
      ...manager('robot_manager'),
      ...manager('robot_manager_2'),
    ],
  },
  {
    title: t.sections.robot,
    switches: ['has_robot', 'has_robot_space'],
    fields: [{ name: 'robot_space_area', md: 4, inputMode: 'decimal' }],
  },
  {
    title: t.sections.experience,
    switches: ['has_spd_experience', 'has_center_management_experience'],
    systems: true,
    fields: [
      { name: 'num_technicians', md: 4, inputMode: 'numeric' },
      { name: 'num_pharmacists', md: 4, inputMode: 'numeric' },
      { name: 'num_spd_patients', md: 4, inputMode: 'numeric' },
      { name: 'current_system', md: 6 },
    ],
  },
]
```

`web/src/features/pharmacies/PharmacyForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import {
  Autocomplete,
  Button,
  Card,
  CardContent,
  FormControlLabel,
  Grid,
  Stack,
  Switch,
  TextField,
  Typography,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { Controller, useForm } from 'react-hook-form'

import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import { fieldError } from '@/lib/forms/fields'

import { useCreatePharmacy, useUpdatePharmacy } from './api'
import { PHARMACY_FIELDS, pharmacySchema, toPharmacyPayload, type PharmacyInput } from './schemas'
import { PHARMACY_SECTIONS } from './sections'

const t = es.pharmacies

type Props = { defaultValues: PharmacyInput; pharmacyId?: number }

export function PharmacyForm({ defaultValues, pharmacyId }: Props) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { update } = useSession()
  const create = useCreatePharmacy()
  const save = useUpdatePharmacy(pharmacyId ?? 0)
  const [limitMessage, setLimitMessage] = useState<string | null>(null)
  const { register, control, handleSubmit, formState, setError } = useForm<PharmacyInput>({
    resolver: zodResolver(pharmacySchema),
    defaultValues,
  })
  const editing = pharmacyId !== undefined

  const onSubmit = handleSubmit(async values => {
    setLimitMessage(null)

    try {
      const payload = toPharmacyPayload(values)
      const pharmacy = editing ? await save.mutateAsync(payload) : await create.mutateAsync(payload)
      // La sesión guarda las farmacias del usuario (inicio, formulario de usuarios): se refresca.
      void update()
      enqueueSnackbar(editing ? t.updated : t.created, { variant: 'success' })
      router.push(`/farmacias/${pharmacy.id}`)
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'PLAN_LIMIT_REACHED') setLimitMessage(apiError.message)
      else if (!applyFieldErrors(apiError, setError, PHARMACY_FIELDS))
        enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  const systemsError = fieldError(formState.errors, 'pharmacy_systems')

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      {limitMessage && <PlanLimitNotice message={limitMessage} />}
      {PHARMACY_SECTIONS.map(section => (
        <Card key={section.title}>
          <CardContent>
            <Typography variant="h3" mb={2}>
              {section.title}
            </Typography>
            <Grid container spacing={2}>
              {section.switches?.map(name => (
                <Grid key={name} size={{ xs: 12, md: 6 }}>
                  <Controller
                    name={name}
                    control={control}
                    render={({ field }) => (
                      <FormControlLabel
                        label={t.fields[name]}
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
              ))}
              {section.fields.map(def => {
                const message = fieldError(formState.errors, def.name)

                return (
                  <Grid key={def.name} size={{ xs: 12, md: def.md }}>
                    <TextField
                      label={t.fields[def.name]}
                      type={def.type}
                      slotProps={{ htmlInput: def.inputMode ? { inputMode: def.inputMode } : undefined }}
                      {...register(def.name)}
                      error={!!message}
                      helperText={message}
                    />
                  </Grid>
                )
              })}
              {section.systems && (
                <Grid size={{ xs: 12 }}>
                  <Controller
                    name="pharmacy_systems"
                    control={control}
                    render={({ field }) => (
                      <Autocomplete
                        multiple
                        freeSolo
                        options={[]}
                        value={field.value}
                        onChange={(_, value) => field.onChange(value.map(item => item.trim()).filter(Boolean))}
                        onBlur={field.onBlur}
                        renderInput={params => (
                          <TextField
                            {...params}
                            label={t.fields.pharmacy_systems}
                            error={!!systemsError}
                            helperText={systemsError ?? t.systemsHelp}
                          />
                        )}
                      />
                    )}
                  />
                </Grid>
              )}
            </Grid>
          </CardContent>
        </Card>
      ))}
      <Stack direction="row" justifyContent="flex-end" spacing={2}>
        <Button component={Link} href={editing ? `/farmacias/${pharmacyId}` : '/farmacias'}>
          {es.common.cancel}
        </Button>
        <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
          {es.common.save}
        </Button>
      </Stack>
    </Stack>
  )
}
```

`web/src/features/pharmacies/PharmacySummary.tsx`:

```tsx
'use client'

import { Card, CardContent, Grid, Stack, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { Pharmacy } from '@/lib/api/types'

import { PHARMACY_SECTIONS } from './sections'

const t = es.pharmacies

function display(value: unknown): string {
  if (typeof value === 'boolean') return value ? es.common.yes : es.common.no
  if (value === null || value === undefined || value === '') return es.common.empty

  return String(value)
}

function Item({ label, value }: { label: string; value: string }) {
  return (
    <Grid size={{ xs: 12, sm: 6, md: 4 }}>
      <Typography component="dt" variant="body2" color="text.secondary">
        {label}
      </Typography>
      <Typography component="dd" sx={{ m: 0, overflowWrap: 'anywhere' }}>
        {value}
      </Typography>
    </Grid>
  )
}

export function PharmacySummary({ pharmacy }: { pharmacy: Pharmacy }) {
  return (
    <Stack spacing={2}>
      {PHARMACY_SECTIONS.map(section => (
        <Card key={section.title}>
          <CardContent>
            <Typography variant="h3" mb={2}>
              {section.title}
            </Typography>
            <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
              {section.switches?.map(name => (
                <Item key={name} label={t.fields[name]} value={display(pharmacy[name])} />
              ))}
              {section.fields.map(field => (
                <Item key={field.name} label={t.fields[field.name]} value={display(pharmacy[field.name])} />
              ))}
              {section.systems && (
                <Item
                  label={t.fields.pharmacy_systems}
                  value={display(pharmacy.pharmacy_systems.join(', '))}
                />
              )}
            </Grid>
          </CardContent>
        </Card>
      ))}
    </Stack>
  )
}
```

`web/src/features/pharmacies/PharmacyDetail.tsx`:

```tsx
'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import { Button, CircularProgress, Stack, Tab, Tabs, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { FileList } from '@/features/files/FileList'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { usePermissions } from '@/lib/auth/usePermissions'

import { useDeletePharmacy, usePharmacy } from './api'
import { PharmacySummary } from './PharmacySummary'

const t = es.pharmacies

type PharmacyTab = 'summary' | 'users' | 'documents'

export function PharmacyDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { update } = useSession()
  const { can } = usePermissions()
  const { data: pharmacy, isPending, error, refetch } = usePharmacy(id)
  const remove = useDeletePharmacy(id)
  const [tab, setTab] = useState<PharmacyTab>('summary')
  const [confirming, setConfirming] = useState(false)

  if (isPending) return <CircularProgress />
  if (error || !pharmacy) return <LoadError error={error} onRetry={refetch} />

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      void update()
      enqueueSnackbar(t.deleted, { variant: 'success' })
      router.push('/farmacias')
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      setConfirming(false)
    }
  }

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', sm: 'row' }}
        justifyContent="space-between"
        alignItems={{ sm: 'center' }}
        spacing={2}
      >
        <Typography variant="h1">{pharmacy.name}</Typography>
        <Stack direction="row" spacing={1}>
          {can('pharmacies.update') && (
            <Button component={Link} href={`/farmacias/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {can('pharmacies.delete') && (
            <Button variant="outlined" color="error" startIcon={<DeleteOutline />} onClick={() => setConfirming(true)}>
              {es.common.delete}
            </Button>
          )}
        </Stack>
      </Stack>
      <Tabs
        value={tab}
        onChange={(_, value: PharmacyTab) => setTab(value)}
        variant="scrollable"
        allowScrollButtonsMobile
      >
        <Tab value="summary" label={t.tabs.summary} />
        <Tab value="documents" label={t.tabs.documents} />
      </Tabs>
      {tab === 'summary' && <PharmacySummary pharmacy={pharmacy} />}
      {tab === 'documents' && (
        <FileList
          endpoint={`/pharmacies/${id}/files`}
          canUpload={can('pharmacies.update')}
          canDelete={can('pharmacies.update')}
        />
      )}
      <ConfirmDialog
        open={confirming}
        title={t.deleteTitle}
        message={t.deleteConfirm(pharmacy.name)}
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

`web/src/features/pharmacies/PharmacyEditView.tsx`:

```tsx
'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'

import { usePharmacy } from './api'
import { PharmacyForm } from './PharmacyForm'
import { pharmacyToForm } from './schemas'

export function PharmacyEditView({ id }: { id: number }) {
  const { data: pharmacy, isPending, error, refetch } = usePharmacy(id)

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.pharmacies.edit}</Typography>
      {isPending ? (
        <CircularProgress />
      ) : error || !pharmacy ? (
        <LoadError error={error} onRetry={refetch} />
      ) : (
        <PharmacyForm key={pharmacy.id} pharmacyId={pharmacy.id} defaultValues={pharmacyToForm(pharmacy)} />
      )}
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/farmacias/nueva/page.tsx`:

```tsx
import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { PharmacyForm } from '@/features/pharmacies/PharmacyForm'
import { emptyPharmacy } from '@/features/pharmacies/schemas'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.pharmacies.new }

export default async function NewPharmacyPage() {
  await requireTenantPermission('pharmacies.create')

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.pharmacies.new}</Typography>
      <PharmacyForm defaultValues={emptyPharmacy} />
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/farmacias/[id]/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { PharmacyDetail } from '@/features/pharmacies/PharmacyDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.pharmacies.detailTitle }

export default async function PharmacyPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('pharmacies.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <PharmacyDetail id={id} />
}
```

`web/src/app/(app)/(main)/farmacias/[id]/editar/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { PharmacyEditView } from '@/features/pharmacies/PharmacyEditView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.pharmacies.edit }

export default async function EditPharmacyPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('pharmacies.update')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <PharmacyEditView id={id} />
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

**Notas para quien implemente:**
- Si `pharmacy[name]` en `PharmacySummary` da error de tipos, es que alguna clave de `PharmacyInput` no existe en `Pharmacy`: hay que corregir el tipo, no castear.
- Si Testing Library no encuentra el `Switch` por `getByLabelText`, comprobar que `FormControlLabel` envuelve el `Switch` (asocia la etiqueta al `input`); no añadir `aria-label` duplicados.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): formulario y ficha de farmacias con documentos

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 5: Usuarios (I): listado, formulario y reactivación de un usuario desactivado

**Archivos:**
- Crear:
  - `web/src/lib/auth/roles.ts`
  - `web/src/features/roles/api.ts` (solo `roleKeys` y `useRoles`; la tarea 7 lo amplía)
  - `web/src/features/users/api.ts`, `web/src/features/users/format.ts`, `web/src/features/users/inactive.ts`
  - `web/src/features/users/schemas.ts`
  - `web/src/features/users/UsersTable.tsx`, `web/src/features/users/UserForm.tsx`, `web/src/features/users/ReactivateDialog.tsx`
  - `web/src/app/(app)/(main)/usuarios/page.tsx`, `web/src/app/(app)/(main)/usuarios/nuevo/page.tsx`
- Modificar:
  - `web/src/lib/api/errors.ts` (`ApiError.details`)
  - `web/src/lib/api/types.ts` (`TenantUser`, `UserPayload`, `Role`)
  - `web/src/test/fixtures.ts` (`makeUser`)
  - `web/src/features/navigation/nav.ts`, `web/src/i18n/es.ts` (`nav.users`, `users`)
- Test:
  - `web/src/lib/api/errors.test.ts`, `web/src/features/users/inactive.test.ts`, `web/src/features/users/schemas.test.ts`
  - `web/src/features/users/UsersTable.test.tsx`, `web/src/features/users/UserForm.test.tsx`, `web/src/features/users/ReactivateDialog.test.tsx`
  - `web/src/features/navigation/nav.test.ts`

**Interfaces:**
- Consume: `useServerList`, `DataTable`, `FilterSelect`, `LinkCell` (tarea 1); `PlanLimitNotice`, `pharmacyKeys`, `requireTenantPermission`, `makeAccount` (tarea 3); `requiredString`, `optionalString`, `requiredEmail`, `emptyToNull` (tarea 4).
- Produce:
  - `ApiError.details: Record<string, unknown>` (el objeto `errors` de la respuesta tal cual, aunque no sean errores de campo).
  - Tipos `TenantUser`, `UserPayload` y `Role` (véase el contrato).
  - `OWNER_ROLE = 'Titular'`.
  - `roleKeys = { all, list, detail(id), catalog }`, `useRoles({ enabled? })`.
  - `UserFilters = { role: string; pharmacy: string; active: '' | 'true' | 'false' }`, `userKeys = { all, lists, list(params), detail(id) }`, `useUsers(params)`, `useUser(id)`, `useCreateUser()`, `useUpdateUser(id)`, `useUserAction()` (`mutateAsync({ id, action: 'activate' | 'deactivate' | 'resend-invite' }) → TenantUser | null`), `useDeleteUser(id)`.
  - `fullName(user: { name: string; last_name: string | null }): string`.
  - `inactiveUserFrom(error: ApiError): { userId: number; name: string } | null`.
  - `buildUserSchema({ requirePharmacy })`, `type UserInput`, `UserTextField`, `emptyUser`, `USER_FIELDS`, `userToForm(user)`, `toUserPayload(values)`.
  - `<UsersTable pharmacyId? />` (con `pharmacyId`, sin título ni filtro de farmacia: para la pestaña de la farmacia), `<UserForm user? />`, `<ReactivateDialog user onClose />`.
  - `makeUser(overrides?)` en `@/test/fixtures`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

Añadir a `web/src/lib/api/errors.test.ts`:

```ts
  it('conserva en details los errores que no son de campo (USER_EXISTS_INACTIVE)', () => {
    const error = toApiError(
      axiosErrorWith(409, {
        message: 'Ya existe un usuario desactivado con ese email.',
        code: 'USER_EXISTS_INACTIVE',
        errors: { user_id: 5, name: 'Ana López' },
      })
    )

    expect(error.fieldErrors).toEqual({})
    expect(error.details).toEqual({ user_id: 5, name: 'Ana López' })
  })
```

Añadir a `web/src/test/fixtures.ts` (y `TenantUser` al import de tipos):

```ts
export function makeUser(overrides: Partial<TenantUser> = {}): TenantUser {
  return {
    id: 2,
    name: 'Luis',
    last_name: 'Pérez',
    email: 'luis@farmacia.com',
    dni: null,
    phone: null,
    address: null,
    city: null,
    province: null,
    zip_code: null,
    role: 'Farmacéutico',
    pharmacies: [{ id: 10, name: 'Farmacia Centro' }],
    active: true,
    last_login_at: null,
    avatar_url: null,
    has_password: true,
    created_at: '2026-10-01T10:00:00Z',
    ...overrides,
  }
}
```

`web/src/features/users/inactive.test.ts`:

```ts
import { ApiError } from '@/lib/api/errors'

import { inactiveUserFrom } from './inactive'

describe('inactiveUserFrom', () => {
  it('lee el usuario desactivado del 409', () => {
    const error = new ApiError(409, 'USER_EXISTS_INACTIVE', 'x', {}, { user_id: 5, name: 'Ana López' })

    expect(inactiveUserFrom(error)).toEqual({ userId: 5, name: 'Ana López' })
  })

  it('admite también el formato de errores de validación (listas)', () => {
    const error = new ApiError(409, 'USER_EXISTS_INACTIVE', 'x', {}, { user_id: ['5'], name: ['Ana'] })

    expect(inactiveUserFrom(error)).toEqual({ userId: 5, name: 'Ana' })
  })

  it('devuelve null con cualquier otro error o sin datos', () => {
    expect(inactiveUserFrom(new ApiError(409, 'RESOURCE_IN_USE', 'x'))).toBeNull()
    expect(inactiveUserFrom(new ApiError(409, 'USER_EXISTS_INACTIVE', 'x'))).toBeNull()
  })
})
```

`web/src/features/users/schemas.test.ts`:

```ts
import { es } from '@/i18n/es'
import { makeUser } from '@/test/fixtures'

import { buildUserSchema, emptyUser, toUserPayload, userToForm } from './schemas'

const valid = { ...emptyUser, name: 'Luis', email: ' luis@farmacia.com ', role: 'Técnico' }

describe('esquema de usuario', () => {
  it('sin pharmacies.access_all exige al menos una farmacia', () => {
    const result = buildUserSchema({ requirePharmacy: true }).safeParse(valid)

    expect(result.error?.issues[0]).toMatchObject({ path: ['pharmacy_ids'], message: es.users.pharmacyRequired })
    expect(buildUserSchema({ requirePharmacy: false }).safeParse(valid).success).toBe(true)
  })

  it('exige nombre, email válido y rol', () => {
    const result = buildUserSchema({ requirePharmacy: false }).safeParse({ ...emptyUser, email: 'luis@' })
    const paths = (result.error?.issues ?? []).map(issue => issue.path.join('.'))

    expect(paths).toEqual(expect.arrayContaining(['name', 'email', 'role']))
  })

  it('userToForm y toUserPayload: vacíos como null y farmacias como ids', () => {
    const form = userToForm(makeUser({ dni: '12345678Z' }))

    expect(form).toMatchObject({ name: 'Luis', last_name: 'Pérez', dni: '12345678Z', phone: '', pharmacy_ids: [10] })
    expect(toUserPayload(form)).toEqual({
      name: 'Luis',
      last_name: 'Pérez',
      email: 'luis@farmacia.com',
      dni: '12345678Z',
      phone: null,
      address: null,
      city: null,
      province: null,
      zip_code: null,
      role: 'Farmacéutico',
      pharmacy_ids: [10],
    })
  })
})
```

`web/src/features/users/UsersTable.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeUser } from '@/test/fixtures'

import type { UserListParams } from './api'
import { UsersTable } from './UsersTable'

const useUsers = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update: vi.fn() }) }))
vi.mock('@/features/roles/api', () => ({
  useRoles: () => ({ data: [{ id: 2, name: 'Farmacéutico', protected: false, users_count: 1, assignable: true }] }),
}))
vi.mock('./api', () => ({ useUsers: (params: UserListParams) => useUsers(params) }))

const t = es.users
const lastParams = () => useUsers.mock.calls.at(-1)?.[0] as UserListParams
const label = (text: string) => new RegExp(`^${text}`)

async function pick(field: string, option: string) {
  await userEvent.click(screen.getByRole('combobox', { name: label(field) }))
  await userEvent.click(screen.getByRole('option', { name: option }))
}

describe('UsersTable', () => {
  beforeEach(() => {
    useUsers.mockReset()
    useUsers.mockReturnValue({
      data: { data: [makeUser({ id: 7 })], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
    account = makeAccount({ permissions: ['users.view', 'users.create'] })
  })

  it('enlaza cada usuario a su ficha y muestra rol, farmacias y estado', () => {
    render(<UsersTable />)

    expect(screen.getByRole('link', { name: 'Luis Pérez' })).toHaveAttribute('href', '/usuarios/7')
    expect(screen.getByText('Farmacia Centro')).toBeInTheDocument()
    expect(screen.getByText(t.active)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.new })).toHaveAttribute('href', '/usuarios/nuevo')
  })

  it('solo permite ordenar por las columnas que admite la API', () => {
    render(<UsersTable />)

    const sortable = screen
      .getAllByRole('columnheader')
      .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
      .map(header => header.getAttribute('data-field'))

    expect(sortable).toEqual(['name', 'email', 'last_login_at', 'created_at'])
  })

  it('filtra por rol, farmacia y estado en el servidor', async () => {
    render(<UsersTable />)

    await pick(t.fields.role, 'Farmacéutico')
    await pick(t.filterPharmacy, 'Farmacia Centro')
    await pick(es.common.status, t.activeFilter.inactive)

    expect(lastParams()).toMatchObject({ page: 1, filters: { role: 'Farmacéutico', pharmacy: '10', active: 'false' } })
  })

  it('dentro de una farmacia fija su filtro y no muestra título ni filtro de farmacia', () => {
    render(<UsersTable pharmacyId={10} />)

    expect(lastParams().filters.pharmacy).toBe('10')
    expect(screen.queryByRole('heading', { name: t.title })).not.toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: label(t.filterPharmacy) })).not.toBeInTheDocument()
  })
})
```

`web/src/features/users/UserForm.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeUser } from '@/test/fixtures'

import { UserForm } from './UserForm'

const push = vi.fn()
const create = vi.fn()
const save = vi.fn()
const runAction = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/roles/api', () => ({
  useRoles: () => ({
    data: [
      { id: 1, name: 'Titular', protected: true, users_count: 1, assignable: false },
      { id: 2, name: 'Farmacéutico', protected: false, users_count: 0, assignable: true },
      { id: 3, name: 'Administración', protected: false, users_count: 1, assignable: false },
    ],
  }),
}))
vi.mock('./api', () => ({
  useCreateUser: () => ({ mutateAsync: create }),
  useUpdateUser: () => ({ mutateAsync: save }),
  useUserAction: () => ({ mutateAsync: runAction, isPending: false }),
}))

const t = es.users
const label = (text: string) => new RegExp(`^${text}`)
const submit = () => userEvent.click(screen.getByRole('button', { name: es.common.save }))

async function fillRequired() {
  await userEvent.type(screen.getByRole('textbox', { name: t.fields.name }), 'Luis')
  await userEvent.type(screen.getByRole('textbox', { name: t.fields.email }), 'luis@farmacia.com')
  await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.role) }))
  await userEvent.click(screen.getByRole('option', { name: 'Farmacéutico' }))
}

async function pickPharmacy(name: string) {
  await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.pharmacies) }))
  await userEvent.click(screen.getByRole('option', { name }))
  await userEvent.keyboard('{Escape}')
}

describe('UserForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({
      permissions: ['users.create', 'users.update', 'pharmacies.access_all', 'billing.manage'],
    })
  })

  it('crea el usuario con rol y farmacias y lleva a su ficha', async () => {
    create.mockResolvedValue(makeUser({ id: 9 }))
    render(<UserForm />)

    await fillRequired()
    await pickPharmacy('Farmacia Centro')
    await submit()

    expect(create).toHaveBeenCalledWith(
      expect.objectContaining({
        name: 'Luis',
        last_name: null,
        email: 'luis@farmacia.com',
        role: 'Farmacéutico',
        pharmacy_ids: [10],
      })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.created, { variant: 'success' })
    expect(push).toHaveBeenCalledWith('/usuarios/9')
  })

  it('si el email es de un usuario desactivado ofrece reactivarlo y lleva a su ficha', async () => {
    create.mockRejectedValue(new ApiError(409, 'USER_EXISTS_INACTIVE', 'x', {}, { user_id: 5, name: 'Ana López' }))
    runAction.mockResolvedValue(makeUser({ id: 5 }))
    render(<UserForm />)

    await fillRequired()
    await submit()

    expect(await screen.findByText(t.reactivateBody('Ana López'))).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.reactivate }))

    expect(runAction).toHaveBeenCalledWith({ id: 5, action: 'activate' })
    expect(push).toHaveBeenCalledWith('/usuarios/5')
  })

  it('sin pharmacies.access_all exige una de sus farmacias', async () => {
    account = makeAccount({ roles: ['Farmacéutico'], permissions: ['users.create'] })
    render(<UserForm />)

    await fillRequired()
    await submit()

    expect(await screen.findByText(t.pharmacyRequired)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('solo ofrece los roles que la API marca como asignables', async () => {
    account = makeAccount({ roles: ['Farmacéutico'], permissions: ['users.create', 'pharmacies.access_all'] })
    render(<UserForm />)

    await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.role) }))

    expect(screen.getByRole('option', { name: 'Farmacéutico' })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Titular' })).not.toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Administración' })).not.toBeInTheDocument()
  })

  it('nadie cambia su propio rol', () => {
    render(<UserForm user={makeUser({ id: account.user.id, role: 'Titular' })} />)

    expect(screen.getByRole('combobox', { name: label(t.fields.role) })).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getByText(t.ownRoleLocked)).toBeInTheDocument()
  })

  it('conserva, desactivadas, las farmacias del usuario que no gestiono', async () => {
    account = makeAccount({ roles: ['Farmacéutico'], permissions: ['users.update'] })
    const user = makeUser({
      id: 7,
      pharmacies: [
        { id: 10, name: 'Farmacia Centro' },
        { id: 20, name: 'Farmacia Norte' },
      ],
    })
    save.mockResolvedValue(user)
    render(<UserForm user={user} />)

    await userEvent.click(screen.getByRole('combobox', { name: label(t.fields.pharmacies) }))
    expect(screen.getByRole('option', { name: label('Farmacia Norte') })).toHaveAttribute('aria-disabled', 'true')
    await userEvent.keyboard('{Escape}')
    await submit()

    expect(save).toHaveBeenCalledWith(expect.objectContaining({ pharmacy_ids: [10, 20] }))
  })

  it('al editarse a uno mismo refresca la sesión', async () => {
    const me = makeUser({ id: account.user.id, role: 'Titular' })
    save.mockResolvedValue(me)
    render(<UserForm user={me} />)

    await submit()

    expect(save).toHaveBeenCalled()
    expect(update).toHaveBeenCalled()
  })

  it('sin plazas de trabajadores muestra el aviso con el enlace a Mi suscripción', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'PLAN_LIMIT_REACHED', 'Has alcanzado el máximo de trabajadores de tu plan.')
    )
    render(<UserForm />)

    await fillRequired()
    await submit()

    expect(await screen.findByText('Has alcanzado el máximo de trabajadores de tu plan.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
  })
})
```

`web/src/features/users/ReactivateDialog.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { ReactivateDialog } from './ReactivateDialog'

const push = vi.fn()
const runAction = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }))
vi.mock('./api', () => ({ useUserAction: () => ({ mutateAsync: runAction, isPending: false }) }))

const t = es.users
const user = { userId: 5, name: 'Ana López' }

describe('ReactivateDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ permissions: ['users.update', 'billing.manage'] })
  })

  it('pregunta por el usuario desactivado por su nombre', () => {
    render(<ReactivateDialog user={user} onClose={vi.fn()} />)

    expect(screen.getByText('Este email es de Ana López, que está desactivado. ¿Reactivarlo?')).toBeInTheDocument()
  })

  it('sin plazas libres muestra el límite con enlace y no navega', async () => {
    runAction.mockRejectedValue(new ApiError(422, 'PLAN_LIMIT_REACHED', 'Sin plazas libres.'))
    render(<ReactivateDialog user={user} onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.reactivate }))

    expect(await screen.findByText('Sin plazas libres.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
    expect(push).not.toHaveBeenCalled()
  })

  it('cualquier otro error se muestra dentro del diálogo', async () => {
    runAction.mockRejectedValue(new ApiError(403, 'FORBIDDEN', 'No puedes gestionar a este usuario.'))
    render(<ReactivateDialog user={user} onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: t.reactivate }))

    expect(await screen.findByText('No puedes gestionar a este usuario.')).toBeInTheDocument()
  })
})
```

En `web/src/features/navigation/nav.test.ts`, sustituir la prueba «el menú de cliente…» por:

```ts
  it('el menú de cliente enseña cada módulo solo con su permiso', () => {
    expect(filterNav(tenantNav, []).map(i => i.href)).toEqual(['/'])
    expect(filterNav(tenantNav, ['pharmacies.view', 'users.view', 'billing.manage']).map(i => i.href)).toEqual([
      '/',
      '/farmacias',
      '/usuarios',
      '/suscripcion',
    ])
  })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/lib/api/errors.test.ts src/features/users src/features/navigation`
Resultado esperado: FAIL con `Failed to resolve import "./inactive"`, `"./schemas"`, `"./UsersTable"`, `"./UserForm"` y `"./ReactivateDialog"`; la prueba de `details` falla porque la propiedad no existe.

- [ ] **Paso 3: Implementar**

En `web/src/lib/api/errors.ts`:
- añadir un quinto parámetro al constructor de `ApiError`, después de `fieldErrors`:

```ts
    /** El objeto `errors` de la respuesta tal cual; algunos códigos (USER_EXISTS_INACTIVE) traen datos, no campos. */
    public readonly details: Record<string, unknown> = {}
```

- añadir la función:

```ts
function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}
```

- en `toApiError`, sustituir el `return new ApiError(...)` de la respuesta HTTP por:

```ts
    return new ApiError(
      error.response.status,
      typeof body.code === 'string' ? body.code : 'HTTP_ERROR',
      typeof body.message === 'string' ? body.message : es.errors.generic,
      isFieldErrors(body.errors) ? body.errors : {},
      isRecord(body.errors) ? body.errors : {}
    )
```

En `web/src/lib/api/types.ts` añadir:

```ts
export type TenantUser = {
  id: number
  name: string
  last_name: string | null
  email: string
  dni: string | null
  phone: string | null
  address: string | null
  city: string | null
  province: string | null
  zip_code: string | null
  /** Nombre del rol (uno por usuario). */
  role: string | null
  pharmacies: { id: number; name: string }[]
  active: boolean
  last_login_at: string | null
  avatar_url: string | null
  /** Si ya creó su contraseña (si no, se le puede reenviar la invitación). */
  has_password: boolean
  created_at: string
}

export type UserPayload = {
  name: string
  last_name: string | null
  email: string
  dni: string | null
  phone: string | null
  address: string | null
  city: string | null
  province: string | null
  zip_code: string | null
  role: string
  pharmacy_ids: number[]
}

export type Role = {
  id: number
  name: string
  protected: boolean
  users_count: number
  /** Si quien pide puede dar este rol a un usuario (rol Titular y techo de privilegios de la API). */
  assignable: boolean
  /** Ausente si quien pide no tiene `roles.manage`. */
  permissions?: string[]
}
```

`web/src/lib/auth/roles.ts`:

```ts
/** Rol protegido con todos los permisos (spec de fase 1 y §3.3 del hito 3). */
export const OWNER_ROLE = 'Titular'
```

`web/src/features/roles/api.ts`:

```ts
'use client'

import { useQuery } from '@tanstack/react-query'

import type { Role } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export const roleKeys = {
  all: ['roles'] as const,
  list: ['roles', 'list'] as const,
  detail: (id: number) => ['roles', 'detail', id] as const,
  catalog: ['roles', 'catalog'] as const,
}

/** Con `users.create`/`users.update` sin `roles.manage`, la API la devuelve sin `permissions`. */
export function useRoles({ enabled = true }: { enabled?: boolean } = {}) {
  const api = useApi()

  return useQuery({
    queryKey: roleKeys.list,
    queryFn: async () => (await api.get<{ data: Role[] }>('/roles')).data.data,
    enabled,
  })
}
```

`web/src/features/users/format.ts`:

```ts
export function fullName(user: { name: string; last_name: string | null }): string {
  return [user.name, user.last_name].filter(Boolean).join(' ')
}
```

`web/src/features/users/inactive.ts`:

```ts
import type { ApiError } from '@/lib/api/errors'

export type InactiveUser = { userId: number; name: string }

const first = (value: unknown): unknown => (Array.isArray(value) ? value[0] : value)

/** Datos del 409 USER_EXISTS_INACTIVE (spec §3.7): el usuario desactivado que ya tiene ese email. */
export function inactiveUserFrom(error: ApiError): InactiveUser | null {
  if (error.status !== 409 || error.code !== 'USER_EXISTS_INACTIVE') return null

  const id = first(error.details.user_id)
  const name = first(error.details.name)
  const userId = typeof id === 'number' ? id : typeof id === 'string' && /^\d+$/.test(id) ? Number(id) : null

  return userId !== null && typeof name === 'string' ? { userId, name } : null
}
```

`web/src/features/users/schemas.ts`:

```ts
import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import type { TenantUser, UserPayload } from '@/lib/api/types'
import { emptyToNull, optionalString, requiredEmail, requiredString } from '@/lib/forms/fields'

/** Sin `pharmacies.access_all` hay que asignar al menos una farmacia propia (spec §2). */
export function buildUserSchema({ requirePharmacy }: { requirePharmacy: boolean }) {
  const pharmacies = z.array(z.number().int().positive())

  return z.object({
    name: requiredString(),
    last_name: optionalString(),
    email: requiredEmail,
    dni: optionalString(20),
    phone: optionalString(30),
    address: optionalString(),
    city: optionalString(100),
    province: optionalString(100),
    zip_code: optionalString(10),
    role: z.string().min(1, es.validation.required),
    pharmacy_ids: requirePharmacy ? pharmacies.min(1, es.users.pharmacyRequired) : pharmacies,
  })
}
export type UserInput = z.infer<ReturnType<typeof buildUserSchema>>

export type UserTextField = 'name' | 'last_name' | 'email' | 'dni' | 'phone' | 'address' | 'city' | 'province' | 'zip_code'

export const emptyUser: UserInput = {
  name: '',
  last_name: '',
  email: '',
  dni: '',
  phone: '',
  address: '',
  city: '',
  province: '',
  zip_code: '',
  role: '',
  pharmacy_ids: [],
}

export const USER_FIELDS = [
  'name',
  'last_name',
  'email',
  'dni',
  'phone',
  'address',
  'city',
  'province',
  'zip_code',
  'role',
  'pharmacy_ids',
] as const satisfies readonly Path<UserInput>[]

export function userToForm(user: TenantUser): UserInput {
  return {
    name: user.name,
    last_name: user.last_name ?? '',
    email: user.email,
    dni: user.dni ?? '',
    phone: user.phone ?? '',
    address: user.address ?? '',
    city: user.city ?? '',
    province: user.province ?? '',
    zip_code: user.zip_code ?? '',
    role: user.role ?? '',
    pharmacy_ids: user.pharmacies.map(pharmacy => pharmacy.id),
  }
}

export function toUserPayload(values: UserInput): UserPayload {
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
  }
}
```

`web/src/features/users/api.ts`:

```ts
'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { pharmacyKeys } from '@/features/pharmacies/api'
import { toListQuery, type ListParams } from '@/lib/api/list'
import type { Paginated, TenantUser, UserPayload } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export type UserFilters = { role: string; pharmacy: string; active: '' | 'true' | 'false' }
export type UserListParams = ListParams<UserFilters>
export type UserAction = 'activate' | 'deactivate' | 'resend-invite'

export const userKeys = {
  all: ['users'] as const,
  lists: ['users', 'list'] as const,
  list: (params: UserListParams) => [...userKeys.lists, params] as const,
  detail: (id: number) => ['users', 'detail', id] as const,
}

export function useUsers(params: UserListParams) {
  const api = useApi()

  return useQuery({
    queryKey: userKeys.list(params),
    queryFn: async () => (await api.get<Paginated<TenantUser>>('/users', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

export function useUser(id: number) {
  const api = useApi()

  return useQuery({
    queryKey: userKeys.detail(id),
    queryFn: async () => (await api.get<{ data: TenantUser }>(`/users/${id}`)).data.data,
  })
}

export function useCreateUser() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: UserPayload) => (await api.post<{ data: TenantUser }>('/users', payload)).data.data,
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
      // El listado de farmacias muestra cuántos usuarios tiene cada una.
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.all })
    },
  })
}

export function useUpdateUser(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: UserPayload) =>
      (await api.put<{ data: TenantUser }>(`/users/${id}`, payload)).data.data,
    onSuccess: user => {
      queryClient.setQueryData(userKeys.detail(id), user)
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.all })
    },
  })
}

export function useUserAction() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async ({ id, action }: { id: number; action: UserAction }) => {
      const response = await api.post<{ data: TenantUser } | ''>(`/users/${id}/${action}`)

      if (action === 'resend-invite') return null

      return typeof response.data === 'object' ? response.data.data : null
    },
    onSuccess: (user, { id }) => {
      if (user) queryClient.setQueryData(userKeys.detail(id), user)
      else void queryClient.invalidateQueries({ queryKey: userKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
    },
  })
}

export function useDeleteUser(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/users/${id}`)
    },
    onSuccess: () => {
      queryClient.removeQueries({ queryKey: userKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.all })
    },
  })
}
```

En `web/src/i18n/es.ts`:
- en `nav`, añadir `users: 'Usuarios',`;
- tras `pharmacies`, añadir:

```ts
  users: {
    title: 'Usuarios',
    detailTitle: 'Usuario',
    new: 'Nuevo usuario',
    edit: 'Editar usuario',
    fields: {
      name: 'Nombre',
      last_name: 'Apellidos',
      email: 'Email',
      dni: 'DNI',
      phone: 'Teléfono',
      address: 'Dirección',
      city: 'Ciudad',
      province: 'Provincia',
      zip_code: 'Código postal',
      role: 'Rol',
      pharmacies: 'Farmacias',
    },
    sections: { personal: 'Datos personales', access: 'Acceso' },
    filterPharmacy: 'Farmacia',
    activeFilter: { active: 'Activos', inactive: 'Desactivados' },
    active: 'Activo',
    inactive: 'Desactivado',
    lastLogin: 'Último acceso',
    neverLoggedIn: 'Nunca',
    pendingPassword: 'Sin contraseña',
    emailHelp: 'Recibirá un email para crear su contraseña.',
    pharmacyRequired: 'Asigna al menos una de tus farmacias.',
    ownRoleLocked: 'No puedes cambiar tu propio rol.',
    foreignPharmacy: 'no la gestionas',
    noRole: 'Sin rol',
    noPharmacies: 'Sin farmacias asignadas.',
    data: 'Datos',
    privateDocuments: 'Documentos privados',
    created: 'Usuario creado. Recibirá un email para crear su contraseña.',
    updated: 'Usuario guardado.',
    reactivateTitle: 'Usuario desactivado',
    reactivateBody: (name: string) => `Este email es de ${name}, que está desactivado. ¿Reactivarlo?`,
    reactivate: 'Reactivar',
    reactivated: (name: string) => `${name} vuelve a estar activo.`,
    actions: { activate: 'Activar', deactivate: 'Desactivar', resendInvite: 'Reenviar invitación' },
    done: {
      activate: 'Usuario activado.',
      deactivate: 'Usuario desactivado.',
      'resend-invite': 'Invitación reenviada.',
    },
    deactivateTitle: 'Desactivar usuario',
    deactivateConfirm: (name: string) =>
      `${name} perderá el acceso enseguida y dejará libre su plaza del plan. Su email sigue reservado en tu cuenta por si lo reactivas. ¿Desactivar?`,
    deleteTitle: 'Eliminar usuario',
    deleteConfirm: (name: string) =>
      `Se eliminará a ${name}: perderá el acceso y su email quedará libre para usarse de nuevo, también en otra cuenta. ¿Continuar?`,
    deleted: 'Usuario eliminado.',
  },
```

`web/src/features/users/ReactivateDialog.tsx`:

```tsx
'use client'

import {
  Alert,
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  Stack,
} from '@mui/material'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import { toApiError, type ApiError } from '@/lib/api/errors'

import { useUserAction } from './api'
import type { InactiveUser } from './inactive'

const t = es.users

export function ReactivateDialog({ user, onClose }: { user: InactiveUser | null; onClose: () => void }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const action = useUserAction()
  const [error, setError] = useState<ApiError | null>(null)

  const close = () => {
    setError(null)
    onClose()
  }

  const reactivate = async () => {
    if (!user) return
    setError(null)

    try {
      await action.mutateAsync({ id: user.userId, action: 'activate' })
      enqueueSnackbar(t.reactivated(user.name), { variant: 'success' })
      router.push(`/usuarios/${user.userId}`)
    } catch (e) {
      setError(toApiError(e))
    }
  }

  return (
    <Dialog open={user !== null} onClose={action.isPending ? undefined : close} maxWidth="xs" fullWidth>
      <DialogTitle>{t.reactivateTitle}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          <DialogContentText>{user ? t.reactivateBody(user.name) : ''}</DialogContentText>
          {error &&
            (error.code === 'PLAN_LIMIT_REACHED' ? (
              <PlanLimitNotice message={error.message} />
            ) : (
              <Alert severity="error">{error.message}</Alert>
            ))}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={close} disabled={action.isPending}>
          {es.common.cancel}
        </Button>
        <Button variant="contained" onClick={() => void reactivate()} disabled={action.isPending}>
          {t.reactivate}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
```

`web/src/features/users/UserForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Card, CardContent, Grid, MenuItem, Stack, TextField, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useMemo, useState } from 'react'
import { Controller, useForm } from 'react-hook-form'

import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { useRoles } from '@/features/roles/api'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { TenantUser } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

import { useCreateUser, useUpdateUser } from './api'
import { inactiveUserFrom, type InactiveUser } from './inactive'
import { ReactivateDialog } from './ReactivateDialog'
import {
  buildUserSchema,
  emptyUser,
  toUserPayload,
  USER_FIELDS,
  userToForm,
  type UserInput,
  type UserTextField,
} from './schemas'

const t = es.users

const TEXT_FIELDS: { name: UserTextField; md: number; type?: 'email' }[] = [
  { name: 'name', md: 6 },
  { name: 'last_name', md: 6 },
  { name: 'email', md: 6, type: 'email' },
  { name: 'dni', md: 3 },
  { name: 'phone', md: 3 },
  { name: 'address', md: 12 },
  { name: 'city', md: 5 },
  { name: 'province', md: 5 },
  { name: 'zip_code', md: 2 },
]

/** Alta (`user` ausente) o edición de un usuario. */
export function UserForm({ user }: { user?: TenantUser }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session, update } = useSession()
  const { can } = usePermissions()
  const roles = useRoles()
  const create = useCreateUser()
  const save = useUpdateUser(user?.id ?? 0)
  const [inactive, setInactive] = useState<InactiveUser | null>(null)
  const [limitMessage, setLimitMessage] = useState<string | null>(null)

  const account = session?.account
  const requirePharmacy = !can('pharmacies.access_all')
  const schema = useMemo(() => buildUserSchema({ requirePharmacy }), [requirePharmacy])
  const isSelf = user !== undefined && user.id === account?.user.id

  const { register, control, handleSubmit, formState, setError } = useForm<UserInput>({
    resolver: zodResolver(schema),
    defaultValues: user ? userToForm(user) : emptyUser,
  })

  // Solo los roles que la API deja asignar (rol Titular y techo de privilegios, spec §3.2); el rol actual del usuario
  // editado se deja visible aunque no sea asignable, para que el campo muestre su valor.
  const roleOptions = (roles.data ?? []).filter(role => role.assignable || role.name === user?.role)
  // Las farmacias asignables son las de la sesión (todas con access_all; si no, las propias). La API solo devuelve
  // las del usuario que ve quien consulta y conserva las demás al guardar; si la sesión está desfasada y llega una
  // que no está en ella, se muestra desactivada y se reenvía (la API acepta las que el usuario ya tenía).
  const own = account?.pharmacies ?? []
  const ownIds = new Set(own.map(pharmacy => pharmacy.id))
  const pharmacyOptions = [
    ...own.map(pharmacy => ({ ...pharmacy, foreign: false })),
    ...(user?.pharmacies ?? [])
      .filter(pharmacy => !ownIds.has(pharmacy.id))
      .map(pharmacy => ({ ...pharmacy, foreign: true })),
  ]
  const pharmacyName = (id: number) => pharmacyOptions.find(pharmacy => pharmacy.id === id)?.name ?? `#${id}`

  const onSubmit = handleSubmit(async values => {
    setLimitMessage(null)

    try {
      const payload = toUserPayload(values)
      const saved = user ? await save.mutateAsync(payload) : await create.mutateAsync(payload)
      if (isSelf) void update()
      enqueueSnackbar(user ? t.updated : t.created, { variant: 'success' })
      router.push(`/usuarios/${saved.id}`)
    } catch (error) {
      const apiError = toApiError(error)
      const existing = inactiveUserFrom(apiError)

      if (existing) setInactive(existing)
      else if (apiError.code === 'PLAN_LIMIT_REACHED') setLimitMessage(apiError.message)
      else if (!applyFieldErrors(apiError, setError, USER_FIELDS))
        enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      {limitMessage && <PlanLimitNotice message={limitMessage} />}
      <Card>
        <CardContent>
          <Typography variant="h3" mb={2}>
            {t.sections.personal}
          </Typography>
          <Grid container spacing={2}>
            {TEXT_FIELDS.map(field => (
              <Grid key={field.name} size={{ xs: 12, md: field.md }}>
                <TextField
                  label={t.fields[field.name]}
                  type={field.type}
                  {...register(field.name)}
                  error={!!formState.errors[field.name]}
                  helperText={
                    formState.errors[field.name]?.message ?? (field.name === 'email' && !user ? t.emailHelp : undefined)
                  }
                />
              </Grid>
            ))}
          </Grid>
        </CardContent>
      </Card>
      <Card>
        <CardContent>
          <Typography variant="h3" mb={2}>
            {t.sections.access}
          </Typography>
          <Grid container spacing={2}>
            <Grid size={{ xs: 12, md: 6 }}>
              <Controller
                name="role"
                control={control}
                render={({ field, fieldState }) => (
                  <TextField
                    select
                    label={t.fields.role}
                    value={field.value}
                    onChange={field.onChange}
                    onBlur={field.onBlur}
                    inputRef={field.ref}
                    disabled={isSelf}
                    error={!!fieldState.error}
                    helperText={fieldState.error?.message ?? (isSelf ? t.ownRoleLocked : undefined)}
                  >
                    {roleOptions.map(role => (
                      <MenuItem key={role.id} value={role.name}>
                        {role.name}
                      </MenuItem>
                    ))}
                  </TextField>
                )}
              />
            </Grid>
            <Grid size={{ xs: 12, md: 6 }}>
              <Controller
                name="pharmacy_ids"
                control={control}
                render={({ field, fieldState }) => (
                  <TextField
                    select
                    label={t.fields.pharmacies}
                    value={field.value}
                    onChange={event => {
                      const value: unknown = event.target.value
                      field.onChange(
                        Array.isArray(value) ? value.map(Number) : String(value).split(',').filter(Boolean).map(Number)
                      )
                    }}
                    onBlur={field.onBlur}
                    inputRef={field.ref}
                    error={!!fieldState.error}
                    helperText={fieldState.error?.message}
                    slotProps={{
                      select: {
                        multiple: true,
                        renderValue: selected => (selected as number[]).map(pharmacyName).join(', '),
                      },
                    }}
                  >
                    {pharmacyOptions.map(pharmacy => (
                      <MenuItem key={pharmacy.id} value={pharmacy.id} disabled={pharmacy.foreign}>
                        {pharmacy.foreign ? `${pharmacy.name} (${t.foreignPharmacy})` : pharmacy.name}
                      </MenuItem>
                    ))}
                  </TextField>
                )}
              />
            </Grid>
          </Grid>
        </CardContent>
      </Card>
      <Stack direction="row" justifyContent="flex-end" spacing={2}>
        <Button component={Link} href={user ? `/usuarios/${user.id}` : '/usuarios'}>
          {es.common.cancel}
        </Button>
        <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
          {es.common.save}
        </Button>
      </Stack>
      <ReactivateDialog user={inactive} onClose={() => setInactive(null)} />
    </Stack>
  )
}
```

`web/src/features/users/UsersTable.tsx`:

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { useServerList } from '@/components/data/useServerList'
import { useRoles } from '@/features/roles/api'
import { es } from '@/i18n/es'
import type { TenantUser } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'
import { formatDate, formatDateTime } from '@/lib/format'

import { useUsers, type UserFilters } from './api'
import { fullName } from './format'

const t = es.users

const ACTIVE_OPTIONS = [
  { value: 'true', label: t.activeFilter.active },
  { value: 'false', label: t.activeFilter.inactive },
] as const

const columns: GridColDef<TenantUser>[] = [
  {
    field: 'name',
    headerName: t.fields.name,
    flex: 1.3,
    minWidth: 180,
    renderCell: ({ row }) => <LinkCell href={`/usuarios/${row.id}`}>{fullName(row)}</LinkCell>,
  },
  { field: 'email', headerName: t.fields.email, flex: 1.2, minWidth: 200 },
  {
    field: 'role',
    headerName: t.fields.role,
    width: 150,
    sortable: false,
    valueFormatter: (value: string | null) => value ?? t.noRole,
  },
  {
    field: 'pharmacies',
    headerName: t.fields.pharmacies,
    flex: 1,
    minWidth: 160,
    sortable: false,
    valueGetter: (_value, row) => row.pharmacies.map(pharmacy => pharmacy.name).join(', '),
  },
  {
    field: 'active',
    headerName: es.common.status,
    width: 130,
    sortable: false,
    renderCell: ({ row }) => (
      <StatusChip label={row.active ? t.active : t.inactive} color={row.active ? 'success' : 'default'} />
    ),
  },
  {
    field: 'last_login_at',
    headerName: t.lastLogin,
    width: 160,
    valueFormatter: (value: string | null) => (value ? formatDateTime(value) : t.neverLoggedIn),
  },
  {
    field: 'created_at',
    headerName: es.common.createdAt,
    width: 130,
    valueFormatter: (value: string) => formatDate(value),
  },
]

/** Listado de usuarios. Con `pharmacyId` es la pestaña «Usuarios» de una farmacia: sin título ni filtro de farmacia. */
export function UsersTable({ pharmacyId }: { pharmacyId?: number }) {
  const router = useRouter()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const embedded = pharmacyId !== undefined
  const list = useServerList<UserFilters>({
    filters: { role: '', pharmacy: embedded ? String(pharmacyId) : '', active: '' },
  })
  const query = useUsers(list.params)
  // GET /roles solo se permite con roles.manage, users.create o users.update (spec §3.3).
  const roles = useRoles({ enabled: can(['roles.manage', 'users.create', 'users.update']) })
  const roleOptions = (roles.data ?? []).map(role => ({ value: role.name, label: role.name }))
  const pharmacyOptions = (session?.account?.pharmacies ?? []).map(pharmacy => ({
    value: String(pharmacy.id),
    label: pharmacy.name,
  }))

  const table = (
    <DataTable
      label={t.title}
      list={list}
      query={query}
      columns={columns}
      onRowClick={row => router.push(`/usuarios/${row.id}`)}
      toolbar={
        <>
          {roleOptions.length > 0 && (
            <FilterSelect
              label={t.fields.role}
              value={list.filters.role}
              options={roleOptions}
              onChange={value => list.setFilter('role', value)}
            />
          )}
          {!embedded && (
            <FilterSelect
              label={t.filterPharmacy}
              value={list.filters.pharmacy}
              options={pharmacyOptions}
              onChange={value => list.setFilter('pharmacy', value)}
            />
          )}
          <FilterSelect
            label={es.common.status}
            value={list.filters.active}
            options={ACTIVE_OPTIONS}
            onChange={value => list.setFilter('active', value)}
          />
        </>
      }
    />
  )

  if (embedded) return table

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {can('users.create') && (
          <Button component={Link} href="/usuarios/nuevo" variant="contained" startIcon={<AddOutlined />}>
            {t.new}
          </Button>
        )}
      </Stack>
      {table}
    </Stack>
  )
}
```

En `web/src/features/navigation/nav.ts`:
- añadir `import PeopleOutlined from '@mui/icons-material/PeopleOutlined'`;
- en `tenantNav`, tras Farmacias:

```ts
  { label: es.nav.users, href: '/usuarios', icon: PeopleOutlined, permission: 'users.view' },
```

`web/src/app/(app)/(main)/usuarios/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { UsersTable } from '@/features/users/UsersTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.users.title }

export default async function UsersPage() {
  await requireTenantPermission('users.view')

  return <UsersTable />
}
```

`web/src/app/(app)/(main)/usuarios/nuevo/page.tsx`:

```tsx
import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { UserForm } from '@/features/users/UserForm'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.users.new }

export default async function NewUserPage() {
  await requireTenantPermission('users.create')

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.users.new}</Typography>
      <UserForm />
    </Stack>
  )
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

**Nota:** si el `TextField select` lleva `name` (o `SelectDisplayProps.id`), MUI añade el valor mostrado al nombre accesible del `combobox` («Rol Farmacéutico»). Por eso las pruebas lo buscan con `^Etiqueta` (helper `label()`), que funciona en los dos casos.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): listado y formulario de usuarios con reactivación de desactivados

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 6: Usuarios (II): ficha con acciones y documentos privados; pestaña «Usuarios» de la farmacia

**Archivos:**
- Crear:
  - `web/src/features/users/UserDetail.tsx`, `web/src/features/users/UserEditView.tsx`
  - `web/src/app/(app)/(main)/usuarios/[id]/page.tsx`, `web/src/app/(app)/(main)/usuarios/[id]/editar/page.tsx`
- Modificar: `web/src/features/pharmacies/PharmacyDetail.tsx`
- Test: `web/src/features/users/UserDetail.test.tsx`, `web/src/features/pharmacies/PharmacyDetail.test.tsx`

**Interfaces:**
- Consume: `useUser`, `useUserAction`, `useDeleteUser`, `UserAction`, `fullName`, `UserForm`, `UsersTable` (tarea 5); `FileList` (tarea 2); `PlanLimitNotice`, `parseId`, `requireTenantPermission`, `LoadError`, `ConfirmDialog`.
- Produce:
  - `<UserDetail id />`: datos, rol, farmacias, estado y documentos privados; acciones según permisos:
    - «Editar» con `users.update`;
    - «Reenviar invitación» con `users.update` y solo si `has_password` es falso;
    - «Activar» o «Desactivar» (con confirmación) con `users.update`, nunca sobre uno mismo;
    - «Eliminar» (confirmación que explica que el email queda libre) con `users.delete`, nunca sobre uno mismo;
    - documentos privados visibles con `users.update` o si es la propia ficha; subir y borrar solo con `users.update`.
  - `<UserEditView id />`.
  - `PharmacyDetail` con la pestaña `users` (solo con `users.view`), que monta `<UsersTable pharmacyId={id} />`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/users/UserDetail.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData, TenantUser } from '@/lib/api/types'
import { makeAccount, makeUser } from '@/test/fixtures'

import { UserDetail } from './UserDetail'

const useUser = vi.fn()
const runAction = vi.fn()
const removeUser = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useUser: () => useUser(),
  useUserAction: () => ({ mutateAsync: runAction, isPending: false }),
  useDeleteUser: () => ({ mutateAsync: removeUser, isPending: false }),
}))
vi.mock('@/features/files/FileList', () => ({
  FileList: ({ endpoint }: { endpoint: string }) => <div>{`files:${endpoint}`}</div>,
}))

const t = es.users

function present(overrides: Partial<TenantUser> = {}) {
  useUser.mockReturnValue({
    data: makeUser({ id: 5, ...overrides }),
    isPending: false,
    error: null,
    refetch: vi.fn(),
  })
}

describe('UserDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    present()
    account = makeAccount({ permissions: ['users.view', 'users.update', 'users.delete', 'billing.manage'] })
  })

  it('muestra datos, rol, farmacias y documentos privados', () => {
    render(<UserDetail id={5} />)

    expect(screen.getByRole('heading', { name: 'Luis Pérez' })).toBeInTheDocument()
    expect(screen.getByText('luis@farmacia.com')).toBeInTheDocument()
    expect(screen.getByText('Farmacéutico')).toBeInTheDocument()
    expect(screen.getByText('Farmacia Centro')).toBeInTheDocument()
    expect(screen.getByText('files:/users/5/files')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/usuarios/5/editar')
  })

  it('reenvía la invitación solo si aún no tiene contraseña', async () => {
    render(<UserDetail id={5} />)
    expect(screen.queryByRole('button', { name: t.actions.resendInvite })).not.toBeInTheDocument()

    present({ has_password: false })
    runAction.mockResolvedValue(null)
    render(<UserDetail id={5} />)
    await userEvent.click(screen.getByRole('button', { name: t.actions.resendInvite }))

    expect(runAction).toHaveBeenCalledWith({ id: 5, action: 'resend-invite' })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.done['resend-invite'], { variant: 'success' })
  })

  it('desactivar pide confirmación', async () => {
    runAction.mockResolvedValue(makeUser({ id: 5, active: false }))
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.deactivate }))
    const dialog = screen.getByRole('dialog')
    expect(dialog).toHaveTextContent(t.deactivateConfirm('Luis Pérez'))
    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.deactivate }))

    expect(runAction).toHaveBeenCalledWith({ id: 5, action: 'deactivate' })
  })

  it('borrar explica que el email queda libre y vuelve al listado', async () => {
    removeUser.mockResolvedValue(undefined)
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    const dialog = screen.getByRole('dialog')
    expect(dialog).toHaveTextContent(/su email quedará libre/)
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    expect(removeUser).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/usuarios')
  })

  it('reactivar sin plazas libres enlaza a Mi suscripción', async () => {
    present({ active: false })
    runAction.mockRejectedValue(
      new ApiError(422, 'PLAN_LIMIT_REACHED', 'Has alcanzado el máximo de trabajadores de tu plan.')
    )
    render(<UserDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.activate }))

    expect(await screen.findByText('Has alcanzado el máximo de trabajadores de tu plan.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.plan.goToSubscription })).toHaveAttribute('href', '/suscripcion')
  })

  it('uno mismo no puede desactivarse ni borrarse, pero ve sus documentos', () => {
    account = makeAccount({ user: { ...makeAccount().user, id: 5 }, permissions: ['users.view'] })
    render(<UserDetail id={5} />)

    expect(screen.queryByRole('button', { name: t.actions.deactivate })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()
    expect(screen.getByText('files:/users/5/files')).toBeInTheDocument()
  })

  it('sin users.update no ve los documentos privados de otros ni las acciones', () => {
    account = makeAccount({ permissions: ['users.view'] })
    render(<UserDetail id={5} />)

    expect(screen.queryByText(/files:/)).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.actions.deactivate })).not.toBeInTheDocument()
  })
})
```

En `web/src/features/pharmacies/PharmacyDetail.test.tsx`:
- añadir junto a los otros `vi.mock`:

```tsx
vi.mock('@/features/users/UsersTable', () => ({
  UsersTable: ({ pharmacyId }: { pharmacyId: number }) => <div>{`users:${pharmacyId}`}</div>,
}))
```

- añadir dentro del `describe`:

```tsx
  it('con users.view muestra la pestaña Usuarios con los usuarios de la farmacia', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'users.view'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.users }))

    expect(screen.getByText('users:10')).toBeInTheDocument()
  })

  it('sin users.view no hay pestaña Usuarios', () => {
    render(<PharmacyDetail id={10} />)

    expect(screen.queryByRole('tab', { name: t.tabs.users })).not.toBeInTheDocument()
  })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/users/UserDetail.test.tsx src/features/pharmacies/PharmacyDetail.test.tsx`
Resultado esperado: FAIL con `Failed to resolve import "./UserDetail"` y, en `PharmacyDetail`, `Unable to find role="tab" and name "Usuarios"`.

- [ ] **Paso 3: Implementar**

`web/src/features/users/UserDetail.tsx`:

```tsx
'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import { Avatar, Button, Card, CardContent, Chip, CircularProgress, Grid, Stack, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { FileList } from '@/features/files/FileList'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { usePermissions } from '@/lib/auth/usePermissions'
import { formatDateTime } from '@/lib/format'

import { useDeleteUser, useUser, useUserAction, type UserAction } from './api'
import { fullName } from './format'

const t = es.users

type Confirming = 'deactivate' | 'delete' | null

export function UserDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const { data: user, isPending, error, refetch } = useUser(id)
  const action = useUserAction()
  const remove = useDeleteUser(id)
  const [confirming, setConfirming] = useState<Confirming>(null)
  const [limitMessage, setLimitMessage] = useState<string | null>(null)

  if (isPending) return <CircularProgress />
  if (error || !user) return <LoadError error={error} onRetry={refetch} />

  const isSelf = session?.account?.user.id === user.id
  const canUpdate = can('users.update')
  const name = fullName(user)

  const run = async (kind: UserAction) => {
    setLimitMessage(null)

    try {
      await action.mutateAsync({ id, action: kind })
      enqueueSnackbar(t.done[kind], { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)

      if (apiError.code === 'PLAN_LIMIT_REACHED') setLimitMessage(apiError.message)
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    } finally {
      setConfirming(null)
    }
  }

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      enqueueSnackbar(t.deleted, { variant: 'success' })
      router.push('/usuarios')
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      setConfirming(null)
    }
  }

  const address = [user.address, user.zip_code, user.city, user.province].filter(Boolean).join(', ')
  const details: [string, string][] = [
    [t.fields.email, user.email],
    [t.fields.dni, user.dni ?? es.common.empty],
    [t.fields.phone, user.phone ?? es.common.empty],
    [t.fields.address, address || es.common.empty],
    [t.lastLogin, user.last_login_at ? formatDateTime(user.last_login_at) : t.neverLoggedIn],
    [es.common.createdAt, formatDateTime(user.created_at)],
  ]

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', md: 'row' }}
        justifyContent="space-between"
        alignItems={{ md: 'center' }}
        spacing={2}
      >
        <Stack direction="row" spacing={2} alignItems="center">
          <Avatar src={user.avatar_url ?? undefined} alt={name} sx={{ width: 56, height: 56 }}>
            {user.name.charAt(0).toUpperCase()}
          </Avatar>
          <Stack spacing={0.5}>
            <Typography variant="h1">{name}</Typography>
            <Stack direction="row" spacing={1}>
              <StatusChip label={user.active ? t.active : t.inactive} color={user.active ? 'success' : 'default'} />
              {!user.has_password && <StatusChip label={t.pendingPassword} color="warning" />}
            </Stack>
          </Stack>
        </Stack>
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          {canUpdate && (
            <Button component={Link} href={`/usuarios/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {canUpdate && user.active && !user.has_password && (
            <Button variant="outlined" onClick={() => void run('resend-invite')} disabled={action.isPending}>
              {t.actions.resendInvite}
            </Button>
          )}
          {canUpdate && !isSelf && !user.active && (
            <Button variant="outlined" onClick={() => void run('activate')} disabled={action.isPending}>
              {t.actions.activate}
            </Button>
          )}
          {canUpdate && !isSelf && user.active && (
            <Button variant="outlined" color="warning" onClick={() => setConfirming('deactivate')}>
              {t.actions.deactivate}
            </Button>
          )}
          {can('users.delete') && !isSelf && (
            <Button
              variant="outlined"
              color="error"
              startIcon={<DeleteOutline />}
              onClick={() => setConfirming('delete')}
            >
              {es.common.delete}
            </Button>
          )}
        </Stack>
      </Stack>
      {limitMessage && <PlanLimitNotice message={limitMessage} />}
      <Grid container spacing={2}>
        <Grid size={{ xs: 12, md: 7 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Typography variant="h3" mb={2}>
                {t.data}
              </Typography>
              <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
                {details.map(([label, value]) => (
                  <Grid key={label} size={{ xs: 12, sm: 6 }}>
                    <Typography component="dt" variant="body2" color="text.secondary">
                      {label}
                    </Typography>
                    <Typography component="dd" sx={{ m: 0, overflowWrap: 'anywhere' }}>
                      {value}
                    </Typography>
                  </Grid>
                ))}
              </Grid>
            </CardContent>
          </Card>
        </Grid>
        <Grid size={{ xs: 12, md: 5 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Typography variant="h3" mb={2}>
                {t.sections.access}
              </Typography>
              <Typography variant="body2" color="text.secondary">
                {t.fields.role}
              </Typography>
              <Typography mb={2}>{user.role ?? t.noRole}</Typography>
              <Typography variant="body2" color="text.secondary">
                {t.fields.pharmacies}
              </Typography>
              {user.pharmacies.length === 0 ? (
                <Typography>{t.noPharmacies}</Typography>
              ) : (
                <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap mt={0.5}>
                  {user.pharmacies.map(pharmacy => (
                    <Chip key={pharmacy.id} label={pharmacy.name} size="small" />
                  ))}
                </Stack>
              )}
            </CardContent>
          </Card>
        </Grid>
      </Grid>
      {(canUpdate || isSelf) && (
        <FileList
          endpoint={`/users/${id}/files`}
          title={t.privateDocuments}
          canUpload={canUpdate}
          canDelete={canUpdate}
        />
      )}
      <ConfirmDialog
        open={confirming === 'deactivate'}
        title={t.deactivateTitle}
        message={t.deactivateConfirm(name)}
        confirmLabel={t.actions.deactivate}
        color="warning"
        loading={action.isPending}
        onConfirm={() => void run('deactivate')}
        onClose={() => setConfirming(null)}
      />
      <ConfirmDialog
        open={confirming === 'delete'}
        title={t.deleteTitle}
        message={t.deleteConfirm(name)}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void onDelete()}
        onClose={() => setConfirming(null)}
      />
    </Stack>
  )
}
```

`web/src/features/users/UserEditView.tsx`:

```tsx
'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'

import { useUser } from './api'
import { UserForm } from './UserForm'

export function UserEditView({ id }: { id: number }) {
  const { data: user, isPending, error, refetch } = useUser(id)

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.users.edit}</Typography>
      {isPending ? (
        <CircularProgress />
      ) : error || !user ? (
        <LoadError error={error} onRetry={refetch} />
      ) : (
        <UserForm key={user.id} user={user} />
      )}
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/usuarios/[id]/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { UserDetail } from '@/features/users/UserDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.users.detailTitle }

export default async function UserPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('users.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <UserDetail id={id} />
}
```

`web/src/app/(app)/(main)/usuarios/[id]/editar/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { UserEditView } from '@/features/users/UserEditView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.users.edit }

export default async function EditUserPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('users.update')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <UserEditView id={id} />
}
```

En `web/src/features/pharmacies/PharmacyDetail.tsx`:
- añadir `import { UsersTable } from '@/features/users/UsersTable'`;
- entre las pestañas Resumen y Documentos:

```tsx
        {can('users.view') && <Tab value="users" label={t.tabs.users} />}
```

- tras `{tab === 'summary' && …}`:

```tsx
      {tab === 'users' && <UsersTable pharmacyId={id} />}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): ficha de usuario con acciones y documentos privados; usuarios de cada farmacia

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 7: Roles con matriz de permisos

**Archivos:**
- Crear:
  - `web/src/features/roles/matrix.ts`, `web/src/features/roles/schemas.ts`
  - `web/src/features/roles/PermissionMatrix.tsx`, `web/src/features/roles/RolesTable.tsx`
  - `web/src/features/roles/RoleForm.tsx`, `web/src/features/roles/RoleEditor.tsx`
  - `web/src/app/(app)/(main)/roles/page.tsx`, `web/src/app/(app)/(main)/roles/nuevo/page.tsx`, `web/src/app/(app)/(main)/roles/[id]/page.tsx`
- Modificar:
  - `web/src/features/roles/api.ts` (completo)
  - `web/src/lib/api/types.ts` (`PermissionModule`)
  - `web/src/features/navigation/nav.ts`, `web/src/i18n/es.ts` (`nav.roles`, `roles`)
- Test:
  - `web/src/features/roles/matrix.test.ts`, `web/src/features/roles/schemas.test.ts`
  - `web/src/features/roles/PermissionMatrix.test.tsx`, `web/src/features/roles/RolesTable.test.tsx`, `web/src/features/roles/RoleForm.test.tsx`
  - `web/src/features/navigation/nav.test.ts`

**Interfaces:**
- Consume: `Role`, `roleKeys`, `useRoles` (tarea 5); `OWNER_ROLE`; `requiredString` (tarea 4); `LinkCell`, `LoadError` (tarea 1); `ConfirmDialog`; `parseId`, `requireTenantPermission`.
- Produce:
  - Tipo `PermissionModule = { module: string; label: string; permissions: { name: string; label: string; restriction: boolean }[] }` (contrato de 3A).
  - `PERMISSIONS_PATH = '/permissions'`; `RolePayload = { name: string; permissions: string[] }`; `useRole(id)`, `usePermissionCatalog()`, `useCreateRole()`, `useUpdateRole(id)`, `useDeleteRole(id)`.
  - `isRestriction(permission): boolean` (termina en `_assigned_only`), `moduleState(module, selected): 'all' | 'some' | 'none'`, `toggleModule(module, selected, checked): string[]`, `togglePermission(selected, permission, checked): string[]`. «Marcar todo» nunca marca ni desmarca restricciones.
  - `roleSchema`, `RoleInput`, `ROLE_FIELDS`.
  - `<PermissionMatrix catalog value onChange disabled? />`, `<RolesTable />`, `<RoleForm role? />`, `<RoleEditor id />`.

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/roles/matrix.test.ts`:

```ts
import type { PermissionModule } from '@/lib/api/types'

import { isRestriction, moduleState, toggleModule, togglePermission } from './matrix'

const centers: PermissionModule = {
  module: 'centers',
  label: 'Centros',
  permissions: [
    { name: 'centers.view', label: 'Ver centros', restriction: false },
    { name: 'centers.create', label: 'Crear centros', restriction: false },
    { name: 'centers.view_assigned_only', label: 'Solo centros asignados', restriction: true },
  ],
}

describe('matriz de permisos', () => {
  it('reconoce las restricciones «solo asignados»', () => {
    expect(isRestriction('centers.view_assigned_only')).toBe(true)
    expect(isRestriction('centers.view')).toBe(false)
  })

  it('el estado del módulo ignora las restricciones', () => {
    expect(moduleState(centers, [])).toBe('none')
    expect(moduleState(centers, ['centers.view'])).toBe('some')
    expect(moduleState(centers, ['centers.view', 'centers.create'])).toBe('all')
    expect(moduleState(centers, ['centers.view_assigned_only'])).toBe('none')
  })

  it('«marcar todo» marca y desmarca el módulo sin tocar las restricciones ni otros módulos', () => {
    expect(toggleModule(centers, ['users.view'], true)).toEqual(['users.view', 'centers.view', 'centers.create'])
    expect(
      toggleModule(centers, ['users.view', 'centers.view', 'centers.create', 'centers.view_assigned_only'], false)
    ).toEqual(['users.view', 'centers.view_assigned_only'])
  })

  it('marca un permiso sin duplicarlo y lo desmarca', () => {
    expect(togglePermission(['a'], 'b', true)).toEqual(['a', 'b'])
    expect(togglePermission(['a', 'b'], 'b', true)).toEqual(['a', 'b'])
    expect(togglePermission(['a', 'b'], 'a', false)).toEqual(['b'])
  })
})
```

`web/src/features/roles/schemas.test.ts`:

```ts
import { es } from '@/i18n/es'

import { roleSchema } from './schemas'

describe('esquema de rol', () => {
  it('exige nombre y no admite el del rol Titular, sin importar mayúsculas', () => {
    expect(roleSchema.safeParse({ name: 'Auxiliar', permissions: [] }).success).toBe(true)
    expect(roleSchema.safeParse({ name: '  ', permissions: [] }).error?.issues[0]?.message).toBe(
      es.validation.required
    )
    expect(roleSchema.safeParse({ name: ' titular ', permissions: [] }).error?.issues[0]?.message).toBe(
      es.roles.reservedName
    )
  })
})
```

`web/src/features/roles/PermissionMatrix.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'

import { es } from '@/i18n/es'
import type { PermissionModule } from '@/lib/api/types'

import { PermissionMatrix } from './PermissionMatrix'

const catalog: PermissionModule[] = [
  {
    module: 'pharmacies',
    label: 'Farmacias',
    permissions: [
      { name: 'pharmacies.view', label: 'Ver farmacias', restriction: false },
      { name: 'pharmacies.create', label: 'Crear farmacias', restriction: false },
    ],
  },
  {
    module: 'centers',
    label: 'Centros',
    permissions: [
      { name: 'centers.view', label: 'Ver centros', restriction: false },
      { name: 'centers.view_assigned_only', label: 'Solo centros asignados', restriction: true },
    ],
  },
]

const changes: string[][] = []

function Harness({ initial, disabled }: { initial: string[]; disabled?: boolean }) {
  const [value, setValue] = useState(initial)

  return (
    <PermissionMatrix
      catalog={catalog}
      value={value}
      disabled={disabled}
      onChange={next => {
        changes.push(next)
        setValue(next)
      }}
    />
  )
}

describe('PermissionMatrix', () => {
  beforeEach(() => {
    changes.length = 0
  })

  it('pinta una tarjeta por módulo con sus casillas y las restricciones como «Solo asignados»', () => {
    render(<Harness initial={['pharmacies.view']} />)

    expect(screen.getByText('Farmacias')).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Ver farmacias' })).toBeChecked()
    expect(screen.getByRole('checkbox', { name: 'Crear farmacias' })).not.toBeChecked()
    expect(screen.getByText(es.roles.restrictions)).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: es.roles.selectAll('Farmacias') })).toHaveAttribute(
      'data-indeterminate',
      'true'
    )
  })

  it('«marcar todo» marca los permisos del módulo pero no la restricción', async () => {
    render(<Harness initial={[]} />)

    await userEvent.click(screen.getByRole('checkbox', { name: es.roles.selectAll('Centros') }))

    expect(changes.at(-1)).toEqual(['centers.view'])
    expect(screen.getByRole('checkbox', { name: 'Solo centros asignados' })).not.toBeChecked()
  })

  it('marca un permiso suelto', async () => {
    render(<Harness initial={['pharmacies.view']} />)

    await userEvent.click(screen.getByRole('checkbox', { name: 'Crear farmacias' }))

    expect(changes.at(-1)).toEqual(['pharmacies.view', 'pharmacies.create'])
    expect(screen.getByRole('checkbox', { name: es.roles.selectAll('Farmacias') })).toBeChecked()
  })

  it('en solo lectura todas las casillas están desactivadas', () => {
    render(<Harness initial={['pharmacies.view']} disabled />)

    for (const checkbox of screen.getAllByRole('checkbox')) expect(checkbox).toBeDisabled()
  })
})
```

`web/src/features/roles/RolesTable.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'

import { RolesTable } from './RolesTable'

const useRoles = vi.fn()
vi.mock('./api', () => ({ useRoles: () => useRoles() }))

describe('RolesTable', () => {
  it('lista los roles con su número de usuarios y un candado en el protegido', () => {
    useRoles.mockReturnValue({
      data: [
        { id: 1, name: 'Titular', protected: true, users_count: 1, assignable: true },
        { id: 2, name: 'Técnico', protected: false, users_count: 4, assignable: true },
      ],
      isPending: false,
      isError: false,
      error: null,
      refetch: vi.fn(),
    })
    render(<RolesTable />)

    expect(screen.getByRole('link', { name: 'Titular' })).toHaveAttribute('href', '/roles/1')
    expect(screen.getByRole('link', { name: 'Técnico' })).toHaveAttribute('href', '/roles/2')
    expect(screen.getAllByTitle(es.roles.protected)).toHaveLength(1)
    expect(screen.getByRole('row', { name: /Técnico/ })).toHaveTextContent('4')
    expect(screen.getByRole('link', { name: es.roles.new })).toHaveAttribute('href', '/roles/nuevo')
  })

  it('si falla ofrece reintentar', () => {
    useRoles.mockReturnValue({
      data: undefined,
      isPending: false,
      isError: true,
      error: new ApiError(500, 'SERVER_ERROR', 'Fallo'),
      refetch: vi.fn(),
    })
    render(<RolesTable />)

    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })
})
```

`web/src/features/roles/RoleForm.test.tsx`:

```tsx
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { PermissionModule, Role, SessionData } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { RoleForm } from './RoleForm'

const create = vi.fn()
const save = vi.fn()
const remove = vi.fn()
const push = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

const catalog: PermissionModule[] = [
  {
    module: 'pharmacies',
    label: 'Farmacias',
    permissions: [
      { name: 'pharmacies.view', label: 'Ver farmacias', restriction: false },
      { name: 'pharmacies.create', label: 'Crear farmacias', restriction: false },
    ],
  },
]

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  usePermissionCatalog: () => ({ data: catalog, isPending: false, isError: false, error: null, refetch: vi.fn() }),
  useCreateRole: () => ({ mutateAsync: create }),
  useUpdateRole: () => ({ mutateAsync: save }),
  useDeleteRole: () => ({ mutateAsync: remove, isPending: false }),
}))

const t = es.roles
const pharmacist: Role = {
  id: 2,
  name: 'Farmacéutico',
  protected: false,
  users_count: 3,
  assignable: true,
  permissions: ['pharmacies.view'],
}
const submit = () => userEvent.click(screen.getByRole('button', { name: es.common.save }))

describe('RoleForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account = makeAccount({ roles: ['Titular'], permissions: ['roles.manage'] })
  })

  it('el rol Titular se muestra en solo lectura', () => {
    render(
      <RoleForm
        role={{
          id: 1,
          name: 'Titular',
          protected: true,
          users_count: 1,
          assignable: true,
          permissions: ['pharmacies.view', 'pharmacies.create'],
        }}
      />
    )

    expect(screen.getByText(t.protectedNotice)).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: t.name })).toBeDisabled()
    for (const checkbox of screen.getAllByRole('checkbox')) expect(checkbox).toBeDisabled()
    expect(screen.queryByRole('button', { name: es.common.save })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()
  })

  it('al guardar un rol que tiene el propio usuario refresca la sesión', async () => {
    account = makeAccount({ roles: ['Farmacéutico'], permissions: ['roles.manage'] })
    save.mockResolvedValue({ ...pharmacist, permissions: ['pharmacies.view', 'pharmacies.create'] })
    render(<RoleForm role={pharmacist} />)

    await userEvent.click(screen.getByRole('checkbox', { name: 'Crear farmacias' }))
    await submit()

    expect(save).toHaveBeenCalledWith({ name: 'Farmacéutico', permissions: ['pharmacies.view', 'pharmacies.create'] })
    expect(update).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/roles')
  })

  it('al guardar un rol ajeno no refresca la sesión', async () => {
    save.mockResolvedValue(pharmacist)
    render(<RoleForm role={pharmacist} />)

    await submit()

    expect(save).toHaveBeenCalled()
    expect(update).not.toHaveBeenCalled()
  })

  it('no deja crear un rol con el nombre del Titular', async () => {
    render(<RoleForm />)

    await userEvent.type(screen.getByRole('textbox', { name: t.name }), 'titular')
    await submit()

    expect(await screen.findByText(t.reservedName)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()
  })

  it('pinta el 422 de nombre duplicado en su campo', async () => {
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { name: ['Ya existe un rol con ese nombre.'] })
    )
    render(<RoleForm />)

    await userEvent.type(screen.getByRole('textbox', { name: t.name }), 'Auxiliar')
    await submit()

    expect(await screen.findByText('Ya existe un rol con ese nombre.')).toBeInTheDocument()
  })

  it('un rol con usuarios no se borra: muestra el aviso de la API', async () => {
    remove.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', 'El rol tiene usuarios asignados.'))
    render(<RoleForm role={pharmacist} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('El rol tiene usuarios asignados.', { variant: 'error' })
    expect(push).not.toHaveBeenCalled()
  })
})
```

En `web/src/features/navigation/nav.test.ts`, sustituir la prueba «el menú de cliente…» por:

```ts
  it('el menú de cliente enseña cada módulo solo con su permiso', () => {
    expect(filterNav(tenantNav, []).map(i => i.href)).toEqual(['/'])
    expect(
      filterNav(tenantNav, ['pharmacies.view', 'users.view', 'roles.manage', 'billing.manage']).map(i => i.href)
    ).toEqual(['/', '/farmacias', '/usuarios', '/roles', '/suscripcion'])
  })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/roles src/features/navigation`
Resultado esperado: FAIL con `Failed to resolve import "./matrix"`, `"./schemas"`, `"./PermissionMatrix"`, `"./RolesTable"` y `"./RoleForm"`; la prueba del menú falla porque falta `/roles`.

- [ ] **Paso 3: Implementar**

En `web/src/lib/api/types.ts` añadir:

```ts
export type PermissionModule = {
  module: string
  label: string
  /** `restriction` es `true` en los permisos `*_assigned_only` («Solo asignados»). */
  permissions: { name: string; label: string; restriction: boolean }[]
}
```

`web/src/features/roles/api.ts` (completo; conserva `roleKeys` y `useRoles` de la tarea 5):

```ts
'use client'

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { PermissionModule, Role } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

/** Catálogo de permisos (spec §3.3, «GET /permissions»). Si 3A lo publica en otra ruta, se cambia solo aquí. */
export const PERMISSIONS_PATH = '/permissions'

export type RolePayload = { name: string; permissions: string[] }

export const roleKeys = {
  all: ['roles'] as const,
  list: ['roles', 'list'] as const,
  detail: (id: number) => ['roles', 'detail', id] as const,
  catalog: ['roles', 'catalog'] as const,
}

/** Con `users.create`/`users.update` sin `roles.manage`, la API la devuelve sin `permissions`. */
export function useRoles({ enabled = true }: { enabled?: boolean } = {}) {
  const api = useApi()

  return useQuery({
    queryKey: roleKeys.list,
    queryFn: async () => (await api.get<{ data: Role[] }>('/roles')).data.data,
    enabled,
  })
}

export function useRole(id: number) {
  const api = useApi()

  return useQuery({
    queryKey: roleKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Role }>(`/roles/${id}`)).data.data,
  })
}

export function usePermissionCatalog() {
  const api = useApi()

  return useQuery({
    queryKey: roleKeys.catalog,
    queryFn: async () => (await api.get<{ data: PermissionModule[] }>(PERMISSIONS_PATH)).data.data,
    staleTime: Infinity,
  })
}

export function useCreateRole() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: RolePayload) => (await api.post<{ data: Role }>('/roles', payload)).data.data,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: roleKeys.list }),
  })
}

export function useUpdateRole(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: RolePayload) => (await api.put<{ data: Role }>(`/roles/${id}`, payload)).data.data,
    onSuccess: role => {
      queryClient.setQueryData(roleKeys.detail(id), role)
      void queryClient.invalidateQueries({ queryKey: roleKeys.list })
    },
  })
}

export function useDeleteRole(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/roles/${id}`)
    },
    onSuccess: () => {
      queryClient.removeQueries({ queryKey: roleKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: roleKeys.list })
    },
  })
}
```

`web/src/features/roles/matrix.ts`:

```ts
import type { PermissionModule } from '@/lib/api/types'

/** Permisos que recortan el acceso (`centers.view_assigned_only`…): en pantalla, «Solo asignados». */
export function isRestriction(permission: string): boolean {
  return permission.endsWith('_assigned_only')
}

export type ModuleState = 'all' | 'some' | 'none'

function grantable(module: PermissionModule): string[] {
  return module.permissions.map(permission => permission.name).filter(name => !isRestriction(name))
}

export function moduleState(module: PermissionModule, selected: readonly string[]): ModuleState {
  const names = grantable(module)
  const count = names.filter(name => selected.includes(name)).length

  if (count === 0) return 'none'

  return count === names.length ? 'all' : 'some'
}

/** «Marcar todo» marca o desmarca los permisos del módulo, nunca las restricciones (marcarlas recortaría el acceso). */
export function toggleModule(module: PermissionModule, selected: readonly string[], checked: boolean): string[] {
  const names = grantable(module)

  return checked
    ? [...selected, ...names.filter(name => !selected.includes(name))]
    : selected.filter(name => !names.includes(name))
}

export function togglePermission(selected: readonly string[], permission: string, checked: boolean): string[] {
  if (!checked) return selected.filter(name => name !== permission)

  return selected.includes(permission) ? [...selected] : [...selected, permission]
}
```

`web/src/features/roles/schemas.ts`:

```ts
import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import { OWNER_ROLE } from '@/lib/auth/roles'
import { requiredString } from '@/lib/forms/fields'

export const roleSchema = z.object({
  name: requiredString(100).refine(
    name => name.toLocaleLowerCase('es') !== OWNER_ROLE.toLocaleLowerCase('es'),
    es.roles.reservedName
  ),
  permissions: z.array(z.string()),
})
export type RoleInput = z.infer<typeof roleSchema>

export const ROLE_FIELDS = ['name', 'permissions'] as const satisfies readonly Path<RoleInput>[]
```

En `web/src/i18n/es.ts`:
- en `nav`, añadir `roles: 'Roles',`;
- tras `users`, añadir:

```ts
  roles: {
    title: 'Roles',
    new: 'Nuevo rol',
    name: 'Nombre del rol',
    usersCount: 'Usuarios',
    protected: 'Rol protegido',
    permissions: 'Permisos',
    selectAll: (module: string) => `Marcar todo: ${module}`,
    restrictions: 'Solo asignados',
    protectedNotice: 'El rol Titular tiene siempre todos los permisos y no se puede modificar ni eliminar.',
    reservedName: 'Ese nombre está reservado para el rol Titular.',
    created: 'Rol creado.',
    updated: 'Rol guardado.',
    deleted: 'Rol eliminado.',
    deleteTitle: 'Eliminar rol',
    deleteConfirm: (name: string) => `Se eliminará el rol ${name}. ¿Continuar?`,
  },
```

`web/src/features/roles/PermissionMatrix.tsx`:

```tsx
'use client'

import { Card, CardContent, Checkbox, FormControlLabel, FormGroup, Grid, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { PermissionModule } from '@/lib/api/types'

import { isRestriction, moduleState, toggleModule, togglePermission } from './matrix'

const t = es.roles

type Props = {
  catalog: PermissionModule[]
  value: readonly string[]
  onChange: (value: string[]) => void
  disabled?: boolean
}

export function PermissionMatrix({ catalog, value, onChange, disabled }: Props) {
  const checkbox = (name: string, label: string) => (
    <FormControlLabel
      key={name}
      label={label}
      control={
        <Checkbox
          checked={value.includes(name)}
          disabled={disabled}
          onChange={(_, checked) => onChange(togglePermission(value, name, checked))}
        />
      }
    />
  )

  return (
    <Grid container spacing={2}>
      {catalog.map(module => {
        const state = moduleState(module, value)
        const regular = module.permissions.filter(permission => !isRestriction(permission.name))
        const restrictions = module.permissions.filter(permission => isRestriction(permission.name))

        return (
          <Grid key={module.module} size={{ xs: 12, md: 6, lg: 4 }}>
            <Card sx={{ height: '100%' }}>
              <CardContent>
                <FormControlLabel
                  label={<Typography fontWeight={600}>{module.label}</Typography>}
                  control={
                    <Checkbox
                      checked={state === 'all'}
                      indeterminate={state === 'some'}
                      disabled={disabled}
                      onChange={(_, checked) => onChange(toggleModule(module, value, checked))}
                      slotProps={{ input: { 'aria-label': t.selectAll(module.label) } }}
                    />
                  }
                />
                <FormGroup sx={{ pl: 3 }}>
                  {regular.map(permission => checkbox(permission.name, permission.label))}
                </FormGroup>
                {restrictions.length > 0 && (
                  <>
                    <Typography variant="overline" color="text.secondary" component="p" sx={{ pl: 3, mt: 1 }}>
                      {t.restrictions}
                    </Typography>
                    <FormGroup sx={{ pl: 3 }}>
                      {restrictions.map(permission => checkbox(permission.name, permission.label))}
                    </FormGroup>
                  </>
                )}
              </CardContent>
            </Card>
          </Grid>
        )
      })}
    </Grid>
  )
}
```

`web/src/features/roles/RolesTable.tsx`:

```tsx
'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import LockOutlined from '@mui/icons-material/LockOutlined'
import {
  Button,
  Card,
  CircularProgress,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableRow,
  Typography,
} from '@mui/material'
import Link from 'next/link'

import { LinkCell } from '@/components/data/LinkCell'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'

import { useRoles } from './api'

const t = es.roles

/** Los roles de una cuenta son pocos y la API los devuelve sin paginar: tabla simple en lugar de DataGrid. */
export function RolesTable() {
  const roles = useRoles()

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        <Button component={Link} href="/roles/nuevo" variant="contained" startIcon={<AddOutlined />}>
          {t.new}
        </Button>
      </Stack>
      {roles.isError ? (
        <LoadError error={roles.error} onRetry={roles.refetch} />
      ) : roles.isPending ? (
        <CircularProgress />
      ) : (
        <Card>
          <Table aria-label={t.title}>
            <TableHead>
              <TableRow>
                <TableCell>{t.name}</TableCell>
                <TableCell align="right">{t.usersCount}</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {roles.data.map(role => (
                <TableRow key={role.id} hover>
                  <TableCell>
                    <Stack direction="row" spacing={1} alignItems="center">
                      <LinkCell href={`/roles/${role.id}`}>{role.name}</LinkCell>
                      {role.protected && <LockOutlined fontSize="small" color="action" titleAccess={t.protected} />}
                    </Stack>
                  </TableCell>
                  <TableCell align="right">{role.users_count}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </Card>
      )}
    </Stack>
  )
}
```

`web/src/features/roles/RoleForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Box, Button, Card, CardContent, CircularProgress, Stack, TextField, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { Controller, useForm } from 'react-hook-form'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { Role } from '@/lib/api/types'

import { useCreateRole, useDeleteRole, usePermissionCatalog, useUpdateRole } from './api'
import { PermissionMatrix } from './PermissionMatrix'
import { ROLE_FIELDS, roleSchema, type RoleInput } from './schemas'

const t = es.roles

/** Alta (`role` ausente) o edición de un rol. El rol protegido (Titular) se muestra en solo lectura. */
export function RoleForm({ role }: { role?: Role }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session, update } = useSession()
  const catalog = usePermissionCatalog()
  const create = useCreateRole()
  const save = useUpdateRole(role?.id ?? 0)
  const remove = useDeleteRole(role?.id ?? 0)
  const [confirming, setConfirming] = useState(false)
  const readOnly = role?.protected ?? false
  const { register, control, handleSubmit, formState, setError } = useForm<RoleInput>({
    resolver: zodResolver(roleSchema),
    defaultValues: { name: role?.name ?? '', permissions: role?.permissions ?? [] },
  })

  const onSubmit = handleSubmit(async values => {
    try {
      const saved = role ? await save.mutateAsync(values) : await create.mutateAsync(values)
      const myRoles = session?.account?.roles ?? []

      // Si es uno de mis roles, mis permisos han cambiado: se refresca la sesión (menú y botones) sin esperar 5 min.
      if (myRoles.includes(saved.name) || (role !== undefined && myRoles.includes(role.name))) await update()

      enqueueSnackbar(role ? t.updated : t.created, { variant: 'success' })
      router.push('/roles')
    } catch (error) {
      const apiError = toApiError(error)

      if (!applyFieldErrors(apiError, setError, ROLE_FIELDS)) enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      enqueueSnackbar(t.deleted, { variant: 'success' })
      router.push('/roles')
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    } finally {
      setConfirming(false)
    }
  }

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      {readOnly && <Alert severity="info">{t.protectedNotice}</Alert>}
      <Card>
        <CardContent>
          <TextField
            label={t.name}
            {...register('name')}
            disabled={readOnly}
            error={!!formState.errors.name}
            helperText={formState.errors.name?.message}
            sx={{ maxWidth: 420 }}
          />
        </CardContent>
      </Card>
      <Typography variant="h2">{t.permissions}</Typography>
      {formState.errors.permissions?.message && <Alert severity="error">{formState.errors.permissions.message}</Alert>}
      {catalog.isError ? (
        <LoadError error={catalog.error} onRetry={catalog.refetch} />
      ) : catalog.isPending ? (
        <CircularProgress />
      ) : (
        <Controller
          name="permissions"
          control={control}
          render={({ field }) => (
            <PermissionMatrix catalog={catalog.data} value={field.value} onChange={field.onChange} disabled={readOnly} />
          )}
        />
      )}
      <Stack direction="row" justifyContent="space-between" spacing={2}>
        <Box>
          {role && !readOnly && (
            <Button color="error" variant="outlined" onClick={() => setConfirming(true)}>
              {es.common.delete}
            </Button>
          )}
        </Box>
        <Stack direction="row" spacing={2}>
          <Button component={Link} href="/roles">
            {readOnly ? es.common.back : es.common.cancel}
          </Button>
          {!readOnly && (
            <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
              {es.common.save}
            </Button>
          )}
        </Stack>
      </Stack>
      {role && (
        <ConfirmDialog
          open={confirming}
          title={t.deleteTitle}
          message={t.deleteConfirm(role.name)}
          confirmLabel={es.common.delete}
          color="error"
          loading={remove.isPending}
          onConfirm={() => void onDelete()}
          onClose={() => setConfirming(false)}
        />
      )}
    </Stack>
  )
}
```

`web/src/features/roles/RoleEditor.tsx`:

```tsx
'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'

import { LoadError } from '@/components/feedback/LoadError'

import { useRole } from './api'
import { RoleForm } from './RoleForm'

export function RoleEditor({ id }: { id: number }) {
  const { data: role, isPending, error, refetch } = useRole(id)

  if (isPending) return <CircularProgress />
  if (error || !role) return <LoadError error={error} onRetry={refetch} />

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{role.name}</Typography>
      <RoleForm key={role.id} role={role} />
    </Stack>
  )
}
```

En `web/src/features/navigation/nav.ts`:
- añadir `import AdminPanelSettingsOutlined from '@mui/icons-material/AdminPanelSettingsOutlined'`;
- en `tenantNav`, tras Usuarios:

```ts
  { label: es.nav.roles, href: '/roles', icon: AdminPanelSettingsOutlined, permission: 'roles.manage' },
```

`web/src/app/(app)/(main)/roles/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { RolesTable } from '@/features/roles/RolesTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.roles.title }

export default async function RolesPage() {
  await requireTenantPermission('roles.manage')

  return <RolesTable />
}
```

`web/src/app/(app)/(main)/roles/nuevo/page.tsx`:

```tsx
import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { RoleForm } from '@/features/roles/RoleForm'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.roles.new }

export default async function NewRolePage() {
  await requireTenantPermission('roles.manage')

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.roles.new}</Typography>
      <RoleForm />
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/roles/[id]/page.tsx`:

```tsx
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { RoleEditor } from '@/features/roles/RoleEditor'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.roles.title }

export default async function RolePage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('roles.manage')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <RoleEditor id={id} />
}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde.

**Notas para quien implemente:**
- Si `slotProps.input` del `Checkbox` no tipa en la versión instalada de MUI, usar `inputProps={{ 'aria-label': … }}`; el nombre accesible es lo que comprueban las pruebas.
- MUI marca la casilla indeterminada con `data-indeterminate="true"` en el `input`; si cambiara, comprobar `indeterminate` desde la clase `MuiCheckbox-indeterminate`.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): roles con matriz de permisos y refresco de la sesión al cambiar los propios

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 8: Página «Mi perfil» con avatar y cambio de contraseña

**Archivos:**
- Crear:
  - `web/src/features/profile/api.ts`, `web/src/features/profile/schemas.ts`
  - `web/src/features/profile/AvatarCard.tsx`, `web/src/features/profile/ProfileForm.tsx`
  - `web/src/features/profile/PasswordChangeForm.tsx`, `web/src/features/profile/ProfileView.tsx`
  - `web/src/app/(app)/(main)/perfil/page.tsx`
- Modificar:
  - `web/src/features/auth/schemas.ts` (exportar `newPassword`)
  - `web/src/components/layout/UserMenu.tsx`
  - `web/src/lib/api/types.ts` (`ProfilePayload`, `PasswordChangePayload`)
  - `web/src/i18n/es.ts` (`account`, `profile`)
- Test:
  - `web/src/features/profile/schemas.test.ts`, `web/src/features/profile/AvatarCard.test.tsx`
  - `web/src/features/profile/ProfileForm.test.tsx`, `web/src/features/profile/PasswordChangeForm.test.tsx`
  - `web/src/components/layout/UserMenu.test.tsx`

**Interfaces:**
- Consume: `TenantUser`, `fullName`, `makeUser`, `makeAccount` (tareas 3 y 5); `requiredString`, `optionalString`, `emptyToNull` (tarea 4); `LoadError`; `requireTenantSession`.
- Produce:
  - `newPassword` (Zod: 8 caracteres con letras y números), reutilizado por `passwordSchema` y por el cambio de contraseña.
  - `profileKeys = { me: ['profile', 'me'] }`; `useProfile()`, `useUpdateProfile()`, `useUploadAvatar()` (`mutateAsync(file)`), `useDeleteAvatar()`, `useChangePassword()`.
  - `profileSchema`, `ProfileInput`, `PROFILE_FIELDS`, `profileToForm(user)`, `toProfilePayload(values)`; `passwordChangeSchema`, `PasswordChangeInput`, `PASSWORD_CHANGE_FIELDS`; `AVATAR_MAX_BYTES`, `AVATAR_TYPES`, `isValidAvatar(file)`.
  - `<ProfileView />` con `<AvatarCard user />`, `<ProfileForm user />` y `<PasswordChangeForm />`.
  - `UserMenu`: `aria-label` «Cuenta de {nombre}» y entrada «Mi perfil» (solo usuarios de cliente).

- [ ] **Paso 1: Escribir las pruebas que fallan**

`web/src/features/profile/schemas.test.ts`:

```ts
import { es } from '@/i18n/es'
import { makeUser } from '@/test/fixtures'

import { isValidAvatar, passwordChangeSchema, profileToForm, toProfilePayload } from './schemas'

describe('esquemas del perfil', () => {
  it('el perfil no envía email, rol ni estado', () => {
    const payload = toProfilePayload(profileToForm(makeUser({ dni: '12345678Z' })))

    expect(payload).toEqual({
      name: 'Luis',
      last_name: 'Pérez',
      dni: '12345678Z',
      phone: null,
      address: null,
      city: null,
      province: null,
      zip_code: null,
    })
  })

  it('el cambio de contraseña exige la actual, la política y que coincidan', () => {
    const base = { current_password: 'Vieja1234', password: 'Nueva1234', password_confirmation: 'Nueva1234' }

    expect(passwordChangeSchema.safeParse(base).success).toBe(true)
    expect(passwordChangeSchema.safeParse({ ...base, current_password: '' }).error?.issues[0]).toMatchObject({
      path: ['current_password'],
      message: es.validation.required,
    })
    expect(
      passwordChangeSchema.safeParse({ ...base, password: 'corta', password_confirmation: 'corta' }).error?.issues[0]
        ?.message
    ).toBe(es.validation.passwordRules)
    expect(passwordChangeSchema.safeParse({ ...base, password_confirmation: 'Otra1234' }).error?.issues[0]).toMatchObject(
      { path: ['password_confirmation'], message: es.validation.passwordMismatch }
    )
  })

  it('el avatar es una imagen JPG, PNG o WEBP de 2 MB como máximo', () => {
    expect(isValidAvatar({ type: 'image/png', size: 1024 })).toBe(true)
    expect(isValidAvatar({ type: 'image/gif', size: 1024 })).toBe(false)
    expect(isValidAvatar({ type: 'image/jpeg', size: 2 * 1024 * 1024 + 1 })).toBe(false)
  })
})
```

`web/src/features/profile/AvatarCard.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { makeUser } from '@/test/fixtures'

import { AvatarCard } from './AvatarCard'

const upload = vi.fn()
const remove = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('next-auth/react', () => ({ useSession: () => ({ update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useUploadAvatar: () => ({ mutateAsync: upload, isPending: false }),
  useDeleteAvatar: () => ({ mutateAsync: remove, isPending: false }),
}))

const t = es.profile

describe('AvatarCard', () => {
  beforeAll(() => {
    // jsdom no implementa las URL de objeto.
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: vi.fn(() => 'blob:preview') })
    Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: vi.fn() })
  })

  beforeEach(() => vi.clearAllMocks())

  it('muestra la vista previa y la guarda, refrescando la sesión', async () => {
    upload.mockResolvedValue(makeUser({ avatar_url: 'https://files.test/a.png' }))
    render(<AvatarCard user={makeUser()} />)

    const file = new File(['png'], 'yo.png', { type: 'image/png' })
    await userEvent.upload(screen.getByLabelText(t.changeAvatar), file)

    expect(screen.getByRole('img', { name: t.avatarAlt('Luis Pérez') })).toHaveAttribute('src', 'blob:preview')
    await userEvent.click(screen.getByRole('button', { name: t.saveAvatar }))

    expect(upload).toHaveBeenCalledWith(file)
    expect(update).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.avatarSaved, { variant: 'success' })
  })

  it('rechaza imágenes de más de 2 MB sin subirlas', async () => {
    render(<AvatarCard user={makeUser()} />)

    const big = new File(['png'], 'grande.png', { type: 'image/png' })
    Object.defineProperty(big, 'size', { value: 3 * 1024 * 1024 })
    await userEvent.upload(screen.getByLabelText(t.changeAvatar), big)

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.avatarInvalid, { variant: 'error' })
    expect(screen.queryByRole('button', { name: t.saveAvatar })).not.toBeInTheDocument()
  })

  it('quita la foto actual', async () => {
    remove.mockResolvedValue(makeUser())
    render(<AvatarCard user={makeUser({ avatar_url: 'https://files.test/a.png' })} />)

    await userEvent.click(screen.getByRole('button', { name: t.removeAvatar }))

    expect(remove).toHaveBeenCalled()
    expect(update).toHaveBeenCalled()
  })
})
```

`web/src/features/profile/ProfileForm.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeUser } from '@/test/fixtures'

import { ProfileForm } from './ProfileForm'

const save = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('next-auth/react', () => ({ useSession: () => ({ update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({ useUpdateProfile: () => ({ mutateAsync: save }) }))

const f = es.users.fields

describe('ProfileForm', () => {
  beforeEach(() => vi.clearAllMocks())

  it('guarda los datos y refresca la sesión; el email no se puede cambiar', async () => {
    save.mockResolvedValue(makeUser({ name: 'Luisa' }))
    render(<ProfileForm user={makeUser()} />)

    expect(screen.getByRole('textbox', { name: f.email })).toBeDisabled()
    const name = screen.getByRole('textbox', { name: f.name })
    await userEvent.clear(name)
    await userEvent.type(name, 'Luisa')
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith({
      name: 'Luisa',
      last_name: 'Pérez',
      dni: null,
      phone: null,
      address: null,
      city: null,
      province: null,
      zip_code: null,
    })
    expect(update).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(es.profile.saved, { variant: 'success' })
  })

  it('pinta los 422 en su campo', async () => {
    save.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { dni: ['El DNI no es válido.'] }))
    render(<ProfileForm user={makeUser()} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(await screen.findByText('El DNI no es válido.')).toBeInTheDocument()
    expect(update).not.toHaveBeenCalled()
  })
})
```

`web/src/features/profile/PasswordChangeForm.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'

import { PasswordChangeForm } from './PasswordChangeForm'

const change = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({ useChangePassword: () => ({ mutateAsync: change }) }))

const t = es.profile

async function fill(current: string, next: string, confirmation: string) {
  await userEvent.type(screen.getByLabelText(t.currentPassword), current)
  await userEvent.type(screen.getByLabelText(t.newPassword), next)
  await userEvent.type(screen.getByLabelText(t.confirmation), confirmation)
  await userEvent.click(screen.getByRole('button', { name: t.changePassword }))
}

describe('PasswordChangeForm', () => {
  beforeEach(() => vi.clearAllMocks())

  it('cambia la contraseña, avisa y vacía el formulario', async () => {
    change.mockResolvedValue(undefined)
    render(<PasswordChangeForm />)

    await fill('Vieja1234', 'Nueva1234', 'Nueva1234')

    expect(change).toHaveBeenCalledWith({
      current_password: 'Vieja1234',
      password: 'Nueva1234',
      password_confirmation: 'Nueva1234',
    })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.passwordChanged, { variant: 'success' })
    expect(screen.getByLabelText(t.currentPassword)).toHaveValue('')
  })

  it('si la contraseña actual no es correcta lo dice en su campo', async () => {
    change.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { current_password: ['La contraseña actual no es correcta.'] })
    )
    render(<PasswordChangeForm />)

    await fill('Mala1234', 'Nueva1234', 'Nueva1234')

    expect(await screen.findByText('La contraseña actual no es correcta.')).toBeInTheDocument()
  })

  it('no envía si las contraseñas nuevas no coinciden', async () => {
    render(<PasswordChangeForm />)

    await fill('Vieja1234', 'Nueva1234', 'Otra12345')

    expect(await screen.findByText(es.validation.passwordMismatch)).toBeInTheDocument()
    expect(change).not.toHaveBeenCalled()
  })
})
```

`web/src/components/layout/UserMenu.test.tsx`:

```tsx
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { SessionData } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { UserMenu } from './UserMenu'

let account: SessionData = makeAccount()

vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }), signOut: vi.fn() }))

describe('UserMenu', () => {
  it('el avatar se anuncia como «Cuenta de …» y el menú lleva a Mi perfil', async () => {
    account = makeAccount()
    render(<UserMenu />)

    await userEvent.click(screen.getByRole('button', { name: es.account.menuAria('Ana') }))

    expect(screen.getByRole('menuitem', { name: es.account.profile })).toHaveAttribute('href', '/perfil')
  })

  it('el Super-administrador no tiene página de perfil en este hito', async () => {
    account = makeAccount({ user: { ...makeAccount().user, is_superadmin: true }, tenant: null })
    render(<UserMenu />)

    await userEvent.click(screen.getByRole('button', { name: es.account.menuAria('Ana') }))

    expect(screen.queryByRole('menuitem', { name: es.account.profile })).not.toBeInTheDocument()
  })
})
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/features/profile src/components/layout`
Resultado esperado: FAIL con `Failed to resolve import "./schemas"`, `"./AvatarCard"`, `"./ProfileForm"` y `"./PasswordChangeForm"`; `UserMenu` falla porque el botón no se llama «Cuenta de Ana».

- [ ] **Paso 3: Implementar**

En `web/src/lib/api/types.ts` añadir:

```ts
export type ProfilePayload = {
  name: string
  last_name: string | null
  dni: string | null
  phone: string | null
  address: string | null
  city: string | null
  province: string | null
  zip_code: string | null
}

export type PasswordChangePayload = { current_password: string; password: string; password_confirmation: string }
```

En `web/src/features/auth/schemas.ts`, sustituir `passwordSchema` por:

```ts
/** Política de contraseña de la API: 8 caracteres como mínimo, con letras y números. */
export const newPassword = z
  .string()
  .min(8, es.validation.passwordRules)
  .regex(/[A-Za-z]/, es.validation.passwordRules)
  .regex(/\d/, es.validation.passwordRules)

export const passwordSchema = z
  .object({ password: newPassword, password_confirmation: z.string() })
  .refine(values => values.password === values.password_confirmation, {
    path: ['password_confirmation'],
    message: es.validation.passwordMismatch,
  })
```

En `web/src/i18n/es.ts`, tras `roles`, añadir:

```ts
  account: {
    menuAria: (name: string) => `Cuenta de ${name}`,
    profile: 'Mi perfil',
  },
  profile: {
    title: 'Mi perfil',
    data: 'Tus datos',
    emailLocked: 'Para cambiar tu email, pide al titular de la cuenta que lo cambie.',
    saved: 'Perfil guardado.',
    avatar: 'Foto',
    avatarAlt: (name: string) => `Foto de ${name}`,
    changeAvatar: 'Cambiar foto',
    saveAvatar: 'Guardar foto',
    removeAvatar: 'Quitar foto',
    avatarRules: 'JPG, PNG o WEBP. Máximo 2 MB.',
    avatarInvalid: 'La foto debe ser una imagen JPG, PNG o WEBP de 2 MB como máximo.',
    avatarSaved: 'Foto actualizada.',
    avatarRemoved: 'Foto eliminada.',
    password: 'Contraseña',
    currentPassword: 'Contraseña actual',
    newPassword: 'Nueva contraseña',
    confirmation: 'Repite la nueva contraseña',
    changePassword: 'Cambiar contraseña',
    passwordChanged: 'Contraseña cambiada. Se ha cerrado la sesión en tus otros dispositivos.',
  },
```

`web/src/features/profile/schemas.ts`:

```ts
import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { newPassword } from '@/features/auth/schemas'
import { es } from '@/i18n/es'
import type { ProfilePayload, TenantUser } from '@/lib/api/types'
import { emptyToNull, optionalString, requiredString } from '@/lib/forms/fields'

/** Spec §3.5: el perfil no toca email, estado ni rol. */
export const profileSchema = z.object({
  name: requiredString(),
  last_name: optionalString(),
  dni: optionalString(20),
  phone: optionalString(30),
  address: optionalString(),
  city: optionalString(100),
  province: optionalString(100),
  zip_code: optionalString(10),
})
export type ProfileInput = z.infer<typeof profileSchema>

export const PROFILE_FIELDS = [
  'name',
  'last_name',
  'dni',
  'phone',
  'address',
  'city',
  'province',
  'zip_code',
] as const satisfies readonly Path<ProfileInput>[]

export function profileToForm(user: TenantUser): ProfileInput {
  return {
    name: user.name,
    last_name: user.last_name ?? '',
    dni: user.dni ?? '',
    phone: user.phone ?? '',
    address: user.address ?? '',
    city: user.city ?? '',
    province: user.province ?? '',
    zip_code: user.zip_code ?? '',
  }
}

export function toProfilePayload(values: ProfileInput): ProfilePayload {
  return {
    name: values.name.trim(),
    last_name: emptyToNull(values.last_name),
    dni: emptyToNull(values.dni),
    phone: emptyToNull(values.phone),
    address: emptyToNull(values.address),
    city: emptyToNull(values.city),
    province: emptyToNull(values.province),
    zip_code: emptyToNull(values.zip_code),
  }
}

export const passwordChangeSchema = z
  .object({
    current_password: z.string().min(1, es.validation.required),
    password: newPassword,
    password_confirmation: z.string(),
  })
  .refine(values => values.password === values.password_confirmation, {
    path: ['password_confirmation'],
    message: es.validation.passwordMismatch,
  })
export type PasswordChangeInput = z.infer<typeof passwordChangeSchema>

export const PASSWORD_CHANGE_FIELDS = [
  'current_password',
  'password',
  'password_confirmation',
] as const satisfies readonly Path<PasswordChangeInput>[]

export const AVATAR_MAX_BYTES = 2 * 1024 * 1024
export const AVATAR_TYPES = ['image/jpeg', 'image/png', 'image/webp'] as const

export function isValidAvatar(file: { type: string; size: number }): boolean {
  return (AVATAR_TYPES as readonly string[]).includes(file.type) && file.size <= AVATAR_MAX_BYTES
}
```

`web/src/features/profile/api.ts`:

```ts
'use client'

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { PasswordChangePayload, ProfilePayload, TenantUser } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export const profileKeys = { me: ['profile', 'me'] as const }

export function useProfile() {
  const api = useApi()

  return useQuery({
    queryKey: profileKeys.me,
    queryFn: async () => (await api.get<{ data: TenantUser }>('/me')).data.data,
  })
}

export function useUpdateProfile() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: ProfilePayload) => (await api.put<{ data: TenantUser }>('/me', payload)).data.data,
    onSuccess: user => queryClient.setQueryData(profileKeys.me, user),
  })
}

export function useUploadAvatar() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (file: File) => {
      const body = new FormData()
      body.append('avatar', file)

      return (await api.post<{ data: TenantUser }>('/me/avatar', body, { timeout: 60_000 })).data.data
    },
    onSuccess: user => queryClient.setQueryData(profileKeys.me, user),
  })
}

export function useDeleteAvatar() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      const response = await api.delete<{ data: TenantUser } | ''>('/me/avatar')

      return typeof response.data === 'object' ? response.data.data : null
    },
    onSuccess: user => {
      if (user) queryClient.setQueryData(profileKeys.me, user)
      else void queryClient.invalidateQueries({ queryKey: profileKeys.me })
    },
  })
}

export function useChangePassword() {
  const api = useApi()

  return useMutation({
    mutationFn: async (payload: PasswordChangePayload) => {
      await api.put('/me/password', payload)
    },
  })
}
```

`web/src/features/profile/AvatarCard.tsx`:

```tsx
'use client'

import { Avatar, Button, Card, CardContent, Stack, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useEffect, useState } from 'react'

import { fullName } from '@/features/users/format'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { TenantUser } from '@/lib/api/types'

import { useDeleteAvatar, useUploadAvatar } from './api'
import { AVATAR_TYPES, isValidAvatar } from './schemas'

const t = es.profile

export function AvatarCard({ user }: { user: TenantUser }) {
  const { enqueueSnackbar } = useSnackbar()
  const { update } = useSession()
  const upload = useUploadAvatar()
  const remove = useDeleteAvatar()
  const [preview, setPreview] = useState<{ file: File; url: string } | null>(null)

  // Libera la URL de la vista previa al cambiarla o al salir de la página.
  useEffect(() => {
    if (!preview) return

    const url = preview.url

    return () => URL.revokeObjectURL(url)
  }, [preview])

  const choose = (file: File | undefined) => {
    if (!file) return

    if (!isValidAvatar(file)) {
      enqueueSnackbar(t.avatarInvalid, { variant: 'error' })

      return
    }

    setPreview({ file, url: URL.createObjectURL(file) })
  }

  const save = async () => {
    if (!preview) return

    try {
      await upload.mutateAsync(preview.file)
      setPreview(null)
      void update()
      enqueueSnackbar(t.avatarSaved, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.fieldErrors.avatar?.[0] ?? apiError.message, { variant: 'error' })
    }
  }

  const clear = async () => {
    try {
      await remove.mutateAsync()
      void update()
      enqueueSnackbar(t.avatarRemoved, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const name = fullName(user)

  return (
    <Card>
      <CardContent>
        <Typography variant="h3" mb={2}>
          {t.avatar}
        </Typography>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={3} alignItems="center">
          <Avatar
            src={preview?.url ?? user.avatar_url ?? undefined}
            alt={t.avatarAlt(name)}
            sx={{ width: 96, height: 96, fontSize: 36 }}
          >
            {user.name.charAt(0).toUpperCase()}
          </Avatar>
          <Stack spacing={1}>
            <Stack direction="row" spacing={1}>
              {preview ? (
                <>
                  <Button variant="contained" onClick={() => void save()} disabled={upload.isPending}>
                    {t.saveAvatar}
                  </Button>
                  <Button onClick={() => setPreview(null)} disabled={upload.isPending}>
                    {es.common.cancel}
                  </Button>
                </>
              ) : (
                <>
                  <Button component="label" variant="outlined">
                    {t.changeAvatar}
                    <input
                      hidden
                      type="file"
                      accept={AVATAR_TYPES.join(',')}
                      onChange={event => {
                        choose(event.target.files?.[0])
                        event.target.value = ''
                      }}
                    />
                  </Button>
                  {user.avatar_url && (
                    <Button color="error" onClick={() => void clear()} disabled={remove.isPending}>
                      {t.removeAvatar}
                    </Button>
                  )}
                </>
              )}
            </Stack>
            <Typography variant="body2" color="text.secondary">
              {t.avatarRules}
            </Typography>
          </Stack>
        </Stack>
      </CardContent>
    </Card>
  )
}
```

`web/src/features/profile/ProfileForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Card, CardContent, Grid, Stack, TextField, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { TenantUser } from '@/lib/api/types'

import { useUpdateProfile } from './api'
import { PROFILE_FIELDS, profileSchema, profileToForm, toProfilePayload, type ProfileInput } from './schemas'

const f = es.users.fields

const FIELDS: { name: keyof ProfileInput; md: number }[] = [
  { name: 'name', md: 6 },
  { name: 'last_name', md: 6 },
  { name: 'dni', md: 3 },
  { name: 'phone', md: 3 },
  { name: 'address', md: 12 },
  { name: 'city', md: 5 },
  { name: 'province', md: 5 },
  { name: 'zip_code', md: 2 },
]

export function ProfileForm({ user }: { user: TenantUser }) {
  const { enqueueSnackbar } = useSnackbar()
  const { update } = useSession()
  const save = useUpdateProfile()
  const { register, handleSubmit, formState, setError, reset } = useForm<ProfileInput>({
    resolver: zodResolver(profileSchema),
    defaultValues: profileToForm(user),
  })

  const onSubmit = handleSubmit(async values => {
    try {
      const saved = await save.mutateAsync(toProfilePayload(values))
      reset(profileToForm(saved))
      // El nombre del menú de usuario sale de la sesión.
      void update()
      enqueueSnackbar(es.profile.saved, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)

      if (!applyFieldErrors(apiError, setError, PROFILE_FIELDS)) enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  return (
    <Card component="form" onSubmit={onSubmit} noValidate>
      <CardContent>
        <Typography variant="h3" mb={2}>
          {es.profile.data}
        </Typography>
        <Grid container spacing={2}>
          <Grid size={{ xs: 12, md: 6 }}>
            <TextField label={f.email} value={user.email} disabled helperText={es.profile.emailLocked} />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }} />
          {FIELDS.map(field => (
            <Grid key={field.name} size={{ xs: 12, md: field.md }}>
              <TextField
                label={f[field.name]}
                {...register(field.name)}
                error={!!formState.errors[field.name]}
                helperText={formState.errors[field.name]?.message}
              />
            </Grid>
          ))}
        </Grid>
        <Stack direction="row" justifyContent="flex-end" mt={2}>
          <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
            {es.common.save}
          </Button>
        </Stack>
      </CardContent>
    </Card>
  )
}
```

`web/src/features/profile/PasswordChangeForm.tsx`:

```tsx
'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Card, CardContent, Stack, TextField, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

import { useChangePassword } from './api'
import { PASSWORD_CHANGE_FIELDS, passwordChangeSchema, type PasswordChangeInput } from './schemas'

const t = es.profile
const empty: PasswordChangeInput = { current_password: '', password: '', password_confirmation: '' }

export function PasswordChangeForm() {
  const { enqueueSnackbar } = useSnackbar()
  const change = useChangePassword()
  const { register, handleSubmit, formState, setError, reset } = useForm<PasswordChangeInput>({
    resolver: zodResolver(passwordChangeSchema),
    defaultValues: empty,
  })

  const onSubmit = handleSubmit(async values => {
    try {
      await change.mutateAsync(values)
      reset(empty)
      enqueueSnackbar(t.passwordChanged, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)

      if (!applyFieldErrors(apiError, setError, PASSWORD_CHANGE_FIELDS))
        enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  return (
    <Card component="form" onSubmit={onSubmit} noValidate>
      <CardContent>
        <Typography variant="h3" mb={2}>
          {t.password}
        </Typography>
        <Stack spacing={2} maxWidth={420}>
          <TextField
            id="current_password"
            label={t.currentPassword}
            type="password"
            autoComplete="current-password"
            {...register('current_password')}
            error={!!formState.errors.current_password}
            helperText={formState.errors.current_password?.message}
          />
          <TextField
            id="new_password"
            label={t.newPassword}
            type="password"
            autoComplete="new-password"
            {...register('password')}
            error={!!formState.errors.password}
            helperText={formState.errors.password?.message ?? es.validation.passwordRules}
          />
          <TextField
            id="new_password_confirmation"
            label={t.confirmation}
            type="password"
            autoComplete="new-password"
            {...register('password_confirmation')}
            error={!!formState.errors.password_confirmation}
            helperText={formState.errors.password_confirmation?.message}
          />
          <Stack direction="row" justifyContent="flex-end">
            <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
              {t.changePassword}
            </Button>
          </Stack>
        </Stack>
      </CardContent>
    </Card>
  )
}
```

`web/src/features/profile/ProfileView.tsx`:

```tsx
'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'

import { useProfile } from './api'
import { AvatarCard } from './AvatarCard'
import { PasswordChangeForm } from './PasswordChangeForm'
import { ProfileForm } from './ProfileForm'

export function ProfileView() {
  const profile = useProfile()

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.profile.title}</Typography>
      {profile.isError ? (
        <LoadError error={profile.error} onRetry={profile.refetch} />
      ) : profile.isPending ? (
        <CircularProgress />
      ) : (
        <>
          <AvatarCard user={profile.data} />
          <ProfileForm key={profile.data.id} user={profile.data} />
          <PasswordChangeForm />
        </>
      )}
    </Stack>
  )
}
```

`web/src/app/(app)/(main)/perfil/page.tsx`:

```tsx
import type { Metadata } from 'next'

import { ProfileView } from '@/features/profile/ProfileView'
import { es } from '@/i18n/es'
import { requireTenantSession } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.profile.title }

export default async function ProfilePage() {
  await requireTenantSession()

  return <ProfileView />
}
```

En `web/src/components/layout/UserMenu.tsx`:
- añadir los imports `import PersonOutlined from '@mui/icons-material/PersonOutlined'` e `import Link from 'next/link'`;
- en el `IconButton`, cambiar `aria-label={user.name}` por `aria-label={es.account.menuAria(user.name)}`;
- entre el `<Divider />` y la entrada de cerrar sesión, añadir:

```tsx
        {!user.is_superadmin && (
          <MenuItem component={Link} href="/perfil" onClick={() => setAnchor(null)}>
            <ListItemIcon>
              <PersonOutlined fontSize="small" />
            </ListItemIcon>
            {es.account.profile}
          </MenuItem>
        )}
```

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde, incluidas las pruebas existentes de `features/auth` (el refactor de `passwordSchema` no cambia su comportamiento).

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "feat(web): página Mi perfil con avatar, datos y cambio de contraseña

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 9: Pendientes de la web: `z.email()`, `ERR_CANCELED` y pruebas de `createApiClient`

**Archivos:**
- Crear: `web/src/lib/api/retry.ts`
- Modificar:
  - `web/src/lib/api/errors.ts`, `web/src/app/providers.tsx`
  - `web/src/features/auth/schemas.ts`, `web/src/features/platform/tenants/schemas.ts`, `web/src/features/signup/schemas.ts`
  - `web/src/features/platform/tenants/TenantForm.tsx`
  - `web/src/i18n/es.ts` (`errors.canceled`)
- Test: `web/src/lib/api/errors.test.ts`, `web/src/lib/api/retry.test.ts`, `web/src/lib/api/client.test.ts`, `web/src/features/auth/schemas.test.ts`

**Interfaces:**
- Consume: `requiredString`, `optionalString`, `requiredEmail`, `fieldError` (tarea 4); `handleUnauthorized`, `resetUnauthorized` (`lib/api/unauthorized.ts`).
- Produce:
  - `toApiError` devuelve `ApiError(0, 'CANCELED', es.errors.canceled)` para una petición abortada (`ERR_CANCELED`), distinta de `NETWORK_ERROR`.
  - `shouldRetry(failureCount: number, error: unknown): boolean` (la usa el `QueryClient`): reintenta hasta 2 veces los fallos de red y los 5xx; nunca los 4xx ni los `CANCELED`.
  - Ningún esquema usa ya `z.string().email()`: todos usan `requiredEmail` (`z.email()`).

- [ ] **Paso 1: Escribir las pruebas que fallan**

Añadir a `web/src/lib/api/errors.test.ts` (y `CanceledError` al import de `axios`):

```ts
  it('distingue una petición cancelada (ERR_CANCELED) de un fallo de red', () => {
    const error = toApiError(new CanceledError())

    expect(error).toMatchObject({ status: 0, code: 'CANCELED', message: es.errors.canceled })
  })
```

`web/src/lib/api/retry.test.ts`:

```ts
import { ApiError } from './errors'
import { shouldRetry } from './retry'

describe('shouldRetry', () => {
  it('reintenta hasta 2 veces los fallos de red y los 5xx', () => {
    expect(shouldRetry(0, new ApiError(0, 'NETWORK_ERROR', 'x'))).toBe(true)
    expect(shouldRetry(1, new ApiError(503, 'HTTP_ERROR', 'x'))).toBe(true)
    expect(shouldRetry(2, new ApiError(503, 'HTTP_ERROR', 'x'))).toBe(false)
  })

  it('no reintenta los 4xx ni las peticiones canceladas', () => {
    expect(shouldRetry(0, new ApiError(404, 'NOT_FOUND', 'x'))).toBe(false)
    expect(shouldRetry(0, new ApiError(422, 'VALIDATION_FAILED', 'x'))).toBe(false)
    expect(shouldRetry(0, new ApiError(0, 'CANCELED', 'x'))).toBe(false)
  })

  it('reintenta los errores que no son de la API', () => {
    expect(shouldRetry(0, new Error('x'))).toBe(true)
  })
})
```

Añadir a `web/src/lib/api/client.test.ts` (con `import { handleUnauthorized, resetUnauthorized } from './unauthorized'`):

```ts
  it('sin token no envía la cabecera Authorization', async () => {
    const client = createApiClient()
    new MockAdapter(client).onGet('/x').reply(config => [200, { auth: config.headers?.Authorization ?? null }])

    await expect(client.get('/x')).resolves.toMatchObject({ data: { auth: null } })
  })

  it('varios 401 a la vez cierran la sesión una sola vez', async () => {
    resetUnauthorized()
    const signOut = vi.fn().mockResolvedValue(undefined)
    const client = createApiClient({ token: 't', onUnauthorized: () => handleUnauthorized(signOut) })
    new MockAdapter(client).onGet('/me').reply(401, {})

    await Promise.allSettled([client.get('/me'), client.get('/me'), client.get('/me')])

    expect(signOut).toHaveBeenCalledTimes(1)
  })

  it('una petición cancelada no es un error de red ni cierra la sesión', async () => {
    const onUnauthorized = vi.fn()
    const client = createApiClient({ token: 't', onUnauthorized })
    new MockAdapter(client).onGet('/lenta').reply(200, {})
    const controller = new AbortController()
    controller.abort()

    await expect(client.get('/lenta', { signal: controller.signal })).rejects.toMatchObject({
      status: 0,
      code: 'CANCELED',
    })
    expect(onUnauthorized).not.toHaveBeenCalled()
  })
```

Añadir a `web/src/features/auth/schemas.test.ts`:

```ts
  it('valida el email con el mensaje en español', () => {
    expect(loginSchema.safeParse({ email: 'ana@', password: 'x' }).error?.issues[0]?.message).toBe(es.validation.email)
    expect(forgotSchema.safeParse({ email: '' }).error?.issues[0]?.message).toBe(es.validation.required)
  })
```

- [ ] **Paso 2: Ejecutar las pruebas y comprobar que fallan**

Ejecutar: `pnpm test src/lib/api src/features/auth`
Resultado esperado: FAIL con `Failed to resolve import "./retry"`; la prueba de `CanceledError` falla porque hoy se convierte en `NETWORK_ERROR`, y la de la petición cancelada del cliente por lo mismo. Las de los esquemas pasan ya (protegen el refactor del paso 3).

Además, comprobar los usos que hay que quitar:

Ejecutar: `grep -rn "\.email(" src`
Resultado esperado: tres coincidencias (`features/auth/schemas.ts`, `features/platform/tenants/schemas.ts`, `features/signup/schemas.ts`).

- [ ] **Paso 3: Implementar**

En `web/src/i18n/es.ts`, en `errors`, añadir `canceled: 'La petición se ha cancelado.',`.

En `web/src/lib/api/errors.ts`:
- cambiar el import a `import { isAxiosError, isCancel } from 'axios'`;
- al principio de `toApiError`, tras `if (error instanceof ApiError) return error`:

```ts
  // Una petición abortada (navegación, AbortController) no es un fallo de red: no se avisa ni se reintenta.
  if (isCancel(error) || (isAxiosError(error) && error.code === 'ERR_CANCELED'))
    return new ApiError(0, 'CANCELED', es.errors.canceled)
```

`web/src/lib/api/retry.ts`:

```ts
import { ApiError } from './errors'

/** Reintentos de TanStack Query: hasta 2 para fallos de red y 5xx; nunca 4xx ni peticiones canceladas. */
export function shouldRetry(failureCount: number, error: unknown): boolean {
  if (failureCount >= 2) return false
  if (!(error instanceof ApiError)) return true
  if (error.code === 'CANCELED') return false

  return error.status === 0 || error.status >= 500
}
```

En `web/src/app/providers.tsx`:
- sustituir `import { ApiError } from '@/lib/api/errors'` por `import { shouldRetry } from '@/lib/api/retry'`;
- en `defaultOptions.queries`, sustituir la función `retry` por `retry: shouldRetry,`.

En `web/src/features/auth/schemas.ts`:
- borrar `const email = …`;
- añadir `import { requiredEmail } from '@/lib/forms/fields'`;
- usar `requiredEmail`:

```ts
export const loginSchema = z.object({ email: requiredEmail, password: z.string().min(1, es.validation.required) })
export type LoginInput = z.infer<typeof loginSchema>

export const forgotSchema = z.object({ email: requiredEmail })
export type ForgotInput = z.infer<typeof forgotSchema>
```

En `web/src/features/platform/tenants/schemas.ts`:
- borrar las tres constantes locales `required`, `optional` y `email`;
- añadir, con los demás imports:

```ts
import { optionalString as optional, requiredEmail as email, requiredString as required } from '@/lib/forms/fields'
```

(El resto del archivo no cambia: sigue usando `required()`, `optional()` y `email` con la misma firma.)

En `web/src/features/signup/schemas.ts`:
- borrar las constantes locales `required` y `optional`;
- añadir `import { optionalString as optional, requiredEmail, requiredString as required } from '@/lib/forms/fields'`;
- en `owner`, sustituir `email: z.string().trim().min(1, es.validation.required).email(es.validation.email),` por `email: requiredEmail,`.

En `web/src/features/platform/tenants/TenantForm.tsx` (pendiente «helpers de formulario duplicados»):
- borrar la función local `errorAt`;
- añadir `import { fieldError } from '@/lib/forms/fields'`;
- sustituir `const message = errorAt(formState.errors, field.name)` por `const message = fieldError(formState.errors, field.name)`.

- [ ] **Paso 4: Ejecutar las pruebas y comprobar que pasan**

Ejecutar: `pnpm test && pnpm typecheck && pnpm lint`
Resultado esperado: todo en verde, incluidas las pruebas existentes de `signup`, `platform/tenants` y `auth`.

Ejecutar: `grep -rn "\.email(" src`
Resultado esperado: ninguna coincidencia.

- [ ] **Paso 5: Comprobación completa y commit**

```bash
pnpm format && pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add web && git commit -m "fix(web): z.email() en todos los esquemas, peticiones canceladas aparte y pruebas de createApiClient

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Tarea 10: Documentación y prueba en el navegador

**Archivos:**
- Modificar: `CLAUDE.md` (sección «Reglas de la web»), `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`

**Interfaces:**
- Consume: todo lo anterior y la API de 3A terminada.
- Produce: reglas de la web actualizadas, pendientes al día y el flujo completo verificado en el navegador.

- [ ] **Paso 1: CLAUDE.md**

En «Reglas de la web», sustituir el punto que empieza por «Listados (`DataGrid`)» por:

```markdown
- Listados: `useServerList` + `DataTable` (`src/components/data/`). Paginación y ordenación en servidor, `sortingOrder={['asc','desc']}` y `-created_at` por defecto; búsqueda con debounce real (300 ms) y filtros con `FilterSelect` (sus claves son los nombres de `filter[...]` de la API), que vuelven a la página 0. La query de cada feature recibe `list.params` (que forman parte de la clave) y los envía con `toListQuery()`. Solo son ordenables las columnas que admite la API (el resto con `sortable: false`). La columna principal es un `LinkCell` a la ficha (teclado); el clic en la fila queda para el ratón. Errores con `LoadError` (Reintentar). Excepción: catálogos cortos que la API no pagina (roles) usan una `Table` simple.
```

y añadir al final de la sección:

```markdown
- Páginas de cliente: todas en `src/app/(app)/(main)`; las que exigen permiso llaman a `requireTenantPermission(permiso)` (404 sin él, como la API) y leen los ids con `parseId()`.
- Documentos: `FileList` con el endpoint de la colección (`/pharmacies/{id}/files`, `/users/{id}/files`); quien la monta decide `canUpload`/`canDelete` con los permisos de la ficha dueña. La descarga pide la URL firmada (`GET /files/{id}/url`) y la abre con `openUrl()`.
- Límites del plan: un 422 `PLAN_LIMIT_REACHED` se muestra con `PlanLimitNotice` (enlace a `/suscripcion` solo con `billing.manage`). El límite de farmacias se adelanta con `pharmacyLimitReached(account)`.
- Sesión: llamar a `update()` tras guardar el perfil o el avatar, crear/editar/borrar farmacias (la sesión lista las farmacias) y guardar un rol que tiene el propio usuario.
- Formularios: helpers de Zod en `src/lib/forms/fields.ts` (`requiredString`, `optionalString`, `requiredEmail`/`optionalEmail` con `z.email()`, `integerString`, `decimalString`) y paso al payload con `emptyToNull`/`toNumberOrNull`; `fieldError()` para rutas con puntos. Nunca `z.string().email()`.
- Errores: `ApiError.details` trae el `errors` de la respuesta tal cual (p. ej. `USER_EXISTS_INACTIVE` → `{user_id, name}`); una petición abortada es `CANCELED`, no `NETWORK_ERROR`, y no se reintenta (`shouldRetry`).
- Pruebas: datos de ejemplo en `src/test/fixtures.ts` (`makeAccount`, `makePharmacy`, `makeUser`). Los `select` de MUI se buscan por `combobox` con `^Etiqueta` (con `name`, su nombre accesible incluye el valor mostrado).
```

- [ ] **Paso 2: Pendientes**

En `docs/superpowers/backlog/2026-10-06-pendientes-tras-hito1.md`:
- en «Hito 3», borrar la subsección «### Web» completa (todos sus puntos quedan hechos en este plan). La subsección «### API» la limpia el plan 3A;
- en «Pulido de suscripciones», sustituir «Web: helpers de formulario duplicados entre features; segundo botón en la pantalla de bloqueo.» por «Web: segundo botón en la pantalla de bloqueo.»;
- añadir al final:

```markdown
## Tras el hito 3 (web)

- Avatar en el menú de usuario: necesita `user.avatar_url` en `/auth/login` y `/auth/me`.
- Descargas: si algún navegador bloquea la pestaña que abre `openUrl()` tras pedir la URL firmada, abrir la pestaña antes de la petición y asignarle la URL después.
- Pestaña activa de la ficha de farmacia en la URL (`?tab=`) para poder enlazarla.
- Perfil y avatar del Super-administrador (hito 7, spec del hito 3 §3.5).
```

- [ ] **Paso 3: Prueba en el navegador del flujo completo**

Preparación (API de 3A en el puerto 8001; ver «Comandos (api/)» en CLAUDE.md):

```bash
# api/
php artisan migrate --force && php artisan gesfar:sync-permissions
php artisan db:seed --class=LocalDemoSeeder          # titular@gesfar.test, plan de 2 farmacias y 5 trabajadores
php artisan gesfar:create-superadmin                 # si no hay Super-administrador local
php artisan serve --port=8001
php artisan queue:work                               # en otra terminal: invitaciones
# web/
NEXT_PUBLIC_API_URL=http://localhost:8001/api pnpm dev
```

Crear la contraseña de `titular@gesfar.test` con el enlace de `storage/logs/laravel.log` y comprobar, en este orden:

1. **Menú y perfil.** Entrar como titular: el menú tiene Inicio, Farmacias, Usuarios, Roles y Mi suscripción. El lector de pantalla anuncia el avatar como «Cuenta de Titular» y su menú lleva a «Mi perfil».
2. **Plataforma.** Como Super-administrador, en `/platform/tenants` y `/platform/demo-requests`:
   - la búsqueda solo pide al dejar de teclear (pestaña Red);
   - los filtros vuelven a la página 1;
   - la ordenación alterna ascendente y descendente, sin estado «sin orden»;
   - con Tab se llega al enlace (o a «Ver») de cada fila y Enter abre la ficha.
3. **Farmacias.**
   - Crear una segunda farmacia rellenando todas las secciones, con dos sistemas como chips: se abre su ficha y la portada (Inicio) ya la lista.
   - Con 2 de 2, el botón «Nueva farmacia» queda desactivado y el aviso enlaza a «Mi suscripción».
   - En «Documentos»:
     - subir un PDF arrastrándolo y otro con «Elegir archivo»;
     - descargar uno: se abre en otra pestaña;
     - borrar uno tras confirmar;
     - un `.exe` o un archivo de más de 10 MB se rechazan sin llamar a la API.
   - Eliminar la segunda farmacia; al intentar eliminar la última, aparece el aviso de la API.
4. **Usuarios.**
   - Crear un farmacéutico asignado a «Farmacia Demo Centro»: aparece la invitación en el log.
   - Filtrar por rol, farmacia y estado.
   - En su ficha: «Reenviar invitación», y luego «Desactivar» con confirmación.
   - Dar de alta otra vez ese email: aparece «Este email es de …, que está desactivado. ¿Reactivarlo?» y, al aceptar, se abre su ficha activa.
   - Crear usuarios hasta pasar de 5 activos: el aviso enlaza a «Mi suscripción».
   - Eliminar un usuario: la confirmación explica que el email queda libre.
   - Subir un documento privado.
   - La pestaña «Usuarios» de la farmacia lista solo a los suyos.
5. **Roles.**
   - El Titular aparece con candado y en solo lectura.
   - Crear «Auxiliar» con «Marcar todo» en Farmacias: no marca ninguna restricción «Solo asignados» de Centros o Albaranes.
   - Borrar un rol con usuarios muestra el 409 de la API.
   - Dar `roles.manage` al rol Farmacéutico y entrar como ese usuario. Quitar `users.view` de su propio rol: «Usuarios» desaparece del menú al guardar, sin cerrar sesión.
6. **Perfil.**
   - Cambiar el nombre: el menú del avatar lo muestra al momento.
   - Subir una foto con vista previa, guardarla y quitarla; una de más de 2 MB se rechaza.
   - Cambiar la contraseña con la actual mal (error en su campo) y bien: aparece el aviso y, en otra sesión abierta en otro navegador, la siguiente petición devuelve al login.
7. **Aislamiento.** Con un segundo cliente creado desde la plataforma, abrir `/farmacias/{id}` y `/usuarios/{id}` de ids del primero: la página muestra el error de la API (404) con «Reintentar» y ningún dato ajeno.
8. **Red.** Con la API parada, los listados muestran el error con «Reintentar». Al volver a arrancarla, «Reintentar» recupera la lista. Navegar deprisa entre páginas no muestra avisos de «petición cancelada».

Si algún punto falla, se corrige antes del commit siguiendo superpowers:systematic-debugging, con una prueba que lo reproduzca en la tarea dueña del código.

- [ ] **Paso 4: Comprobación final y commit**

```bash
pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build
cd .. && git add CLAUDE.md docs web && git commit -m "docs: reglas de la web del hito 3 y pendientes

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

## Cobertura de la especificación

| Spec | Tarea |
|---|---|
| §4 Tabla de listado compartida (`useServerList`, `DataTable`) y migración de plataforma | 1 |
| §4 `FileList` (arrastrar o elegir, listar, descargar con URL firmada, borrar con confirmación, según permisos) | 2 |
| §4 Farmacias: listado, «Nueva farmacia» desactivada en el límite con enlace a «Mi suscripción» | 3 |
| §4 Farmacias: formulario por secciones, ficha con Resumen y Documentos | 4 |
| §4 Farmacias: pestaña Usuarios | 6 |
| §4 Usuarios: listado con filtros de rol, farmacia y estado; alta y edición; diálogo `USER_EXISTS_INACTIVE` | 5 |
| §4 Usuarios: ficha con datos, rol, farmacias, documentos privados, activar/desactivar, reenviar invitación, borrar (email libre), límite enlazado | 6 |
| §4 Roles: listado con usuarios y candado, matriz por módulo con «marcar todo» y «Solo asignados», Titular en solo lectura | 7 |
| §4 Perfil: `/perfil` desde el menú del avatar, datos, avatar con vista previa, contraseña, `update()` | 8 |
| §4 Sesión: `update()` tras el propio perfil y tras editar un rol propio | 7, 8 (y farmacias en 4) |
| §4 Menú: Farmacias, Usuarios y Roles con su permiso | 3, 5, 7 |
| §4 Grupo de rutas `(app)/(main)` | 3–8 |
| §4 Pendientes: `z.email()`, `aria-label` del avatar, `ERR_CANCELED`, pruebas de `createApiClient` | 9 (avatar en 8) |
| §5 Web: pruebas de `useServerList`, `DataTable`, `FileList`, matriz, diálogo de reactivación y esquemas | 1, 2, 4, 5, 7, 8 |
| §5 Web: prueba en el navegador con la API en :8001 | 10 |
| §6 3B.7 Documentación | 10 |
