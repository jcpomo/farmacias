import { ApiError } from './errors'

/** Reintentos de TanStack Query: hasta 2 para fallos de red y 5xx; nunca 4xx ni peticiones canceladas. */
export function shouldRetry(failureCount: number, error: unknown): boolean {
  if (failureCount >= 2) return false
  if (!(error instanceof ApiError)) return true
  if (error.code === 'CANCELED') return false

  return error.status === 0 || error.status >= 500
}
