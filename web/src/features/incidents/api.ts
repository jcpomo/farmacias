'use client'

import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'

import { notificationKeys } from '@/features/notifications/api'
import { toListQuery, type ListParams } from '@/lib/api/list'
import type {
  Incident,
  IncidentListItem,
  IncidentPayload,
  IncidentStatus,
  NamedRef,
  NewIncidentPayload,
  Paginated,
} from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

/** Claves de `filter[...]` de `GET /incidents` (contrato 6B-1). */
export type IncidentFilters = {
  status: '' | IncidentStatus
  center_id: string
  pharmacy_id: string
  from: string
  to: string
  mine: '' | 'true'
}
export type IncidentListParams = ListParams<IncidentFilters>
export type IncidentAction = 'start' | 'resolve' | 'reopen'

export const EMPTY_INCIDENT_FILTERS: IncidentFilters = {
  status: '',
  center_id: '',
  pharmacy_id: '',
  from: '',
  to: '',
  mine: '',
}

/** Adjuntos de hasta 10 MB cada uno: más que el timeout general de 20 s. */
const UPLOAD_TIMEOUT_MS = 120_000

export const incidentKeys = {
  all: ['incidents'] as const,
  lists: ['incidents', 'list'] as const,
  list: (params: IncidentListParams) => [...incidentKeys.lists, params] as const,
  detail: (id: number) => ['incidents', 'detail', id] as const,
  mentionCandidates: (centerId: number, search: string) =>
    ['incidents', 'mention-candidates', centerId, search] as const,
}

/** `attachments[]`: Laravel lo recibe como lista aunque solo haya un archivo. */
function appendFiles(body: FormData, files: readonly File[]): void {
  for (const file of files) body.append('attachments[]', file)
}

/** Listado general y pestaña «Incidencias» del centro (con `center_id` fijo en `params`). */
export function useIncidents(params: IncidentListParams) {
  const api = useApi()

  return useQuery({
    queryKey: incidentKeys.list(params),
    queryFn: async () =>
      (await api.get<Paginated<IncidentListItem>>('/incidents', { params: toListQuery(params) })).data,
    placeholderData: keepPreviousData,
  })
}

/**
 * `enabled` se desactiva al borrar la ficha para que no se vuelva a pedir una incidencia que ya no existe. La edición
 * pasa `refetchOnWindowFocus: false`: volver a la pestaña no debe cambiar los datos bajo un formulario a medias.
 */
export function useIncident(id: number, enabled = true, options: { refetchOnWindowFocus?: boolean } = {}) {
  const api = useApi()

  return useQuery({
    queryKey: incidentKeys.detail(id),
    queryFn: async () => (await api.get<{ data: Incident }>(`/incidents/${id}`)).data.data,
    enabled,
    refetchOnWindowFocus: options.refetchOnWindowFocus ?? true,
  })
}

/** Personas que se pueden mencionar en las incidencias del centro (hasta 20). Sin centro no se pide nada. */
export function useMentionCandidates(centerId: number | null, search: string, enabled: boolean) {
  const api = useApi()

  return useQuery({
    queryKey: incidentKeys.mentionCandidates(centerId ?? 0, search),
    queryFn: async () =>
      (
        await api.get<{ data: NamedRef[] }>('/incidents/mention-candidates', {
          params: { center_id: centerId, search: search || undefined },
        })
      ).data.data,
    enabled: enabled && centerId !== null,
    // Mientras se escribe se conserva la lista anterior, pero nunca la de otro centro.
    placeholderData: (previous, previousQuery) =>
      previousQuery?.queryKey[2] === (centerId ?? 0) ? previous : undefined,
  })
}

/**
 * Acción sobre una incidencia que responde con la ficha: la guarda en caché y marca los listados como desfasados. Si
 * falla (otro usuario la resolvió entre medias, 422 `INVALID_TRANSITION`; o un 403 de los 15 minutos) se vuelve a
 * pedir la ficha para que los botones (`abilities`, `can_edit`) se pongan al día.
 */
function useIncidentMutation<V>(id: number, request: (variables: V) => Promise<Incident>) {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: request,
    onSuccess: incident => {
      queryClient.setQueryData(incidentKeys.detail(incident.id), incident)
      void queryClient.invalidateQueries({ queryKey: incidentKeys.lists })
    },
    onError: () => void queryClient.invalidateQueries({ queryKey: incidentKeys.detail(id) }),
  })
}

/** Alta multipart (spec §4.1): los adjuntos viajan en la misma petición. */
export function useCreateIncident() {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async ({ attachments, ...fields }: NewIncidentPayload) => {
      const body = new FormData()
      body.append('center_id', String(fields.center_id))
      body.append('incident_date', fields.incident_date)
      body.append('title', fields.title)
      body.append('description', fields.description)
      appendFiles(body, attachments)

      return (await api.post<{ data: Incident }>('/incidents', body, { timeout: UPLOAD_TIMEOUT_MS })).data.data
    },
    onSuccess: incident => {
      queryClient.setQueryData(incidentKeys.detail(incident.id), incident)
      void queryClient.invalidateQueries({ queryKey: incidentKeys.lists })
    },
  })
}

export function useUpdateIncident(id: number) {
  const api = useApi()

  return useIncidentMutation(
    id,
    async (payload: IncidentPayload) => (await api.put<{ data: Incident }>(`/incidents/${id}`, payload)).data.data
  )
}

/** Pasar a en curso, resolver (con `resolution_notes`) y reabrir. */
export function useIncidentTransition(id: number) {
  const api = useApi()

  return useIncidentMutation(
    id,
    async ({ action, body }: { action: IncidentAction; body?: { resolution_notes: string } }) =>
      (await api.post<{ data: Incident }>(`/incidents/${id}/${action}`, body ?? {})).data.data
  )
}

export function useAddIncidentAttachments(id: number) {
  const api = useApi()

  return useIncidentMutation(id, async (files: File[]) => {
    const body = new FormData()
    appendFiles(body, files)

    return (await api.post<{ data: Incident }>(`/incidents/${id}/attachments`, body, { timeout: UPLOAD_TIMEOUT_MS }))
      .data.data
  })
}

export function useCreateIncidentComment(id: number) {
  const api = useApi()

  return useIncidentMutation(id, async ({ body: html, attachments }: { body: string; attachments: File[] }) => {
    const body = new FormData()
    body.append('body', html)
    appendFiles(body, attachments)

    return (await api.post<{ data: Incident }>(`/incidents/${id}/comments`, body, { timeout: UPLOAD_TIMEOUT_MS })).data
      .data
  })
}

export function useUpdateIncidentComment(id: number) {
  const api = useApi()

  return useIncidentMutation(
    id,
    async ({ commentId, body }: { commentId: number; body: string }) =>
      (await api.put<{ data: Incident }>(`/incidents/${id}/comments/${commentId}`, { body })).data.data
  )
}

/**
 * Borrados que responden 204 (un comentario o un adjunto de la incidencia o de un comentario): se vuelve a pedir la
 * ficha al terminar, también si fallan; el número de comentarios del listado cambia, así que también los listados.
 */
function useIncidentDeletion(id: number, path: (targetId: number) => string) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async (targetId: number) => {
      await api.delete(path(targetId))
    },
    onSettled: () => {
      void queryClient.invalidateQueries({ queryKey: incidentKeys.detail(id) })
      void queryClient.invalidateQueries({ queryKey: incidentKeys.lists })
    },
  })
}

export function useDeleteIncidentComment(id: number) {
  return useIncidentDeletion(id, commentId => `/incidents/${id}/comments/${commentId}`)
}

/** Adjuntos (de la incidencia o de un comentario): `DELETE /files/{id}`, que la API autoriza según su dueño. */
export function useDeleteIncidentAttachment(id: number) {
  return useIncidentDeletion(id, fileId => `/files/${fileId}`)
}

/**
 * Borrado definitivo (204), con sus comentarios, adjuntos y avisos de campana. La ficha no se quita de la caché aquí: la
 * página la sigue observando hasta navegar y la volvería a pedir (404); la ficha desactiva su consulta
 * (`useIncident(id, false)`) antes de salir.
 */
export function useDeleteIncident(id: number) {
  const api = useApi()
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: async () => {
      await api.delete(`/incidents/${id}`)
    },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: incidentKeys.lists })
      // La API borra también los avisos de campana de la incidencia: el contador y el panel cambian.
      void queryClient.invalidateQueries({ queryKey: notificationKeys.unreadCount })
      void queryClient.invalidateQueries({ queryKey: notificationKeys.lists })
    },
  })
}
