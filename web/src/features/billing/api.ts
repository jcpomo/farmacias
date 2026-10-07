'use client'

import { useQuery } from '@tanstack/react-query'

import { publicApi } from '@/lib/api/client'
import type { Pricing } from '@/lib/api/types'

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
