'use client'

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { PermissionModule, Role } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export type RolePayload = { name: string; permissions: string[] }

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

/** `enabled` se desactiva al borrar el rol para que no se vuelva a pedir uno que ya no existe. */
export function useRole(id: number, enabled = true) {
  const api = useApi()

  return useQuery({
    queryKey: roleKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Role }>(`/roles/${id}`)).data.data,
    enabled,
  })
}

export function usePermissionCatalog() {
  const api = useApi()

  return useQuery({
    queryKey: roleKeys.catalog,
    queryFn: async () => (await api.get<{ data: PermissionModule[] }>('/permissions')).data.data,
    staleTime: Infinity,
  })
}

export function useCreateRole() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: RolePayload) => (await api.post<{ data: Role }>('/roles', payload)).data.data,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: roleKeys.list }),
  })
}

export function useUpdateRole(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: RolePayload) => (await api.put<{ data: Role }>(`/roles/${id}`, payload)).data.data,
    onSuccess: role => {
      queryClient.setQueryData(roleKeys.detail(id), role)
      void queryClient.invalidateQueries({ queryKey: roleKeys.list })
    },
  })
}

export function useDeleteRole(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/roles/${id}`)
    },
    onSuccess: () => {
      // No se elimina la query del rol: RoleEditor seguiría montado y volvería a pedir un rol que ya no existe.
      void queryClient.invalidateQueries({ queryKey: roleKeys.list })
    },
  })
}
