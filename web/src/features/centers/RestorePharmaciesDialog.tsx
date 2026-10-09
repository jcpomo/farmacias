'use client'

import {
  Button,
  Checkbox,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  FormControlLabel,
  FormGroup,
  Stack,
} from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'

type Props = {
  /** Mensaje de la API en `pharmacy_ids` («Este centro ya no tiene farmacias…»). */
  message: string
  pharmacies: { id: number; name: string }[]
  loading: boolean
  onConfirm: (pharmacyIds: number[]) => void
  onClose: () => void
}

/** Se monta abierto: quien lo usa lo pinta solo mientras hace falta, y así cada apertura empieza sin selección. */
export function RestorePharmaciesDialog({ message, pharmacies, loading, onConfirm, onClose }: Props) {
  const [selected, setSelected] = useState<number[]>([])
  const toggle = (id: number, checked: boolean) =>
    setSelected(current => (checked ? [...current, id] : current.filter(item => item !== id)))

  return (
    <Dialog
      open
      onClose={loading ? undefined : onClose}
      maxWidth="xs"
      fullWidth
      aria-labelledby="restore-pharmacies-title"
    >
      <DialogTitle id="restore-pharmacies-title">{es.centers.restoreTitle}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          <DialogContentText>{message}</DialogContentText>
          <FormGroup>
            {pharmacies.map(pharmacy => (
              <FormControlLabel
                key={pharmacy.id}
                label={pharmacy.name}
                control={
                  <Checkbox
                    checked={selected.includes(pharmacy.id)}
                    onChange={(_, checked) => toggle(pharmacy.id, checked)}
                  />
                }
              />
            ))}
          </FormGroup>
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button variant="contained" onClick={() => onConfirm(selected)} disabled={loading || selected.length === 0}>
          {es.centers.restore}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
