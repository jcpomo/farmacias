import type { Path, UseFormSetError } from 'react-hook-form'

import type { ApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

import type { ShipmentFormValues } from './form'

export const SHIPMENT_FIELDS: readonly Path<ShipmentFormValues>[] = [
  'type',
  'pharmacy_id',
  'center_id',
  'driver_id',
  'scheduled_at',
  'num_packages',
  'num_containers',
  'container_serials',
  'other_products',
  'room_cooler_serial',
  'cold_chain_cooler_serial',
  'notes',
]

const ITEM_FIELDS: readonly string[] = ['name', 'national_code', 'quantity', 'batch', 'expiry_date', 'notes']

const ITEM_KEY = /^items\.(\d+)\.([a-z_]+)$/

/**
 * Pinta los 422 del alta o la edición. Los campos del albarán van con `applyFieldErrors`; las claves de línea
 * (`items.N.campo`) cuentan las líneas enviadas, y `itemRows[N]` es su fila en el formulario (las vacías no se envían).
 * Devuelve `true` solo si todos los errores se han pintado en un campo; si no, quien llama avisa con el mensaje general.
 */
export function applyShipmentErrors(
  error: ApiError,
  setError: UseFormSetError<ShipmentFormValues>,
  itemRows: readonly number[]
): boolean {
  const keys = Object.keys(error.fieldErrors)

  if (keys.length === 0) return false

  applyFieldErrors(error, setError, SHIPMENT_FIELDS)
  let allPainted = true

  for (const key of keys) {
    if ((SHIPMENT_FIELDS as readonly string[]).includes(key)) continue

    const match = ITEM_KEY.exec(key)
    const row = match ? itemRows[Number(match[1])] : undefined
    const field = match?.[2]
    const message = error.fieldErrors[key]?.[0]

    if (row === undefined || field === undefined || !ITEM_FIELDS.includes(field) || !message) {
      allPainted = false
      continue
    }

    setError(`items.${row}.${field}` as Path<ShipmentFormValues>, { type: 'server', message })
  }

  return allPainted
}
