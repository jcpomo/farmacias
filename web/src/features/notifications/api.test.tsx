import { focusManager, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { ApiError } from '@/lib/api/errors'
import { makeNotification } from '@/test/fixtures'

import {
  EMPTY_NOTIFICATION_FILTERS,
  notificationKeys,
  useDeleteNotification,
  useLatestNotifications,
  useMarkAllNotificationsRead,
  useMarkNotificationRead,
  useNotificationPreferences,
  useNotifications,
  useUnreadCount,
  useUpdateNotificationPreferences,
} from './api'

const get = vi.fn()
const post = vi.fn()
const put = vi.fn()
const del = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, post, put, delete: del }) }))

const page = <T,>(data: T[]) => ({ data, meta: { current_page: 1, per_page: 10, total: data.length, last_page: 1 } })

/** `staleTime` como el de `app/providers.tsx` (30 s) cuando la prueba depende de él. */
function setup(staleTime = 0) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('API de notificaciones', () => {
  beforeEach(() => vi.clearAllMocks())

  afterEach(() => {
    vi.useRealTimers()
    focusManager.setFocused(undefined)
  })

  it('el contador devuelve el número y se vuelve a pedir cada 30 segundos', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    get.mockResolvedValue({ data: { data: { count: 3 } } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useUnreadCount(), { wrapper })

    await waitFor(() => expect(result.current.data).toBe(3))
    expect(get).toHaveBeenCalledWith('/notifications/unread-count')
    expect(get).toHaveBeenCalledTimes(1)

    await act(() => vi.advanceTimersByTimeAsync(30_000))

    expect(get).toHaveBeenCalledTimes(2)
  })

  it('al volver a la pestaña pide el contador aunque el staleTime global sea de 30 s', async () => {
    get.mockResolvedValue({ data: { data: { count: 1 } } })
    const { wrapper } = setup(30_000)

    const { result } = renderHook(() => useUnreadCount(), { wrapper })
    await waitFor(() => expect(result.current.isSuccess).toBe(true))

    act(() => focusManager.setFocused(false))
    act(() => focusManager.setFocused(true))

    await waitFor(() => expect(get).toHaveBeenCalledTimes(2))
  })

  it('el listado envía página y filtro, pero ni búsqueda ni orden', async () => {
    get.mockResolvedValue({ data: page([makeNotification()]) })
    const { wrapper } = setup()

    const { result } = renderHook(
      () =>
        useNotifications({
          page: 2,
          perPage: 25,
          search: '',
          sort: '-created_at',
          filters: { ...EMPTY_NOTIFICATION_FILTERS, unread: 'true' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    const [url, config] = get.mock.calls[0] as [string, { params: Record<string, unknown> }]
    expect(url).toBe('/notifications')
    expect(config.params).toMatchObject({ page: 2, per_page: 25, 'filter[unread]': 'true' })
    expect(config.params.sort).toBeUndefined()
    expect(config.params.search).toBeUndefined()
  })

  it('el panel pide los 10 últimos y los vuelve a pedir cada vez que se abre (aunque estén en caché)', async () => {
    get.mockResolvedValue({ data: page([makeNotification()]) })
    const { wrapper } = setup(30_000)

    const first = renderHook(() => useLatestNotifications(), { wrapper })
    await waitFor(() => expect(first.result.current.data).toEqual([makeNotification()]))
    expect(get).toHaveBeenCalledWith('/notifications', { params: { per_page: 10 } })
    first.unmount()

    renderHook(() => useLatestNotifications(), { wrapper })

    await waitFor(() => expect(get).toHaveBeenCalledTimes(2))
  })

  it('marcar uno como leído invalida el contador y los listados (no las preferencias)', async () => {
    post.mockResolvedValue({ data: { data: makeNotification({ read_at: '2026-10-10T09:00:00Z' }) } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useMarkNotificationRead(), { wrapper })
    await act(() => result.current.mutateAsync('abc'))

    expect(post).toHaveBeenCalledWith('/notifications/abc/read')
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.unreadCount })
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.lists })
    expect(invalidate).not.toHaveBeenCalledWith({ queryKey: notificationKeys.preferences })
  })

  it('marcar todos devuelve cuántos ha marcado e invalida', async () => {
    post.mockResolvedValue({ data: { data: { updated: 4 } } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useMarkAllNotificationsRead(), { wrapper })
    let updated = 0
    await act(async () => {
      updated = await result.current.mutateAsync()
    })

    expect(post).toHaveBeenCalledWith('/notifications/read-all')
    expect(updated).toBe(4)
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.unreadCount })
  })

  it('borrar un aviso que ya no existe (404) también invalida, porque la lista estaba desfasada', async () => {
    del.mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'No encontrado.'))
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useDeleteNotification(), { wrapper })
    await act(() => result.current.mutateAsync('abc').catch(() => undefined))

    expect(del).toHaveBeenCalledWith('/notifications/abc')
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.lists })
  })

  it('las preferencias se leen y, al guardarlas, la caché queda con la respuesta', async () => {
    get.mockResolvedValue({ data: { data: { shipments: true, billing: null } } })
    put.mockResolvedValue({ data: { data: { shipments: false, billing: null } } })
    const { client, wrapper } = setup()

    const { result } = renderHook(
      () => ({ preferences: useNotificationPreferences(), update: useUpdateNotificationPreferences() }),
      { wrapper }
    )
    await waitFor(() => expect(result.current.preferences.data).toEqual({ shipments: true, billing: null }))
    expect(get).toHaveBeenCalledWith('/me/notification-preferences')

    await act(() => result.current.update.mutateAsync({ shipments: false }))

    expect(put).toHaveBeenCalledWith('/me/notification-preferences', { shipments: false })
    expect(client.getQueryData(notificationKeys.preferences)).toEqual({ shipments: false, billing: null })
  })
})
