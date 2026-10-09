'use client'

import { Button, Dialog, DialogActions, DialogContent, DialogTitle, Stack } from '@mui/material'
import type { BaseSyntheticEvent, ReactNode } from 'react'

import { es } from '@/i18n/es'

type Props = {
  title: string
  submitLabel: string
  submitting: boolean
  onClose: () => void
  onSubmit: (event?: BaseSyntheticEvent) => Promise<void>
  color?: 'primary' | 'success' | 'warning' | 'error'
  children: ReactNode
}

/** Marco de los diálogos de acción: se monta abierto (formulario limpio cada vez) y no se cierra mientras envía. */
export function ActionDialog({
  title,
  submitLabel,
  submitting,
  onClose,
  onSubmit,
  color = 'primary',
  children,
}: Props) {
  return (
    <Dialog open onClose={submitting ? undefined : onClose} maxWidth="sm" fullWidth>
      <form
        noValidate
        onSubmit={event => {
          event.preventDefault()
          if (!submitting) void onSubmit(event)
        }}
      >
        <DialogTitle>{title}</DialogTitle>
        <DialogContent>
          <Stack spacing={2} sx={{ pt: 1 }}>
            {children}
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={onClose} disabled={submitting}>
            {es.shipments.dialogs.back}
          </Button>
          <Button type="submit" variant="contained" color={color} disabled={submitting}>
            {submitLabel}
          </Button>
        </DialogActions>
      </form>
    </Dialog>
  )
}
