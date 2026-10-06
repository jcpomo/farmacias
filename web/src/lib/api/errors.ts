import { isAxiosError } from 'axios'

import { es } from '@/i18n/es'

export type FieldErrors = Record<string, string[]>

export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string,
    message: string,
    public readonly fieldErrors: FieldErrors = {}
  ) {
    super(message)
    this.name = 'ApiError'
  }
}

type ErrorBody = { message?: unknown; code?: unknown; errors?: unknown }

function isFieldErrors(value: unknown): value is FieldErrors {
  return (
    typeof value === 'object' &&
    value !== null &&
    Object.values(value).every(messages => Array.isArray(messages) && messages.every(m => typeof m === 'string'))
  )
}

export function toApiError(error: unknown): ApiError {
  if (error instanceof ApiError) return error

  if (isAxiosError(error)) {
    if (!error.response) return new ApiError(0, 'NETWORK_ERROR', es.errors.network)

    const body: ErrorBody =
      typeof error.response.data === 'object' && error.response.data !== null ? error.response.data : {}

    return new ApiError(
      error.response.status,
      typeof body.code === 'string' ? body.code : 'HTTP_ERROR',
      typeof body.message === 'string' ? body.message : es.errors.generic,
      isFieldErrors(body.errors) ? body.errors : {}
    )
  }

  return new ApiError(0, 'UNKNOWN', es.errors.generic)
}
