import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook } from '@testing-library/react'
import type { ReactNode } from 'react'

import { tenantKeys, useTenantBillingAction } from './api'

const post = vi.fn()
vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ post: (...a: unknown[]) => post(...a) }) }))

describe('useTenantBillingAction', () => {
  it('tras purgar no toca la ficha (la desactiva TenantDetail) e invalida solo los listados', async () => {
    post.mockResolvedValue({ data: '' })
    const queryClient = new QueryClient()
    const listKey = tenantKeys.list({
      page: 1,
      perPage: 25,
      search: '',
      sort: undefined,
      filters: { status: '', billing_status: '' },
    })
    queryClient.setQueryData(tenantKeys.detail(7), { id: 7 })
    queryClient.setQueryData(listKey, { data: [] })
    const invalidate = vi.spyOn(queryClient, 'invalidateQueries')
    const wrapper = ({ children }: { children: ReactNode }) => (
      <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
    )

    const { result } = renderHook(() => useTenantBillingAction(7), { wrapper })
    await act(() => result.current.mutateAsync({ action: 'purge', body: { confirm_name: 'X' } }))

    expect(queryClient.getQueryState(tenantKeys.detail(7))?.isInvalidated).toBe(false)
    expect(invalidate).toHaveBeenCalledWith({ queryKey: [...tenantKeys.all, 'list'] })
    expect(queryClient.getQueryState(listKey)?.isInvalidated).toBe(true)
  })
})
