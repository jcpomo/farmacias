'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Alert, Button, Card, Link as MuiLink, MenuItem, Stack, TextField, Typography } from '@mui/material'
import { DataGrid, type GridColDef, type GridPaginationModel, type GridSortModel } from '@mui/x-data-grid'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useDeferredValue, useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { BillingStatus, Tenant, TenantStatus } from '@/lib/api/types'
import { toApiError } from '@/lib/api/errors'
import { DEFAULT_SORT_MODEL, toSortParam } from '@/lib/api/sort'
import { formatDate } from '@/lib/format'

import { useTenants } from './api'
import { BILLING_STATUS_COLOR, TENANT_STATUS_COLOR } from './status'

const t = es.platform.tenants

const columns: GridColDef<Tenant>[] = [
  {
    field: 'name',
    headerName: t.name,
    flex: 1.5,
    minWidth: 180,
    renderCell: ({ row }) => (
      <MuiLink component={Link} href={`/platform/tenants/${row.id}`} onClick={e => e.stopPropagation()}>
        {row.name}
      </MuiLink>
    ),
  },
  { field: 'cif', headerName: t.cif, width: 120, sortable: false },
  { field: 'contact_email', headerName: t.contactEmail, flex: 1, minWidth: 180, sortable: false },
  {
    field: 'status',
    headerName: es.common.status,
    width: 130,
    renderCell: ({ row }) => <StatusChip label={t.status[row.status]} color={TENANT_STATUS_COLOR[row.status]} />,
  },
  {
    field: 'billing_status',
    headerName: t.billingStatus,
    width: 150,
    sortable: false,
    renderCell: ({ row }) => (
      <StatusChip label={es.billing.status[row.billing_status]} color={BILLING_STATUS_COLOR[row.billing_status]} />
    ),
  },
  {
    field: 'trial_ends_at',
    headerName: t.trialEnds,
    width: 140,
    valueFormatter: (value: string | null) => (value ? formatDate(value) : ''),
  },
  { field: 'pharmacies_count', headerName: t.pharmacies, width: 100, type: 'number', sortable: false },
  { field: 'users_count', headerName: t.users, width: 100, type: 'number', sortable: false },
  {
    field: 'created_at',
    headerName: es.common.createdAt,
    width: 130,
    valueFormatter: (value: string) => formatDate(value),
  },
]

export function TenantsTable() {
  const router = useRouter()
  const [pagination, setPagination] = useState<GridPaginationModel>({ page: 0, pageSize: 25 })
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState<TenantStatus | ''>('')
  const [billingStatus, setBillingStatus] = useState<BillingStatus | ''>('')
  const [sortModel, setSortModel] = useState<GridSortModel>(DEFAULT_SORT_MODEL)
  const deferredSearch = useDeferredValue(search)
  const { data, isFetching, error, refetch } = useTenants({
    page: pagination.page + 1,
    perPage: pagination.pageSize,
    search: deferredSearch,
    status,
    billingStatus,
    sort: toSortParam(sortModel),
  })

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        <Button component={Link} href="/platform/tenants/new" variant="contained" startIcon={<AddOutlined />}>
          {t.new}
        </Button>
      </Stack>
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
              setStatus(e.target.value as TenantStatus | '')
              setPagination(p => ({ ...p, page: 0 }))
            }}
            sx={{ maxWidth: 200 }}
          >
            <MenuItem value="">{es.common.all}</MenuItem>
            {(Object.keys(t.status) as TenantStatus[]).map(key => (
              <MenuItem key={key} value={key}>
                {t.status[key]}
              </MenuItem>
            ))}
          </TextField>
          <TextField
            select
            label={t.billingStatus}
            value={billingStatus}
            onChange={e => {
              setBillingStatus(e.target.value as BillingStatus | '')
              setPagination(p => ({ ...p, page: 0 }))
            }}
            sx={{ maxWidth: 200 }}
          >
            <MenuItem value="">{es.common.all}</MenuItem>
            {(Object.keys(es.billing.status) as BillingStatus[]).map(key => (
              <MenuItem key={key} value={key}>
                {es.billing.status[key]}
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
          onRowClick={({ row }) => router.push(`/platform/tenants/${row.id}`)}
          sx={{ border: 0, '& .MuiDataGrid-row': { cursor: 'pointer' } }}
        />
      </Card>
    </Stack>
  )
}
