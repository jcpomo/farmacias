'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import AddAPhotoOutlined from '@mui/icons-material/AddAPhotoOutlined'
import { Box, Button, FormHelperText, Stack, TextField, Typography } from '@mui/material'
import { useId, useRef } from 'react'
import { Controller, FormProvider, useForm, useWatch } from 'react-hook-form'

import { useStepFocus } from '@/features/centers/useStepFocus'
import { es } from '@/i18n/es'
import type { Shipment } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useShipmentTransition } from '../api'
import {
  coolersOf,
  DELIVER_FIELDS,
  deliverSchema,
  EMPTY_DELIVER,
  PHOTO_ACCEPT,
  toDeliverFormData,
  type DeliverValues,
} from '../schemas/actions'
import { SignaturePad } from '../SignaturePad'
import { ActionDialog } from './ActionDialog'
import { MomentAndTemperatures } from './MomentAndTemperatures'
import { useActionRunner } from './useActionRunner'

const t = es.shipments
const d = t.dialogs

export function DeliverDialog({ shipment, onClose }: { shipment: Shipment; onClose: () => void }) {
  const coolers = coolersOf(shipment)
  const form = useForm<DeliverValues>({
    shouldFocusError: false,
    resolver: zodResolver(deliverSchema(coolers)),
    defaultValues: EMPTY_DELIVER,
  })
  const { register, control, formState, setValue } = form
  const photo = useWatch({ control, name: 'photo' })
  const photoErrorId = useId()
  const photoInput = useRef<HTMLInputElement>(null)
  const transition = useShipmentTransition(shipment.id)
  const run = useActionRunner()
  const { fieldsRef, focusFirstError } = useStepFocus()
  const error = (name: 'signer_name' | 'signer_id_document' | 'photo') => fieldError(formState.errors, name)

  const onSubmit = form.handleSubmit(
    values =>
      run(() => transition.mutateAsync({ action: 'deliver', body: toDeliverFormData(values, coolers) }), {
        success: t.done.deliver,
        setError: form.setError,
        fields: DELIVER_FIELDS,
        onDone: onClose,
        onFieldErrors: focusFirstError,
      }),
    focusFirstError
  )

  return (
    <FormProvider {...form}>
      <ActionDialog
        title={d.deliverTitle}
        submitLabel={t.actions.deliver}
        color="success"
        submitting={formState.isSubmitting}
        onClose={onClose}
        onSubmit={onSubmit}
        fieldsRef={fieldsRef}
      >
        <TextField
          label={d.signerName}
          required
          {...register('signer_name')}
          error={error('signer_name') !== undefined}
          helperText={error('signer_name')}
        />
        <TextField
          label={d.signerId}
          {...register('signer_id_document')}
          error={error('signer_id_document') !== undefined}
          helperText={error('signer_id_document')}
        />
        <MomentAndTemperatures coolers={coolers} />
        <Controller
          name="signature"
          control={control}
          render={({ field, fieldState }) => (
            <SignaturePad label={d.signature} onChange={field.onChange} error={fieldState.error?.message} />
          )}
        />
        <Box>
          <Typography variant="body2" color="text.secondary" mb={1}>
            {d.photo}
          </Typography>
          <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
            <Button
              variant="outlined"
              startIcon={<AddAPhotoOutlined />}
              onClick={() => photoInput.current?.click()}
              aria-invalid={error('photo') ? true : undefined}
              aria-describedby={error('photo') ? photoErrorId : undefined}
            >
              {d.choosePhoto}
            </Button>
            {photo && (
              <>
                <Typography variant="body2">{photo.name}</Typography>
                <Button size="small" onClick={() => setValue('photo', null, { shouldValidate: true })}>
                  {d.removePhoto}
                </Button>
              </>
            )}
          </Stack>
          <input
            ref={photoInput}
            hidden
            type="file"
            accept={PHOTO_ACCEPT}
            aria-label={d.choosePhoto}
            onChange={event => {
              const file = event.target.files?.[0] ?? null
              event.target.value = ''
              setValue('photo', file, { shouldValidate: true })
            }}
          />
          {error('photo') && (
            <FormHelperText error id={photoErrorId}>
              {error('photo')}
            </FormHelperText>
          )}
        </Box>
      </ActionDialog>
    </FormProvider>
  )
}
