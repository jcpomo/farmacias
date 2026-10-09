import type { ShipmentStatus, ShipmentStatusChange } from '@/lib/api/types'
import { makeShipment } from '@/test/fixtures'

import { timelineOf } from './timeline'

const change = (id: number, from: ShipmentStatus | null, to: ShipmentStatus, at: string): ShipmentStatusChange => ({
  id,
  from_status: from,
  to_status: to,
  reason: null,
  changed_at: at,
  changed_by: null,
})

const CREATED = change(1, null, 'draft', '2026-10-09T09:00:00+00:00')
const PUBLISHED = change(2, 'draft', 'pending', '2026-10-09T10:00:00+00:00')

describe('línea de tiempo del albarán', () => {
  it('un borrador solo ha cumplido «Creado»', () => {
    expect(timelineOf(makeShipment())).toEqual([
      { key: 'created', at: '2026-10-09T09:00:00+00:00', tone: 'normal' },
      { key: 'published', at: null, tone: 'normal' },
      { key: 'inTransit', at: null, tone: 'normal' },
      { key: 'delivered', at: null, tone: 'normal' },
    ])
  })

  it('un entregado tiene todos los hitos con su hora', () => {
    const steps = timelineOf(
      makeShipment({
        status: 'delivered',
        departed_at: '2026-10-10T08:00:00+00:00',
        arrived_at: '2026-10-10T09:00:00+00:00',
        completed_at: '2026-10-10T09:00:00+00:00',
        status_history: [CREATED, PUBLISHED],
      })
    )

    expect(steps.map(step => [step.key, step.at])).toEqual([
      ['created', '2026-10-09T09:00:00+00:00'],
      ['published', '2026-10-09T10:00:00+00:00'],
      ['inTransit', '2026-10-10T08:00:00+00:00'],
      ['delivered', '2026-10-10T09:00:00+00:00'],
    ])
  })

  it('una fallida o una devolución acaban en su estado, en rojo', () => {
    const failed = timelineOf(
      makeShipment({
        status: 'failed',
        departed_at: '2026-10-10T08:00:00+00:00',
        completed_at: '2026-10-10T09:30:00+00:00',
        status_history: [CREATED, PUBLISHED],
      })
    )

    expect(failed.at(-1)).toEqual({ key: 'failed', at: '2026-10-10T09:30:00+00:00', tone: 'error' })
    expect(timelineOf(makeShipment({ status: 'returned', completed_at: 'x' })).at(-1)?.key).toBe('returned')
  })

  it('un borrador cancelado salta de «Creado» a «Cancelado»; uno publicado conserva «Publicado»', () => {
    const fromDraft = timelineOf(makeShipment({ status: 'cancelled', completed_at: '2026-10-09T11:00:00+00:00' }))
    expect(fromDraft.map(step => step.key)).toEqual(['created', 'cancelled'])

    const fromPending = timelineOf(
      makeShipment({
        status: 'cancelled',
        completed_at: '2026-10-09T11:00:00+00:00',
        status_history: [CREATED, PUBLISHED],
      })
    )
    expect(fromPending.map(step => step.key)).toEqual(['created', 'published', 'cancelled'])
    expect(fromPending.at(-1)?.tone).toBe('error')
  })
})
