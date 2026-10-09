'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import {
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  MenuItem,
  Stack,
  TextField,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { Controller, useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { ApiError, toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { CenterInvitationWithUrl } from '@/lib/api/types'

import { useCreateCenterInvitation } from './api'
import { InvitationLink } from './InvitationLink'
import {
  collapseIndexedErrors,
  emptyInvite,
  INVITE_FIELDS,
  inviteSchema,
  toInvitePayload,
  type InviteInput,
} from './schemas'

const t = es.centerInvitations

/** Se monta al abrirlo (InviteCenterButton): al cerrarlo se desmonta y el enlace mostrado desaparece. */
export function InviteCenterDialog({ onClose }: { onClose: () => void }) {
  const { data: session } = useSession()
  const pharmacies = session?.account?.pharmacies ?? []
  const create = useCreateCenterInvitation()
  const { enqueueSnackbar } = useSnackbar()
  const [created, setCreated] = useState<CenterInvitationWithUrl | null>(null)
  const { control, register, handleSubmit, setError, formState } = useForm<InviteInput>({
    resolver: zodResolver(inviteSchema),
    defaultValues: emptyInvite(pharmacies),
  })
  const pharmacyName = (id: number) => pharmacies.find(pharmacy => pharmacy.id === id)?.name ?? es.common.idRef(id)

  const onSubmit = handleSubmit(async values => {
    try {
      setCreated(await create.mutateAsync(toInvitePayload(values)))
    } catch (error) {
      const apiError = toApiError(error)
      const byField = new ApiError(
        apiError.status,
        apiError.code,
        apiError.message,
        collapseIndexedErrors(apiError.fieldErrors)
      )

      if (!applyFieldErrors(byField, setError, INVITE_FIELDS)) {
        enqueueSnackbar(apiError.status === 429 ? t.tooMany : apiError.message, { variant: 'error' })
      }
    }
  })

  return (
    <Dialog open onClose={formState.isSubmitting ? undefined : onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{created ? t.linkTitle : t.dialogTitle}</DialogTitle>
      {created ? (
        <>
          <DialogContent>
            <InvitationLink url={created.url} email={created.email} />
          </DialogContent>
          <DialogActions>
            <Button onClick={onClose}>{t.close}</Button>
          </DialogActions>
        </>
      ) : (
        <form onSubmit={onSubmit} noValidate>
          <DialogContent>
            <Stack spacing={2}>
              <DialogContentText>{t.dialogIntro}</DialogContentText>
              <Controller
                name="pharmacy_ids"
                control={control}
                render={({ field, fieldState }) => (
                  <TextField
                    select
                    label={t.pharmacies}
                    value={field.value}
                    onChange={event => {
                      const value: unknown = event.target.value
                      field.onChange(
                        Array.isArray(value) ? value.map(Number) : String(value).split(',').filter(Boolean).map(Number)
                      )
                    }}
                    onBlur={field.onBlur}
                    inputRef={field.ref}
                    error={!!fieldState.error}
                    helperText={fieldState.error?.message}
                    slotProps={{
                      select: {
                        multiple: true,
                        renderValue: selected => (selected as number[]).map(pharmacyName).join(', '),
                      },
                    }}
                  >
                    {pharmacies.map(pharmacy => (
                      <MenuItem key={pharmacy.id} value={pharmacy.id}>
                        {pharmacy.name}
                      </MenuItem>
                    ))}
                  </TextField>
                )}
              />
              <TextField
                label={t.email}
                type="email"
                {...register('email')}
                error={!!formState.errors.email}
                helperText={formState.errors.email?.message ?? t.emailHelp}
              />
            </Stack>
          </DialogContent>
          <DialogActions>
            <Button onClick={onClose} disabled={formState.isSubmitting}>
              {es.common.cancel}
            </Button>
            <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
              {t.create}
            </Button>
          </DialogActions>
        </form>
      )}
    </Dialog>
  )
}
