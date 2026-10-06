import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { DemoRequest } from '@/lib/api/types'

import type { DemoRequestListParams } from './api'
import { DemoRequestsTable } from './DemoRequestsTable'

const useDemoRequests = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }))
vi.mock('./api', () => ({
  useDemoRequests: (params: DemoRequestListParams) => useDemoRequests(params),
  useUpdateDemoRequest: () => ({ mutateAsync: vi.fn() }),
}))

const t = es.platform.demoRequests

const demo: DemoRequest = {
  id: 3,
  contact_name: 'Ana López',
  pharmacy_name: 'Farmacia Norte',
  email: 'ana@farmacia.com',
  phone: '600000000',
  province: 'Madrid',
  num_pharmacies: 1,
  message: null,
  status: 'new',
  internal_notes: null,
  tenant_id: null,
  created_at: '2026-10-01T10:00:00Z',
}

function lastParams(): DemoRequestListParams {
  return useDemoRequests.mock.calls.at(-1)?.[0] as DemoRequestListParams
}

describe('DemoRequestsTable', () => {
  beforeEach(() => {
    useDemoRequests.mockReset()
    useDemoRequests.mockReturnValue({
      data: { data: [demo], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } },
      isFetching: false,
      error: null,
      refetch: vi.fn(),
    })
  })

  it('abre la solicitud desde un botón accesible por teclado', async () => {
    render(<DemoRequestsTable />)

    await userEvent.click(screen.getByRole('button', { name: t.viewAria('Farmacia Norte') }))

    expect(screen.getByRole('heading', { name: 'Farmacia Norte' })).toBeInTheDocument()
  })

  it('pide la lista ordenada en el servidor, por defecto por fecha descendente', async () => {
    render(<DemoRequestsTable />)

    expect(lastParams().sort).toBe('-created_at')

    const header = screen.getByRole('columnheader', { name: t.pharmacyName })
    await userEvent.click(within(header).getByText(t.pharmacyName))

    expect(lastParams()).toMatchObject({ sort: 'pharmacy_name', page: 1 })
  })
})
