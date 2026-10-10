'use client'

import { FormControlLabel, Stack, Switch, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'

import { DataTable } from '@/components/data/DataTable'
import { useServerList } from '@/components/data/useServerList'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { AppNotification } from '@/lib/api/types'

import {
  EMPTY_NOTIFICATION_FILTERS,
  useDeleteNotification,
  useMarkNotificationRead,
  useNotifications,
  type NotificationFilters,
} from './api'
import { notificationColumns } from './columns'
import { useOpenNotification } from './useOpenNotification'

const t = es.notifications

/** Página `/notificaciones` (spec §5): todos los avisos del usuario, con «Solo no leídos» y acciones por fila. */
export function NotificationsTable() {
  const { enqueueSnackbar } = useSnackbar()
  const list = useServerList<NotificationFilters>({ filters: EMPTY_NOTIFICATION_FILTERS })
  const query = useNotifications(list.params)
  const markRead = useMarkNotificationRead()
  const remove = useDeleteNotification()
  const openNotification = useOpenNotification()
  const rows = query.data?.data ?? []
  const onlyUnread = list.filters.unread === 'true'

  /** La fila que se va era la única de una página que no es la primera: sin esto quedaría una página vacía. */
  const leaveIfEmptied = () => {
    if (rows.length === 1 && list.pagination.page > 0)
      list.setPagination({ ...list.pagination, page: list.pagination.page - 1 })
  }

  const runMarkRead = async (row: AppNotification) => {
    try {
      await markRead.mutateAsync(row.id)
      // Con «Solo no leídos» la fila desaparece del listado; sin el filtro sigue ahí.
      if (onlyUnread) leaveIfEmptied()
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const runDelete = async (row: AppNotification) => {
    try {
      await remove.mutateAsync(row.id)
      leaveIfEmptied()
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const columns = notificationColumns({
    onVisit: row => {
      // Si marcar como leído falla se ignora a propósito: la navegación del enlace sigue adelante.
      if (row.read_at === null) markRead.mutate(row.id)
    },
    onMarkRead: row => void runMarkRead(row),
    onDelete: row => void runDelete(row),
    busy: markRead.isPending || remove.isPending,
  })

  return (
    <Stack spacing={2}>
      <Typography variant="h1">{t.title}</Typography>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        searchable={false}
        onRowClick={row => void openNotification(row)}
        toolbar={
          <FormControlLabel
            label={t.onlyUnread}
            control={
              <Switch checked={onlyUnread} onChange={(_, checked) => list.setFilter('unread', checked ? 'true' : '')} />
            }
          />
        }
      />
    </Stack>
  )
}
