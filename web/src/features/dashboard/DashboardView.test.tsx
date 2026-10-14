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
    expect(replace).toHaveBeenLastCalledWith('/?farmacia=10', { scroll: false })

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(t.pharmacy) }))
    await userEvent.click(screen.getByRole('option', { name: t.allPharmacies }))
    expect(replace).toHaveBeenLastCalledWith('/', { scroll: false })
  })

  it('con una sola farmacia no hay selector', () => {
    view(null, ONE)

    expect(screen.queryByRole('combobox', { name: startsWith(t.pharmacy) })).not.toBeInTheDocument()
  })
})
