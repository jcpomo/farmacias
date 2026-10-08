import { z } from 'zod'

import { es } from '@/i18n/es'

export const requiredString = (max = 255) =>
  z.string().trim().min(1, es.validation.required).max(max, es.validation.max(max))

export const optionalString = (max = 255) => z.string().trim().max(max, es.validation.max(max))

/** Email obligatorio con `z.email()` de Zod 4 (no el método `.email()` de string, obsoleto), tras recortar espacios. */
export const requiredEmail = requiredString().pipe(z.email(es.validation.email))

const emailFormat = z.email()

/** Vacío o email válido. Con `refine` (no `z.union`) para que el mensaje sea el nuestro y no «Invalid input». */
export const optionalEmail = optionalString().refine(
  value => value === '' || emailFormat.safeParse(value).success,
  es.validation.email
)

/** Número entero escrito en un campo de texto; vacío permitido. */
export const integerString = z
  .string()
  .trim()
  .regex(/^\d{0,6}$/, es.validation.integer)

/** Decimal con punto o coma y hasta 2 decimales; vacío permitido. */
export const decimalString = z
  .string()
  .trim()
  .regex(/^(\d{1,6}([.,]\d{1,2})?)?$/, es.validation.decimal)

export function emptyToNull(value: string): string | null {
  const trimmed = value.trim()

  return trimmed === '' ? null : trimmed
}

export function toNumberOrNull(value: string): number | null {
  const trimmed = value.trim().replace(',', '.')

  return trimmed === '' ? null : Number(trimmed)
}

/** Mensaje de error de React Hook Form en una ruta con puntos (`owner.email`). */
export function fieldError(errors: object, path: string): string | undefined {
  const value = path
    .split('.')
    .reduce<unknown>(
      (acc, key) => (acc && typeof acc === 'object' ? (acc as Record<string, unknown>)[key] : undefined),
      errors
    )

  return value && typeof value === 'object' && 'message' in value && typeof value.message === 'string'
    ? value.message
    : undefined
}
