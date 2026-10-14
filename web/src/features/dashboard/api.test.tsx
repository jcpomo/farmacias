import { focusManager, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeDashboard } from '@/test/fixtures'

import { dashboardKeys, useDashboard } from './api'

const get = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get }) }))

/** `staleTime` de 30 s, como el de `app/providers.tsx`. */
function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 30_000 } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('useDashboard', () => {
  beforeEach(() => vi.clearAllMocks())

  afterEach(() => {
    vi.useRealTimers()
    focusManager.setFocused(undefined)
  })

  it('pide el panel sin filtro o con la farmacia, y la farmacia forma parte de la clave', async () => {
    get.mockResolvedValue({ data: { data: makeDashboard() } })
    const { client, wrapper } = setup()

    const all = renderHook(() => useDashboard(null), { wrapper })
    await waitFor(() => expect(all.result.current.data).toEqual(makeDashboard()))
    expect(get).toHaveBeenLastCalledWith('/dashboard', { params: {} })

    const one = renderHook(() => useDashboard(10), { wrapper })
    await waitFor(() => expect(one.result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenLastCalledWith('/dashboard', { params: { 'filter[pharmacy_id]': 10 } })
    expect(client.getQueryData(dashboardKeys.summary(10))).toEqual(makeDashboard())
  })

  it('se vuelve a pedir cada minuto y al volver a la pestaña aunque no hayan pasado 30 s', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    get.mockResolvedValue({ data: { data: makeDashboard() } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useDashboard(null), { wrapper })
    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledTimes(1)

    await act(() => vi.advanceTimersByTimeAsync(60_000))
    await waitFor(() => expect(get).toHaveBeenCalledTimes(2))

    act(() => {
      focusManager.setFocused(false)
      focusManager.setFocused(true)
    })
    await waitFor(() => expect(get).toHaveBeenCalledTimes(3))
  })
})
