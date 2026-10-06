'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Link as MuiLink, Stack, TextField } from '@mui/material'
import Link from 'next/link'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { publicApi } from '@/lib/api/client'
import { toApiError } from '@/lib/api/errors'

import { forgotSchema, type ForgotInput } from './schemas'

export function ForgotPasswordForm() {
  const [result, setResult] = useState<{ ok: boolean; message: string } | null>(null)
  const { register, handleSubmit, formState } = useForm<ForgotInput>({
    resolver: zodResolver(forgotSchema),
    defaultValues: { email: '' },
  })

  const onSubmit = handleSubmit(async values => {
    try {
      const response = await publicApi.post<{ data: { message: string } }>('/auth/forgot-password', values)
      setResult({ ok: true, message: response.data.data.message })
    } catch (error) {
      setResult({ ok: false, message: toApiError(error).message })
    }
  })

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate>
      {result && <Alert severity={result.ok ? 'success' : 'error'}>{result.message}</Alert>}
      <TextField
        label={es.auth.login.email}
        type="email"
        autoComplete="email"
        {...register('email')}
        error={!!formState.errors.email}
        helperText={formState.errors.email?.message}
      />
      <Button type="submit" variant="contained" size="large" disabled={formState.isSubmitting}>
        {es.auth.forgot.submit}
      </Button>
      <MuiLink component={Link} href="/login" variant="body2" textAlign="center">
        {es.auth.forgot.backToLogin}
      </MuiLink>
    </Stack>
  )
}
