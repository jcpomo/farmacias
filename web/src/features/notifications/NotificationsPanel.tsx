'use client'

import {
  Box,
  Button,
  CircularProgress,
  Divider,
  List,
  ListItemButton,
  ListItemText,
  Stack,
  Typography,
} from '@mui/material'
import Link from 'next/link'
import { useSnackbar } from 'notistack'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { AppNotification } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'
import { formatRelative } from '@/lib/relativeTime'

import { useLatestNotifications, useMarkAllNotificationsRead } from './api'
import { useOpenNotification } from './useOpenNotification'

const t = es.notifications

/** Texto solo para lectores de pantalla («Sin leer: …»): el resaltado de color no basta. */
const SCREEN_READER_ONLY = {
  position: 'absolute',
  width: 1,
  height: 1,
  overflow: 'hidden',
  clip: 'rect(0 0 0 0)',
  whiteSpace: 'nowrap',
} as const

type Props = {
  /** Contador de la campana: decide si «Marcar todos» tiene algo que hacer aunque no esté entre los 10 últimos. */
  unreadCount: number
  onClose: () => void
}

/** Contenido del `Popover` de la campana: se monta al abrirlo (y entonces pide los 10 últimos avisos). */
export function NotificationsPanel({ unreadCount, onClose }: Props) {
  const { enqueueSnackbar } = useSnackbar()
  const latest = useLatestNotifications()
  const markAll = useMarkAllNotificationsRead()
  const openNotification = useOpenNotification()
  const items = latest.data ?? []
  const hasUnread = unreadCount > 0 || items.some(item => item.read_at === null)

  const open = (notification: AppNotification) => {
    if (openNotification(notification)) onClose()
  }

  const runMarkAll = async () => {
    try {
      await markAll.mutateAsync()
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  return (
    <>
      <Stack direction="row" alignItems="center" justifyContent="space-between" spacing={1} px={2} py={1.5}>
        <Typography variant="h3" component="h2">
          {t.title}
        </Typography>
        <Button size="small" onClick={() => void runMarkAll()} disabled={!hasUnread || markAll.isPending}>
          {t.markAllRead}
        </Button>
      </Stack>
      <Divider />
      {latest.isError && !latest.data ? (
        <Box p={2}>
          <LoadError error={latest.error} onRetry={latest.refetch} />
        </Box>
      ) : latest.isPending ? (
        <Box p={3} display="flex" justifyContent="center">
          <CircularProgress size={28} aria-label={es.common.loading} />
        </Box>
      ) : items.length === 0 ? (
        <Typography p={3} color="text.secondary" textAlign="center">
          {t.empty}
        </Typography>
      ) : (
        <List disablePadding sx={{ maxHeight: 420, overflowY: 'auto' }}>
          {items.map(item => {
            const unread = item.read_at === null

            return (
              <ListItemButton
                key={item.id}
                onClick={() => open(item)}
                alignItems="flex-start"
                divider
                sx={{ bgcolor: unread ? 'action.hover' : undefined }}
              >
                <ListItemText
                  primary={
                    <>
                      {unread && (
                        <>
                          <Box component="span" sx={SCREEN_READER_ONLY}>{`${t.unread}:`}</Box>{' '}
                        </>
                      )}
                      {item.title}
                    </>
                  }
                  secondary={
                    <>
                      {item.body && (
                        <Box component="span" display="block">
                          {item.body}
                        </Box>
                      )}
                      <Box component="span" display="block" title={formatDateTime(item.created_at)}>
                        {formatRelative(item.created_at)}
                      </Box>
                    </>
                  }
                  slotProps={{ primary: { sx: { fontWeight: unread ? 600 : 400 } } }}
                />
              </ListItemButton>
            )
          })}
        </List>
      )}
      <Divider />
      <Box p={1} textAlign="center">
        <Button component={Link} href="/notificaciones" onClick={onClose}>
          {t.seeAll}
        </Button>
      </Box>
    </>
  )
}
