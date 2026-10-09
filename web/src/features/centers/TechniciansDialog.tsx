'use client'

import {
  Alert,
  Button,
  Checkbox,
  CircularProgress,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  FormControlLabel,
  FormHelperText,
  List,
  ListItem,
  Stack,
  TextField,
  Typography,
} from '@mui/material'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Center } from '@/lib/api/types'
import { fullName } from '@/lib/format'

import { useTechnicianCandidates, useUpdateCenterTechnicians } from './api'

const t = es.centers.technicians

type Person = { id: number; name: string; email: string }

/** Se monta abierto: quien lo usa lo pinta solo mientras hace falta, y así cada apertura parte de lo guardado. */
export function TechniciansDialog({ center, onClose }: { center: Center; onClose: () => void }) {
  const { enqueueSnackbar } = useSnackbar()
  const candidates = useTechnicianCandidates(true)
  const save = useUpdateCenterTechnicians(center.id)
  const [selected, setSelected] = useState<number[]>(() => center.technicians.map(technician => technician.id))
  const [search, setSearch] = useState('')
  const [errors, setErrors] = useState<Record<number, string>>({})
  const [general, setGeneral] = useState<string | null>(null)
  // Técnicos que quien asigna no puede gestionar (techo de privilegios): la API los conserva aunque no vayan en
  // `user_ids`, así que no se pueden desmarcar (siguen en `selected` y se reenvían).
  const locked = new Set(
    center.technicians.filter(technician => !technician.removable).map(technician => technician.id)
  )

  const fromApi: Person[] = (candidates.data ?? []).map(user => ({
    id: user.id,
    name: fullName(user),
    email: user.email,
  }))
  // Un técnico asignado que ya no es candidato (cambió de rol, se desactivó) sigue en la lista para poder quitarlo.
  const people = [
    ...fromApi,
    ...center.technicians.filter(technician => !fromApi.some(person => person.id === technician.id)),
  ]
  const term = search.trim().toLocaleLowerCase('es')
  const shown = term
    ? people.filter(person => `${person.name} ${person.email}`.toLocaleLowerCase('es').includes(term))
    : people

  const toggle = (id: number, checked: boolean) => {
    setSelected(current => (checked ? [...current, id] : current.filter(item => item !== id)))
    setErrors(current => Object.fromEntries(Object.entries(current).filter(([key]) => Number(key) !== id)))
  }

  const submit = async () => {
    setErrors({})
    setGeneral(null)

    try {
      await save.mutateAsync(selected)
      enqueueSnackbar(t.saved, { variant: 'success' })
      onClose()
    } catch (error) {
      const apiError = toApiError(error)
      const byUser: Record<number, string> = {}

      // `user_ids.N` es la posición en el array enviado: se traduce al usuario que la ocupaba.
      for (const [key, messages] of Object.entries(apiError.fieldErrors)) {
        const index = /^user_ids\.(\d+)$/.exec(key)?.[1]
        const userId = index === undefined ? undefined : selected[Number(index)]

        if (userId !== undefined && messages[0]) byUser[userId] = messages[0]
      }

      if (Object.keys(byUser).length > 0) setErrors(byUser)
      else setGeneral(apiError.fieldErrors.user_ids?.[0] ?? apiError.message)
    }
  }

  return (
    <Dialog
      open
      onClose={save.isPending ? undefined : onClose}
      maxWidth="sm"
      fullWidth
      aria-labelledby="technicians-dialog-title"
    >
      <DialogTitle id="technicians-dialog-title">{t.dialogTitle}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          <DialogContentText>{t.help}</DialogContentText>
          {general && <Alert severity="error">{general}</Alert>}
          <TextField
            type="search"
            label={es.common.search}
            value={search}
            onChange={event => setSearch(event.target.value)}
            fullWidth
          />
          {candidates.isError ? (
            <LoadError error={candidates.error} onRetry={candidates.refetch} />
          ) : candidates.isPending ? (
            <CircularProgress size={24} aria-label={es.common.loading} />
          ) : people.length === 0 ? (
            <Typography color="text.secondary">{t.none}</Typography>
          ) : (
            <List dense disablePadding>
              {shown.map(person => {
                const errorId = `technician-error-${person.id}`
                const helpId = `technician-help-${person.id}`
                const isLocked = locked.has(person.id)
                const describedBy = errors[person.id] ? errorId : isLocked ? helpId : undefined

                return (
                  <ListItem key={person.id} divider disableGutters>
                    <Stack>
                      <FormControlLabel
                        label={
                          <Stack component="span">
                            <Typography component="span" variant="body2">
                              {person.name}
                            </Typography>
                            <Typography component="span" variant="caption" color="text.secondary">
                              {person.email}
                            </Typography>
                          </Stack>
                        }
                        control={
                          <Checkbox
                            checked={selected.includes(person.id)}
                            disabled={isLocked}
                            onChange={(_, checked) => toggle(person.id, checked)}
                            slotProps={{ input: { 'aria-describedby': describedBy } }}
                          />
                        }
                      />
                      {errors[person.id] && (
                        <FormHelperText id={errorId} error>
                          {errors[person.id]}
                        </FormHelperText>
                      )}
                      {isLocked && !errors[person.id] && <FormHelperText id={helpId}>{t.notRemovable}</FormHelperText>}
                    </Stack>
                  </ListItem>
                )
              })}
            </List>
          )}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={save.isPending}>
          {es.common.cancel}
        </Button>
        <Button variant="contained" onClick={() => void submit()} disabled={save.isPending}>
          {es.common.save}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
