import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'

import { makeShipment } from '@/test/fixtures'

import {
  EMPTY_SHIPMENT_FILTERS,
  shipmentKeys,
  useCreateShipment,
  useDeleteShipment,
  useDownloadShipmentPdf,
  useDriverCandidates,
  useDriverChoices,
  useForceDeleteShipment,
  usePharmacyCenterChoices,
  useShipments,
  useShipmentTransition,
  useUploadShipmentPhoto,
} from './api'

const get = vi.fn()
const post = vi.fn()
const put = vi.fn()
const del = vi.fn()

vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, post, put, delete: del }) }))

const page = <T,>(data: T[]) => ({ data, meta: { current_page: 1, per_page: 100, total: data.length, last_page: 1 } })

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => (
    <QueryClientProvider client={client}>{children}</QueryClientProvider>
  )

  return { client, wrapper }
}

describe('API de albaranes', () => {
  beforeEach(() => vi.clearAllMocks())

  it('el listado envía búsqueda, orden, filtros y rango de fechas', async () => {
    get.mockResolvedValue({ data: page([]) })
    const { wrapper } = setup()

    const { result } = renderHook(
      () =>
        useShipments({
          page: 1,
          perPage: 25,
          search: 'ALB-2026',
          sort: '-scheduled_at',
          filters: { ...EMPTY_SHIPMENT_FILTERS, status: 'pending', pharmacy_id: '10', date_from: '2026-10-01' },
        }),
      { wrapper }
    )

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledWith('/shipments', {
      params: {
        page: 1,
        per_page: 25,
        search: 'ALB-2026',
        sort: '-scheduled_at',
        'filter[status]': 'pending',
        'filter[type]': undefined,
        'filter[pharmacy_id]': '10',
        'filter[center_id]': undefined,
        'filter[driver_id]': undefined,
        'filter[date_from]': '2026-10-01',
        'filter[date_to]': undefined,
        'filter[trashed]': undefined,
      },
    })
  })

  it('sin farmacia no pide candidatos ni centros; con farmacia los pide para ella', async () => {
    get.mockImplementation((url: string) =>
      Promise.resolve(
        url === '/centers'
          ? { data: page([{ id: 5, nombre_centro: 'Residencia Los Olivos' }]) }
          : { data: { data: [{ id: 7, name: 'Ana Ruiz' }] } }
      )
    )
    const { wrapper } = setup()

    const { rerender, result } = renderHook(
      ({ pharmacyId }: { pharmacyId: number | null }) => ({
        drivers: useDriverCandidates(pharmacyId),
        centers: usePharmacyCenterChoices(pharmacyId),
      }),
      { wrapper, initialProps: { pharmacyId: null as number | null } }
    )
    expect(get).not.toHaveBeenCalled()

    rerender({ pharmacyId: 10 })
    await waitFor(() => expect(result.current.drivers.isSuccess && result.current.centers.isSuccess).toBe(true))

    expect(get).toHaveBeenCalledWith('/shipments/driver-candidates', { params: { pharmacy_id: 10 } })
    expect(get).toHaveBeenCalledWith('/centers', {
      params: { per_page: 100, sort: 'nombre_centro', 'filter[pharmacy]': 10 },
    })
    expect(result.current.drivers.data).toEqual([{ id: 7, name: 'Ana Ruiz' }])
    expect(result.current.centers.data).toEqual([{ id: 5, nombre_centro: 'Residencia Los Olivos' }])
  })

  it('el filtro de conductor lista usuarios con nombre completo solo si se habilita', async () => {
    get.mockResolvedValue({ data: page([{ id: 7, name: 'Ana', last_name: 'Ruiz' }]) })
    const { wrapper } = setup()

    const { result, rerender } = renderHook(({ enabled }: { enabled: boolean }) => useDriverChoices(enabled), {
      wrapper,
      initialProps: { enabled: false },
    })
    expect(get).not.toHaveBeenCalled()

    rerender({ enabled: true })
    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(get).toHaveBeenCalledWith('/users', { params: { per_page: 100, sort: 'name' } })
    expect(result.current.data).toEqual([{ id: 7, name: 'Ana Ruiz' }])
  })

  it('crear guarda la ficha en caché y marca los listados como desfasados', async () => {
    const shipment = makeShipment()
    post.mockResolvedValue({ data: { data: shipment } })
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useCreateShipment(), { wrapper })
    const payload = { publish: false } as Parameters<typeof result.current.mutateAsync>[0]
    await act(() => result.current.mutateAsync(payload))

    expect(post).toHaveBeenCalledWith('/shipments', payload)
    expect(client.getQueryData(shipmentKeys.detail(12))).toEqual(shipment)
    expect(invalidate).toHaveBeenCalledWith({ queryKey: shipmentKeys.lists })
  })

  it('las acciones van a /shipments/{id}/{acción}; la entrega en multipart con más tiempo', async () => {
    post.mockResolvedValue({ data: { data: makeShipment({ status: 'pending' }) } })
    const { wrapper } = setup()

    const { result } = renderHook(() => useShipmentTransition(12), { wrapper })
    await act(() => result.current.mutateAsync({ action: 'publish' }))
    expect(post).toHaveBeenLastCalledWith('/shipments/12/publish', {}, undefined)

    const body = new FormData()
    body.append('signer_name', 'Marta')
    await act(() => result.current.mutateAsync({ action: 'deliver', body }))
    expect(post).toHaveBeenLastCalledWith('/shipments/12/deliver', body, { timeout: 120_000 })
  })

  it('si una acción falla vuelve a pedir la ficha (el estado puede haber cambiado)', async () => {
    post.mockRejectedValue(new Error('422'))
    const { client, wrapper } = setup()
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result } = renderHook(() => useShipmentTransition(12), { wrapper })
    await act(() => result.current.mutateAsync({ action: 'depart', body: { room_temp: 20 } }).catch(() => undefined))

    expect(invalidate).toHaveBeenCalledWith({ queryKey: shipmentKeys.detail(12) })
  })

  it('sube una foto en el campo photo', async () => {
    post.mockResolvedValue({ data: { data: makeShipment() } })
    const { wrapper } = setup()
    const file = new File(['x'], 'entrega.jpg', { type: 'image/jpeg' })

    const { result } = renderHook(() => useUploadShipmentPhoto(12), { wrapper })
    await act(() => result.current.mutateAsync(file))

    const [url, body, config] = post.mock.calls[0] as [string, FormData, { timeout: number }]
    expect(url).toBe('/shipments/12/photos')
    expect(body.get('photo')).toBe(file)
    expect(config).toEqual({ timeout: 120_000 })
  })

  it('borrar invalida los listados; el borrado definitivo además olvida la ficha', async () => {
    del.mockResolvedValue({})
    const { client, wrapper } = setup()
    client.setQueryData(shipmentKeys.detail(12), makeShipment())
    const invalidate = vi.spyOn(client, 'invalidateQueries')

    const { result: remove } = renderHook(() => useDeleteShipment(12), { wrapper })
    await act(() => remove.current.mutateAsync())
    expect(del).toHaveBeenLastCalledWith('/shipments/12')
    expect(invalidate).toHaveBeenCalledWith({ queryKey: shipmentKeys.lists })
    expect(invalidate).toHaveBeenCalledWith({ queryKey: shipmentKeys.detail(12) })
    expect(client.getQueryState(shipmentKeys.detail(12))?.isInvalidated).toBe(true)

    const { result: purge } = renderHook(() => useForceDeleteShipment(), { wrapper })
    await act(() => purge.current.mutateAsync({ id: 12 }))
    expect(del).toHaveBeenLastCalledWith('/shipments/12/force')
    expect(client.getQueryData(shipmentKeys.detail(12))).toBeUndefined()
  })

  it('el PDF llega como blob con el nombre de la cabecera o Albaran_{código}.pdf', async () => {
    const blob = new Blob(['%PDF'])
    get
      .mockResolvedValueOnce({
        data: blob,
        headers: { 'content-disposition': 'attachment; filename="Albaran_ALB-2026-0007.pdf"' },
      })
      .mockResolvedValueOnce({ data: blob, headers: {} })
    const { wrapper } = setup()

    const { result } = renderHook(() => useDownloadShipmentPdf(12), { wrapper })

    await expect(result.current.mutateAsync('ALB-2026-0007')).resolves.toEqual({
      blob,
      filename: 'Albaran_ALB-2026-0007.pdf',
    })
    expect(get).toHaveBeenCalledWith('/shipments/12/pdf', { responseType: 'blob', timeout: 60_000 })
    await expect(result.current.mutateAsync('ALB-2026-0008')).resolves.toEqual({
      blob,
      filename: 'Albaran_ALB-2026-0008.pdf',
    })
  })
})
