import { z } from 'zod'

import { es } from '@/i18n/es'
import { optionalString, requiredString } from '@/lib/forms/fields'

export const UNSIGNED_SMALL_MAX = 65535

export type StepIssue = { path: string; message: string }

export type Check = {
  /** Valida `value` con `schema` y, si falla, apunta su primer mensaje en `path` (ruta con puntos del formulario). */
  field: (path: string, schema: z.ZodType, value: unknown) => void
  fail: (path: string, message: string) => void
}

/**
 * Esquema de un paso. Las reglas se escriben como código porque casi todas dependen de otros campos (anexo,
 * «Reglas condicionales»): un campo oculto no se valida aunque conserve un valor antiguo. Con `z.custom` todas las
 * reglas se evalúan a la vez (un `z.object` no ejecutaría las condicionales si fallara un campo base).
 */
export function defineStep<T>(rules: (values: T, check: Check) => void) {
  return z.custom<T>().superRefine((values, ctx) => {
    const fail = (path: string, message: string) => ctx.addIssue({ code: 'custom', path: path.split('.'), message })

    rules(values, {
      field: (path, schema, value) => {
        const result = schema.safeParse(value)

        if (!result.success) fail(path, result.error.issues[0]?.message ?? es.validation.required)
      },
      fail,
    })
  })
}

/** Errores de un paso, uno por ruta (el primero). */
export function collectIssues(schema: z.ZodType, values: unknown): StepIssue[] {
  const result = schema.safeParse(values)

  if (result.success) return []

  const seen = new Set<string>()

  return result.error.issues.flatMap(issue => {
    const path = issue.path.map(String).join('.')

    if (seen.has(path)) return []
    seen.add(path)

    return [{ path, message: issue.message }]
  })
}

export const text = (max = 255) => optionalString(max)

export const requiredText = (max = 255, min = 1) =>
  min > 1 ? requiredString(max).min(min, es.validation.min(min)) : requiredString(max)

const DIGITS = /^\d+$/

/** Entero escrito en un campo de texto, dentro de [min, max]. */
export function intField({
  min = 0,
  max = UNSIGNED_SMALL_MAX,
  required,
}: {
  min?: number
  max?: number
  required: boolean
}) {
  return z
    .string()
    .trim()
    .refine(value => !required || value !== '', es.validation.required)
    .refine(value => value === '' || DIGITS.test(value), es.validation.integer)
    .refine(
      value => !DIGITS.test(value) || (Number(value) >= min && Number(value) <= max),
      es.validation.between(min, max)
    )
}

/** Sí/No obligatorio: `null` (sin responder) no vale. */
export const yesNo = z.boolean({ error: es.validation.required })

/** Elección única obligatoria (el valor sale del catálogo; la API comprueba que esté en la lista). */
export const choice = z.string().min(1, es.validation.required)

export const atLeastOne = z.array(z.string()).min(1, es.validation.chooseAtLeastOne)

const HOUR = /^([01]\d|2[0-3]):[0-5]\d$/

export const isHour = (value: string) => HOUR.test(value)

export const hour = z.string().min(1, es.validation.required).regex(HOUR, es.validation.hour)

/** Lista cuyos valores están todos en `allowed` (plantas que existen en el centro). */
export const onlyFrom = (allowed: readonly string[]) =>
  z
    .array(z.string())
    .refine(values => values.every(value => allowed.includes(value)), es.centers.validation.invalidPlant)
