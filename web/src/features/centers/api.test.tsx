import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeCenter } from '@/test/fixtures'

import {
  centerKeys,
  useCenters,
  useCreateCenter,
  useDeleteCenter,
  useDownloadCenterReport,
  useGeocode,
  useRestoreCenter,
  useTechnicianCandidates,
  useUpdateCenterStep,
  useUpdateCenterTechnicians,
} from './api'

const get = vi.fn()
const post = vi.fn()
const put = vi.fn()

const del = vi.fn()
const update = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, post, put, delete: del }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: null, update }) }))

const page = (total: number) => ({ data: [], meta: { current_page: 1, per_page: 1, total, last_page: 1 } })

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('API de centros', () => {
  beforeEach(() => vi.clearAllMocks())

  it('el listado envía búsqueda, orden y filtros (también la papelera)', async () => {
    get.mockResolvedValue({ data: page(0) })
    const { wrapper } = setup()

    const { result } = renderHook(
      () =>
        useCenters({
          page: 2,
          perPage: 25,
          search: 'olivos',
          sort: 'nombre_centro',
          filters: { status: 'active', pharmacy: '', trashed: 'only' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledWith('/centers', {
      params: {
        page: 2,
        per_page: 25,
        search: 'olivos',
        sort: 'nombre_centro',
        'filter[status]': 'active',
        'filter[pharmacy]': undefined,
        'filter[trashed]': 'only',
      },
    })
  })

  it('guardar un paso usa PUT /steps/{n} y actualiza la ficha en caché', async () => {
    const center = makeCenter({ tipologia: ['otros'], tipologia_especificar: 'Salud mental' })
    put.mockResolvedValue({ data: { data: center } })
    const { client, wrapper } = setup()

    const { result } = renderHook(() => useUpdateCenterStep(5), { wrapper })
    await act(() =>
      result.current.mutateAsync({
        step: 2,
        payload: { tipologia: ['otros'], tipologia_especificar: 'Salud mental' },
      })
    )

    expect(put).toHaveBeenCalledWith('/centers/5/steps/2', {
      tipologia: ['otros'],
      tipologia_especificar: 'Salud mental',
    })
    expect(client.getQueryData(centerKeys.detail(5))).toEqual(center)
    // Solo el paso 1 (estado) refresca el uso del plan de la sesión.
    expect(update).not.toHaveBeenCalled()

    await act(() => result.current.mutateAsync({ step: 1, payload: { status: 'inactive' } }))
    expect(update).toHaveBeenCalledTimes(1)
  })

  it('crear y borrar un centro refrescan la sesión (billing.usage.centers)', async () => {
    post.mockResolvedValue({ data: { data: makeCenter() } })
    del.mockResolvedValue({})
    const { wrapper } = setup()

    const { result: created } = renderHook(() => useCreateCenter(), { wrapper })
    await act(() => created.current.mutateAsync({ nombre_centro: 'Residencia Sol' }))
    expect(update).toHaveBeenCalledTimes(1)

    const { result: deleted } = renderHook(() => useDeleteCenter(5), { wrapper })
    await act(() => deleted.current.mutateAsync())
    expect(del).toHaveBeenCalledWith('/centers/5')
    expect(update).toHaveBeenCalledTimes(2)
  })

  it('restaurar envía las farmacias solo cuando se eligen', async () => {
    post.mockResolvedValue({ data: { data: makeCenter() } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useRestoreCenter(), { wrapper })
    await act(() => result.current.mutateAsync({ id: 5 }))
    await act(() => result.current.mutateAsync({ id: 5, pharmacyIds: [10, 11] }))

    expect(post).toHaveBeenNthCalledWith(1, '/centers/5/restore', {})
    expect(post).toHaveBeenNthCalledWith(2, '/centers/5/restore', { pharmacy_ids: [10, 11] })
    expect(update).toHaveBeenCalledTimes(2)
  })

  it('el informe se pide como blob y toma el nombre de la cabecera o uno de reserva', async () => {
    const blob = new Blob(['%PDF'])
    get.mockResolvedValueOnce({
      data: blob,
      headers: { 'content-disposition': 'attachment; filename="informe-centro-olivos-2026-10-09.pdf"' },
    })
    get.mockResolvedValueOnce({ data: blob, headers: {} })
    const { wrapper } = setup()

    const { result } = renderHook(() => useDownloadCenterReport(5), { wrapper })
    const first = await act(() => result.current.mutateAsync())
    const second = await act(() => result.current.mutateAsync())

    expect(get).toHaveBeenCalledWith('/centers/5/report', { responseType: 'blob', timeout: 60_000 })
    expect(first).toEqual({ blob, filename: 'informe-centro-olivos-2026-10-09.pdf' })
    expect(second.filename).toBe('informe-centro-5.pdf')
  })

  it('los candidatos a técnico son los usuarios activos con rol limitado a centros asignados', async () => {
    get.mockResolvedValue({ data: page(0) })
    const { wrapper } = setup()

    const { result } = renderHook(() => useTechnicianCandidates(true), { wrapper })
    await waitFor(() => expect(result.current.isSuccess).toBe(true))

    expect(get).toHaveBeenCalledWith('/users', {
      params: { per_page: 100, sort: 'name', 'filter[active]': 'true', 'filter[centers_assigned_only]': 'true' },
    })
  })

  it('guardar técnicos descarta las fichas de usuario en caché (sus centros asignados cambian)', async () => {
    put.mockResolvedValue({ data: { data: makeCenter() } })
    const { client, wrapper } = setup()
    client.setQueryData(['users', 'detail', 3], { id: 3 })

    const { result } = renderHook(() => useUpdateCenterTechnicians(5), { wrapper })
    await act(() => result.current.mutateAsync([3]))

    expect(put).toHaveBeenCalledWith('/centers/5/technicians', { user_ids: [3] })
    expect(client.getQueryData(['users', 'detail', 3])).toBeUndefined()
  })

  it('el geocodificado pasa por la API', async () => {
    const results = [{ label: 'Calle Mayor 10, Valencia', latitude: 39.47, longitude: -0.376 }]
    get.mockResolvedValue({ data: { data: results } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useGeocode(), { wrapper })
    const found = await act(() => result.current.mutateAsync('Calle Mayor 10'))

    expect(get).toHaveBeenCalledWith('/geocode', { params: { q: 'Calle Mayor 10' } })
    expect(found).toEqual(results)
  })
})
