'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { FormProvider, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'

import { useShipmentTransition } from '../api'
import {
  coolersOf,
  DEPART_FIELDS,
  departSchema,
  EMPTY_DEPART,
  toDepartBody,
  type DepartValues,
} from '../schemas/actions'
import { ActionDialog } from './ActionDialog'
import { MomentAndTemperatures } from './MomentAndTemperatures'
import { useActionRunner } from './useActionRunner'

const t = es.shipments

export function DepartDialog({ shipment, onClose }: { shipment: Shipment; onClose: () => void }) {
  const coolers = coolersOf(shipment)
  const form = useForm<DepartValues>({
    shouldFocusError: false,
    resolver: zodResolver(departSchema(coolers)),
    defaultValues: EMPTY_DEPART,
  })
  const transition = useShipmentTransition(shipment.id)
  const run = useActionRunner()
  const { fieldsRef, focusFirstError } = useStepFocus()

  const onSubmit = form.handleSubmit(
    values =>
      run(() => transition.mutateAsync({ action: 'depart', body: toDepartBody(values, coolers) }), {
        success: t.done.depart,
        setError: form.setError,
        fields: DEPART_FIELDS,
        onDone: onClose,
        onFieldErrors: focusFirstError,
      }),
    focusFirstError
  )

  return (
    <FormProvider {...form}>
      <ActionDialog
        title={t.dialogs.departTitle}
        submitLabel={t.actions.depart}
        submitting={form.formState.isSubmitting}
        onClose={onClose}
        onSubmit={onSubmit}
        fieldsRef={fieldsRef}
      >
        <MomentAndTemperatures coolers={coolers} />
      </ActionDialog>
    </FormProvider>
  )
}
