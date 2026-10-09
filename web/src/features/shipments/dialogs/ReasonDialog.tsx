'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { TextField } from '@mui/material'
import { useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useShipmentTransition } from '../api'
import { REASON_FIELDS, reasonSchema, toReasonBody, type ReasonValues } from '../schemas/actions'
import { ActionDialog } from './ActionDialog'
import { useActionRunner } from './useActionRunner'

const t = es.shipments
const d = t.dialogs

type Props = { action: 'fail' | 'cancel'; shipment: Shipment; onClose: () => void }

/** «Marcar fallida» (motivo obligatorio) y «Cancelar albarán» (motivo opcional). */
export function ReasonDialog({ action, shipment, onClose }: Props) {
  const required = action === 'fail'
  const form = useForm<ReasonValues>({
    shouldFocusError: false,
    resolver: zodResolver(reasonSchema(required)),
    defaultValues: { reason: '' },
  })
  const transition = useShipmentTransition(shipment.id)
  const run = useActionRunner()
  const { fieldsRef, focusFirstError } = useStepFocus()
  const message = fieldError(form.formState.errors, 'reason')

  const onSubmit = form.handleSubmit(
    values =>
      run(() => transition.mutateAsync({ action, body: toReasonBody(values) }), {
        success: t.done[action],
        setError: form.setError,
        fields: REASON_FIELDS,
        onDone: onClose,
        onFieldErrors: focusFirstError,
      }),
    focusFirstError
  )

  return (
    <ActionDialog
      title={required ? d.failTitle : d.cancelTitle}
      submitLabel={t.actions[action]}
      color={required ? 'error' : 'warning'}
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
      fieldsRef={fieldsRef}
    >
      <TextField
        label={required ? d.reason : d.reasonOptional}
        required={required}
        multiline
        minRows={3}
        {...form.register('reason')}
        error={message !== undefined}
        helperText={message}
      />
    </ActionDialog>
  )
}
