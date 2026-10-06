import type { GridSortModel } from '@mui/x-data-grid'

/**
 * Convierte la ordenación del DataGrid al parámetro `sort` de la API (`campo` o `-campo`). Solo se usa la primera columna.
 */
export function toSortParam(model: GridSortModel): string | undefined {
  const [first] = model

  if (!first?.sort) return undefined

  return first.sort === 'desc' ? `-${first.field}` : first.field
}

export const DEFAULT_SORT_MODEL: GridSortModel = [{ field: 'created_at', sort: 'desc' }]
