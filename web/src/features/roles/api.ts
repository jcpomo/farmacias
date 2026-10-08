'use client'

import { useQuery } from '@tanstack/react-query'

import type { Role } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export const roleKeys = {
  all: ['roles'] as const,
  list: ['roles', 'list'] as const,
  detail: (id: number) => ['roles', 'detail', id] as const,
  catalog: ['roles', 'catalog'] as const,
}

/** Con `users.create`/`users.update` sin `roles.manage`, la API la devuelve sin `permissions`. */
export function useRoles({ enabled = true }: { enabled?: boolean } = {}) {
  const api = useApi()

  return useQuery({
    queryKey: roleKeys.list,
    queryFn: async () => (await api.get<{ data: Role[] }>('/roles')).data.data,
    enabled,
  })
}
