import { toApiError } from '@/lib/api/errors'

/**
 * La incidencia o el comentario cambiaron entre medias: 422 `INVALID_TRANSITION` (la resolvieron) o 403 `FORBIDDEN`
 * (pasaron los 15 minutos). El diálogo ya no tiene sentido.
 */
export function isStaleError(error: unknown): boolean {
  const apiError = toApiError(error)

  return apiError.code === 'INVALID_TRANSITION' || (apiError.status === 403 && apiError.code === 'FORBIDDEN')
}

/**
 * Envuelve la petición de un diálogo: si responde que el estado cambió, cierra el diálogo y deja que `useActionRunner`
 * avise con el mensaje de la API (la mutación ya vuelve a pedir la ficha).
 */
export function closingWhenStale(request: () => Promise<unknown>, onClose: () => void): () => Promise<unknown> {
  return async () => {
    try {
      return await request()
    } catch (error) {
      if (isStaleError(error)) onClose()
      throw error
    }
  }
}
