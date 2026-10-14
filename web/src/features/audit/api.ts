'use client'

import { keepPreviousData, useQuery } from '@tanstack/react-query'

import { toListQuery, type ListParams } from '@/lib/api/list'
import type { AuditActor, AuditLog, AuditSubjectType, Paginated } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

/** Claves de `filter[...]` de `GET /audit-logs` que usa la web (spec 6C §3.4 y §5.2). */
export type AuditFilters = { actor_id: string; subject_type: '' | AuditSubjectType; from: string; to: string }
export type AuditListParams = ListParams<AuditFilters>

export const EMPTY_AUDIT_FILTERS: AuditFilters = { actor_id: '', subject_type: '', from: '', to: '' }

export const auditKeys = {
  all: ['audit'] as const,
  lists: ['audit', 'list'] as const,
  list: (params: AuditListParams) => [...auditKeys.lists, params] as const,
  actors: ['audit', 'actors'] as const,
}

/** La API ordena siempre por `-created_at` (su única ordenación): el `sort` de la tabla es ese. */
export function useAuditLogs(params: AuditListParams) {
  const api = useApi()

  return useQuery({
    queryKey: auditKeys.list(params),
    queryFn: async () => (await api.get<Paginated<AuditLog>>('/audit-logs', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/** Autores para el filtro «Usuario» (ordenados por nombre en la API; los borrados con `deleted: true`). */
export function useAuditActors() {
  const api = useApi()

  return useQuery({
    queryKey: auditKeys.actors,
    queryFn: async () => (await api.get<{ data: AuditActor[] }>('/audit-logs/actors')).data.data,
  })
}
