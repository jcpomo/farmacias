'use client'

import {
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  Stack,
  TextField,
} from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'

const t = es.shipments

type Props = { code: string; loading: boolean; onConfirm: () => void; onClose: () => void }

/** Borrado definitivo: se confirma escribiendo el código (sin distinguir mayúsculas ni espacios de los extremos). */
export function ForceDeleteDialog({ code, loading, onConfirm, onClose }: Props) {
  const [typed, setTyped] = useState('')
  const matches = typed.trim().toUpperCase() === code.toUpperCase()

  return (
    <Dialog open onClose={loading ? undefined : onClose} maxWidth="xs" fullWidth>
      <DialogTitle>{t.forceDelete}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          <DialogContentText>{t.forceDeleteConfirm(code)}</DialogContentText>
          <TextField
            label={t.forceDeleteCode}
            value={typed}
            onChange={event => setTyped(event.target.value)}
            autoComplete="off"
            autoFocus
          />
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button onClick={onConfirm} variant="contained" color="error" disabled={!matches || loading}>
          {t.forceDelete}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
