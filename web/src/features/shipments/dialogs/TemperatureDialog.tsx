'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { MenuItem, TextField } from '@mui/material'
import { Controller, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useAddTemperature } from '../api'
import { coolerLabel } from '../labels'
import {
  carriedCoolers,
  coolersOf,
  emptyTemperature,
  TEMPERATURE_FIELDS,
  temperatureSchema,
  toTemperatureBody,
  type TemperatureValues,
} from '../schemas/actions'
import { ActionDialog } from './ActionDialog'
import { useActionRunner } from './useActionRunner'

const t = es.shipments
const tf = t.temperatures.fields

export function TemperatureDialog({ shipment, onClose }: { shipment: Shipment; onClose: () => void }) {
  const coolers = coolersOf(shipment)
  const form = useForm<TemperatureValues>({
    shouldFocusError: false,
    resolver: zodResolver(temperatureSchema(coolers)),
    defaultValues: emptyTemperature(coolers),
  })
  const add = useAddTemperature(shipment.id)
  const run = useActionRunner()
  const { fieldsRef, focusFirstError } = useStepFocus()
  const error = (name: 'temp_celsius' | 'recorded_at' | 'notes') => fieldError(form.formState.errors, name)

  const onSubmit = form.handleSubmit(
    values =>
      run(() => add.mutateAsync(toTemperatureBody(values)), {
        success: t.temperatures.added,
        setError: form.setError,
        fields: TEMPERATURE_FIELDS,
        onDone: onClose,
        onFieldErrors: focusFirstError,
      }),
    focusFirstError
  )

  return (
    <ActionDialog
      title={t.temperatures.addTitle}
      submitLabel={t.temperatures.add}
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
      fieldsRef={fieldsRef}
    >
      <Controller
        name="cooler_type"
        control={form.control}
        render={({ field, fieldState }) => (
          <TextField
            select
            label={tf.cooler_type}
            required
            value={field.value}
            onChange={event => field.onChange(event.target.value)}
            onBlur={field.onBlur}
            inputRef={field.ref}
            error={!!fieldState.error}
            helperText={fieldState.error?.message}
          >
            {carriedCoolers(coolers).map(cooler => (
              <MenuItem key={cooler} value={cooler}>
                {coolerLabel(cooler)}
              </MenuItem>
            ))}
          </TextField>
        )}
      />
      <TextField
        label={tf.temp_celsius}
        required
        {...form.register('temp_celsius')}
        error={error('temp_celsius') !== undefined}
        helperText={error('temp_celsius')}
      />
      <TextField
        type="datetime-local"
        label={tf.recorded_at}
        {...form.register('recorded_at')}
        error={error('recorded_at') !== undefined}
        helperText={error('recorded_at') ?? t.dialogs.occurredAtHelp}
        slotProps={{ inputLabel: { shrink: true } }}
      />
      <TextField
        label={tf.notes}
        multiline
        minRows={2}
        {...form.register('notes')}
        error={error('notes') !== undefined}
        helperText={error('notes')}
      />
    </ActionDialog>
  )
}
