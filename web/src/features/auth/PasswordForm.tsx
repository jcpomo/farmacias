'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Link as MuiLink, Stack, TextField } from '@mui/material'
import Link from 'next/link'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { publicApi } from '@/lib/api/client'
import { toApiError } from '@/lib/api/errors'

import { passwordSchema, type PasswordInput } from './schemas'

type Props = { type: 'reset' | 'set'; token?: string; email?: string }

export function PasswordForm({ type, token, email }: Props) {
  const [done, setDone] = useState<string | null>(null)
  const [linkError, setLinkError] = useState<string | null>(null)
  const { register, handleSubmit, formState, setError } = useForm<PasswordInput>({
    resolver: zodResolver(passwordSchema),
    defaultValues: { password: '', password_confirmation: '' },
  })

  if (!token || !email) {
    return (
      <Stack spacing={2}>
        <Alert severity="warning">{es.auth.password.invalidLink}</Alert>
        <MuiLink component={Link} href="/forgot-password">
          {es.auth.password.requestNew}
        </MuiLink>
      </Stack>
    )
  }

  if (done) {
    return (
      <Stack spacing={2}>
        <Alert severity="success">{done}</Alert>
        <Button component={Link} href="/login" variant="contained">
          {es.auth.password.goToLogin}
        </Button>
      </Stack>
    )
  }

  const onSubmit = handleSubmit(async values => {
    setLinkError(null)

    try {
      const response = await publicApi.post<{ data: { message: string } }>('/auth/reset-password', {
        token,
        email,
        ...values,
        type,
      })
      setDone(response.data.data.message)
    } catch (error) {
      const apiError = toApiError(error)
      const tokenError = apiError.fieldErrors.token?.[0]
      const passwordError = apiError.fieldErrors.password?.[0]

      if (passwordError) setError('password', { type: 'server', message: passwordError })
      setLinkError(tokenError ?? (passwordError ? null : apiError.message))
    }
  })

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate>
      {linkError && (
        <Alert
          severity="error"
          action={
            <MuiLink component={Link} href="/forgot-password" color="inherit">
              {es.auth.password.requestNew}
            </MuiLink>
          }
        >
          {linkError}
        </Alert>
      )}
      <TextField
        id="password"
        label={es.auth.password.password}
        type="password"
        autoComplete="new-password"
        {...register('password')}
        error={!!formState.errors.password}
        helperText={formState.errors.password?.message ?? es.validation.passwordRules}
      />
      <TextField
        id="password_confirmation"
        label={es.auth.password.confirmation}
        type="password"
        autoComplete="new-password"
        {...register('password_confirmation')}
        error={!!formState.errors.password_confirmation}
        helperText={formState.errors.password_confirmation?.message}
      />
      <Button type="submit" variant="contained" size="large" disabled={formState.isSubmitting}>
        {es.auth.password.submit}
      </Button>
    </Stack>
  )
}
