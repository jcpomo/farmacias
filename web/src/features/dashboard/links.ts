import type { IncidentStatus, ShipmentStatus } from '@/lib/api/types'
import { hrefWithQuery } from '@/lib/api/urlFilters'
import { todayDate, weekRange } from '@/lib/dateTime'
import { parseId } from '@/lib/routeParams'

export type DashboardPeriod = 'today' | 'week'

/** Rango `YYYY-MM-DD` del periodo en Europe/Madrid, el mismo que cuenta la API (spec 6C §2). */
export function periodRange(period: DashboardPeriod, now: Date = new Date()): { from: string; to: string } {
  if (period === 'week') return weekRange(now)

  const today = todayDate(now)

  return { from: today, to: today }
}

/**
 * Enlaces del panel a los listados, solo con filtros que esos listados leen de la URL (sus páginas, con
 * `filtersFromSearchParams`). Las claves son las de `filter[...]` de cada listado: `pharmacy_id` en albaranes e
 * incidencias, `pharmacy` en centros y usuarios.
 */
export function shipmentsHref(options: {
  pharmacyId: number | null
  status?: ShipmentStatus
  range?: { from: string; to: string }
}): string {
  return hrefWithQuery('/albaranes', {
    status: options.status,
    pharmacy_id: options.pharmacyId,
    date_from: options.range?.from,
    date_to: options.range?.to,
  })
}

export function incidentsHref(options: { pharmacyId: number | null; status?: IncidentStatus }): string {
  return hrefWithQuery('/incidencias', { status: options.status, pharmacy_id: options.pharmacyId })
}

export function activeCentersHref(pharmacyId: number | null): string {
  return hrefWithQuery('/centros', { status: 'active', pharmacy: pharmacyId })
}

export function activeUsersHref(pharmacyId: number | null): string {
  return hrefWithQuery('/usuarios', { active: 'true', pharmacy: pharmacyId })
}

/**
 * Farmacia del panel desde `?farmacia=`: solo una de la sesión (las visibles) y solo si hay más de una (con una sola no
 * hay selector y el filtro no cambiaría nada). Cualquier otro valor (`abc`, otra farmacia, repetido) → `null` (todas).
 */
export function pharmacyFromQuery(
  raw: string | string[] | undefined,
  pharmacies: readonly { id: number }[]
): number | null {
  const id = typeof raw === 'string' ? parseId(raw) : null

  return pharmacies.length > 1 && pharmacies.some(pharmacy => pharmacy.id === id) ? id : null
}
