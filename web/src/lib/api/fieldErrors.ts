import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'

import type { ApiError } from './errors'

/**
 * Pinta los 422 de la API en los campos del formulario. Devuelve false si ningún error correspondía a un campo.
 */
export function applyFieldErrors<T extends FieldValues>(
  error: ApiError,
  setError: UseFormSetError<T>,
  fields: readonly Path<T>[]
): boolean {
  let applied = false

  for (const [key, messages] of Object.entries(error.fieldErrors)) {
    const field = fields.find(f => f === key)

    if (field && messages[0]) {
      setError(field, { type: 'server', message: messages[0] })
      applied = true
    }
  }

  return applied
}
