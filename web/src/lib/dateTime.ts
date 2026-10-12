const pad = (value: number) => String(value).padStart(2, '0')

const LOCAL_PATTERN = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/

/**
 * ISO de la API → valor de `<input type="datetime-local">` (`YYYY-MM-DDTHH:mm`) en la hora local del navegador.
 * `''` si no hay fecha o no es válida. Los segundos se pierden: quien reenvía el valor sin tocarlo debe reenviar el
 * ISO original (ver `toShipmentPayload`).
 */
export function toDateTimeLocal(iso: string | null | undefined): string {
  if (!iso) return ''

  const date = new Date(iso)

  if (Number.isNaN(date.getTime())) return ''

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/** Valor de `datetime-local` (hora local del navegador) → ISO en UTC para la API; `null` si está vacío o no es válido. */
export function fromDateTimeLocal(value: string): string | null {
  const match = LOCAL_PATTERN.exec(value.trim())

  if (!match) return null

  const [, year, month, day, hour, minute, second] = match
  const date = new Date(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute), Number(second ?? 0))

  // `new Date` corrige los desbordes (31 de febrero → 3 de marzo): se rechazan.
  if (date.getMonth() !== Number(month) - 1 || date.getDate() !== Number(day)) return null

  return date.toISOString()
}

const madridDate = new Intl.DateTimeFormat('en-CA', {
  timeZone: 'Europe/Madrid',
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
})

/** Fecha de hoy (`YYYY-MM-DD`) en Europe/Madrid, la zona de los usuarios y la `display_timezone` de la API. */
export function todayDate(now: Date = new Date()): string {
  return madridDate.format(now)
}
