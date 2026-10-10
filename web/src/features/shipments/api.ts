'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { centerKeys, type CenterChoice } from '@/features/centers/api'
import { filenameFrom } from '@/features/files/download'
import { userKeys } from '@/features/users/api'
import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  CenterListItem,
  CoolerType,
  NamedRef,
  Paginated,
  Shipment,
  ShipmentListItem,
  ShipmentPayload,
  TenantUser,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'
import { fullName } from '@/lib/format'

export type ShipmentFilters = {
  status: string
  type: string
  pharmacy_id: string
  center_id: string
  driver_id: string
  date_from: string
  date_to: string
  trashed: '' | 'only'
}
export type ShipmentListParams = ListParams<ShipmentFilters>
export type ShipmentAction = 'publish' | 'depart' | 'deliver' | 'fail' | 'return' | 'cancel'
export type TransitionBody = Record<string, unknown> | FormData
export type TemperatureBody = { cooler_type: CoolerType; temp_celsius: number; recorded_at?: string; notes?: string }

export const EMPTY_SHIPMENT_FILTERS: ShipmentFilters = {
  status: '',
  type: '',
  pharmacy_id: '',
  center_id: '',
  driver_id: '',
  date_from: '',
  date_to: '',
  trashed: '',
}

/** Firma y fotos de hasta 10 MB: más que el timeout general de 20 s. */
const UPLOAD_TIMEOUT_MS = 120_000

export const shipmentKeys = {
  all: ['shipments'] as const,
  lists: ['shipments', 'list'] as const,
  list: (params: ShipmentListParams) => [...shipmentKeys.lists, params] as const,
  detail: (id: number) => ['shipments', 'detail', id] as const,
  driverCandidates: (pharmacyId: number) => ['shipments', 'driver-candidates', pharmacyId] as const,
}

/** Listado general y pestañas «Albaranes» de farmacia y centro (con el filtro fijo en `params`). */
export function useShipments(params: ShipmentListParams) {
  const api = useApi()

  return useQuery({
    queryKey: shipmentKeys.list(params),
    queryFn: async () =>
      (await api.get<Paginated<ShipmentListItem>>('/shipments', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/** `enabled` se desactiva al borrar la ficha para que no se vuelva a pedir un albarán que ya no se ve. */
export function useShipment(id: number, enabled = true) {
  const api = useApi()

  return useQuery({
    queryKey: shipmentKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Shipment }>(`/shipments/${id}`)).data.data,
    enabled,
  })
}

/** Conductores asignables para la farmacia (spec §2). Sin farmacia no se pide nada. */
export function useDriverCandidates(pharmacyId: number | null) {
  const api = useApi()

  return useQuery({
    queryKey: shipmentKeys.driverCandidates(pharmacyId ?? 0),
    queryFn: async () =>
      (await api.get<{ data: NamedRef[] }>('/shipments/driver-candidates', { params: { pharmacy_id: pharmacyId } }))
        .data.data,
    enabled: pharmacyId !== null,
  })
}

/**
 * Centros visibles que atiende la farmacia (selector «Centro» del formulario): los 100 primeros por nombre. Cuelga de
 * `centerKeys.lists` para que los cambios de centros la refresquen.
 */
export function usePharmacyCenterChoices(pharmacyId: number | null) {
  const api = useApi()

  return useQuery({
    queryKey: [...centerKeys.lists, 'pharmacy-choices', pharmacyId ?? 0] as const,
    queryFn: async (): Promise<CenterChoice[]> =>
      (
        await api.get<Paginated<CenterListItem>>('/centers', {
          params: { per_page: 100, sort: 'nombre_centro', 'filter[pharmacy]': pharmacyId },
        })
      ).data.data.map(center => ({ id: center.id, nombre_centro: center.nombre_centro })),
    enabled: pharmacyId !== null,
  })
}

/** Usuarios para el filtro «Conductor» del listado (exige `users.view`): los 100 primeros por nombre. */
export function useDriverChoices(enabled: boolean) {
  const api = useApi()

  return useQuery({
    queryKey: [...userKeys.lists, 'driver-choices'] as const,
    queryFn: async (): Promise<NamedRef[]> =>
      (await api.get<Paginated<TenantUser>>('/users', { params: { per_page: 100, sort: 'name' } })).data.data.map(
        user => ({ id: user.id, name: fullName(user) })
      ),
    enabled,
  })
}

/** Guarda en caché la ficha que devuelve la API y marca los listados (y las pestañas) como desfasados. */
function useShipmentMutation<V>(request: (variables: V) => Promise<Shipment>, onError?: () => void) {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: request,
    onSuccess: shipment => {
      queryClient.setQueryData(shipmentKeys.detail(shipment.id), shipment)
      void queryClient.invalidateQueries({ queryKey: shipmentKeys.lists })
    },
    onError,
  })
}

export function useCreateShipment() {
  const api = useApi()

  return useShipmentMutation(
    async (payload: ShipmentPayload) => (await api.post<{ data: Shipment }>('/shipments', payload)).data.data
  )
}

export function useUpdateShipment(id: number) {
  const api = useApi()

  return useShipmentMutation(
    async (payload: ShipmentPayload) => (await api.put<{ data: Shipment }>(`/shipments/${id}`, payload)).data.data
  )
}

/**
 * Publicar, salida, entrega, fallida, devolución o cancelar. Si falla (otro usuario cambió el estado, 422
 * `INVALID_TRANSITION`) se vuelve a pedir la ficha para que los botones (`abilities`) se pongan al día.
 */
export function useShipmentTransition(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useShipmentMutation(
    async ({ action, body }: { action: ShipmentAction; body?: TransitionBody }) =>
      (
        await api.post<{ data: Shipment }>(
          `/shipments/${id}/${action}`,
          body ?? {},
          body instanceof FormData ? { timeout: UPLOAD_TIMEOUT_MS } : undefined
        )
      ).data.data,
    () => void queryClient.invalidateQueries({ queryKey: shipmentKeys.detail(id) })
  )
}

export function useAddTemperature(id: number) {
  const api = useApi()

  return useShipmentMutation(
    async (body: TemperatureBody) =>
      (await api.post<{ data: Shipment }>(`/shipments/${id}/temperature-logs`, body)).data.data
  )
}

export function useUploadShipmentPhoto(id: number) {
  const api = useApi()

  return useShipmentMutation(async (file: File) => {
    const body = new FormData()
    body.append('photo', file)

    return (await api.post<{ data: Shipment }>(`/shipments/${id}/photos`, body, { timeout: UPLOAD_TIMEOUT_MS })).data
      .data
  })
}

/**
 * Papelera (204). La ficha se invalida, no se elimina: la API sirve el detalle de un albarán en la papelera
 * (`deleted_at` y sin acciones), así que volver a ella muestra el estado real y no el de antes del borrado.
 */
export function useDeleteShipment(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/shipments/${id}`)
    },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: shipmentKeys.lists })
      void queryClient.invalidateQueries({ queryKey: shipmentKeys.detail(id) })
    },
  })
}

export function useRestoreShipment() {
  const api = useApi()

  return useShipmentMutation(
    async ({ id }: { id: number }) => (await api.post<{ data: Shipment }>(`/shipments/${id}/restore`)).data.data
  )
}

export function useForceDeleteShipment() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async ({ id }: { id: number }) => {
      await api.delete(`/shipments/${id}/force`)
    },
    onSuccess: (_data, { id }) => {
      queryClient.removeQueries({ queryKey: shipmentKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: shipmentKeys.lists })
    },
  })
}

/** El PDF se pide con el token de la sesión (no hay URL firmada): llega como blob. */
export function useDownloadShipmentPdf(id: number) {
  const api = useApi()

  return useMutation({
    mutationFn: async (code: string) => {
      const response = await api.get<Blob>(`/shipments/${id}/pdf`, { responseType: 'blob', timeout: 60_000 })

      return {
        blob: response.data,
        filename: filenameFrom(response.headers['content-disposition'], `Albaran_${code}.pdf`),
      }
    },
  })
}
