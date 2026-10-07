'use client'

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { publicApi } from '@/lib/api/client'
import type { BillingSummary, PlanQuantities, Pricing } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export const billingKeys = {
  all: ['billing'] as const,
  pricing: ['billing', 'pricing'] as const,
  summary: ['billing', 'summary'] as const,
}

export function usePricing() {
  return useQuery({
    queryKey: billingKeys.pricing,
    queryFn: async () => (await publicApi.get<{ data: Pricing }>('/public/pricing')).data.data,
    staleTime: 60 * 60 * 1000,
    retry: false,
  })
}

export function useBillingSummary({ pollWhilePending }: { pollWhilePending: boolean }) {
  const api = useApi()

  return useQuery({
    queryKey: billingKeys.summary,
    queryFn: async () => (await api.get<{ data: BillingSummary }>('/billing')).data.data,
    refetchInterval: query => (pollWhilePending && query.state.data?.status !== 'active' ? 3000 : false),
  })
}

export function useCheckout() {
  const api = useApi()

  return useMutation({
    mutationFn: async (plan: PlanQuantities) =>
      (await api.post<{ data: { url: string } }>('/billing/checkout', plan)).data.data.url,
  })
}

export function useChangePlan() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (plan: PlanQuantities) =>
      (await api.put<{ data: BillingSummary }>('/billing/plan', plan)).data.data,
    onSuccess: async summary => {
      queryClient.setQueryData(billingKeys.summary, summary)
      await queryClient.invalidateQueries({ queryKey: billingKeys.all })
    },
  })
}

export function usePortal() {
  const api = useApi()

  return useMutation({
    mutationFn: async () => (await api.post<{ data: { url: string } }>('/billing/portal')).data.data.url,
  })
}
