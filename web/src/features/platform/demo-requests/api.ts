'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { toListQuery, type ListParams } from '@/lib/api/list'
import type { DemoRequest, DemoRequestStatus, Paginated } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

import type { DemoRequestUpdateInput } from './schemas'

export type DemoRequestFilters = { status: DemoRequestStatus | '' }
export type DemoRequestListParams = ListParams<DemoRequestFilters>

export const demoRequestKeys = {
  all: ['platform', 'demo-requests'] as const,
  list: (params: DemoRequestListParams) => [...demoRequestKeys.all, 'list', params] as const,
  detail: (id: number) => [...demoRequestKeys.all, 'detail', id] as const,
}

export function useDemoRequests(params: DemoRequestListParams) {
  const api = useApi()

  return useQuery({
    queryKey: demoRequestKeys.list(params),
    queryFn: async () =>
      (
        await api.get<Paginated<DemoRequest>>('/platform/demo-requests', {
          params: toListQuery(params),
        })
      ).data,
    placeholderData: keepPreviousData,
  })
}

export function useDemoRequest(id: number | undefined) {
  const api = useApi()

  return useQuery({
    queryKey: demoRequestKeys.detail(id ?? 0),
    queryFn: async () => (await api.get<{ data: DemoRequest }>(`/platform/demo-requests/${id}`)).data.data,
    enabled: id !== undefined,
  })
}

export function useUpdateDemoRequest(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (input: Partial<DemoRequestUpdateInput>) =>
      (await api.patch<{ data: DemoRequest }>(`/platform/demo-requests/${id}`, input)).data.data,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: demoRequestKeys.all }),
  })
}
