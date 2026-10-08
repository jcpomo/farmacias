'use client'

import type { GridPaginationModel, GridSortModel } from '@mui/x-data-grid'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'

import type { ListFilters, ListParams, NoFilters } from '@/lib/api/list'
import { DEFAULT_SORT_MODEL, toSortParam } from '@/lib/api/sort'

export const SEARCH_DEBOUNCE_MS = 300
export const PAGE_SIZE_OPTIONS = [10, 25, 50, 100]

export type ServerListOptions<F extends ListFilters> = {
  filters?: F
  sort?: GridSortModel
  pageSize?: number
  debounceMs?: number
}

export type ServerList<F extends ListFilters = NoFilters> = {
  params: ListParams<F>
  search: string
  setSearch: (value: string) => void
  filters: F
  setFilter: <K extends keyof F>(key: K, value: F[K]) => void
  pagination: GridPaginationModel
  setPagination: (model: GridPaginationModel) => void
  sortModel: GridSortModel
  setSortModel: (model: GridSortModel) => void
}

const firstPage = (model: GridPaginationModel): GridPaginationModel =>
  model.page === 0 ? model : { ...model, page: 0 }

/**
 * Estado de un listado con paginación y ordenación en servidor. La búsqueda se aplica tras un debounce real
 * (no `useDeferredValue`) y, como los filtros y la ordenación, vuelve a la primera página.
 */
export function useServerList<F extends ListFilters = NoFilters>(options: ServerListOptions<F> = {}): ServerList<F> {
  const debounceMs = options.debounceMs ?? SEARCH_DEBOUNCE_MS
  const [pagination, setPagination] = useState<GridPaginationModel>({ page: 0, pageSize: options.pageSize ?? 25 })
  const [search, setSearchInput] = useState('')
  const [appliedSearch, setAppliedSearch] = useState('')
  const [filters, setFilters] = useState<F>(() => options.filters ?? ({} as F))
  const [sortModel, setSortState] = useState<GridSortModel>(options.sort ?? DEFAULT_SORT_MODEL)
  const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)

  useEffect(() => {
    const pending = timer

    return () => clearTimeout(pending.current)
  }, [])

  const setSearch = useCallback(
    (value: string) => {
      setSearchInput(value)
      clearTimeout(timer.current)
      timer.current = setTimeout(() => {
        setAppliedSearch(value.trim())
        setPagination(firstPage)
      }, debounceMs)
    },
    [debounceMs]
  )

  const setFilter = useCallback(<K extends keyof F>(key: K, value: F[K]) => {
    setFilters(current => ({ ...current, [key]: value }))
    setPagination(firstPage)
  }, [])

  const setSortModel = useCallback((model: GridSortModel) => {
    setSortState(model)
    setPagination(firstPage)
  }, [])

  const params = useMemo<ListParams<F>>(
    () => ({
      page: pagination.page + 1,
      perPage: pagination.pageSize,
      search: appliedSearch,
      sort: toSortParam(sortModel),
      filters,
    }),
    [pagination, appliedSearch, sortModel, filters]
  )

  return { params, search, setSearch, filters, setFilter, pagination, setPagination, sortModel, setSortModel }
}
