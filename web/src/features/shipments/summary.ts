import type { Shipment } from '@/lib/api/types'

/** Motivo de una fallida, devolución o cancelación: el del último cambio a ese estado. Una entrega no lleva motivo. */
export function closingReason(shipment: Pick<Shipment, 'status' | 'status_history'>): string | null {
  if (!['failed', 'returned', 'cancelled'].includes(shipment.status)) return null

  return shipment.status_history.findLast(change => change.to_status === shipment.status)?.reason ?? null
}
