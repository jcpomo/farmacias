'use client'

import { Alert, Button, Card, MenuItem, Stack, TextField, Typography } from '@mui/material'
import { DataGrid, type GridColDef, type GridPaginationModel, type GridSortModel } from '@mui/x-data-grid'
import { useDeferredValue, useMemo, useState } from 'react'

import { StatusChip, type ChipColor } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { DEFAULT_SORT_MODEL, toSortParam } from '@/lib/api/sort'
import type { DemoRequest, DemoRequestStatus } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { useDemoRequests } from './api'
import { DemoRequestDrawer } from './DemoRequestDrawer'

const t = es.platform.demoRequests

const STATUS_COLOR: Record<DemoRequestStatus, ChipColor> = {
  new: 'info',
  contacted: 'warning',
  converted: 'success',
  discarded: 'default',
}

function buildColumns(onView: (demo: DemoRequest) => void): GridColDef<DemoRequest>[] {
  return [
    {
      field: 'created_at',
      headerName: es.common.createdAt,
      width: 160,
      valueFormatter: (value: string) => formatDateTime(value),
    },
    { field: 'pharmacy_name', headerName: t.pharmacyName, flex: 1, minWidth: 160 },
    { field: 'contact_name', headerName: t.contactName, flex: 1, minWidth: 140, sortable: false },
    { field: 'email', headerName: t.email, flex: 1, minWidth: 180, sortable: false },
    { field: 'phone', headerName: t.phone, width: 130, sortable: false },
    { field: 'province', headerName: t.province, width: 130, sortable: false },
    {
      field: 'status',
      headerName: es.common.status,
      width: 130,
      renderCell: ({ row }) => <StatusChip label={t.status[row.status]} color={STATUS_COLOR[row.status]} />,
    },
    {
      field: 'actions',
      headerName: es.common.actions,
      width: 100,
      sortable: false,
      disableColumnMenu: true,
      renderCell: ({ row }) => (
        <Button
          size="small"
          aria-label={t.viewAria(row.pharmacy_name)}
          onClick={e => {
            e.stopPropagation()
            onView(row)
          }}
        >
          {t.view}
        </Button>
      ),
    },
  ]
}

export function DemoRequestsTable() {
  const [pagination, setPagination] = useState<GridPaginationModel>({ page: 0, pageSize: 25 })
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState<DemoRequestStatus | ''>('')
  const [selected, setSelected] = useState<DemoRequest | null>(null)
  const [sortModel, setSortModel] = useState<GridSortModel>(DEFAULT_SORT_MODEL)
  const columns = useMemo(() => buildColumns(setSelected), [])
  const deferredSearch = useDeferredValue(search)
  const { data, isFetching, error, refetch } = useDemoRequests({
    page: pagination.page + 1,
    perPage: pagination.pageSize,
    search: deferredSearch,
    status,
    sort: toSortParam(sortModel),
  })

  return (
    <Stack spacing={2}>
      <Typography variant="h1">{t.title}</Typography>
      <Card sx={{ p: 2 }}>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} mb={2}>
          <TextField
            label={es.common.search}
            value={search}
            onChange={e => {
              setSearch(e.target.value)
              setPagination(p => ({ ...p, page: 0 }))
            }}
            sx={{ maxWidth: 360 }}
          />
          <TextField
            select
            label={es.common.status}
            value={status}
            onChange={e => {
              setStatus(e.target.value as DemoRequestStatus | '')
              setPagination(p => ({ ...p, page: 0 }))
            }}
            sx={{ maxWidth: 200 }}
          >
            <MenuItem value="">{es.common.all}</MenuItem>
            {(Object.keys(t.status) as DemoRequestStatus[]).map(key => (
              <MenuItem key={key} value={key}>
                {t.status[key]}
              </MenuItem>
            ))}
          </TextField>
        </Stack>
        {error && (
          <Alert
            severity="error"
            sx={{ mb: 2 }}
            action={
              <Button color="inherit" size="small" onClick={() => void refetch()}>
                {es.common.retry}
              </Button>
            }
          >
            {toApiError(error).message}
          </Alert>
        )}
        <DataGrid
          autoHeight
          rows={data?.data ?? []}
          columns={columns}
          loading={isFetching}
          rowCount={data?.meta.total ?? 0}
          paginationMode="server"
          paginationModel={pagination}
          onPaginationModelChange={setPagination}
          sortingMode="server"
          sortModel={sortModel}
          onSortModelChange={model => {
            setSortModel(model)
            setPagination(p => ({ ...p, page: 0 }))
          }}
          pageSizeOptions={[10, 25, 50, 100]}
          disableColumnFilter
          disableRowSelectionOnClick
          onRowClick={({ row }) => setSelected(row)}
          sx={{ border: 0, '& .MuiDataGrid-row': { cursor: 'pointer' } }}
        />
      </Card>
      {selected && <DemoRequestDrawer key={selected.id} demo={selected} onClose={() => setSelected(null)} />}
    </Stack>
  )
}
