'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { toListQuery, type ListParams } from '@/lib/api/list'
import type { ErrorReport, ErrorReportListItem, ErrorReportSource, ErrorReportStatus, Paginated } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export type ErrorReportFilters = { status: ErrorReportStatus | ''; source: ErrorReportSource | '' }
export type ErrorReportListParams = ListParams<ErrorReportFilters>

export const errorReportKeys = {
  all: ['platform', 'error-reports'] as const,
  lists: ['platform', 'error-reports', 'list'] as const,
  list: (params: ErrorReportListParams) => [...errorReportKeys.lists, params] as const,
  detail: (id: number) => [...errorReportKeys.all, 'detail', id] as const,
}

export function useErrorReports(params: ErrorReportListParams) {
  const api = useApi()

  return useQuery({
    queryKey: errorReportKeys.list(params),
    queryFn: async () =>
      (await api.get<Paginated<ErrorReportListItem>>('/platform/error-reports', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

export function useErrorReport(id: number) {
  const api = useApi()

  return useQuery({
    queryKey: errorReportKeys.detail(id),
    queryFn: async () => (await api.get<{ data: ErrorReport }>(`/platform/error-reports/${id}`)).data.data,
  })
}

/** `PATCH {resolved}`: guarda la ficha devuelta e invalida listados y ficha (también si falla, para releerla). */
export function useSetErrorReportResolved(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (resolved: boolean) =>
      (await api.patch<{ data: ErrorReport }>(`/platform/error-reports/${id}`, { resolved })).data.data,
    onSuccess: report => queryClient.setQueryData(errorReportKeys.detail(id), report),
    onSettled: async () => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: errorReportKeys.lists }),
        queryClient.invalidateQueries({ queryKey: errorReportKeys.detail(id) }),
      ])
    },
  })
}
