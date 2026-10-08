'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Card, CardContent, Stack, TextField, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

import { useChangePassword } from './api'
import { PASSWORD_CHANGE_FIELDS, passwordChangeSchema, type PasswordChangeInput } from './schemas'

const t = es.profile
const empty: PasswordChangeInput = { current_password: '', password: '', password_confirmation: '' }

export function PasswordChangeForm() {
  const { enqueueSnackbar } = useSnackbar()
  const change = useChangePassword()
  const { register, handleSubmit, formState, setError, reset } = useForm<PasswordChangeInput>({
    resolver: zodResolver(passwordChangeSchema),
    defaultValues: empty,
  })

  const onSubmit = handleSubmit(async values => {
    try {
      await change.mutateAsync(values)
      reset(empty)
      enqueueSnackbar(t.passwordChanged, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.status === 429) enqueueSnackbar(t.passwordThrottled, { variant: 'error' })
      else if (!applyFieldErrors(apiError, setError, PASSWORD_CHANGE_FIELDS))
        enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  return (
    <Card component="form" onSubmit={onSubmit} noValidate>
      <CardContent>
        <Typography variant="h3" mb={2}>
          {t.password}
        </Typography>
        <Stack spacing={2} maxWidth={420}>
          <TextField
            id="current_password"
            label={t.currentPassword}
            type="password"
            autoComplete="current-password"
            {...register('current_password')}
            error={!!formState.errors.current_password}
            helperText={formState.errors.current_password?.message}
          />
          <TextField
            id="new_password"
            label={t.newPassword}
            type="password"
            autoComplete="new-password"
            {...register('password')}
            error={!!formState.errors.password}
            helperText={formState.errors.password?.message ?? es.validation.passwordRules}
          />
          <TextField
            id="new_password_confirmation"
            label={t.confirmation}
            type="password"
            autoComplete="new-password"
            {...register('password_confirmation')}
            error={!!formState.errors.password_confirmation}
            helperText={formState.errors.password_confirmation?.message}
          />
          <Stack direction="row" justifyContent="flex-end">
            <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
              {t.changePassword}
            </Button>
          </Stack>
        </Stack>
      </CardContent>
    </Card>
  )
}
