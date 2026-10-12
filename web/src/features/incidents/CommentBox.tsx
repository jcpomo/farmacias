'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Box, Button, Stack } from '@mui/material'
import { useSnackbar } from 'notistack'
import { Controller, useForm } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Incident } from '@/lib/api/types'

import { useCreateIncidentComment } from './api'
import { AttachmentPicker } from './AttachmentPicker'
import { RichTextEditor } from './editor/RichTextEditor'
import { applyIncidentErrors, COMMENT_FIELDS, commentSchema, type CommentValues } from './schemas'

const t = es.incidents.comments

/** Caja al final de la línea de tiempo (spec §6.4): editor con menciones del centro, adjuntos y «Comentar». */
export function CommentBox({ incident }: { incident: Incident }) {
  const { enqueueSnackbar } = useSnackbar()
  const create = useCreateIncidentComment(incident.id)
  const form = useForm<CommentValues>({
    shouldFocusError: false,
    resolver: zodResolver(commentSchema),
    defaultValues: { body: '', attachments: [] },
  })
  const { fieldsRef, focusFirstError } = useStepFocus()
  const busy = form.formState.isSubmitting

  const onSubmit = form.handleSubmit(async values => {
    try {
      await create.mutateAsync(values)
      form.reset()
      enqueueSnackbar(t.added, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'CANCELED') return
      // `INVALID_TRANSITION` (la resolvieron entre medias): aviso; la ficha se vuelve a pedir y la caja desaparece.
      if (applyIncidentErrors(apiError, form.setError, COMMENT_FIELDS, values.attachments)) focusFirstError()
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  }, focusFirstError)

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate aria-label={t.formLabel}>
      <Stack ref={fieldsRef} spacing={2}>
        <Controller
          control={form.control}
          name="body"
          render={({ field, fieldState }) => (
            <RichTextEditor
              label={t.label}
              value={field.value}
              onChange={field.onChange}
              onBlur={field.onBlur}
              error={fieldState.error?.message}
              disabled={busy}
              mentionCenterId={incident.center.id}
            />
          )}
        />
        <Controller
          control={form.control}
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
      <Box>
        <Button type="submit" variant="contained" disabled={busy}>
          {t.submit}
        </Button>
      </Box>
    </Stack>
  )
}
