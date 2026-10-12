'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, MenuItem, Stack, TextField, Typography } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { Controller, useForm, useWatch } from 'react-hook-form'

import type { CenterChoice } from '@/features/centers/api'
import { useStepFocus } from '@/features/centers/useStepFocus'
import { useUnsavedChangesGuard } from '@/features/centers/useUnsavedChangesGuard'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Incident } from '@/lib/api/types'
import { todayDate } from '@/lib/dateTime'

import { useCreateIncident, useUpdateIncident } from './api'
import { AttachmentPicker } from './AttachmentPicker'
import { RichTextEditor } from './editor/RichTextEditor'
import {
  applyIncidentErrors,
  INCIDENT_FIELDS,
  incidentFormSchema,
  toIncidentPayload,
  toNewIncidentPayload,
  type IncidentFormValues,
} from './schemas'

const t = es.incidents
const f = t.fields

type Props = {
  defaultValues: IncidentFormValues
  /** Alta: centros que se pueden elegir. */
  centers?: CenterChoice[]
  /** Edición: la incidencia (el centro no cambia y los adjuntos se gestionan en la ficha). */
  incident?: Incident
}

/** Alta y edición (spec §6.2): centro, fecha (no futura), título, descripción y, solo en el alta, adjuntos. */
export function IncidentForm({ defaultValues, centers = [], incident }: Props) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const create = useCreateIncident()
  const update = useUpdateIncident(incident?.id ?? 0)
  const form = useForm<IncidentFormValues>({
    resolver: zodResolver(incidentFormSchema),
    defaultValues,
    // RHF enfocaría el input oculto del desplegable: el foco lo pone `useStepFocus` en el primer `aria-invalid`.
    shouldFocusError: false,
  })
  const { control, register, handleSubmit, setError, formState } = form
  const [saved, setSaved] = useState(false)
  const { fieldsRef, focusFirstError } = useStepFocus()
  const centerId = useWatch({ control, name: 'center_id' })
  // Máximo del campo de fecha: se calcula al montar (no en cada render).
  const [today] = useState(todayDate)

  useUnsavedChangesGuard(formState.isDirty && !saved, t.unsavedConfirm)

  const onSubmit = handleSubmit(async values => {
    try {
      const result = incident
        ? await update.mutateAsync(toIncidentPayload(values))
        : await create.mutateAsync(toNewIncidentPayload(values))
      setSaved(true)
      enqueueSnackbar(incident ? t.updated : t.created(result.code), { variant: 'success' })
      router.push(`/incidencias/${result.id}`)
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'CANCELED') return
      // 422 en campos (también «No puedes mencionar a este usuario» en la descripción y los de adjuntos); si no hay
      // ninguno (INVALID_TRANSITION: la resolvieron entre medias), aviso con el mensaje de la API.
      if (applyIncidentErrors(apiError, setError, INCIDENT_FIELDS, values.attachments)) focusFirstError()
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  }, focusFirstError)

  // Tras guardar, hasta que termina la navegación, no se puede volver a enviar (duplicaría el alta).
  const busy = formState.isSubmitting || saved
  const errors = formState.errors

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      <Stack ref={fieldsRef} spacing={3}>
        {incident ? (
          <Stack spacing={0.5}>
            <Typography variant="body2" color="text.secondary">
              {f.center_id}
            </Typography>
            <Typography>{incident.center.name}</Typography>
          </Stack>
        ) : (
          <Controller
            control={control}
            name="center_id"
            render={({ field, fieldState }) => (
              <TextField
                select
                required
                fullWidth
                label={f.center_id}
                value={field.value}
                onChange={event => field.onChange(event.target.value)}
                onBlur={field.onBlur}
                inputRef={field.ref}
                error={fieldState.error !== undefined}
                helperText={fieldState.error?.message}
              >
                {centers.map(center => (
                  <MenuItem key={center.id} value={String(center.id)}>
                    {center.nombre_centro}
                  </MenuItem>
                ))}
              </TextField>
            )}
          />
        )}
        <TextField
          type="date"
          required
          label={f.incident_date}
          {...register('incident_date')}
          error={errors.incident_date !== undefined}
          helperText={errors.incident_date?.message}
          slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: today } }}
          sx={{ maxWidth: 220 }}
        />
        <TextField
          required
          label={f.title}
          {...register('title')}
          error={errors.title !== undefined}
          helperText={errors.title?.message ?? f.titleHelp}
          slotProps={{ htmlInput: { maxLength: 160 } }}
        />
        <Controller
          control={control}
          name="description"
          render={({ field, fieldState }) => (
            <RichTextEditor
              label={f.description}
              required
              value={field.value}
              onChange={field.onChange}
              onBlur={field.onBlur}
              error={fieldState.error?.message}
              mentionCenterId={centerId === '' ? null : Number(centerId)}
            />
          )}
        />
        {!incident && (
          <Stack spacing={1}>
            <Typography variant="body2" color="text.secondary">
              {f.attachments}
            </Typography>
            <Controller
              control={control}
              name="attachments"
              render={({ field, fieldState }) => (
                <AttachmentPicker
                  files={field.value}
                  onChange={field.onChange}
                  error={fieldState.error?.message}
                  disabled={busy}
                />
              )}
            />
          </Stack>
        )}
      </Stack>
      <Stack direction={{ xs: 'column-reverse', sm: 'row' }} justifyContent="flex-end" spacing={2}>
        <Button component={Link} href={incident ? `/incidencias/${incident.id}` : '/incidencias'}>
          {es.common.cancel}
        </Button>
        <Button type="submit" variant="contained" disabled={busy}>
          {incident ? t.saveChanges : t.create}
        </Button>
      </Stack>
    </Stack>
  )
}
