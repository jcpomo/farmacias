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
