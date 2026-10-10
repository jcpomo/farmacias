'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  AppNotification,
  NotificationPreferences,
  NotificationPreferencesPayload,
  Paginated,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

/** Claves de `filter[...]` de `GET /notifications`. */
export type NotificationFilters = { unread: '' | 'true' }
export type NotificationListParams = ListParams<NotificationFilters>

export const EMPTY_NOTIFICATION_FILTERS: NotificationFilters = { unread: '' }

/** Spec §2: la web consulta el contador cada 30 segundos (sin websockets). */
export const UNREAD_COUNT_INTERVAL_MS = 30_000
/** Avisos del panel de la campana (spec §5). */
export const PANEL_SIZE = 10

export const notificationKeys = {
  all: ['notifications'] as const,
  unreadCount: ['notifications', 'unread-count'] as const,
  /** Página `/notificaciones` y panel: lo que se invalida al marcar o borrar. */
  lists: ['notifications', 'list'] as const,
  list: (params: NotificationListParams) => [...notificationKeys.lists, params] as const,
  latest: ['notifications', 'list', 'latest'] as const,
  preferences: ['notifications', 'preferences'] as const,
}

export function useUnreadCount() {
  const api = useApi()

  return useQuery({
    queryKey: notificationKeys.unreadCount,
    queryFn: async () => (await api.get<{ data: { count: number } }>('/notifications/unread-count')).data.data.count,
    refetchInterval: UNREAD_COUNT_INTERVAL_MS,
    // `'always'`: con el staleTime global de 30 s, `true` no pediría nada al volver a la pestaña antes de ese tiempo.
    refetchOnWindowFocus: 'always',
  })
}

/** Página `/notificaciones`. La API ordena siempre de más reciente a más antiguo y no busca: no se envían. */
export function useNotifications(params: NotificationListParams) {
  const api = useApi()

  return useQuery({
    queryKey: notificationKeys.list(params),
    queryFn: async () =>
      (
        await api.get<Paginated<AppNotification>>('/notifications', {
          params: { ...toListQuery(params), search: undefined, sort: undefined },
        })
      ).data,
    placeholderData: keepPreviousData,
  })
}

/** Panel de la campana: se monta al abrirlo y pide siempre la lista (la campana puede anunciar avisos nuevos). */
export function useLatestNotifications() {
  const api = useApi()

  return useQuery({
    queryKey: notificationKeys.latest,
    queryFn: async () =>
      (await api.get<Paginated<AppNotification>>('/notifications', { params: { per_page: PANEL_SIZE } })).data.data,
    refetchOnMount: 'always',
  })
}

/** Contador y listados (también el panel). Va en `onSettled`: un 404 significa que la lista estaba desfasada. */
function useInvalidateNotifications() {
  const queryClient = useQueryClient()

  return () => {
    void queryClient.invalidateQueries({ queryKey: notificationKeys.unreadCount })
    void queryClient.invalidateQueries({ queryKey: notificationKeys.lists })
  }
}

export function useMarkNotificationRead() {
  const api = useApi()
  const invalidate = useInvalidateNotifications()

  return useMutation({
    mutationFn: async (id: string) =>
      (await api.post<{ data: AppNotification }>(`/notifications/${id}/read`)).data.data,
    onSettled: invalidate,
  })
}

export function useMarkAllNotificationsRead() {
  const api = useApi()
  const invalidate = useInvalidateNotifications()

  return useMutation({
    mutationFn: async () =>
      (await api.post<{ data: { updated: number } }>('/notifications/read-all')).data.data.updated,
    onSettled: invalidate,
  })
}

export function useDeleteNotification() {
  const api = useApi()
  const invalidate = useInvalidateNotifications()

  return useMutation({
    mutationFn: async (id: string) => {
      await api.delete(`/notifications/${id}`)
    },
    onSettled: invalidate,
  })
}

export function useNotificationPreferences() {
  const api = useApi()

  return useQuery({
    queryKey: notificationKeys.preferences,
    queryFn: async () => (await api.get<{ data: NotificationPreferences }>('/me/notification-preferences')).data.data,
  })
}

export function useUpdateNotificationPreferences() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: NotificationPreferencesPayload) =>
      (await api.put<{ data: NotificationPreferences }>('/me/notification-preferences', payload)).data.data,
    onSuccess: preferences => queryClient.setQueryData(notificationKeys.preferences, preferences),
  })
}
