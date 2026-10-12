'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Controller, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { ActionDialog } from '@/features/shipments/dialogs/ActionDialog'
import { useActionRunner } from '@/features/shipments/dialogs/useActionRunner'
import { es } from '@/i18n/es'
import type { Incident } from '@/lib/api/types'

import { useIncidentTransition } from '../api'
import { RichTextEditor } from '../editor/RichTextEditor'
import { RESOLVE_FIELDS, resolveSchema, type ResolveValues } from '../schemas'

import { closingWhenStale } from './stale'

const t = es.incidents

/**
 * «Resolver» con notas obligatorias (spec §6.4). Un 422 en `resolution_notes` se pinta en el editor. Un
 * `INVALID_TRANSITION` (otro la resolvió entre medias) cierra el diálogo, se avisa con el mensaje de la API y la ficha
 * se vuelve a pedir (`useIncidentTransition`).
 */
export function ResolveDialog({ incident, onClose }: { incident: Incident; onClose: () => void }) {
  const form = useForm<ResolveValues>({
    shouldFocusError: false,
    resolver: zodResolver(resolveSchema),
    defaultValues: { resolution_notes: '' },
  })
  const transition = useIncidentTransition(incident.id)
  const run = useActionRunner()
  const { fieldsRef, focusFirstError } = useStepFocus()

  const onSubmit = form.handleSubmit(
    values =>
      run(
        closingWhenStale(() => transition.mutateAsync({ action: 'resolve', body: values }), onClose),
        {
          success: t.done.resolve,
          setError: form.setError,
          fields: RESOLVE_FIELDS,
          onDone: onClose,
          onFieldErrors: focusFirstError,
        }
      ),
    focusFirstError
  )

  return (
    <ActionDialog
      title={t.resolveTitle}
      submitLabel={t.actions.resolve}
      color="success"
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
      fieldsRef={fieldsRef}
    >
      <Controller
        control={form.control}
        name="resolution_notes"
        render={({ field, fieldState }) => (
          <RichTextEditor
            label={t.resolutionNotes}
            required
            value={field.value}
            onChange={field.onChange}
            onBlur={field.onBlur}
            error={fieldState.error?.message}
            autoFocus
          />
        )}
      />
    </ActionDialog>
  )
}
