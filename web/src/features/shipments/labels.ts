import type { FilterOption } from '@/components/data/FilterSelect'
import type { ChipColor } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { CoolerType, ShipmentStatus, ShipmentType } from '@/lib/api/types'

const t = es.shipments

export const SHIPMENT_STATUSES: readonly ShipmentStatus[] = [
  'draft',
  'pending',
  'in_transit',
  'delivered',
  'failed',
  'cancelled',
  'returned',
]

export const FINAL_STATUSES: readonly ShipmentStatus[] = ['delivered', 'failed', 'cancelled', 'returned']

/** Tipos que se pueden elegir: `domicilio` existe en la base de datos, pero queda fuera del hito 5 (spec §1). */
export const SELECTABLE_TYPES = ['residencia', 'clinica'] as const
export type SelectableShipmentType = (typeof SELECTABLE_TYPES)[number]

export const STATUS_COLORS: Record<ShipmentStatus, ChipColor> = {
  draft: 'default',
  pending: 'warning',
  in_transit: 'info',
  delivered: 'success',
  failed: 'error',
  cancelled: 'default',
  returned: 'error',
}

export const statusLabel = (status: ShipmentStatus): string => t.statuses[status]

export const typeLabel = (type: ShipmentType): string => t.types[type]

export const coolerLabel = (cooler: CoolerType): string => t.coolers[cooler]

export const STATUS_OPTIONS: FilterOption<ShipmentStatus>[] = SHIPMENT_STATUSES.map(value => ({
  value,
  label: statusLabel(value),
}))

export const TYPE_OPTIONS: FilterOption<SelectableShipmentType>[] = SELECTABLE_TYPES.map(value => ({
  value,
  label: typeLabel(value),
}))

export function isFinal(status: ShipmentStatus): boolean {
  return FINAL_STATUSES.includes(status)
}
