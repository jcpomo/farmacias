'use client'

import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'

import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { ShipmentListItem } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { STATUS_COLORS, statusLabel, typeLabel } from './labels'

const t = es.shipments

type ColumnOptions = {
  trashed?: boolean
  onRestore?: (row: ShipmentListItem) => void
  onForceDelete?: (row: ShipmentListItem) => void
  busy?: boolean
}

/** Campos que `DataTable` no pinta (`hiddenFields`). */
const HIDDEN_SHIPMENT_FIELDS = ['created_at']

/**
 * Columnas del listado de albaranes junto con los campos que no se pintan. Solo son ordenables las que admite la API
 * (`code`, `status`, `scheduled_at` y `created_at`, spec §3.3).
 */
export function shipmentColumns({ trashed = false, onRestore, onForceDelete, busy = false }: ColumnOptions): {
  columns: GridColDef<ShipmentListItem>[]
  hiddenFields: string[]
} {
  const columns: GridColDef<ShipmentListItem>[] = [
    {
      field: 'code',
      headerName: t.columns.code,
      flex: 1,
      minWidth: 150,
      // En la papelera solo se restaura o se elimina: sin enlace a la ficha.
      renderCell: ({ row }) =>
        trashed ? (
          <Typography variant="body2" component="span">
            {row.code}
          </Typography>
        ) : (
          <LinkCell href={`/albaranes/${row.id}`}>{row.code}</LinkCell>
        ),
    },
    {
      field: 'status',
      headerName: es.common.status,
      width: 130,
      renderCell: ({ row }) => <StatusChip label={statusLabel(row.status)} color={STATUS_COLORS[row.status]} />,
    },
    {
      field: 'type',
      headerName: t.columns.type,
      width: 120,
      sortable: false,
      valueGetter: (_value, row) => typeLabel(row.type),
    },
    {
      field: 'center',
      headerName: t.columns.center,
      flex: 1.2,
      minWidth: 180,
      sortable: false,
      valueGetter: (_value, row) => row.center?.name ?? t.noCenter,
    },
    {
      field: 'pharmacy',
      headerName: t.columns.pharmacy,
      flex: 1,
      minWidth: 160,
      sortable: false,
      valueGetter: (_value, row) => row.pharmacy.name,
    },
    {
      field: 'driver',
      headerName: t.columns.driver,
      flex: 1,
      minWidth: 150,
      sortable: false,
      valueGetter: (_value, row) => row.driver?.name ?? t.noDriver,
    },
    {
      field: 'scheduled_at',
      headerName: t.columns.scheduledAt,
      width: 160,
      valueFormatter: (value: string | null) => formatDateTime(value),
    },
    { field: 'items_count', headerName: t.columns.items, width: 90, sortable: false, type: 'number' },
    {
      // La API ordena por defecto por `-created_at`: sin columna con ese campo el DataGrid descartaría esa ordenación.
      field: 'created_at',
      headerName: es.common.createdAt,
      sortable: false,
    },
  ]

  if (trashed && (onRestore || onForceDelete)) {
    columns.push({
      field: 'actions',
      headerName: es.common.actions,
      width: 300,
      sortable: false,
      renderCell: ({ row }) => (
        <Stack direction="row" spacing={1} alignItems="center" sx={{ height: '100%' }}>
          {onRestore && (
            <Button
              size="small"
              aria-label={t.restoreAria(row.code)}
              disabled={busy}
              onClick={event => {
                event.stopPropagation()
                onRestore(row)
              }}
            >
              {t.restore}
            </Button>
          )}
          {onForceDelete && (
            <Button
              size="small"
              color="error"
              aria-label={t.forceDeleteAria(row.code)}
              disabled={busy}
              onClick={event => {
                event.stopPropagation()
                onForceDelete(row)
              }}
            >
              {t.forceDelete}
            </Button>
          )}
        </Stack>
      ),
    })
  }

  return { columns, hiddenFields: HIDDEN_SHIPMENT_FIELDS }
}
