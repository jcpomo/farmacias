'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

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

export function usePharmacy(id: number) {
  const api = useApi()

  return useQuery({
    queryKey: pharmacyKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Pharmacy }>(`/pharmacies/${id}`)).data.data,
  })
}

export function useCreatePharmacy() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: PharmacyPayload) =>
      (await api.post<{ data: Pharmacy }>('/pharmacies', payload)).data.data,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: pharmacyKeys.lists }),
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
      queryClient.removeQueries({ queryKey: pharmacyKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.lists })
    },
  })
}
