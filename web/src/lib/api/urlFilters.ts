import type { ListFilters } from './list'

/** `searchParams` de una página de Next (ya resuelto). */
export type PageSearchParams = Record<string, string | string[] | undefined>

/** `'date'`: `YYYY-MM-DD` que existe; una lista: solo esos valores. */
export type UrlFilterRule = 'date' | readonly string[]

const DATE_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/

function isDate(value: string): boolean {
  const match = DATE_PATTERN.exec(value)

  if (!match) return false

  const [, year, month, day] = match
  const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)))

  // `Date.UTC` corrige los desbordes (31 de febrero → 3 de marzo): se rechazan.
  return date.getUTCMonth() === Number(month) - 1 && date.getUTCDate() === Number(day)
}

/**
 * Filtros iniciales de un listado desde la URL (`/albaranes?status=pending&date_from=…`; las claves son las de
 * `filter[...]` de la API). Solo se leen las claves con regla y solo valores válidos: lo demás se ignora (un valor fuera
 * de las opciones de un `FilterSelect` haría avisar a MUI y pediría a la API algo que rechaza). Con `range`, un «desde»
 * posterior al «hasta» suelta el «hasta», como al elegirlo en la tabla.
 */
export function filtersFromSearchParams<F extends ListFilters>(
  searchParams: PageSearchParams,
  rules: { readonly [K in keyof F]?: UrlFilterRule },
  range?: readonly [keyof F & string, keyof F & string]
): Partial<F> {
  const filters: Record<string, string> = {}

  for (const [key, rule] of Object.entries(rules) as [string, UrlFilterRule][]) {
    const raw = searchParams[key]

    if (typeof raw !== 'string' || raw === '') continue

    const valid = rule === 'date' ? isDate(raw) : rule.includes(raw)

    if (valid) filters[key] = raw
  }

  if (range) {
    const [fromKey, toKey] = range
    const from = filters[fromKey]
    const to = filters[toKey]

    if (from !== undefined && to !== undefined && from > to) delete filters[toKey]
  }

  return filters as Partial<F>
}

/** `path?clave=valor&…` sin las claves vacías (`null`, `undefined` o `''`). */
export function hrefWithQuery(path: string, query: Record<string, string | number | null | undefined>): string {
  const params = new URLSearchParams()

  for (const [key, value] of Object.entries(query)) {
    if (value !== null && value !== undefined && value !== '') params.set(key, String(value))
  }

  const search = params.toString()

  return search ? `${path}?${search}` : path
}
