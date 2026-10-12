'use client'

import type { GridColDef } from '@mui/x-data-grid'

import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { IncidentListItem } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { STATUS_COLORS, statusLabel } from './labels'

const t = es.incidents

/** Campos que `DataTable` no pinta (`hiddenFields`). */
export const HIDDEN_INCIDENT_FIELDS = ['created_at']

/**
 * Columnas del listado (spec §6.1). Desde la cabecera solo se ordenan `code`, `status` e `incident_date`, que admite la
 * API. `created_at` va oculta y sin ordenación propia: existe solo para que el DataGrid conserve la ordenación por
 * defecto (`-created_at`), que descartaría si ninguna columna tuviera ese campo.
 */
export const incidentColumns: GridColDef<IncidentListItem>[] = [
  {
    field: 'code',
    headerName: t.columns.code,
    width: 150,
    renderCell: ({ row }) => <LinkCell href={`/incidencias/${row.id}`}>{row.code}</LinkCell>,
  },
  { field: 'title', headerName: t.columns.title, flex: 1.5, minWidth: 220, sortable: false },
  {
    field: 'center',
    headerName: t.columns.center,
    flex: 1,
    minWidth: 180,
    sortable: false,
    valueGetter: (_value, row) => row.center.name,
  },
  {
    field: 'status',
    headerName: es.common.status,
    width: 130,
    renderCell: ({ row }) => <StatusChip label={statusLabel(row.status)} color={STATUS_COLORS[row.status]} />,
  },
  {
    field: 'incident_date',
    headerName: t.columns.date,
    width: 120,
    valueFormatter: (value: string) => formatDate(value),
  },
  {
    field: 'created_by',
    headerName: t.columns.author,
    flex: 1,
    minWidth: 150,
    sortable: false,
    valueGetter: (_value, row) => row.created_by.name,
  },
  { field: 'created_at', headerName: es.common.createdAt, sortable: false },
]
