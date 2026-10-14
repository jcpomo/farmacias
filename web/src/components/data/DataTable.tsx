'use client'

import { Box, Card, Stack, TextField } from '@mui/material'
import { DataGrid, type GridColDef, type GridValidRowModel } from '@mui/x-data-grid'
import type { ReactNode } from 'react'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import type { ListFilters } from '@/lib/api/list'
import type { Paginated } from '@/lib/api/types'

import { PAGE_SIZE_OPTIONS, type ServerList } from './useServerList'

export type ListQueryResult<R> = {
  data: Paginated<R> | undefined
  isFetching: boolean
  error: unknown
  refetch: () => unknown
}

type Props<R extends GridValidRowModel, F extends ListFilters> = {
  /** Nombre accesible de la tabla. */
  label: string
  list: ServerList<F>
  query: ListQueryResult<R>
  columns: GridColDef<R>[]
  searchable?: boolean
  /** Filtros (normalmente `FilterSelect`) que se pintan junto al buscador. */
  toolbar?: ReactNode
  onRowClick?: (row: R) => void
  /** Columnas que se declaran (p. ej. para conservar la ordenación por defecto) pero no se pintan. */
  hiddenFields?: string[]
  /** Filas con la altura de su contenido (detalle desplegable en la fila, como la auditoría). */
  autoRowHeight?: boolean
}

export function DataTable<R extends GridValidRowModel, F extends ListFilters>({
  label,
  list,
  query,
  columns,
  searchable = true,
  toolbar,
  onRowClick,
  hiddenFields,
  autoRowHeight = false,
}: Props<R, F>) {
  const { data, isFetching, error, refetch } = query

  return (
    <Card sx={{ p: 2 }}>
      {(searchable || toolbar) && (
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} mb={2} flexWrap="wrap" useFlexGap>
          {searchable && (
            <TextField
              type="search"
              label={es.common.search}
              value={list.search}
              onChange={event => list.setSearch(event.target.value)}
              sx={{ maxWidth: 360 }}
            />
          )}
          {toolbar}
        </Stack>
      )}
      {error ? (
        <Box mb={2}>
          <LoadError error={error} onRetry={refetch} />
        </Box>
      ) : null}
      <DataGrid<R>
        aria-label={label}
        autoHeight
        rows={data?.data ?? []}
        columns={columns}
        loading={isFetching}
        rowCount={data?.meta.total ?? 0}
        paginationMode="server"
        paginationModel={list.pagination}
        onPaginationModelChange={list.setPagination}
        sortingMode="server"
        sortingOrder={['asc', 'desc']}
        sortModel={list.sortModel}
        onSortModelChange={list.setSortModel}
        pageSizeOptions={PAGE_SIZE_OPTIONS}
        disableColumnFilter
        columnVisibilityModel={hiddenFields && Object.fromEntries(hiddenFields.map(field => [field, false]))}
        disableRowSelectionOnClick
        getRowHeight={autoRowHeight ? () => 'auto' : undefined}
        onRowClick={onRowClick ? ({ row }) => onRowClick(row) : undefined}
        sx={{ border: 0, '& .MuiDataGrid-row': { cursor: onRowClick ? 'pointer' : 'default' } }}
      />
    </Card>
  )
}
