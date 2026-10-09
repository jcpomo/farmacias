'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { centerKeys } from '@/features/centers/api'
import { toListQuery, type ListParams } from '@/lib/api/list'
import type { Paginated, Pharmacy, PharmacyPayload } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export const pharmacyKeys = {
  all: ['pharmacies'] as const,
  lists: ['pharmacies', 'list'] as const,
  list: (params: ListParams) => [...pharmacyKeys.lists, params] as const,
  detail: (id: number) => ['pharmacies', 'detail', id] as const,
}

export function usePharmacies(params: ListParams) {
  const api = useApi()

  return useQuery({
    queryKey: pharmacyKeys.list(params),
    queryFn: async () => (await api.get<Paginated<Pharmacy>>('/pharmacies', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/** `enabled` se desactiva al borrar la ficha para que no se vuelva a pedir una farmacia que ya no existe. */
export function usePharmacy(id: number, enabled = true) {
  const api = useApi()

  return useQuery({
    queryKey: pharmacyKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Pharmacy }>(`/pharmacies/${id}`)).data.data,
    enabled,
  })
}

export function useCreatePharmacy() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: PharmacyPayload) =>
      (await api.post<{ data: Pharmacy }>('/pharmacies', payload)).data.data,
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: centerKeys.all })

      return queryClient.invalidateQueries({ queryKey: pharmacyKeys.lists })
    },
  })
}

export function useUpdatePharmacy(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: PharmacyPayload) =>
      (await api.put<{ data: Pharmacy }>(`/pharmacies/${id}`, payload)).data.data,
    onSuccess: pharmacy => {
      queryClient.setQueryData(pharmacyKeys.detail(id), pharmacy)
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.lists })
      // Los centros muestran los nombres de sus farmacias.
      void queryClient.invalidateQueries({ queryKey: centerKeys.all })
    },
  })
}

export function useDeletePharmacy(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/pharmacies/${id}`)
    },
    onSuccess: () => {
      // No se elimina la query de la ficha: seguiría montada y volvería a pedir una farmacia que ya no existe.
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.lists })
      void queryClient.invalidateQueries({ queryKey: centerKeys.all })
    },
  })
}
