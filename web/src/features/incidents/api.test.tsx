import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { notificationKeys } from '@/features/notifications/api'
import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'

import {
  EMPTY_INCIDENT_FILTERS,
  incidentKeys,
  useAddIncidentAttachments,
  useCreateIncident,
  useCreateIncidentComment,
  useDeleteIncident,
  useDeleteIncidentAttachment,
  useDeleteIncidentComment,
  useIncidents,
  useIncidentTransition,
  useMentionCandidates,
  useUpdateIncidentComment,
} from './api'

const get = vi.fn()
const post = vi.fn()
const put = vi.fn()
const del = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, post, put, delete: del }) }))

const page = <T,>(data: T[]) => ({ data, meta: { current_page: 1, per_page: 25, total: data.length, last_page: 1 } })

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

const file = (name: string) => new File(['x'], name, { type: 'application/pdf' })

describe('API de incidencias', () => {
  beforeEach(() => vi.clearAllMocks())

  it('el listado envía búsqueda, orden y los filtros con sus nombres de la API', async () => {
    get.mockResolvedValue({ data: page([]) })
    const { wrapper } = setup()

    const { result } = renderHook(
      () =>
        useIncidents({
          page: 1,
          perPage: 25,
          search: 'nevera',
          sort: '-incident_date',
          filters: { ...EMPTY_INCIDENT_FILTERS, status: 'open', center_id: '4', from: '2026-10-01', mine: 'true' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledWith('/incidents', {
      params: {
        page: 1,
        per_page: 25,
        search: 'nevera',
        sort: '-incident_date',
        'filter[status]': 'open',
        'filter[center_id]': '4',
        'filter[pharmacy_id]': undefined,
        'filter[from]': '2026-10-01',
        'filter[to]': undefined,
        'filter[mine]': 'true',
      },
    })
  })

  it('los candidatos a mención solo se piden con centro', async () => {
    get.mockResolvedValue({ data: { data: [{ id: 7, name: 'Luis Gil' }] } })
    const { wrapper } = setup()

    const without = renderHook(() => useMentionCandidates(null, 'lu', true), { wrapper })
    expect(without.result.current.fetchStatus).toBe('idle')

    const { result } = renderHook(() => useMentionCandidates(4, 'lu', true), { wrapper })
    await waitFor(() => expect(result.current.data).toEqual([{ id: 7, name: 'Luis Gil' }]))
    expect(get).toHaveBeenCalledTimes(1)
    expect(get).toHaveBeenCalledWith('/incidents/mention-candidates', { params: { center_id: 4, search: 'lu' } })
  })

  it('los candidatos conservan la lista al cambiar la búsqueda, pero no al cambiar de centro', async () => {
    get.mockResolvedValueOnce({ data: { data: [{ id: 7, name: 'Luis Gil' }] } })
    get.mockReturnValue(new Promise(() => {}))
    const { wrapper } = setup()
    const { result, rerender } = renderHook(
      ({ centerId, search }: { centerId: number; search: string }) => useMentionCandidates(centerId, search, true),
      { wrapper, initialProps: { centerId: 4, search: 'l' } }
    )
    await waitFor(() => expect(result.current.data).toEqual([{ id: 7, name: 'Luis Gil' }]))

    rerender({ centerId: 4, search: 'lu' })
    expect(result.current.data).toEqual([{ id: 7, name: 'Luis Gil' }])

    rerender({ centerId: 5, search: 'lu' })
    expect(result.current.data).toBeUndefined()
  })

  it('el alta va en multipart con attachments[] y guarda la ficha en caché', async () => {
    const incident = makeIncident()
    post.mockResolvedValue({ data: { data: incident } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    const { result } = renderHook(() => useCreateIncident(), { wrapper })

    await act(() =>
      result.current.mutateAsync({
        center_id: 4,
        incident_date: '2026-10-12',
        title: 'Nevera',
        description: '<p>No enfría</p>',
        attachments: [file('a.pdf'), file('b.pdf')],
      })
    )

    const [url, body, config] = post.mock.calls[0] as [string, FormData, { timeout: number }]
    expect(url).toBe('/incidents')
    expect(body.get('center_id')).toBe('4')
    expect(body.get('incident_date')).toBe('2026-10-12')
    expect(body.get('title')).toBe('Nevera')
    expect(body.get('description')).toBe('<p>No enfría</p>')
    expect(body.getAll('attachments[]').map(entry => (entry as File).name)).toEqual(['a.pdf', 'b.pdf'])
    expect(config.timeout).toBe(120_000)
    expect(client.getQueryData(incidentKeys.detail(12))).toEqual(incident)
    expect(invalidate).toHaveBeenCalledWith({ queryKey: incidentKeys.lists })
  })

  it('un comentario sin adjuntos no envía attachments[]', async () => {
    post.mockResolvedValue({ data: { data: makeIncident() } })
    const { wrapper } = setup()
    const { result } = renderHook(() => useCreateIncidentComment(12), { wrapper })

    await act(() => result.current.mutateAsync({ body: '<p>Hola</p>', attachments: [] }))

    const [url, body] = post.mock.calls[0] as [string, FormData]
    expect(url).toBe('/incidents/12/comments')
    expect(body.get('body')).toBe('<p>Hola</p>')
    expect(body.has('attachments[]')).toBe(false)
  })

  it('las transiciones llaman a su ruta y, si fallan, vuelven a pedir la ficha', async () => {
    post.mockResolvedValueOnce({ data: { data: makeIncident({ status: 'resolved' }) } })
    post.mockRejectedValueOnce(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia ya está resuelta.'))
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    const { result } = renderHook(() => useIncidentTransition(12), { wrapper })

    await act(() => result.current.mutateAsync({ action: 'resolve', body: { resolution_notes: '<p>Hecho</p>' } }))
    expect(post).toHaveBeenLastCalledWith('/incidents/12/resolve', { resolution_notes: '<p>Hecho</p>' })

    await act(async () => {
      await expect(result.current.mutateAsync({ action: 'start' })).rejects.toThrow('La incidencia ya está resuelta.')
    })
    expect(post).toHaveBeenLastCalledWith('/incidents/12/start', {})
    expect(invalidate).toHaveBeenCalledWith({ queryKey: incidentKeys.detail(12) })
  })

  it('editar un comentario es PUT con body; añadir adjuntos es multipart', async () => {
    put.mockResolvedValue({ data: { data: makeIncident() } })
    post.mockResolvedValue({ data: { data: makeIncident() } })
    const { wrapper } = setup()
    const comment = renderHook(() => useUpdateIncidentComment(12), { wrapper })
    const attach = renderHook(() => useAddIncidentAttachments(12), { wrapper })

    await act(() => comment.result.current.mutateAsync({ commentId: 40, body: '<p>Corregido</p>' }))
    await act(() => attach.result.current.mutateAsync([file('foto.pdf')]))

    expect(put).toHaveBeenCalledWith('/incidents/12/comments/40', { body: '<p>Corregido</p>' })
    const [url, body] = post.mock.calls[0] as [string, FormData]
    expect(url).toBe('/incidents/12/attachments')
    expect(body.getAll('attachments[]')).toHaveLength(1)
  })

  it('borrar un comentario o un adjunto vuelve a pedir la ficha y los listados, también si falla', async () => {
    del.mockResolvedValueOnce({}).mockRejectedValueOnce(new ApiError(403, 'FORBIDDEN', 'Fuera de plazo.'))
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    const comment = renderHook(() => useDeleteIncidentComment(12), { wrapper })
    const attachment = renderHook(() => useDeleteIncidentAttachment(12), { wrapper })

    await act(() => comment.result.current.mutateAsync(40))
    await act(async () => {
      await expect(attachment.result.current.mutateAsync(31)).rejects.toThrow('Fuera de plazo.')
    })

    expect(del).toHaveBeenNthCalledWith(1, '/incidents/12/comments/40')
    expect(del).toHaveBeenNthCalledWith(2, '/files/31')
    const detailCalls = invalidate.mock.calls.filter(
      ([filters]) => JSON.stringify(filters?.queryKey) === JSON.stringify(incidentKeys.detail(12))
    )
    expect(detailCalls).toHaveLength(2)
    expect(invalidate).toHaveBeenCalledWith({ queryKey: incidentKeys.lists })
  })

  it('borrar la incidencia invalida los listados y los avisos de la campana', async () => {
    del.mockResolvedValue({})
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')
    const { result } = renderHook(() => useDeleteIncident(12), { wrapper })

    await act(() => result.current.mutateAsync())

    expect(del).toHaveBeenCalledWith('/incidents/12')
    expect(invalidate).toHaveBeenCalledWith({ queryKey: incidentKeys.lists })
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.unreadCount })
    expect(invalidate).toHaveBeenCalledWith({ queryKey: notificationKeys.lists })
  })
})
