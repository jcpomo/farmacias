import { es } from '@/i18n/es'
import type { SessionBilling } from '@/lib/api/types'

const DAY_MS = 24 * 60 * 60 * 1000
const madridDay = new Intl.DateTimeFormat('en-CA', {
  timeZone: 'Europe/Madrid',
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
})

/** Días naturales (horario de Madrid) entre hoy y la fecha dada. */
function daysUntil(iso: string, now: Date): number {
  const today = Date.parse(madridDay.format(now))
  const target = Date.parse(madridDay.format(new Date(iso)))

  return Math.round((target - today) / DAY_MS)
}

export type Banner = { severity: 'info' | 'warning' | 'error'; message: string; action: 'activate' | 'payment' }

export function billingBanner(billing: SessionBilling | null, now: Date): Banner | null {
  if (!billing) return null

  if (billing.status === 'past_due') return { severity: 'error', message: es.banner.pastDue, action: 'payment' }

  if (billing.status === 'trialing' && billing.trial_ends_at) {
    const days = Math.max(0, daysUntil(billing.trial_ends_at, now))

    return {
      severity: days <= 3 ? 'warning' : 'info',
      message: days === 0 ? es.banner.trialToday : es.banner.trialDays(days),
      action: 'activate',
    }
  }

  return null
}
