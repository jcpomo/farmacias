import { isAxiosError, isCancel } from 'axios'

import { es } from '@/i18n/es'

export type FieldErrors = Record<string, string[]>

export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string,
    message: string,
    public readonly fieldErrors: FieldErrors = {},
    /** El objeto `errors` de la respuesta tal cual; algunos códigos (USER_EXISTS_INACTIVE) traen datos, no campos. */
    public readonly details: Record<string, unknown> = {}
  ) {
    super(message)
    this.name = 'ApiError'
  }
}

type ErrorBody = { message?: unknown; code?: unknown; errors?: unknown }

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isFieldErrors(value: unknown): value is FieldErrors {
  return (
    typeof value === 'object' &&
    value !== null &&
    Object.values(value).every(messages => Array.isArray(messages) && messages.every(m => typeof m === 'string'))
  )
}

export function toApiError(error: unknown): ApiError {
  if (error instanceof ApiError) return error

  // Una petición abortada (navegación, AbortController) no es un fallo de red: no se avisa ni se reintenta.
  if (isCancel(error) || (isAxiosError(error) && error.code === 'ERR_CANCELED'))
    return new ApiError(0, 'CANCELED', es.errors.canceled)

  if (isAxiosError(error)) {
    if (!error.response) return new ApiError(0, 'NETWORK_ERROR', es.errors.network)

    const body: ErrorBody =
      typeof error.response.data === 'object' && error.response.data !== null ? error.response.data : {}

    return new ApiError(
      error.response.status,
      typeof body.code === 'string' ? body.code : 'HTTP_ERROR',
      typeof body.message === 'string' ? body.message : es.errors.generic,
      isFieldErrors(body.errors) ? body.errors : {},
      isRecord(body.errors) ? body.errors : {}
    )
  }

  return new ApiError(0, 'UNKNOWN', es.errors.generic)
}
