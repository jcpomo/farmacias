'use client'

import { useSnackbar } from 'notistack'
import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'

import { ApiError, toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

type RunOptions<T extends FieldValues> = {
  success: string
  setError: UseFormSetError<T>
  fields: readonly Path<T>[]
  onDone: () => void
  /** Se llama tras pintar 422 en los campos (para llevar el foco al primero inválido). */
  onFieldErrors?: () => void
  /** Clave del formulario a la que corresponde una clave de error de la API (`returned_item_ids.0` → `returned_item_ids`). */
  fieldKey?: (key: string) => string
}

function remapKeys(error: ApiError, fieldKey: (key: string) => string): ApiError {
  const fieldErrors: Record<string, string[]> = {}

  for (const [key, messages] of Object.entries(error.fieldErrors))
    fieldErrors[fieldKey(key)] = [...(fieldErrors[fieldKey(key)] ?? []), ...messages]

  return new ApiError(error.status, error.code, error.message, fieldErrors, error.details)
}

/**
 * Ejecuta la petición de un diálogo: avisa del éxito y lo cierra. Los 422 se pintan en sus campos; si ninguno
 * corresponde (`INVALID_TRANSITION`, otro estado…), aviso con el mensaje de la API y el diálogo sigue abierto.
 */
export function useActionRunner() {
  const { enqueueSnackbar } = useSnackbar()

  return async function run<T extends FieldValues>(request: () => Promise<unknown>, options: RunOptions<T>) {
    try {
      await request()
      enqueueSnackbar(options.success, { variant: 'success' })
      options.onDone()
    } catch (error) {
      if (toApiError(error).code === 'CANCELED') return

      const apiError = options.fieldKey ? remapKeys(toApiError(error), options.fieldKey) : toApiError(error)

      if (applyFieldErrors(apiError, options.setError, options.fields)) options.onFieldErrors?.()
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  }
}
