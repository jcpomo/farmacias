'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Controller, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { ActionDialog } from '@/features/shipments/dialogs/ActionDialog'
import { useActionRunner } from '@/features/shipments/dialogs/useActionRunner'
import { es } from '@/i18n/es'
import type { IncidentTimelineEntry } from '@/lib/api/types'

import { useUpdateIncidentComment } from '../api'
import { RichTextEditor } from '../editor/RichTextEditor'
import { EDIT_COMMENT_FIELDS, editCommentSchema, type EditCommentValues } from '../schemas'

import { closingWhenStale } from './stale'

const t = es.incidents.comments

type Props = { incidentId: number; centerId: number; entry: IncidentTimelineEntry; onClose: () => void }

/**
 * Editar un comentario (autor en sus 15 minutos o `incidents.update`). Fuera de plazo la API responde 403 `FORBIDDEN`
 * con el motivo (o 422 `INVALID_TRANSITION` si la resolvieron): el diálogo se cierra, se avisa con ese mensaje y la
 * ficha se vuelve a pedir (sin «Editar»).
 */
export function EditCommentDialog({ incidentId, centerId, entry, onClose }: Props) {
  const form = useForm<EditCommentValues>({
    shouldFocusError: false,
    resolver: zodResolver(editCommentSchema),
    defaultValues: { body: entry.body ?? '' },
  })
  const update = useUpdateIncidentComment(incidentId)
  const run = useActionRunner()
  const { fieldsRef, focusFirstError } = useStepFocus()

  const onSubmit = form.handleSubmit(
    values =>
      run(
        closingWhenStale(() => update.mutateAsync({ commentId: entry.id, body: values.body }), onClose),
        {
          success: t.updated,
          setError: form.setError,
          fields: EDIT_COMMENT_FIELDS,
          onDone: onClose,
          onFieldErrors: focusFirstError,
        }
      ),
    focusFirstError
  )

  return (
    <ActionDialog
      title={t.editTitle}
      submitLabel={es.common.save}
      submitting={form.formState.isSubmitting}
      onClose={onClose}
      onSubmit={onSubmit}
      fieldsRef={fieldsRef}
    >
      <Controller
        control={form.control}
        name="body"
        render={({ field, fieldState }) => (
          <RichTextEditor
            label={t.label}
            required
            value={field.value}
            onChange={field.onChange}
            onBlur={field.onBlur}
            error={fieldState.error?.message}
            autoFocus
            mentionCenterId={centerId}
          />
        )}
      />
    </ActionDialog>
  )
}
