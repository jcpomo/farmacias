export type ListFilters = Record<string, string>
export type NoFilters = Record<string, never>

/**
 * Parámetros de un listado de la API. `page` empieza en 1, `search` llega ya con debounce y recortado,
 * `sort` es `campo` o `-campo` y las claves de `filters` son los nombres de filtro de la API (`filter[clave]`).
 */
export type ListParams<F extends ListFilters = NoFilters> = {
  page: number
  perPage: number
  search: string
  sort: string | undefined
  filters: F
}

export type ListQuery = Record<string, string | number | undefined>

export function toListQuery<F extends ListFilters>(params: ListParams<F>): ListQuery {
  const query: ListQuery = {
    page: params.page,
    per_page: params.perPage,
    search: params.search || undefined,
    sort: params.sort,
  }

  for (const [key, value] of Object.entries(params.filters)) {
    query[`filter[${key}]`] = value === '' ? undefined : value
  }

  return query
}
