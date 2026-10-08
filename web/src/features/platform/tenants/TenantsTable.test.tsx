import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { Tenant } from '@/lib/api/types'

import type { TenantListParams } from './api'
import { TenantsTable } from './TenantsTable'

const useTenants = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('./api', () => ({ useTenants: (params: TenantListParams) => useTenants(params) }))

const tenant: Tenant = {
  id: 7,
  name: 'Farmacia Centro',
  cif: 'B12345678',
  contact_email: 'centro@farmacia.com',
  contact_phone: null,
  status: 'active',
  notes: null,
  suspended_at: null,
  cancelled_at: null,
  created_at: '2026-10-01T10:00:00Z',
  pharmacies_count: 1,
  users_count: 2,
  billing_status: 'trialing',
  trial_ends_at: '2026-10-16T10:00:00Z',
  billing_blocked_at: null,
  purge_scheduled_at: null,
  limits: { pharmacies: 1, centers: 0, users: 1 },
  has_stripe_customer: false,
  stripe_customer_url: null,
}

function lastParams(): TenantListParams {
  return useTenants.mock.calls.at(-1)?.[0] as TenantListParams
}

describe('TenantsTable', () => {
  beforeEach(() => {
    useTenants.mockReset()
    useTenants.mockReturnValue({
      data: { data: [tenant], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
  })

  it('muestra el error de la lista con opción de reintentar', () => {
    useTenants.mockReturnValue({
      data: undefined,
      isFetching: false,
      error: new ApiError(500, 'SERVER_ERROR', 'Fallo del servidor'),
      refetch: vi.fn(),
    })
    render(<TenantsTable />)

    expect(screen.getByText('Fallo del servidor')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })

  it('pinta el nombre como enlace a la ficha para llegar con el teclado', () => {
    render(<TenantsTable />)

    expect(screen.getByRole('link', { name: 'Farmacia Centro' })).toHaveAttribute('href', '/platform/tenants/7')
  })

  it('pide la lista ordenada en el servidor, por defecto por fecha de alta descendente', async () => {
    render(<TenantsTable />)

    expect(lastParams().sort).toBe('-created_at')

    const header = screen.getByRole('columnheader', { name: es.platform.tenants.name })
    await userEvent.click(within(header).getByText(es.platform.tenants.name))

    expect(lastParams()).toMatchObject({ sort: 'name', page: 1 })
  })

  it('solo permite ordenar por las columnas que admite la API', () => {
    render(<TenantsTable />)

    const sortable = screen
      .getAllByRole('columnheader')
      .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
      .map(header => header.getAttribute('data-field'))

    expect(sortable).toEqual(['name', 'status', 'trial_ends_at', 'created_at'])
  })

  it('filtra por estado de cobro en el servidor y vuelve a la página 1', async () => {
    render(<TenantsTable />)

    await userEvent.click(screen.getByRole('combobox', { name: new RegExp(`^${es.platform.tenants.billingStatus}`) }))
    await userEvent.click(screen.getByRole('option', { name: es.billing.status.past_due }))

    expect(lastParams()).toMatchObject({ page: 1, filters: { status: '', billing_status: 'past_due' } })
  })
})
