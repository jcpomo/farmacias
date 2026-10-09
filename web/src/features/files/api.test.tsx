import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { SIGNED_URL_STALE_MS, useSignedFileUrl } from './api'

const get = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get }) }))

let client: QueryClient

function wrapper({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={client}>{children}</QueryClientProvider>
}

describe('useSignedFileUrl', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  })

  it('pide la URL firmada del archivo', async () => {
    get.mockResolvedValue({ data: { data: { url: 'https://files.test/40?signature=x', expires_at: '…' } } })

    const { result } = renderHook(() => useSignedFileUrl(40), { wrapper })

    await waitFor(() => expect(result.current.data).toBe('https://files.test/40?signature=x'))
    expect(get).toHaveBeenCalledWith('/files/40/url')
  })

  it('sin archivo no pide nada', () => {
    renderHook(() => useSignedFileUrl(null), { wrapper })

    expect(get).not.toHaveBeenCalled()
  })

  it('renueva la URL antes de que caduque (5 minutos)', () => {
    expect(SIGNED_URL_STALE_MS).toBeLessThan(5 * 60_000)
  })
})
