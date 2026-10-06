'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { DemoRequest, DemoRequestStatus, Paginated } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

import type { DemoRequestUpdateInput } from './schemas'

export type DemoRequestListParams = {
  page: number
  perPage: number
  search: string
  status: DemoRequestStatus | ''
  sort: string | undefined
}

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
          params: {
            page: params.page,
            per_page: params.perPage,
            search: params.search || undefined,
            'filter[status]': params.status || undefined,
            sort: params.sort,
          },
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
