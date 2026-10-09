import { z } from 'zod'

import { es } from '@/i18n/es'
import type { Shipment, ShipmentItemPayload, ShipmentPayload } from '@/lib/api/types'
import { fromDateTimeLocal, toDateTimeLocal } from '@/lib/dateTime'
import { emptyToNull, optionalString } from '@/lib/forms/fields'

import { SELECTABLE_TYPES } from '../labels'

const v = es.shipments.validation

export const MAX_ITEMS = 200

/** Longitudes de texto. Las que el contrato no fija son supuestos del plan: la API vuelve a validar. */
export const LIMITS = {
  serials: 255,
  otherProducts: 500,
  coolerSerial: 100,
  notes: 2000,
  itemName: 255,
  nationalCode: 20,
  batch: 100,
  itemNotes: 500,
} as const

/** Contador entero de 0 a 999 escrito en un campo de texto; vacío vale 0. */
const counter = z
  .string()
  .trim()
  .regex(/^\d{0,3}$/, es.validation.between(0, 999))

const itemSchema = z.object({
  /** Id de la línea guardada (`null` si es nueva). No se llama `id`: `useFieldArray` usa esa clave para sus filas. */
  item_id: z.number().nullable(),
  name: z.string(),
  national_code: optionalString(LIMITS.nationalCode),
  quantity: z.string(),
  batch: optionalString(LIMITS.batch),
  /** `YYYY-MM-DD` de `<input type="date">`, o vacío. */
  expiry_date: z.string(),
  requires_cold_chain: z.boolean(),
  notes: optionalString(LIMITS.itemNotes),
})

export type ShipmentItemValues = z.infer<typeof itemSchema>

export function emptyItem(): ShipmentItemValues {
  return {
    item_id: null,
    name: '',
    national_code: '',
    quantity: '1',
    batch: '',
    expiry_date: '',
    requires_cold_chain: false,
    notes: '',
  }
}

/** Fila sin rellenar (la cantidad 1 que trae por defecto no cuenta): no se valida ni se envía (spec §4). */
export function isEmptyItem(item: ShipmentItemValues): boolean {
  return (
    item.name.trim() === '' &&
    item.national_code.trim() === '' &&
    item.batch.trim() === '' &&
    item.expiry_date === '' &&
    item.notes.trim() === '' &&
    !item.requires_cold_chain &&
    ['', '1'].includes(item.quantity.trim())
  )
}

export const shipmentFormSchema = z
  .object({
    type: z.enum(SELECTABLE_TYPES),
    pharmacy_id: z.string().min(1, es.validation.required),
    center_id: z.string().min(1, es.validation.required),
    /** `''` = sin conductor. Obligatorio para publicar y en pendiente: lo comprueba `ShipmentForm` al enviar. */
    driver_id: z.string(),
    /** Valor de `<input type="datetime-local">` en la hora local del navegador, o vacío. */
    scheduled_at: z.string().refine(value => value === '' || fromDateTimeLocal(value) !== null, v.dateTime),
    num_packages: counter,
    num_containers: counter,
    container_serials: optionalString(LIMITS.serials),
    has_food_box: z.boolean(),
    has_diapers: z.boolean(),
    other_products: optionalString(LIMITS.otherProducts),
    documentation_included: z.boolean(),
    has_room_cooler: z.boolean(),
    room_cooler_serial: z.string(),
    has_cold_chain_cooler: z.boolean(),
    cold_chain_cooler_serial: z.string(),
    notes: optionalString(LIMITS.notes),
    items: z.array(itemSchema),
  })
  .superRefine((values, ctx) => {
    // El número de serie de una nevera desmarcada está oculto: no se valida y viaja como null.
    const serials = [
      [values.has_room_cooler, values.room_cooler_serial, 'room_cooler_serial'],
      [values.has_cold_chain_cooler, values.cold_chain_cooler_serial, 'cold_chain_cooler_serial'],
    ] as const

    for (const [carried, serial, path] of serials) {
      if (carried && serial.trim().length > LIMITS.coolerSerial)
        ctx.addIssue({ code: 'custom', path: [path], message: es.validation.max(LIMITS.coolerSerial) })
    }

    let filled = 0

    values.items.forEach((item, index) => {
      if (isEmptyItem(item)) return

      filled += 1
      const name = item.name.trim()

      if (name === '') ctx.addIssue({ code: 'custom', path: ['items', index, 'name'], message: es.validation.required })
      else if (name.length > LIMITS.itemName)
        ctx.addIssue({ code: 'custom', path: ['items', index, 'name'], message: es.validation.max(LIMITS.itemName) })

      const quantity = item.quantity.trim()
      if (!/^\d{1,5}$/.test(quantity) || Number(quantity) < 1)
        ctx.addIssue({ code: 'custom', path: ['items', index, 'quantity'], message: v.quantity })
    })

    if (filled > MAX_ITEMS) ctx.addIssue({ code: 'custom', path: ['items'], message: v.maxItems })
  })

export type ShipmentFormValues = z.infer<typeof shipmentFormSchema>

export function emptyShipmentForm(pharmacyId: number | null): ShipmentFormValues {
  return {
    type: 'residencia',
    pharmacy_id: pharmacyId === null ? '' : String(pharmacyId),
    center_id: '',
    driver_id: '',
    scheduled_at: '',
    num_packages: '0',
    num_containers: '0',
    container_serials: '',
    has_food_box: false,
    has_diapers: false,
    other_products: '',
    documentation_included: false,
    has_room_cooler: false,
    room_cooler_serial: '',
    has_cold_chain_cooler: false,
    cold_chain_cooler_serial: '',
    notes: '',
    items: [emptyItem()],
  }
}

export function shipmentToForm(shipment: Shipment): ShipmentFormValues {
  return {
    type: shipment.type === 'clinica' ? 'clinica' : 'residencia',
    pharmacy_id: String(shipment.pharmacy.id),
    center_id: shipment.center ? String(shipment.center.id) : '',
    driver_id: shipment.driver ? String(shipment.driver.id) : '',
    scheduled_at: toDateTimeLocal(shipment.scheduled_at),
    num_packages: String(shipment.num_packages),
    num_containers: String(shipment.num_containers),
    container_serials: shipment.container_serials ?? '',
    has_food_box: shipment.has_food_box,
    has_diapers: shipment.has_diapers,
    other_products: shipment.other_products ?? '',
    documentation_included: shipment.documentation_included,
    has_room_cooler: shipment.has_room_cooler,
    room_cooler_serial: shipment.room_cooler_serial ?? '',
    has_cold_chain_cooler: shipment.has_cold_chain_cooler,
    cold_chain_cooler_serial: shipment.cold_chain_cooler_serial ?? '',
    notes: shipment.notes ?? '',
    items: shipment.items.map(item => ({
      item_id: item.id,
      name: item.name,
      national_code: item.national_code ?? '',
      quantity: String(item.quantity),
      batch: item.batch ?? '',
      expiry_date: item.expiry_date ?? '',
      requires_cold_chain: item.requires_cold_chain,
      notes: item.notes ?? '',
    })),
  }
}

const count = (value: string) => (value.trim() === '' ? 0 : Number(value.trim()))

/**
 * Sin tocar el campo se reenvía el ISO guardado: `datetime-local` pierde los segundos y el navegador puede estar en
 * otra zona horaria; así una edición que no cambia la fecha no la mueve.
 */
function scheduledAt(value: string, original: string | null): string | null {
  if (value === '') return null
  if (original !== null && value === toDateTimeLocal(original)) return original

  return fromDateTimeLocal(value)
}

export function toShipmentPayload(
  values: ShipmentFormValues,
  { publish, original = null }: { publish: boolean; original?: Shipment | null }
): { payload: ShipmentPayload; itemRows: number[] } {
  const items: ShipmentItemPayload[] = []
  const itemRows: number[] = []

  values.items.forEach((item, index) => {
    if (isEmptyItem(item)) return

    itemRows.push(index)
    items.push({
      ...(item.item_id !== null ? { id: item.item_id } : {}),
      name: item.name.trim(),
      national_code: emptyToNull(item.national_code),
      quantity: Number(item.quantity.trim()),
      batch: emptyToNull(item.batch),
      expiry_date: item.expiry_date === '' ? null : item.expiry_date,
      requires_cold_chain: item.requires_cold_chain,
      notes: emptyToNull(item.notes),
    })
  })

  return {
    payload: {
      type: values.type,
      pharmacy_id: Number(values.pharmacy_id),
      center_id: Number(values.center_id),
      driver_id: values.driver_id === '' ? null : Number(values.driver_id),
      scheduled_at: scheduledAt(values.scheduled_at, original?.scheduled_at ?? null),
      num_packages: count(values.num_packages),
      num_containers: count(values.num_containers),
      container_serials: emptyToNull(values.container_serials),
      has_food_box: values.has_food_box,
      has_diapers: values.has_diapers,
      other_products: emptyToNull(values.other_products),
      documentation_included: values.documentation_included,
      has_room_cooler: values.has_room_cooler,
      room_cooler_serial: values.has_room_cooler ? emptyToNull(values.room_cooler_serial) : null,
      has_cold_chain_cooler: values.has_cold_chain_cooler,
      cold_chain_cooler_serial: values.has_cold_chain_cooler ? emptyToNull(values.cold_chain_cooler_serial) : null,
      notes: emptyToNull(values.notes),
      items,
      publish,
    },
    itemRows,
  }
}
