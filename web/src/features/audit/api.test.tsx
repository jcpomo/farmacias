import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeAuditLog } from '@/test/fixtures'

import { EMPTY_AUDIT_FILTERS, useAuditActors, useAuditLogs } from './api'

const get = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get }) }))

function wrapper({ children }: { children: ReactNode }) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })

  return <QueryClientProvider client={client}>{children}</QueryClientProvider>
}

describe('API de auditoría', () => {
  beforeEach(() => vi.clearAllMocks())

  it('el listado envía página, búsqueda, orden y filtros como filter[...]', async () => {
    const page = { data: [makeAuditLog()], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } }
    get.mockResolvedValue({ data: page })

    const { result } = renderHook(
      () =>
        useAuditLogs({
          page: 2,
          perPage: 25,
          search: 'ALB',
          sort: '-created_at',
          filters: { ...EMPTY_AUDIT_FILTERS, actor_id: '7', subject_type: 'shipment', from: '2026-10-01' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.data).toEqual(page))
    expect(get).toHaveBeenCalledWith('/audit-logs', {
      params: {
        page: 2,
        per_page: 25,
        search: 'ALB',
        sort: '-created_at',
        'filter[actor_id]': '7',
        'filter[subject_type]': 'shipment',
        'filter[from]': '2026-10-01',
        'filter[to]': undefined,
      },
    })
  })

  it('los autores salen de /audit-logs/actors', async () => {
    get.mockResolvedValue({ data: { data: [{ id: 7, name: 'Ana Ruiz', deleted: false }] } })

    const { result } = renderHook(() => useAuditActors(), { wrapper })

    await waitFor(() => expect(result.current.data).toEqual([{ id: 7, name: 'Ana Ruiz', deleted: false }]))
    expect(get).toHaveBeenCalledWith('/audit-logs/actors')
  })
})
