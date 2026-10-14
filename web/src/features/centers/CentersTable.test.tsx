import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeCenterListItem, makeCenterOptions } from '@/test/fixtures'

import type * as ApiModule from './api'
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
vi.mock('./api', async importOriginal => ({
  EMPTY_CENTER_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_CENTER_FILTERS,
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

  it('con centers.create ofrece invitar un centro y ver las invitaciones', () => {
    account = makeAccount({ permissions: ['centers.view', 'centers.create'] })
    render(<CentersTable />)

    expect(screen.getByRole('button', { name: es.centerInvitations.invite })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.centerInvitations.manage })).toHaveAttribute(
      'href',
      '/centros/invitaciones'
    )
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

  it('arranca con los filtros de la URL (enlace «Centros activos» del panel)', () => {
    render(<CentersTable initialFilters={{ status: 'active', pharmacy: '10' }} />)

    expect(lastParams()).toMatchObject({ page: 1, filters: { status: 'active', pharmacy: '10', trashed: '' } })
    expect(screen.getByRole('combobox', { name: /^Estado/ })).toHaveTextContent('Activo')
    expect(screen.getByRole('combobox', { name: new RegExp(`^${t.filterPharmacy}`) })).toHaveTextContent(
      'Farmacia Centro'
    )
  })
})
