'use client'

import AttachFileOutlined from '@mui/icons-material/AttachFileOutlined'
import { Box, Button, Card, CardContent, LinearProgress, Stack, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useRef } from 'react'

import { ACCEPT_ATTRIBUTE, checkFile } from '@/features/files/rules'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Incident } from '@/lib/api/types'

import { useAddIncidentAttachments } from './api'
import { AttachmentList } from './AttachmentList'
import { MAX_ATTACHMENTS } from './labels'
import { remapAttachmentErrors } from './schemas'

const t = es.incidents.attachments

/** Adjuntos de la incidencia (spec §6.4). Con `abilities.update`, «Añadir adjuntos» (hasta 10 en total) y borrar. */
export function IncidentAttachments({ incident }: { incident: Incident }) {
  const { enqueueSnackbar } = useSnackbar()
  const add = useAddIncidentAttachments(incident.id)
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)
  const canEdit = incident.abilities.update
  const room = MAX_ATTACHMENTS - incident.attachments.length

  const upload = async (selected: File[]) => {
    const accepted = selected.filter(file => {
      const problem = checkFile(file)

      if (problem)
        enqueueSnackbar(problem === 'type' ? es.files.invalidType(file.name) : es.files.tooLarge(file.name), {
          variant: 'error',
        })

      return problem === null
    })

    if (accepted.length === 0) return
    if (accepted.length > room) {
      enqueueSnackbar(t.room(room), { variant: 'warning' })
      return
    }

    try {
      await add.mutateAsync(accepted)
      enqueueSnackbar(t.added(accepted.length), { variant: 'success' })
    } catch (error) {
      const apiError = remapAttachmentErrors(toApiError(error), accepted)
      enqueueSnackbar(apiError.fieldErrors.attachments?.join(' ') ?? apiError.message, { variant: 'error' })
    }
  }

  return (
    <Card component="section" aria-labelledby="incident-attachments-title">
      <CardContent>
        <Stack spacing={2}>
          <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={2}>
            <Typography id="incident-attachments-title" variant="h3" component="h2">
              {t.title}
            </Typography>
            {canEdit && (
              <Box>
                <Button
                  variant="outlined"
                  size="small"
                  startIcon={<AttachFileOutlined />}
                  disabled={room <= 0 || add.isPending}
                  onClick={() => inputRef.current?.click()}
                >
                  {t.add}
                </Button>
                <input
                  ref={inputRef}
                  hidden
                  type="file"
                  multiple
                  accept={ACCEPT_ATTRIBUTE}
                  aria-label={t.add}
                  onChange={event => {
                    const selected = Array.from(event.target.files ?? [])
                    event.target.value = ''
                    void upload(selected)
                  }}
                />
              </Box>
            )}
          </Stack>
          {canEdit && room <= 0 && (
            <Typography variant="body2" color="text.secondary">
              {t.full(MAX_ATTACHMENTS)}
            </Typography>
          )}
          {add.isPending && <LinearProgress aria-label={t.adding} />}
          {incident.attachments.length === 0 ? (
            <Typography color="text.secondary">{t.empty}</Typography>
          ) : (
            <AttachmentList incidentId={incident.id} files={incident.attachments} canDelete={canEdit} />
          )}
        </Stack>
      </CardContent>
    </Card>
  )
}
