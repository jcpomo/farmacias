'use client'

import { Button, Link as MuiLink, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import NextLink from 'next/link'

import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { AppNotification } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { internalPath } from './url'

const t = es.notifications

type ColumnOptions = {
  /** Clic en el enlace del título: la navegación la hace el enlace; esto solo marca el aviso como leído. */
  onVisit: (row: AppNotification) => void
  onMarkRead: (row: AppNotification) => void
  onDelete: (row: AppNotification) => void
  busy: boolean
}

/** Columnas de `/notificaciones`. Ninguna es ordenable: la API ordena siempre de más reciente a más antiguo. */
export function notificationColumns({
  onVisit,
  onMarkRead,
  onDelete,
  busy,
}: ColumnOptions): GridColDef<AppNotification>[] {
  return [
    {
      field: 'title',
      headerName: t.columns.title,
      flex: 1.2,
      minWidth: 200,
      sortable: false,
      renderCell: ({ row }) => {
        const path = internalPath(row.url)
        const sx = { fontWeight: row.read_at === null ? 600 : 400 }

        // Sin ruta interna no hay enlace (nunca se abre una URL externa).
        return path ? (
          <MuiLink
            component={NextLink}
            href={path}
            sx={sx}
            onClick={event => {
              event.stopPropagation()
              onVisit(row)
            }}
          >
            {row.title}
          </MuiLink>
        ) : (
          <Typography variant="body2" component="span" sx={sx}>
            {row.title}
          </Typography>
        )
      },
    },
    { field: 'body', headerName: t.columns.body, flex: 2, minWidth: 220, sortable: false },
    {
      field: 'read_at',
      headerName: es.common.status,
      width: 120,
      sortable: false,
      renderCell: ({ row }) =>
        row.read_at === null ? (
          <StatusChip label={t.unread} color="info" />
        ) : (
          <StatusChip label={t.read} color="default" />
        ),
    },
    {
      field: 'created_at',
      headerName: t.columns.date,
      width: 170,
      sortable: false,
      valueFormatter: (value: string) => formatDateTime(value),
    },
    {
      field: 'actions',
      headerName: es.common.actions,
      width: 280,
      sortable: false,
      renderCell: ({ row }) => (
        <Stack direction="row" spacing={1} alignItems="center" sx={{ height: '100%' }}>
          {row.read_at === null && (
            <Button
              size="small"
              aria-label={t.markReadAria(row.title)}
              disabled={busy}
              onClick={event => {
                event.stopPropagation()
                onMarkRead(row)
              }}
            >
              {t.markRead}
            </Button>
          )}
          <Button
            size="small"
            color="error"
            aria-label={t.deleteAria(row.title)}
            disabled={busy}
            onClick={event => {
              event.stopPropagation()
              onDelete(row)
            }}
          >
            {t.delete}
          </Button>
        </Stack>
      ),
    },
  ]
}
