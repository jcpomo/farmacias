import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { formatDateTime } from '@/lib/format'
import { makeErrorReport } from '@/test/fixtures'

import { errorReportKeys } from './api'
import { ErrorReportDetail } from './ErrorReportDetail'

const t = es.platform.errorReports
const get = vi.fn()
const patch = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, patch }) }))

function renderDetail(client = new QueryClient({ defaultOptions: { queries: { retry: false } } })) {
  render(
    <QueryClientProvider client={client}>
      <ErrorReportDetail id={41} />
    </QueryClientProvider>
  )

  return client
}

function term(label: string): HTMLElement {
  const dt = screen.getByText(label, { selector: 'dt' })

  return dt.nextElementSibling as HTMLElement
}

beforeEach(() => {
  get.mockReset()
  patch.mockReset()
  enqueueSnackbar.mockReset()
})

describe('ErrorReportDetail', () => {
  it('muestra mensaje, contexto, veces, fechas y la pila en un <pre>', async () => {
    const report = makeErrorReport()
    get.mockResolvedValue({ data: { data: report } })
    renderDetail()

    expect(await screen.findByRole('heading', { name: report.message })).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/platform/error-reports/41')
    expect(screen.getByText(t.status.open)).toBeInTheDocument()
    expect(term(t.source)).toHaveTextContent(t.sources['web-browser'])
    expect(term(t.occurrences)).toHaveTextContent('3')
    expect(term(t.firstSeen)).toHaveTextContent(formatDateTime(report.first_seen_at))
    expect(term(t.lastSeen)).toHaveTextContent(formatDateTime(report.last_seen_at))
    expect(term(t.path)).toHaveTextContent('/albaranes/12')
    expect(term(t.release)).toHaveTextContent('abc1234')
    expect(term(t.userAgent)).toHaveTextContent('Chrome 120 / Windows')
    expect(term(t.user)).toHaveTextContent('9')
    expect(screen.getByRole('link', { name: '5' })).toHaveAttribute('href', '/platform/tenants/5')
    expect(term(t.method)).toHaveTextContent(es.common.empty)

    const pre = screen.getByText(/at render \(app\.js:10:5\)/)
    expect(pre.tagName).toBe('PRE')
  })

  it('muestra también las claves de contexto que no conoce y archivo:línea', async () => {
    get.mockResolvedValue({
      data: {
        data: makeErrorReport({
          source: 'api',
          file: 'app/Services/X.php',
          line: 12,
          trace: null,
          context: { last_heartbeat_at: '2026-12-21T10:00:00+00:00' },
        }),
      },
    })
    renderDetail()

    expect(await screen.findByText('last_heartbeat_at', { selector: 'dt' })).toBeInTheDocument()
    expect(term('last_heartbeat_at')).toHaveTextContent('2026-12-21T10:00:00+00:00')
    expect(term(t.file)).toHaveTextContent('app/Services/X.php:12')
    expect(screen.getByText(t.noTrace)).toBeInTheDocument()
  })

  it('marca como resuelto con PATCH e invalida listado y ficha', async () => {
    const report = makeErrorReport()
    const resolved = makeErrorReport({ status: 'resolved', resolved_at: '2026-12-21T11:00:00+00:00' })
    get.mockResolvedValueOnce({ data: { data: report } }).mockResolvedValue({ data: { data: resolved } })
    patch.mockResolvedValue({ data: { data: resolved } })
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    renderDetail(client)

    await userEvent.click(await screen.findByRole('button', { name: t.resolve }))

    expect(patch).toHaveBeenCalledWith('/platform/error-reports/41', { resolved: true })
    expect(await screen.findByRole('button', { name: t.reopen })).toBeInTheDocument()
    expect(screen.getByText(t.status.resolved)).toBeInTheDocument()
    expect(invalidate).toHaveBeenCalledWith({ queryKey: errorReportKeys.lists })
    expect(invalidate).toHaveBeenCalledWith({ queryKey: errorReportKeys.detail(41) })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.resolved, { variant: 'success' })
  })

  it('reabre uno resuelto', async () => {
    const resolved = makeErrorReport({ status: 'resolved', resolved_at: '2026-12-21T11:00:00+00:00' })
    get.mockResolvedValue({ data: { data: resolved } })
    patch.mockResolvedValue({ data: { data: makeErrorReport() } })
    renderDetail()

    await userEvent.click(await screen.findByRole('button', { name: t.reopen }))
    expect(term(t.resolvedAt)).toHaveTextContent(formatDateTime(resolved.resolved_at))

    expect(patch).toHaveBeenCalledWith('/platform/error-reports/41', { resolved: false })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.reopened, { variant: 'success' })
  })

  it('si el cambio falla avisa con el mensaje de la API y vuelve a pedir la ficha', async () => {
    get.mockResolvedValue({ data: { data: makeErrorReport() } })
    patch.mockRejectedValue(new ApiError(500, 'SERVER_ERROR', 'Fallo del servidor'))
    renderDetail()

    await userEvent.click(await screen.findByRole('button', { name: t.resolve }))

    await waitFor(() => expect(enqueueSnackbar).toHaveBeenCalledWith('Fallo del servidor', { variant: 'error' }))
    await waitFor(() => expect(get).toHaveBeenCalledTimes(2))
  })

  it('si no carga muestra el error con Reintentar', async () => {
    get.mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'No encontrado'))
    renderDetail()

    expect(await screen.findByText('No encontrado')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })
})
