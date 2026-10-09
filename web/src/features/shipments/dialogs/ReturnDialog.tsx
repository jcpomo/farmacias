'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Checkbox, FormControl, FormControlLabel, FormGroup, FormHelperText, FormLabel, TextField } from '@mui/material'
import { Controller, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useShipmentTransition } from '../api'
import { RETURN_FIELDS, returnSchema, toReturnBody, type ReturnValues } from '../schemas/actions'
import { ActionDialog } from './ActionDialog'
import { useActionRunner } from './useActionRunner'

const t = es.shipments
const d = t.dialogs

export function ReturnDialog({ shipment, onClose }: { shipment: Shipment; onClose: () => void }) {
  const form = useForm<ReturnValues>({
    shouldFocusError: false,
    resolver: zodResolver(returnSchema),
    defaultValues: { reason: '', returned_item_ids: [] },
  })
  const transition = useShipmentTransition(shipment.id)
  const run = useActionRunner()
  const { fieldsRef, focusFirstError } = useStepFocus()
  const message = fieldError(form.formState.errors, 'reason')

  const onSubmit = form.handleSubmit(
    values =>
      run(() => transition.mutateAsync({ action: 'return', body: toReturnBody(values) }), {
        success: t.done.return,
        setError: form.setError,
        fields: RETURN_FIELDS,
        fieldKey: key => key.replace(/^returned_item_ids\.\d+$/, 'returned_item_ids'),
        onDone: onClose,
        onFieldErrors: focusFirstError,
      }),
    focusFirstError
  )

  return (
    <ActionDialog
      title={d.returnTitle}
      submitLabel={t.actions.return}
      color="warning"
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
      fieldsRef={fieldsRef}
    >
      <TextField
        label={d.reason}
        required
        multiline
        minRows={3}
        {...form.register('reason')}
        error={message !== undefined}
        helperText={message}
      />
      {shipment.items.length > 0 && (
        <Controller
          name="returned_item_ids"
          control={form.control}
          render={({ field, fieldState }) => (
            <FormControl component="fieldset" error={!!fieldState.error}>
              <FormLabel component="legend">{d.returnedItems}</FormLabel>
              <FormHelperText sx={{ mx: 0 }}>{fieldState.error?.message ?? d.returnedItemsHelp}</FormHelperText>
              <FormGroup>
                {shipment.items.map(item => (
                  <FormControlLabel
                    key={item.id}
                    label={`${item.name} × ${item.quantity}`}
                    control={
                      <Checkbox
                        slotProps={{ input: { 'aria-invalid': fieldState.error ? true : undefined } }}
                        checked={field.value.includes(item.id)}
                        onChange={(_, checked) =>
                          field.onChange(checked ? [...field.value, item.id] : field.value.filter(id => id !== item.id))
                        }
                      />
                    }
                  />
                ))}
              </FormGroup>
            </FormControl>
          )}
        />
      )}
    </ActionDialog>
  )
}
