'use client'

import { Stack, Tooltip, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'
import type { ErrorReportListItem, ErrorReportSource, ErrorReportStatus } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'
import { formatRelative } from '@/lib/relativeTime'

import { useErrorReports, type ErrorReportFilters } from './api'
import { ERROR_REPORT_STATUS_COLOR } from './status'

const t = es.platform.errorReports

const STATUS_OPTIONS = (Object.keys(t.status) as ErrorReportStatus[]).map(value => ({ value, label: t.status[value] }))
const SOURCE_OPTIONS = (Object.keys(t.sources) as ErrorReportSource[]).map(value => ({
  value,
  label: t.sources[value],
}))

const columns: GridColDef<ErrorReportListItem>[] = [
  {
    field: 'message',
    headerName: t.message,
    flex: 2,
    minWidth: 240,
    sortable: false,
    renderCell: ({ row }) => <LinkCell href={`/platform/errores/${row.id}`}>{row.message}</LinkCell>,
  },
  {
    field: 'source',
    headerName: t.source,
    width: 150,
    sortable: false,
    valueFormatter: (value: ErrorReportSource) => t.sources[value],
  },
  { field: 'occurrences', headerName: t.occurrences, width: 100, type: 'number' },
  {
    field: 'last_seen_at',
    headerName: t.lastSeen,
    width: 150,
    renderCell: ({ row }) => (
      <Tooltip title={formatDateTime(row.last_seen_at)}>
        <span>{formatRelative(row.last_seen_at)}</span>
      </Tooltip>
    ),
  },
  {
    field: 'status',
    headerName: es.common.status,
    width: 120,
    sortable: false,
    renderCell: ({ row }) => <StatusChip label={t.status[row.status]} color={ERROR_REPORT_STATUS_COLOR[row.status]} />,
  },
]

/** Panel «Errores» de plataforma (spec §3.4): abiertos por defecto, del más reciente al más antiguo. */
export function ErrorReportsTable() {
  const router = useRouter()
  const list = useServerList<ErrorReportFilters>({
    filters: { status: 'open', source: '' },
    sort: [{ field: 'last_seen_at', sort: 'desc' }],
  })
  const query = useErrorReports(list.params)

  return (
    <Stack spacing={2}>
      <Typography variant="h1">{t.title}</Typography>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        onRowClick={row => router.push(`/platform/errores/${row.id}`)}
        toolbar={
          <>
            <FilterSelect
              label={es.common.status}
              value={list.filters.status}
              options={STATUS_OPTIONS}
              onChange={value => list.setFilter('status', value)}
            />
            <FilterSelect
              label={t.source}
              value={list.filters.source}
              options={SOURCE_OPTIONS}
              onChange={value => list.setFilter('source', value)}
            />
          </>
        }
      />
    </Stack>
  )
}
