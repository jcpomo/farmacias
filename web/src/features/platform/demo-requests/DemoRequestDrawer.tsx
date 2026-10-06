'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Divider, Drawer, MenuItem, Stack, TextField, Typography } from '@mui/material'
import Link from 'next/link'
import { useSnackbar } from 'notistack'
import { Controller, useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { DemoRequest } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { useUpdateDemoRequest } from './api'
import { demoRequestUpdateSchema, EDITABLE_DEMO_STATUSES, type DemoRequestUpdateInput } from './schemas'

const t = es.platform.demoRequests

function Row({ label, value }: { label: string; value: string | number | null }) {
  return (
    <Stack>
      <Typography variant="caption" color="text.secondary">
        {label}
      </Typography>
      <Typography sx={{ whiteSpace: 'pre-wrap' }}>{value ?? es.common.empty}</Typography>
    </Stack>
  )
}

export function DemoRequestDrawer({ demo, onClose }: { demo: DemoRequest; onClose: () => void }) {
  const { enqueueSnackbar } = useSnackbar()
  const update = useUpdateDemoRequest(demo.id)
  const converted = demo.status === 'converted'
  const { control, register, handleSubmit, formState, setError } = useForm<DemoRequestUpdateInput>({
    resolver: zodResolver(demoRequestUpdateSchema),
    // Una solicitud convertida no puede cambiar de estado (la API responde INVALID_TRANSITION); solo se editan las notas.
    defaultValues: {
      status: demo.status === 'converted' ? 'contacted' : demo.status,
      internal_notes: demo.internal_notes ?? '',
    },
  })

  const onSubmit = handleSubmit(async values => {
    try {
      await update.mutateAsync(converted ? { internal_notes: values.internal_notes } : values)
      enqueueSnackbar(t.updated, { variant: 'success' })
      onClose()
    } catch (error) {
      const apiError = toApiError(error)
      if (!applyFieldErrors(apiError, setError, ['status', 'internal_notes']))
        enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  return (
    <Drawer anchor="right" open onClose={onClose} slotProps={{ paper: { sx: { width: { xs: '100%', sm: 440 } } } }}>
      <Stack component="form" onSubmit={onSubmit} spacing={2} p={3} noValidate>
        <Typography variant="h2">{demo.pharmacy_name}</Typography>
        <Typography variant="body2" color="text.secondary">
          {formatDateTime(demo.created_at)}
        </Typography>
        <Row label={t.contactName} value={demo.contact_name} />
        <Row label={t.email} value={demo.email} />
        <Row label={t.phone} value={demo.phone} />
        <Row label={t.province} value={demo.province} />
        <Row label={t.numPharmacies} value={demo.num_pharmacies} />
        <Row label={t.message} value={demo.message} />
        <Divider />
        {converted ? (
          <Typography color="success.main">{t.status.converted}</Typography>
        ) : (
          <Controller
            name="status"
            control={control}
            render={({ field, fieldState }) => (
              <TextField
                select
                label={es.common.status}
                value={field.value}
                onChange={field.onChange}
                onBlur={field.onBlur}
                inputRef={field.ref}
                error={!!fieldState.error}
                helperText={fieldState.error?.message}
              >
                {EDITABLE_DEMO_STATUSES.map(status => (
                  <MenuItem key={status} value={status}>
                    {t.status[status]}
                  </MenuItem>
                ))}
              </TextField>
            )}
          />
        )}
        <TextField
          label={t.internalNotes}
          multiline
          minRows={3}
          {...register('internal_notes')}
          error={!!formState.errors.internal_notes}
          helperText={formState.errors.internal_notes?.message}
        />
        <Stack direction="row" spacing={1} justifyContent="space-between">
          <Button component={Link} href={`/platform/tenants/new?demo=${demo.id}`} disabled={converted}>
            {t.convert}
          </Button>
          <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
            {es.common.save}
          </Button>
        </Stack>
      </Stack>
    </Drawer>
  )
}
