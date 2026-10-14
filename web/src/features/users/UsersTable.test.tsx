import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeUser } from '@/test/fixtures'

import type * as ApiModule from './api'
import type { UserListParams } from './api'
import { UsersTable } from './UsersTable'

const useUsers = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update: vi.fn() }) }))
vi.mock('@/features/roles/api', () => ({
  useRoles: () => ({ data: [{ id: 2, name: 'Farmacéutico', protected: false, users_count: 1, assignable: true }] }),
}))
vi.mock('./api', async importOriginal => ({
  EMPTY_USER_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_USER_FILTERS,
  useUsers: (params: UserListParams) => useUsers(params),
}))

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

  it('arranca con los filtros de la URL (enlace «Usuarios activos» del panel)', () => {
    render(<UsersTable initialFilters={{ active: 'true', pharmacy: '10' }} />)

    expect(lastParams().filters).toEqual({ role: '', pharmacy: '10', active: 'true' })
    expect(screen.getByRole('combobox', { name: label(es.common.status) })).toHaveTextContent(t.activeFilter.active)
  })

  it('dentro de una farmacia, su filtro fijo manda sobre el de la URL', () => {
    render(<UsersTable pharmacyId={10} initialFilters={{ pharmacy: '11', active: 'true' }} />)

    expect(lastParams().filters).toEqual({ role: '', pharmacy: '10', active: 'true' })
  })
})
