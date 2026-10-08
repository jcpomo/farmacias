'use client'

import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import { useMemo, useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { StatusChip, type ChipColor } from '@/components/data/StatusChip'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'
import type { DemoRequest, DemoRequestStatus } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { useDemoRequests, type DemoRequestFilters } from './api'
import { DemoRequestDrawer } from './DemoRequestDrawer'

const t = es.platform.demoRequests

const STATUS_OPTIONS = (Object.keys(t.status) as DemoRequestStatus[]).map(value => ({ value, label: t.status[value] }))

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
  const [selected, setSelected] = useState<DemoRequest | null>(null)
  const columns = useMemo(() => buildColumns(setSelected), [])
  const list = useServerList<DemoRequestFilters>({ filters: { status: '' } })
  const query = useDemoRequests(list.params)

  return (
    <Stack spacing={2}>
      <Typography variant="h1">{t.title}</Typography>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        onRowClick={setSelected}
        toolbar={
          <FilterSelect
            label={es.common.status}
            value={list.filters.status}
            options={STATUS_OPTIONS}
            onChange={value => list.setFilter('status', value)}
          />
        }
      />
      {selected && <DemoRequestDrawer key={selected.id} demo={selected} onClose={() => setSelected(null)} />}
    </Stack>
  )
}
