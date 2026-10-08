'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'
import type { BillingStatus, Tenant, TenantStatus } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { useTenants, type TenantFilters } from './api'
import { BILLING_STATUS_COLOR, TENANT_STATUS_COLOR } from './status'

const t = es.platform.tenants

const STATUS_OPTIONS = (Object.keys(t.status) as TenantStatus[]).map(value => ({ value, label: t.status[value] }))
const BILLING_OPTIONS = (Object.keys(es.billing.status) as BillingStatus[]).map(value => ({
  value,
  label: es.billing.status[value],
}))

const columns: GridColDef<Tenant>[] = [
  {
    field: 'name',
    headerName: t.name,
    flex: 1.5,
    minWidth: 180,
    renderCell: ({ row }) => <LinkCell href={`/platform/tenants/${row.id}`}>{row.name}</LinkCell>,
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
  const list = useServerList<TenantFilters>({ filters: { status: '', billing_status: '' } })
  const query = useTenants(list.params)

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        <Button component={Link} href="/platform/tenants/new" variant="contained" startIcon={<AddOutlined />}>
          {t.new}
        </Button>
      </Stack>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        onRowClick={row => router.push(`/platform/tenants/${row.id}`)}
        toolbar={
          <>
            <FilterSelect
              label={es.common.status}
              value={list.filters.status}
              options={STATUS_OPTIONS}
              onChange={value => list.setFilter('status', value)}
            />
            <FilterSelect
              label={t.billingStatus}
              value={list.filters.billing_status}
              options={BILLING_OPTIONS}
              onChange={value => list.setFilter('billing_status', value)}
            />
          </>
        }
      />
    </Stack>
  )
}
