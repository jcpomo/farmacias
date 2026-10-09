'use client'

import { Button, Dialog, DialogActions, DialogContent, DialogTitle, Stack } from '@mui/material'
import type { BaseSyntheticEvent, ReactNode, Ref } from 'react'

import { es } from '@/i18n/es'

type Props = {
  title: string
  submitLabel: string
  submitting: boolean
  onClose: () => void
  onSubmit: (event?: BaseSyntheticEvent) => Promise<void>
  color?: 'primary' | 'success' | 'warning' | 'error'
  /** Contenedor de los campos: `useStepFocus` busca ahí el primer control inválido. */
  fieldsRef?: Ref<HTMLDivElement>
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
  fieldsRef,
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
          <Stack ref={fieldsRef} spacing={2} sx={{ pt: 1 }}>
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
