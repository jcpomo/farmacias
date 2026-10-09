'use client'

import HomeWorkOutlined from '@mui/icons-material/HomeWorkOutlined'
import { Avatar, Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'

import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { CenterListItem, CenterOptions } from '@/lib/api/types'

import { optionLabel, STATUS_COLORS } from './options'

const t = es.centers
const count = (value: number | null) => (value === null ? es.common.empty : String(value))

type ColumnOptions = {
  options: CenterOptions | undefined
  trashed?: boolean
  onRestore?: (center: CenterListItem) => void
  restoring?: boolean
}

/** Columnas de los listados de centros. Solo son ordenables las que admite la API (spec §3.3). */
/** Campos que `DataTable` no pinta (`hiddenFields`). */
export const HIDDEN_CENTER_FIELDS = ['created_at']

export function centerColumns({
  options,
  trashed = false,
  onRestore,
  restoring = false,
}: ColumnOptions): GridColDef<CenterListItem>[] {
  const columns: GridColDef<CenterListItem>[] = [
    {
      field: 'nombre_centro',
      headerName: t.columns.center,
      flex: 1.5,
      minWidth: 220,
      renderCell: ({ row }) => (
        <Stack direction="row" spacing={1.5} alignItems="center" sx={{ height: '100%' }}>
          <Avatar src={row.avatar_url ?? undefined} alt="" variant="rounded" sx={{ width: 28, height: 28 }}>
            <HomeWorkOutlined fontSize="small" />
          </Avatar>
          {/* Un centro de la papelera no tiene ficha (la API responde 404): sin enlace. */}
          {trashed ? (
            <Typography variant="body2">{row.nombre_centro}</Typography>
          ) : (
            <LinkCell href={`/centros/${row.id}`}>{row.nombre_centro}</LinkCell>
          )}
        </Stack>
      ),
    },
    { field: 'ciudad', headerName: t.fields.ciudad, flex: 1, minWidth: 120 },
    {
      field: 'pharmacies',
      headerName: t.columns.pharmacies,
      flex: 1,
      minWidth: 160,
      sortable: false,
      valueGetter: (_value, row) => row.pharmacies.map(pharmacy => pharmacy.name).join(', '),
    },
    {
      field: 'plazas',
      headerName: t.columns.places,
      width: 110,
      sortable: false,
      valueGetter: (_value, row) => `${count(row.plazas_ocupadas)}/${count(row.plazas_autorizadas)}`,
    },
    {
      field: 'status',
      headerName: es.common.status,
      width: 130,
      renderCell: ({ row }) => (
        <StatusChip label={optionLabel(options, 'estados_centro', row.status)} color={STATUS_COLORS[row.status]} />
      ),
    },
    {
      // La API ordena por defecto por `-created_at`: sin columna con ese campo el DataGrid descartaría esa ordenación.
      field: 'created_at',
      headerName: es.common.createdAt,
      sortable: false,
    },
  ]

  if (trashed && onRestore) {
    columns.push({
      field: 'actions',
      headerName: es.common.actions,
      width: 140,
      sortable: false,
      renderCell: ({ row }) => (
        <Button
          size="small"
          aria-label={t.restoreAria(row.nombre_centro)}
          disabled={restoring}
          onClick={event => {
            event.stopPropagation()
            onRestore(row)
          }}
        >
          {t.restore}
        </Button>
      ),
    })
  }

  return columns
}
