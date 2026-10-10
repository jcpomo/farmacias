import { es } from '@/i18n/es'
import { formatDate } from '@/lib/format'

const MINUTE = 60_000
const HOUR = 60 * MINUTE
const DAY = 24 * HOUR
const WEEK = 7 * DAY

// «hace 5 min», «hace 3 h»; los días en largo («hace 1 día»: el corto sería «hace 1 d»).
const short = new Intl.RelativeTimeFormat('es', { numeric: 'always', style: 'short' })
const long = new Intl.RelativeTimeFormat('es', { numeric: 'always', style: 'long' })

/**
 * Hora relativa en español: «ahora» (menos de un minuto o fecha futura), «hace 5 min», «hace 3 h», «hace 2 días»; a
 * partir de una semana, la fecha (`formatDate`). Sin fecha o con una inválida, el guion de `es.common.empty`.
 */
export function formatRelative(iso: string | null | undefined, now: Date = new Date()): string {
  if (!iso) return es.common.empty

  const time = new Date(iso).getTime()

  if (Number.isNaN(time)) return es.common.empty

  const elapsed = now.getTime() - time

  if (elapsed < MINUTE) return es.common.justNow
  if (elapsed < HOUR) return short.format(-Math.floor(elapsed / MINUTE), 'minute')
  if (elapsed < DAY) return short.format(-Math.floor(elapsed / HOUR), 'hour')
  if (elapsed < WEEK) return long.format(-Math.floor(elapsed / DAY), 'day')

  return formatDate(iso)
}
