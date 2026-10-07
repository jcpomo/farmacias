import { es } from '@/i18n/es'

import { billingBanner } from './banner'

const base = { trial_ends_at: null, purge_scheduled_at: null, limits: { pharmacies: 1, centers: 0, users: 1 } }
const now = new Date('2026-10-10T09:00:00Z')

describe('billingBanner', () => {
  it('cuenta los días de prueba restantes', () => {
    expect(billingBanner({ ...base, status: 'trialing', trial_ends_at: '2026-10-19T18:00:00Z' }, now)).toEqual({
      severity: 'info',
      message: es.banner.trialDays(9),
      action: 'activate',
    })
  })

  it('el último día dice "termina hoy" y avisa en naranja los últimos 3 días', () => {
    expect(billingBanner({ ...base, status: 'trialing', trial_ends_at: '2026-10-10T20:00:00Z' }, now)?.message).toBe(
      es.banner.trialToday
    )
    expect(billingBanner({ ...base, status: 'trialing', trial_ends_at: '2026-10-12T20:00:00Z' }, now)?.severity).toBe(
      'warning'
    )
  })

  it('avisa del impago y no muestra nada en activa, cortesía o sin sesión de cliente', () => {
    expect(billingBanner({ ...base, status: 'past_due' }, now)).toEqual({
      severity: 'error',
      message: es.banner.pastDue,
      action: 'payment',
    })
    expect(billingBanner({ ...base, status: 'active' }, now)).toBeNull()
    expect(billingBanner({ ...base, status: 'complimentary' }, now)).toBeNull()
    expect(billingBanner(null, now)).toBeNull()
  })
})
