'use client'

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import type { StoredFile } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

export const fileKeys = {
  all: ['files'] as const,
  list: (endpoint: string) => ['files', endpoint] as const,
}

export function useFiles(endpoint: string) {
  const api = useApi()

  return useQuery({
    queryKey: fileKeys.list(endpoint),
    queryFn: async () => (await api.get<{ data: StoredFile[] }>(endpoint)).data.data,
  })
}

export function useUploadFile(endpoint: string) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (file: File) => {
      const body = new FormData()
      body.append('file', file)

      // Un archivo de 10 MB con mala conexión tarda más que el timeout general de 20 s.
      return (await api.post<{ data: StoredFile }>(endpoint, body, { timeout: 120_000 })).data.data
    },
    onSettled: () => queryClient.invalidateQueries({ queryKey: fileKeys.list(endpoint) }),
  })
}

export function useDeleteFile(endpoint: string) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (id: number) => {
      await api.delete(`/files/${id}`)
    },
    onSuccess: () => queryClient.invalidateQueries({ queryKey: fileKeys.list(endpoint) }),
  })
}

export function useFileUrl() {
  const api = useApi()

  return useMutation({
    mutationFn: async (id: number) =>
      (await api.get<{ data: { url: string; expires_at: string } }>(`/files/${id}/url`)).data.data.url,
  })
}
