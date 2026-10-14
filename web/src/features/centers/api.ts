'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useSession } from 'next-auth/react'

import { filenameFrom } from '@/features/files/download'
import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  Center,
  CenterListItem,
  CenterOptions,
  CenterStepPayload,
  GeocodeResult,
  Paginated,
  TenantUser,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export type CenterFilters = { status: string; pharmacy: string; trashed: '' | 'only' }

export const EMPTY_CENTER_FILTERS: CenterFilters = { status: '', pharmacy: '', trashed: '' }
export type CenterListParams = ListParams<CenterFilters>
export type CenterChoice = { id: number; nombre_centro: string }
export type CenterLocation = { latitude: number | null; longitude: number | null }

export const centerKeys = {
  all: ['centers'] as const,
  lists: ['centers', 'list'] as const,
  list: (params: CenterListParams) => [...centerKeys.lists, params] as const,
  pharmacyList: (pharmacyId: number, params: ListParams) =>
    [...centerKeys.lists, 'pharmacy', pharmacyId, params] as const,
  choices: ['centers', 'list', 'choices'] as const,
  detail: (id: number) => ['centers', 'detail', id] as const,
  options: ['centers', 'options'] as const,
  technicianCandidates: ['centers', 'technician-candidates'] as const,
}

export function useCenters(params: CenterListParams) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.list(params),
    queryFn: async () => (await api.get<Paginated<CenterListItem>>('/centers', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/** Pestaña «Centros» de la ficha de farmacia. */
export function usePharmacyCenters(pharmacyId: number, params: ListParams) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.pharmacyList(pharmacyId, params),
    queryFn: async () =>
      (
        await api.get<Paginated<CenterListItem>>(`/pharmacies/${pharmacyId}/centers`, {
          params: toListQuery(params),
        })
      ).data,
    placeholderData: keepPreviousData,
  })
}

/** Centros para elegir (campo «Centros asignados» del usuario): los 100 primeros por nombre. */
export function useCenterChoices(enabled: boolean) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.choices,
    queryFn: async (): Promise<CenterChoice[]> =>
      (
        await api.get<Paginated<CenterListItem>>('/centers', { params: { per_page: 100, sort: 'nombre_centro' } })
      ).data.data.map(center => ({ id: center.id, nombre_centro: center.nombre_centro })),
    enabled,
  })
}

/** `enabled` se desactiva al borrar la ficha para que no se vuelva a pedir un centro que ya no existe. */
export function useCenter(id: number, enabled = true) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Center }>(`/centers/${id}`)).data.data,
    enabled,
  })
}

/** Catálogo de opciones del anexo: no cambia mientras dura la sesión. */
export function useCenterOptions() {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.options,
    queryFn: async () => (await api.get<{ data: CenterOptions }>('/centers/options')).data.data,
    staleTime: Infinity,
  })
}

/** Usuarios activos y visibles cuyo rol tiene `centers.view_assigned_only` (los técnicos que se pueden asignar). */
export function useTechnicianCandidates(enabled: boolean) {
  const api = useApi()

  return useQuery({
    queryKey: centerKeys.technicianCandidates,
    queryFn: async () =>
      (
        await api.get<Paginated<TenantUser>>('/users', {
          params: { per_page: 100, sort: 'name', 'filter[active]': 'true', 'filter[centers_assigned_only]': 'true' },
        })
      ).data.data,
    enabled,
  })
}

/**
 * Crear, borrar, restaurar o cambiar el estado (paso 1) de un centro puede cambiar `billing.usage.centers` de la
 * sesión: se refresca con `useSession().update()` para que `centerLimitReached` no quede desfasado.
 */
export function useCreateCenter() {
  const api = useApi()
  const queryClient = useQueryClient()
  const { update } = useSession()

  return useMutation({
    mutationFn: async (payload: CenterStepPayload) => (await api.post<{ data: Center }>('/centers', payload)).data.data,
    onSuccess: () => {
      void update()
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
    },
  })
}

/** Actualiza la ficha en caché con la respuesta y marca los listados como desfasados. */
function useCenterMutation<V>(id: number, request: (variables: V) => Promise<Center>, after?: (variables: V) => void) {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: request,
    onSuccess: (center, variables) => {
      queryClient.setQueryData(centerKeys.detail(id), center)
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
      after?.(variables)
    },
  })
}

export function useUpdateCenterStep(id: number) {
  const api = useApi()
  const { update } = useSession()

  return useCenterMutation(
    id,
    async ({ step, payload }: { step: number; payload: CenterStepPayload }) =>
      (await api.put<{ data: Center }>(`/centers/${id}/steps/${step}`, payload)).data.data,
    // El paso 1 lleva el estado: activar o desactivar cambia el uso del plan.
    ({ step }) => {
      if (step === 1) void update()
    }
  )
}

export function useUpdateCenterLocation(id: number) {
  const api = useApi()

  return useCenterMutation(
    id,
    async (location: CenterLocation) => (await api.put<{ data: Center }>(`/centers/${id}/location`, location)).data.data
  )
}

export function useUploadCenterAvatar(id: number) {
  const api = useApi()

  return useCenterMutation(id, async (file: File) => {
    const body = new FormData()
    body.append('avatar', file)

    return (await api.post<{ data: Center }>(`/centers/${id}/avatar`, body, { timeout: 60_000 })).data.data
  })
}

/** `DELETE /centers/{id}/avatar` responde 204 sin cuerpo: se vuelve a pedir la ficha. */
export function useDeleteCenterAvatar(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/centers/${id}/avatar`)
    },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: centerKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
    },
  })
}

/** Raíz de `userKeys` (`features/users/api.ts`): literal para no importar `users/api`, que importa `centerKeys`. */
const USERS_KEY = ['users'] as const

/**
 * Los centros asignados también se guardan desde el usuario (`center_ids` sustituye la lista). Se descartan las
 * consultas de usuarios sin montar (el formulario de edición se rellena con la caché y reenviaría centros desfasados)
 * y se invalidan las demás.
 */
export function useUpdateCenterTechnicians(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useCenterMutation(
    id,
    async (userIds: number[]) =>
      (await api.put<{ data: Center }>(`/centers/${id}/technicians`, { user_ids: userIds })).data.data,
    () => {
      queryClient.removeQueries({ queryKey: USERS_KEY, type: 'inactive' })
      void queryClient.invalidateQueries({ queryKey: USERS_KEY })
    }
  )
}

export function useDeleteCenter(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()
  const { update } = useSession()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/centers/${id}`)
    },
    onSuccess: () => {
      void update()
      // No se elimina la query de la ficha: seguiría montada y volvería a pedir un centro que ya no existe.
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
    },
  })
}

export function useRestoreCenter() {
  const api = useApi()
  const queryClient = useQueryClient()
  const { update } = useSession()

  return useMutation({
    mutationFn: async ({ id, pharmacyIds }: { id: number; pharmacyIds?: number[] }) =>
      (await api.post<{ data: Center }>(`/centers/${id}/restore`, pharmacyIds ? { pharmacy_ids: pharmacyIds } : {}))
        .data.data,
    onSuccess: center => {
      void update()
      queryClient.setQueryData(centerKeys.detail(center.id), center)
      void queryClient.invalidateQueries({ queryKey: centerKeys.lists })
    },
  })
}

export function useGeocode() {
  const api = useApi()

  return useMutation({
    mutationFn: async (q: string) =>
      (await api.get<{ data: GeocodeResult[] }>('/geocode', { params: { q } })).data.data,
  })
}

/** El PDF se pide con el token de la sesión (no hay URL firmada): llega como blob. */
export function useDownloadCenterReport(id: number) {
  const api = useApi()

  return useMutation({
    mutationFn: async () => {
      const response = await api.get<Blob>(`/centers/${id}/report`, { responseType: 'blob', timeout: 60_000 })

      return {
        blob: response.data,
        filename: filenameFrom(response.headers['content-disposition'], `informe-centro-${id}.pdf`),
      }
    },
  })
}
