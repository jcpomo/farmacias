'use client'

import { Box, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'

import { LinkCell } from '@/components/data/LinkCell'
import { es } from '@/i18n/es'
import type { AuditLog } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { AuditDetail } from './AuditDetail'
import { subjectHref, subjectTypeLabel } from './labels'

const t = es.audit

type ColumnOptions = { expanded: ReadonlySet<number>; onToggle: (id: number) => void }

/**
 * Columnas de la auditoría (spec 6C §5.2). Ninguna se ordena desde la cabecera: la API solo ordena por `-created_at`,
 * que es la ordenación por defecto de `useServerList` (la columna `created_at` la conserva).
 */
export function auditColumns({ expanded, onToggle }: ColumnOptions): GridColDef<AuditLog>[] {
  return [
    {
      field: 'created_at',
      headerName: t.columns.date,
      width: 160,
      sortable: false,
      valueFormatter: (value: string) => formatDateTime(value),
    },
    {
      field: 'actor',
      headerName: t.columns.actor,
      flex: 1,
      minWidth: 160,
      sortable: false,
      valueGetter: (_value, row) => row.actor.name,
    },
    { field: 'event_label', headerName: t.columns.event, flex: 1, minWidth: 180, sortable: false },
    {
      field: 'subject',
      headerName: t.columns.subject,
      flex: 1.2,
      minWidth: 200,
      sortable: false,
      renderCell: ({ row }) => {
        const href = subjectHref(row.subject)

        return (
          <Box py={1}>
            {href ? <LinkCell href={href}>{row.subject.label}</LinkCell> : row.subject.label}
            <Typography variant="caption" color="text.secondary" display="block">
              {subjectTypeLabel(row.subject.type)}
            </Typography>
          </Box>
        )
      },
    },
    {
      field: 'detail',
      headerName: t.columns.detail,
      flex: 1.6,
      minWidth: 260,
      sortable: false,
      renderCell: ({ row }) => (
        <AuditDetail log={row} expanded={expanded.has(row.id)} onToggle={() => onToggle(row.id)} />
      ),
    },
  ]
}
