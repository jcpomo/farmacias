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
})
