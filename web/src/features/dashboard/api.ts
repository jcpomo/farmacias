'use client'

import { useQuery } from '@tanstack/react-query'

import type { Dashboard } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

/** Spec 6C §5.1: el panel se vuelve a pedir cada minuto y al volver a la pestaña. */
export const DASHBOARD_REFRESH_MS = 60_000

export const dashboardKeys = {
  all: ['dashboard'] as const,
  /** `null` = todas las farmacias. */
  summary: (pharmacyId: number | null) => ['dashboard', pharmacyId] as const,
}

export function useDashboard(pharmacyId: number | null) {
  const api = useApi()

  return useQuery({
    queryKey: dashboardKeys.summary(pharmacyId),
    queryFn: async () =>
      (
        await api.get<{ data: Dashboard }>('/dashboard', {
          params: pharmacyId === null ? {} : { 'filter[pharmacy_id]': pharmacyId },
        })
      ).data.data,
    refetchInterval: DASHBOARD_REFRESH_MS,
    // `'always'`: con el staleTime global de 30 s, `true` no pediría nada al volver a la pestaña antes de ese tiempo.
    refetchOnWindowFocus: 'always',
  })
}
