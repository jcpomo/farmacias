import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { Incident, IncidentPayload, NewIncidentPayload } from '@/lib/api/types'
import { todayDate } from '@/lib/dateTime'
import { requiredString } from '@/lib/forms/fields'

import { htmlText, MAX_HTML } from './editor/html'
import { MAX_ATTACHMENTS } from './labels'

const v = es.incidents.validation

/** HTML del editor obligatorio: con texto visible (spec §4.3: vacío tras sanear = vacío) y dentro del máximo de la API. */
export const richTextField = () =>
  z
    .string()
    .refine(value => htmlText(value) !== '', v.textRequired)
    .refine(value => value.length <= MAX_HTML, v.textTooLong)

export const attachmentsField = (max: number = MAX_ATTACHMENTS) =>
  z.array(z.custom<File>(value => value instanceof File)).max(max, v.tooManyFiles(max))

const DATE = /^\d{4}-\d{2}-\d{2}$/

export const incidentFormSchema = z.object({
  center_id: z.string().min(1, es.validation.required),
  incident_date: z
    .string()
    .regex(DATE, v.date)
    .refine(value => value <= todayDate(), v.futureDate),
  title: requiredString(160),
  description: richTextField(),
  attachments: attachmentsField(),
})

export type IncidentFormValues = z.infer<typeof incidentFormSchema>

export const INCIDENT_FIELDS = ['center_id', 'incident_date', 'title', 'description', 'attachments'] as const

export function emptyIncidentForm(centerId: number | null, today: string): IncidentFormValues {
  return {
    center_id: centerId === null ? '' : String(centerId),
    incident_date: today,
    title: '',
    description: '',
    attachments: [],
  }
}

/** Edición: los adjuntos se gestionan en la ficha, no en el formulario (spec §6.2). */
export function incidentToForm(incident: Incident): IncidentFormValues {
  return {
    center_id: String(incident.center.id),
    incident_date: incident.incident_date,
    title: incident.title,
    description: incident.description,
    attachments: [],
  }
}

export function toIncidentPayload(values: IncidentFormValues): IncidentPayload {
  return { incident_date: values.incident_date, title: values.title.trim(), description: values.description }
}

export function toNewIncidentPayload(values: IncidentFormValues): NewIncidentPayload {
  return { ...toIncidentPayload(values), center_id: Number(values.center_id), attachments: values.attachments }
}

/**
 * Lleva cada 422 de adjuntos a su campo del formulario: `attachments` (cuántos) tal cual y `attachments.N` (tipo o
 * tamaño de uno) a `attachments` con el nombre de ese archivo delante, porque la lista no tiene un control por archivo.
 * Si hay varios, se unen en un solo mensaje.
 */
export function remapAttachmentErrors(error: ApiError, files: readonly File[], field = 'attachments'): ApiError {
  const fieldErrors: Record<string, string[]> = {}

  for (const [key, messages] of Object.entries(error.fieldErrors)) {
    const match = /^attachments\.(\d+)$/.exec(key)
    const target = match || key === 'attachments' ? field : key
    const named = match
      ? messages.map(message => {
          const file = files[Number(match[1])]

          return file ? `«${file.name}»: ${message}` : message
        })
      : messages

    fieldErrors[target] = [...(fieldErrors[target] ?? []), ...named]
  }

  // `applyFieldErrors` pinta solo el primer mensaje: los de varios archivos se unen en uno.
  if ((fieldErrors[field]?.length ?? 0) > 1) fieldErrors[field] = [fieldErrors[field].join(' ')]

  return new ApiError(error.status, error.code, error.message, fieldErrors, error.details)
}

/** Pinta los 422 en el formulario (con los de adjuntos reunidos). Devuelve false si ninguno correspondía a un campo. */
export function applyIncidentErrors<T extends FieldValues>(
  error: ApiError,
  setError: UseFormSetError<T>,
  fields: readonly Path<T>[],
  files: readonly File[] = []
): boolean {
  return applyFieldErrors(remapAttachmentErrors(error, files), setError, fields)
}

export const commentSchema = z.object({ body: richTextField(), attachments: attachmentsField() })
export type CommentValues = z.infer<typeof commentSchema>
export const COMMENT_FIELDS = ['body', 'attachments'] as const

export const editCommentSchema = z.object({ body: richTextField() })
export type EditCommentValues = z.infer<typeof editCommentSchema>
export const EDIT_COMMENT_FIELDS = ['body'] as const

export const resolveSchema = z.object({ resolution_notes: richTextField() })
export type ResolveValues = z.infer<typeof resolveSchema>
export const RESOLVE_FIELDS = ['resolution_notes'] as const
