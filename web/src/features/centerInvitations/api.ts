'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  CenterInvitation,
  CenterInvitationPayload,
  CenterInvitationStatus,
  CenterInvitationWithUrl,
  Paginated,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export type CenterInvitationFilters = { status: '' | CenterInvitationStatus }
export type CenterInvitationListParams = ListParams<CenterInvitationFilters>

export const centerInvitationKeys = {
  all: ['center-invitations'] as const,
  lists: ['center-invitations', 'list'] as const,
  list: (params: CenterInvitationListParams) => [...centerInvitationKeys.lists, params] as const,
}

export function useCenterInvitations(params: CenterInvitationListParams) {
  const api = useApi()

  return useQuery({
    queryKey: centerInvitationKeys.list(params),
    queryFn: async () =>
      (await api.get<Paginated<CenterInvitation>>('/center-invitations', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

export function useCreateCenterInvitation() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: CenterInvitationPayload) =>
      (await api.post<{ data: CenterInvitationWithUrl }>('/center-invitations', payload)).data.data,
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: centerInvitationKeys.lists }),
  })
}

export function useRevokeCenterInvitation() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (id: number) => {
      await api.delete(`/center-invitations/${id}`)
    },
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: centerInvitationKeys.lists }),
  })
}

/** Token y caducidad nuevos: devuelve la URL nueva, que solo se muestra esta vez. */
export function useResendCenterInvitation() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (id: number) =>
      (await api.post<{ data: CenterInvitationWithUrl }>(`/center-invitations/${id}/resend`)).data.data,
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: centerInvitationKeys.lists }),
  })
}
