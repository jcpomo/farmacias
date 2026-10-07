'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { BillingStatus, Paginated, Tenant, TenantStatus } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

import { BILLING_ENDPOINTS, type BillingAction } from './billingActions'
import type { TenantCreateInput, TenantUpdateInput } from './schemas'

export type TenantListParams = {
  page: number
  perPage: number
  search: string
  status: TenantStatus | ''
  billingStatus: BillingStatus | ''
  sort: string | undefined
}
export type TenantAction = 'suspend' | 'reactivate' | 'cancel'

export const tenantKeys = {
  all: ['platform', 'tenants'] as const,
  lists: ['platform', 'tenants', 'list'] as const,
  list: (params: TenantListParams) => [...tenantKeys.lists, params] as const,
  detail: (id: number) => [...tenantKeys.all, 'detail', id] as const,
}

export function useTenants(params: TenantListParams) {
  const api = useApi()

  return useQuery({
    queryKey: tenantKeys.list(params),
    queryFn: async () =>
      (
        await api.get<Paginated<Tenant>>('/platform/tenants', {
          params: {
            page: params.page,
            per_page: params.perPage,
            search: params.search || undefined,
            'filter[status]': params.status || undefined,
            'filter[billing_status]': params.billingStatus || undefined,
            sort: params.sort,
          },
        })
      ).data,
    placeholderData: keepPreviousData,
  })
}

export function useTenant(id: number) {
  const api = useApi()

  return useQuery({
    queryKey: tenantKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Tenant }>(`/platform/tenants/${id}`)).data.data,
  })
}

export function useCreateTenant() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (input: TenantCreateInput) =>
      (await api.post<{ data: Tenant }>('/platform/tenants', input)).data.data,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['platform'] }),
  })
}

export function useUpdateTenant(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (input: TenantUpdateInput) =>
      (await api.patch<{ data: Tenant }>(`/platform/tenants/${id}`, input)).data.data,
    onSuccess: tenant => {
      queryClient.setQueryData(tenantKeys.detail(id), tenant)
      void queryClient.invalidateQueries({ queryKey: tenantKeys.all })
    },
  })
}

export function useTenantAction(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (action: TenantAction) =>
      (await api.post<{ data: Tenant }>(`/platform/tenants/${id}/${action}`)).data.data,
    onSuccess: tenant => {
      queryClient.setQueryData(tenantKeys.detail(id), tenant)
      void queryClient.invalidateQueries({ queryKey: tenantKeys.all })
    },
  })
}

export function useTenantBillingAction(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async ({ action, body }: { action: BillingAction; body?: object }) => {
      const { method, path } = BILLING_ENDPOINTS[action]
      const response = await api[method]<{ data: Tenant } | ''>(`/platform/tenants/${id}/billing/${path}`, body ?? {})

      return action === 'purge' ? null : (response.data as { data: Tenant }).data
    },
    onSuccess: tenant => {
      if (tenant) {
        queryClient.setQueryData(tenantKeys.detail(id), tenant)
        void queryClient.invalidateQueries({ queryKey: tenantKeys.all })

        return
      }

      // Purgado: la ficha ya no existe; volver a pedirla daría un 404 visible antes de navegar al listado.
      queryClient.removeQueries({ queryKey: tenantKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: tenantKeys.lists })
    },
  })
}
