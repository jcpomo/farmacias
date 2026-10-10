import type { Shipment, ShipmentStatus } from '@/lib/api/types'

export type TimelineKey = 'created' | 'published' | 'inTransit' | 'delivered' | 'failed' | 'returned' | 'cancelled'

export type TimelineStep = { key: TimelineKey; at: string | null; tone: 'normal' | 'error' }

type TimelineSource = Pick<
  Shipment,
  'status' | 'created_at' | 'departed_at' | 'arrived_at' | 'completed_at' | 'status_history'
>

/**
 * Hitos del albarán: Creado → Publicado → En ruta → Entregado, o el final que corresponda (Fallido, Devuelto en
 * rojo). Un cancelado salta a «Cancelado» desde el último hito cumplido. `at` es `null` si aún no se ha cumplido.
 */
export function timelineOf(shipment: TimelineSource): TimelineStep[] {
  const reached = (status: ShipmentStatus) =>
    shipment.status_history.find(change => change.to_status === status)?.changed_at ?? null

  const steps: TimelineStep[] = [{ key: 'created', at: reached('draft') ?? shipment.created_at, tone: 'normal' }]
  const published = reached('pending')

  if (shipment.status === 'cancelled') {
    if (published) steps.push({ key: 'published', at: published, tone: 'normal' })
    steps.push({ key: 'cancelled', at: shipment.completed_at ?? reached('cancelled'), tone: 'error' })

    return steps
  }

  steps.push({ key: 'published', at: published, tone: 'normal' })
  steps.push({ key: 'inTransit', at: shipment.departed_at ?? reached('in_transit'), tone: 'normal' })

  if (shipment.status === 'failed' || shipment.status === 'returned') {
    steps.push({ key: shipment.status, at: shipment.completed_at ?? reached(shipment.status), tone: 'error' })
  } else {
    steps.push({ key: 'delivered', at: shipment.arrived_at ?? reached('delivered'), tone: 'normal' })
  }

  return steps
}
