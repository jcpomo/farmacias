import { es } from '@/i18n/es'

const TIME_ZONE = 'Europe/Madrid'

const dateTimeFormatter = new Intl.DateTimeFormat('es-ES', {
  timeZone: TIME_ZONE,
  day: '2-digit',
  month: '2-digit',
  year: 'numeric',
  hour: '2-digit',
  minute: '2-digit',
})

const dateFormatter = new Intl.DateTimeFormat('es-ES', {
  timeZone: TIME_ZONE,
  day: '2-digit',
  month: '2-digit',
  year: 'numeric',
})

const timeFormatter = new Intl.DateTimeFormat('es-ES', { timeZone: TIME_ZONE, hour: '2-digit', minute: '2-digit' })

/** Solo la hora (`HH:mm`, Madrid): listas del día, como «Albaranes de hoy» del panel. */
export function formatTime(iso: string | null | undefined): string {
  return iso ? timeFormatter.format(new Date(iso)) : es.common.empty
}

export function formatDateTime(iso: string | null | undefined): string {
  return iso ? dateTimeFormatter.format(new Date(iso)) : es.common.empty
}

export function formatDate(iso: string | null | undefined): string {
  return iso ? dateFormatter.format(new Date(iso)) : es.common.empty
}

const moneyFormatters = new Map<string, Intl.NumberFormat>()

export function formatMoney(cents: number, currency: string): string {
  const key = currency.toUpperCase()
  let formatter = moneyFormatters.get(key)

  if (!formatter) {
    formatter = new Intl.NumberFormat('es-ES', { style: 'currency', currency: key })
    moneyFormatters.set(key, formatter)
  }

  return formatter.format(cents / 100)
}

const bytesFormatter = new Intl.NumberFormat('es-ES', { maximumFractionDigits: 1 })

export function formatBytes(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${bytesFormatter.format(bytes / 1024)} KB`

  return `${bytesFormatter.format(bytes / (1024 * 1024))} MB`
}

export function fullName(user: { name: string; last_name: string | null }): string {
  return [user.name, user.last_name].filter(Boolean).join(' ')
}
