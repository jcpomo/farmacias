import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { MAX_FILE_BYTES } from '@/features/files/rules'
import { es } from '@/i18n/es'
import type { CoolerType, Shipment } from '@/lib/api/types'
import { fromDateTimeLocal } from '@/lib/dateTime'
import { emptyToNull, optionalString, requiredString, toNumberOrNull } from '@/lib/forms/fields'

import type { TemperatureBody } from '../api'

const v = es.shipments.validation

// --- Neveras y temperaturas ---------------------------------------------------------------------------------------

export type Coolers = Record<CoolerType, boolean>

export function coolersOf(shipment: Pick<Shipment, 'has_room_cooler' | 'has_cold_chain_cooler'>): Coolers {
  return { room: shipment.has_room_cooler, cold_chain: shipment.has_cold_chain_cooler }
}

export function carriedCoolers(coolers: Coolers): CoolerType[] {
  return (['room', 'cold_chain'] as const).filter(cooler => coolers[cooler])
}

/** Límites de `temp_celsius` en la API (spec §3.3). El rango «correcto» de cada nevera lo decide la API. */
export const TEMPERATURE_MIN = -30
export const TEMPERATURE_MAX = 60

/** Temperatura escrita a mano: signo opcional, coma o punto y hasta 2 decimales, entre -30 y 60 °C. */
export function parseTemperature(value: string): number | null {
  const trimmed = value.trim()

  if (!/^-?\d{1,2}([.,]\d{1,2})?$/.test(trimmed)) return null

  const celsius = toNumberOrNull(trimmed)

  return celsius !== null && celsius >= TEMPERATURE_MIN && celsius <= TEMPERATURE_MAX ? celsius : null
}

/** La API admite 5 minutos de adelanto (relojes desajustados). */
const FUTURE_MARGIN_MS = 5 * 60_000

/** Error de una fecha y hora opcional de lo ocurrido (`occurred_at`, `recorded_at`), o `null`. */
export function occurredAtIssue(value: string, now: number = Date.now()): string | null {
  if (value === '') return null

  const iso = fromDateTimeLocal(value)

  if (iso === null) return v.dateTime
  if (new Date(iso).getTime() > now + FUTURE_MARGIN_MS) return v.future

  return null
}

export type TemperatureFieldValues = { occurred_at: string; room_temp: string; cold_chain_temp: string }

const FIELD_BY_COOLER = { room: 'room_temp', cold_chain: 'cold_chain_temp' } as const

/** Comprueba la fecha y las temperaturas de las neveras que lleva el albarán (salida y entrega). */
function checkMoment<T extends TemperatureFieldValues>(values: T, coolers: Coolers, ctx: z.RefinementCtx<T>) {
  const moment = occurredAtIssue(values.occurred_at)

  if (moment) ctx.addIssue({ code: 'custom', path: ['occurred_at'], message: moment })

  for (const cooler of carriedCoolers(coolers)) {
    const field = FIELD_BY_COOLER[cooler]
    const raw = values[field]

    if (raw.trim() === '') ctx.addIssue({ code: 'custom', path: [field], message: v.temperatureRequired })
    else if (parseTemperature(raw) === null) ctx.addIssue({ code: 'custom', path: [field], message: v.temperature })
  }
}

/** `occurred_at` (si se indica) y las temperaturas de las neveras que lleva, como número. */
function momentBody(values: TemperatureFieldValues, coolers: Coolers): Record<string, string | number> {
  const body: Record<string, string | number> = {}
  const occurredAt = fromDateTimeLocal(values.occurred_at)

  if (occurredAt) body.occurred_at = occurredAt

  for (const cooler of carriedCoolers(coolers)) {
    const celsius = parseTemperature(values[FIELD_BY_COOLER[cooler]])

    if (celsius !== null) body[FIELD_BY_COOLER[cooler]] = celsius
  }

  return body
}

// --- Fotos --------------------------------------------------------------------------------------------------------

export const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'] as const
export const PHOTO_ACCEPT = PHOTO_TYPES.join(',')
export const MAX_PHOTOS = 20

/** Comprobación previa de una foto (la API la repite con el contenido real). */
export function photoProblem(file: Pick<File, 'type' | 'size'>): string | null {
  if (!(PHOTO_TYPES as readonly string[]).includes(file.type)) return v.photoType
  if (file.size > MAX_FILE_BYTES) return v.photoSize

  return null
}

// --- Salida -------------------------------------------------------------------------------------------------------

export const departSchema = (coolers: Coolers) =>
  z
    .object({ occurred_at: z.string(), room_temp: z.string(), cold_chain_temp: z.string() })
    .superRefine((values, ctx) => checkMoment(values, coolers, ctx))

export type DepartValues = z.infer<ReturnType<typeof departSchema>>

export const EMPTY_DEPART: DepartValues = { occurred_at: '', room_temp: '', cold_chain_temp: '' }

export const DEPART_FIELDS: readonly Path<DepartValues>[] = ['occurred_at', 'room_temp', 'cold_chain_temp']

export function toDepartBody(values: DepartValues, coolers: Coolers): Record<string, string | number> {
  return momentBody(values, coolers)
}

// --- Entrega ------------------------------------------------------------------------------------------------------

export const deliverSchema = (coolers: Coolers) =>
  z
    .object({
      occurred_at: z.string(),
      signer_name: requiredString(255),
      signer_id_document: optionalString(50),
      /** Data URI PNG de `SignaturePad` (`''` si no hay firma). */
      signature: z.string().min(1, v.signatureRequired),
      room_temp: z.string(),
      cold_chain_temp: z.string(),
      photo: z.custom<File | null>(value => value === null || value instanceof File),
    })
    .superRefine((values, ctx) => {
      checkMoment(values, coolers, ctx)
      const problem = values.photo ? photoProblem(values.photo) : null
      if (problem) ctx.addIssue({ code: 'custom', path: ['photo'], message: problem })
    })

export type DeliverValues = z.infer<ReturnType<typeof deliverSchema>>

export const EMPTY_DELIVER: DeliverValues = {
  occurred_at: '',
  signer_name: '',
  signer_id_document: '',
  signature: '',
  room_temp: '',
  cold_chain_temp: '',
  photo: null,
}

export const DELIVER_FIELDS: readonly Path<DeliverValues>[] = [
  'occurred_at',
  'signer_name',
  'signer_id_document',
  'signature',
  'room_temp',
  'cold_chain_temp',
  'photo',
]

/** `POST /deliver` es multipart: la firma va como texto (data URI) y la foto como archivo. */
export function toDeliverFormData(values: DeliverValues, coolers: Coolers): FormData {
  const body = new FormData()

  // `occurred_at` y las temperaturas de las neveras que lleva (en multipart, como texto).
  for (const [key, value] of Object.entries(momentBody(values, coolers))) body.append(key, String(value))

  body.append('signer_name', values.signer_name.trim())
  const idDocument = emptyToNull(values.signer_id_document)
  if (idDocument) body.append('signer_id_document', idDocument)
  body.append('signature', values.signature)
  if (values.photo) body.append('photo', values.photo)

  return body
}

// --- Fallida, cancelación y devolución ----------------------------------------------------------------------------

/** Fallida (`required`) y cancelación (motivo opcional). Máximo 500 caracteres (spec §3.2). */
export const reasonSchema = (required: boolean) =>
  z.object({ reason: required ? requiredString(500) : optionalString(500) })

export type ReasonValues = z.infer<ReturnType<typeof reasonSchema>>

export const REASON_FIELDS: readonly Path<ReasonValues>[] = ['reason']

export function toReasonBody(values: ReasonValues): { reason?: string } {
  const reason = emptyToNull(values.reason)

  return reason ? { reason } : {}
}

export const returnSchema = z.object({ reason: requiredString(500), returned_item_ids: z.array(z.number()) })

export type ReturnValues = z.infer<typeof returnSchema>

export const RETURN_FIELDS: readonly Path<ReturnValues>[] = ['reason', 'returned_item_ids']

export function toReturnBody(values: ReturnValues): { reason: string; returned_item_ids?: number[] } {
  return values.returned_item_ids.length > 0
    ? { reason: values.reason.trim(), returned_item_ids: values.returned_item_ids }
    : { reason: values.reason.trim() }
}

// --- Lectura de temperatura ---------------------------------------------------------------------------------------

export const temperatureSchema = (coolers: Coolers) =>
  z
    .object({
      cooler_type: z.string(),
      temp_celsius: z.string(),
      recorded_at: z.string(),
      notes: optionalString(500),
    })
    .superRefine((values, ctx) => {
      if (!carriedCoolers(coolers).some(cooler => cooler === values.cooler_type))
        ctx.addIssue({ code: 'custom', path: ['cooler_type'], message: v.cooler })

      if (values.temp_celsius.trim() === '')
        ctx.addIssue({ code: 'custom', path: ['temp_celsius'], message: v.temperatureRequired })
      else if (parseTemperature(values.temp_celsius) === null)
        ctx.addIssue({ code: 'custom', path: ['temp_celsius'], message: v.temperature })

      const moment = occurredAtIssue(values.recorded_at)
      if (moment) ctx.addIssue({ code: 'custom', path: ['recorded_at'], message: moment })
    })

export type TemperatureValues = z.infer<ReturnType<typeof temperatureSchema>>

export const TEMPERATURE_FIELDS: readonly Path<TemperatureValues>[] = [
  'cooler_type',
  'temp_celsius',
  'recorded_at',
  'notes',
]

/** Con una sola nevera ya viene elegida. */
export function emptyTemperature(coolers: Coolers): TemperatureValues {
  const carried = carriedCoolers(coolers)

  return { cooler_type: carried.length === 1 ? carried[0] : '', temp_celsius: '', recorded_at: '', notes: '' }
}

/** Se llama con valores ya validados por `temperatureSchema`. */
export function toTemperatureBody(values: TemperatureValues): TemperatureBody {
  const recordedAt = fromDateTimeLocal(values.recorded_at)
  const notes = emptyToNull(values.notes)

  return {
    cooler_type: values.cooler_type === 'cold_chain' ? 'cold_chain' : 'room',
    temp_celsius: parseTemperature(values.temp_celsius) ?? 0,
    ...(recordedAt ? { recorded_at: recordedAt } : {}),
    ...(notes ? { notes } : {}),
  }
}
