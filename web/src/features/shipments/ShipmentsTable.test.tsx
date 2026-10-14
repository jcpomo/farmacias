import { fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeShipmentListItem } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import type * as ApiModule from './api'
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
  EMPTY_SHIPMENT_FILTERS: (await importOriginal<typeof ApiModule>()).EMPTY_SHIPMENT_FILTERS,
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
})
