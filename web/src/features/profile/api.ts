'use client'

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { PasswordChangePayload, ProfilePayload, TenantUser } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export const profileKeys = { me: ['profile', 'me'] as const }

export function useProfile() {
  const api = useApi()

  return useQuery({
    queryKey: profileKeys.me,
    queryFn: async () => (await api.get<{ data: TenantUser }>('/me')).data.data,
  })
}

export function useUpdateProfile() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (payload: ProfilePayload) => (await api.put<{ data: TenantUser }>('/me', payload)).data.data,
    onSuccess: user => queryClient.setQueryData(profileKeys.me, user),
  })
}

export function useUploadAvatar() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (file: File) => {
      const body = new FormData()
      body.append('avatar', file)

      return (await api.post<{ data: TenantUser }>('/me/avatar', body, { timeout: 60_000 })).data.data
    },
    onSuccess: user => queryClient.setQueryData(profileKeys.me, user),
  })
}

export function useDeleteAvatar() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => (await api.delete<{ data: TenantUser }>('/me/avatar')).data.data,
    onSuccess: user => queryClient.setQueryData(profileKeys.me, user),
  })
}

export function useChangePassword() {
  const api = useApi()

  return useMutation({
    mutationFn: async (payload: PasswordChangePayload) => {
      await api.put('/me/password', payload)
    },
  })
}
