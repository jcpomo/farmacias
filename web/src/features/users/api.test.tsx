import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeUser } from '@/test/fixtures'

import { useDeleteUser, useUserAction } from './api'

const post = vi.fn()
const del = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ post, delete: del }) }))

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('API de usuarios y albaranes', () => {
  beforeEach(() => vi.clearAllMocks())

  it('borrar un usuario refresca los albaranes (sus borradores quedan sin conductor)', async () => {
    del.mockResolvedValue({})
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useDeleteUser(5), { wrapper })
    await act(() => result.current.mutateAsync())

    expect(invalidate).toHaveBeenCalledWith({ queryKey: ['shipments'] })
  })

  it('desactivar un usuario refresca los albaranes (candidatos a conductor)', async () => {
    post.mockResolvedValue({ data: { data: makeUser({ id: 5, active: false }) } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useUserAction(), { wrapper })
    await act(() => result.current.mutateAsync({ id: 5, action: 'deactivate' }))

    expect(invalidate).toHaveBeenCalledWith({ queryKey: ['shipments'] })
  })
})
