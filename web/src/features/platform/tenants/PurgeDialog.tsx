'use client'

import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle, TextField } from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'

const b = es.platform.billing

type Props = {
  open: boolean
  tenantName: string
  loading: boolean
  onClose: () => void
  onConfirm: (name: string) => void
}

export function PurgeDialog({ open, tenantName, loading, onClose, onConfirm }: Props) {
  const [typed, setTyped] = useState('')

  return (
    <Dialog open={open} onClose={loading ? undefined : onClose} maxWidth="xs" fullWidth>
      <DialogTitle>{b.purgeTitle}</DialogTitle>
      <DialogContent>
        <Alert severity="error" sx={{ mb: 2 }}>
          {b.purgeWarning}
        </Alert>
        <TextField
          id="purge-name"
          label={b.purgeTypeName}
          value={typed}
          onChange={e => setTyped(e.target.value)}
          autoComplete="off"
        />
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button
          color="error"
          variant="contained"
          disabled={loading || typed !== tenantName}
          onClick={() => onConfirm(typed)}
        >
          {b.purgeConfirm}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
