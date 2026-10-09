import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook } from '@testing-library/react'
import type { ReactNode } from 'react'

import { centerKeys } from '@/features/centers/api'
import type { PharmacyPayload } from '@/lib/api/types'
import { makePharmacy } from '@/test/fixtures'

import { useCreatePharmacy, useDeletePharmacy, useUpdatePharmacy } from './api'

const post = vi.fn()
const put = vi.fn()
const del = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ post, put, delete: del }) }))

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const invalidate = vi.spyOn(client, 'invalidateQueries')
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { invalidate, wrapper }
}

const invalidatedKeys = (invalidate: ReturnType<typeof setup>['invalidate']) =>
  invalidate.mock.calls.map(call => call[0]?.queryKey)

describe('mutaciones de farmacias', () => {
  beforeEach(() => vi.clearAllMocks())

  it('crear refresca también los centros (muestran el nombre de la farmacia)', async () => {
    post.mockResolvedValue({ data: { data: makePharmacy() } })
    const { invalidate, wrapper } = setup()
    const { result } = renderHook(() => useCreatePharmacy(), { wrapper })

    await act(async () => {
      await result.current.mutateAsync({} as PharmacyPayload)
    })

    expect(invalidatedKeys(invalidate)).toContainEqual(centerKeys.all)
  })

  it('editar refresca también los centros', async () => {
    put.mockResolvedValue({ data: { data: makePharmacy() } })
    const { invalidate, wrapper } = setup()
    const { result } = renderHook(() => useUpdatePharmacy(1), { wrapper })

    await act(async () => {
      await result.current.mutateAsync({} as PharmacyPayload)
    })

    expect(invalidatedKeys(invalidate)).toContainEqual(centerKeys.all)
  })

  it('borrar refresca también los centros', async () => {
    del.mockResolvedValue({})
    const { invalidate, wrapper } = setup()
    const { result } = renderHook(() => useDeletePharmacy(1), { wrapper })

    await act(async () => {
      await result.current.mutateAsync()
    })

    expect(invalidatedKeys(invalidate)).toContainEqual(centerKeys.all)
  })
})
