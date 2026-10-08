'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { LinkCell } from '@/components/data/LinkCell'
import { useServerList } from '@/components/data/useServerList'
import { pharmacyLimitReached } from '@/features/billing/limits'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import type { Pharmacy } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'
import { formatDate } from '@/lib/format'

import { usePharmacies } from './api'

const t = es.pharmacies

const columns: GridColDef<Pharmacy>[] = [
  {
    field: 'name',
    headerName: t.columns.name,
    flex: 1.5,
    minWidth: 180,
    renderCell: ({ row }) => <LinkCell href={`/farmacias/${row.id}`}>{row.name}</LinkCell>,
  },
  { field: 'city', headerName: t.fields.city, flex: 1, minWidth: 120 },
  { field: 'province', headerName: t.fields.province, width: 140, sortable: false },
  { field: 'phone', headerName: t.fields.phone, width: 130, sortable: false },
  { field: 'users_count', headerName: t.columns.users, width: 110, type: 'number', sortable: false },
  {
    field: 'created_at',
    headerName: es.common.createdAt,
    width: 130,
    valueFormatter: (value: string) => formatDate(value),
  },
]

export function PharmaciesTable() {
  const router = useRouter()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const list = useServerList()
  const query = usePharmacies(list.params)
  const canCreate = can('pharmacies.create')
  const limitReached = canCreate && pharmacyLimitReached(session?.account)

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {canCreate && (
          <Button
            component={Link}
            href="/farmacias/nueva"
            variant="contained"
            startIcon={<AddOutlined />}
            disabled={limitReached}
          >
            {t.new}
          </Button>
        )}
      </Stack>
      {limitReached && <PlanLimitNotice message={es.plan.pharmaciesReached} />}
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        onRowClick={row => router.push(`/farmacias/${row.id}`)}
      />
    </Stack>
  )
}
