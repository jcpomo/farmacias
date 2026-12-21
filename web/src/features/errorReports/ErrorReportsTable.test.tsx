import { act, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { SEARCH_DEBOUNCE_MS } from '@/components/data/useServerList'
import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeErrorReportListItem } from '@/test/fixtures'

import type { ErrorReportListParams } from './api'
import { ErrorReportsTable } from './ErrorReportsTable'

const t = es.platform.errorReports
const useErrorReports = vi.fn()
const push = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('./api', () => ({ useErrorReports: (params: ErrorReportListParams) => useErrorReports(params) }))

function lastParams(): ErrorReportListParams {
  return useErrorReports.mock.calls.at(-1)?.[0] as ErrorReportListParams
}

function ok(rows = [makeErrorReportListItem()]) {
  return {
    data: { data: rows, meta: { current_page: 1, per_page: 25, total: rows.length, last_page: 1 } },
    isFetching: false,
    error: null,
    refetch: vi.fn(),
  }
}

describe('ErrorReportsTable', () => {
  beforeEach(() => {
    useErrorReports.mockReset()
    useErrorReports.mockReturnValue(ok())
    push.mockReset()
  })

  it('pinta mensaje (enlace a la ficha), origen, veces y estado', () => {
    render(<ErrorReportsTable />)

    expect(screen.getByRole('heading', { name: t.title })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Cannot read properties of undefined/ })).toHaveAttribute(
      'href',
      '/platform/errores/41'
    )
    const grid = within(screen.getByRole('grid', { name: t.title }))
    expect(grid.getByText(t.sources['web-browser'])).toBeInTheDocument()
    expect(grid.getByRole('gridcell', { name: '3' })).toBeInTheDocument()
    expect(grid.getByText(t.status.open)).toBeInTheDocument()
  })

  it('por defecto pide los abiertos, por última vez descendente', () => {
    render(<ErrorReportsTable />)

    expect(lastParams()).toMatchObject({ sort: '-last_seen_at', filters: { status: 'open', source: '' } })
  })

  it('solo permite ordenar por veces y última vez', () => {
    render(<ErrorReportsTable />)

    const sortable = screen
      .getAllByRole('columnheader')
      .filter(header => header.classList.contains('MuiDataGrid-columnHeader--sortable'))
      .map(header => header.getAttribute('data-field'))

    expect(sortable).toEqual(['occurrences', 'last_seen_at'])
  })

  it('ordena por veces en el servidor', async () => {
    render(<ErrorReportsTable />)

    const header = screen.getByRole('columnheader', { name: t.occurrences })
    await userEvent.click(within(header).getByText(t.occurrences))

    expect(lastParams()).toMatchObject({ sort: 'occurrences', page: 1 })
  })

  it('filtra por estado (también todos) y por origen', async () => {
    render(<ErrorReportsTable />)

    await userEvent.click(screen.getByRole('combobox', { name: new RegExp(`^${es.common.status}`) }))
    await userEvent.click(screen.getByRole('option', { name: t.status.resolved }))
    expect(lastParams().filters).toEqual({ status: 'resolved', source: '' })

    await userEvent.click(screen.getByRole('combobox', { name: new RegExp(`^${es.common.status}`) }))
    await userEvent.click(screen.getByRole('option', { name: es.common.all }))
    expect(lastParams().filters).toEqual({ status: '', source: '' })

    await userEvent.click(screen.getByRole('combobox', { name: new RegExp(`^${t.source}`) }))
    await userEvent.click(screen.getByRole('option', { name: t.sources.api }))
    expect(lastParams()).toMatchObject({ page: 1, filters: { status: '', source: 'api' } })
  })

  it('busca con debounce', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    try {
      render(<ErrorReportsTable />)
      const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime })

      await user.type(screen.getByRole('searchbox', { name: es.common.search }), 'TypeError')
      expect(lastParams().search).toBe('')

      act(() => {
        vi.advanceTimersByTime(SEARCH_DEBOUNCE_MS)
      })
      expect(lastParams().search).toBe('TypeError')
    } finally {
      vi.useRealTimers()
    }
  })

  it('muestra el error de la lista con opción de reintentar', () => {
    useErrorReports.mockReturnValue({
      data: undefined,
      isFetching: false,
      error: new ApiError(500, 'SERVER_ERROR', 'Fallo del servidor'),
      refetch: vi.fn(),
    })
    render(<ErrorReportsTable />)

    expect(screen.getByText('Fallo del servidor')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })
})
