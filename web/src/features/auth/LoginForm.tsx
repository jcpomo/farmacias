'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Link as MuiLink, Stack, TextField } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { signIn } from 'next-auth/react'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { loginErrorMessage } from '@/lib/auth/loginErrors'
import { safeCallbackUrl } from '@/lib/auth/safeCallbackUrl'

import { loginSchema, type LoginInput } from './schemas'

export function LoginForm({ callbackUrl }: { callbackUrl?: string }) {
  const router = useRouter()
  const [error, setError] = useState<string | null>(null)
  const { register, handleSubmit, formState } = useForm<LoginInput>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: '', password: '' },
  })

  const onSubmit = handleSubmit(async values => {
    setError(null)
    const result = await signIn('credentials', { ...values, redirect: false })

    if (!result || result.error) {
      setError(loginErrorMessage(result?.error))

      return
    }

    // El layout de destino redirige a /platform si es super-administrador.
    router.replace(safeCallbackUrl(callbackUrl))
    router.refresh()
  })

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate>
      {error && <Alert severity="error">{error}</Alert>}
      <TextField
        label={es.auth.login.email}
        type="email"
        autoComplete="email"
        autoFocus
        {...register('email')}
        error={!!formState.errors.email}
        helperText={formState.errors.email?.message}
      />
      <TextField
        label={es.auth.login.password}
        type="password"
        autoComplete="current-password"
        {...register('password')}
        error={!!formState.errors.password}
        helperText={formState.errors.password?.message}
      />
      <Button type="submit" variant="contained" size="large" disabled={formState.isSubmitting}>
        {es.auth.login.submit}
      </Button>
      <MuiLink component={Link} href="/forgot-password" variant="body2" textAlign="center">
        {es.auth.login.forgot}
      </MuiLink>
      <MuiLink component={Link} href="/registro" variant="body2" textAlign="center">
        {es.auth.login.noAccount}
      </MuiLink>
    </Stack>
  )
}
