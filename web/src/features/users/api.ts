'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { centerKeys } from '@/features/centers/api'
import { pharmacyKeys } from '@/features/pharmacies/api'
import { toListQuery, type ListParams } from '@/lib/api/list'
import type { Paginated, TenantUser, UserPayload } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export type UserFilters = { role: string; pharmacy: string; active: '' | 'true' | 'false' }

export const EMPTY_USER_FILTERS: UserFilters = { role: '', pharmacy: '', active: '' }
export type UserListParams = ListParams<UserFilters>
export type UserAction = 'activate' | 'deactivate' | 'resend-invite'

export const userKeys = {
  all: ['users'] as const,
  lists: ['users', 'list'] as const,
  list: (params: UserListParams) => [...userKeys.lists, params] as const,
  detail: (id: number) => ['users', 'detail', id] as const,
}

/** Raíz de `shipmentKeys` (`features/shipments/api.ts`): literal para no importar `shipments/api`, que importa `userKeys`. */
const SHIPMENTS_KEY = ['shipments'] as const

export function useUsers(params: UserListParams) {
  const api = useApi()

  return useQuery({
    queryKey: userKeys.list(params),
    queryFn: async () => (await api.get<Paginated<TenantUser>>('/users', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/** `enabled` se desactiva al borrar la ficha para que no se vuelva a pedir un usuario que ya no existe. */
export function useUser(id: number, enabled = true) {
  const api = useApi()

  return useQuery({
    queryKey: userKeys.detail(id),
    queryFn: async () => (await api.get<{ data: TenantUser }>(`/users/${id}`)).data.data,
    enabled,
  })
}

export function useCreateUser() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: UserPayload) => (await api.post<{ data: TenantUser }>('/users', payload)).data.data,
    onSuccess: (_user, payload) => {
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
      // El listado de farmacias muestra cuántos usuarios tiene cada una.
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.all })
      if (payload.center_ids) void queryClient.invalidateQueries({ queryKey: centerKeys.all })
    },
  })
}

export function useUpdateUser(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: UserPayload) =>
      (await api.put<{ data: TenantUser }>(`/users/${id}`, payload)).data.data,
    onSuccess: (user, payload) => {
      queryClient.setQueryData(userKeys.detail(id), user)
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.all })
      if (payload.center_ids) void queryClient.invalidateQueries({ queryKey: centerKeys.all })
    },
  })
}

export function useUserAction() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async ({ id, action }: { id: number; action: UserAction }) => {
      const response = await api.post<{ data: TenantUser }>(`/users/${id}/${action}`)

      // `resend-invite` responde `{data: {message}}`, no un usuario.
      return action === 'resend-invite' ? null : response.data.data
    },
    onSuccess: (user, { id }) => {
      if (user) queryClient.setQueryData(userKeys.detail(id), user)
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
      // El listado de farmacias muestra cuántos usuarios activos tiene cada una.
      if (user) {
        void queryClient.invalidateQueries({ queryKey: pharmacyKeys.all })
        // Los candidatos a conductor cambian.
        void queryClient.invalidateQueries({ queryKey: SHIPMENTS_KEY })
      }
    },
  })
}

/** `DELETE /users/{id}/two-factor` (204; solo Titular): borra su verificación y cierra todas sus sesiones. */
export function useResetTwoFactor(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/users/${id}/two-factor`)
    },
    // También si falla: un 422 INVALID_TRANSITION dice que la ficha estaba desfasada.
    onSettled: () => {
      void queryClient.invalidateQueries({ queryKey: userKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
    },
  })
}

export function useDeleteUser(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/users/${id}`)
    },
    onSuccess: () => {
      // No se elimina la query de la ficha: seguiría montada y volvería a pedir un usuario que ya no existe.
      void queryClient.invalidateQueries({ queryKey: userKeys.lists })
      void queryClient.invalidateQueries({ queryKey: pharmacyKeys.all })
      // Sus borradores de albarán quedan sin conductor.
      void queryClient.invalidateQueries({ queryKey: SHIPMENTS_KEY })
    },
  })
}
