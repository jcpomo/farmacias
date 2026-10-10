'use client'

import NotificationsOutlined from '@mui/icons-material/NotificationsOutlined'
import { Badge, IconButton, Popover } from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'

import { useUnreadCount } from './api'
import { NotificationsPanel } from './NotificationsPanel'

const t = es.notifications
const PANEL_ID = 'notifications-panel'

/** Campana de la barra superior (solo cliente): contador cada 30 s y panel con los últimos avisos. */
export function NotificationBell() {
  const [anchor, setAnchor] = useState<HTMLElement | null>(null)
  const unread = useUnreadCount()
  // Mientras carga o si falla la consulta se cuenta 0: la barra no muestra errores del sondeo.
  const count = unread.data ?? 0
  const open = anchor !== null
  const close = () => setAnchor(null)
  // El contador se sondea cada 30 s: al abrir el panel se pide de nuevo para que coincida con la lista recién cargada.
  const openPanel = (element: HTMLElement) => {
    setAnchor(element)
    void unread.refetch()
  }

  return (
    <>
      <IconButton
        onClick={event => openPanel(event.currentTarget)}
        aria-label={t.bellAria(count)}
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-controls={open ? PANEL_ID : undefined}
        sx={{ mr: 1 }}
      >
        <Badge badgeContent={count} max={99} color="error">
          <NotificationsOutlined />
        </Badge>
      </IconButton>
      <Popover
        open={open}
        anchorEl={anchor}
        onClose={close}
        anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}
        transformOrigin={{ vertical: 'top', horizontal: 'right' }}
        slotProps={{
          paper: {
            id: PANEL_ID,
            role: 'dialog',
            'aria-label': t.title,
            sx: { width: 380, maxWidth: 'calc(100vw - 32px)' },
          },
        }}
      >
        <NotificationsPanel unreadCount={count} onClose={close} />
      </Popover>
    </>
  )
}
