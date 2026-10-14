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
import { challengeFromError } from '@/lib/auth/twoFactor'

import { loginSchema, type LoginInput } from './schemas'
import { TwoFactorChallengeForm } from './TwoFactorChallengeForm'

export function LoginForm({ callbackUrl }: { callbackUrl?: string }) {
  const router = useRouter()
  const [challenge, setChallenge] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  const finish = () => {
    // El layout de destino redirige a /platform si es super-administrador y a /configurar-verificacion si la
    // verificación es obligatoria y aún no está activada.
    router.replace(safeCallbackUrl(callbackUrl))
    router.refresh()
  }

  if (challenge) {
    return (
      <TwoFactorChallengeForm
        challenge={challenge}
        onSuccess={finish}
        onRestart={message => {
          setChallenge(null)
          setError(message)
        }}
      />
    )
  }

  return <CredentialsForm error={error} onError={setError} onChallenge={setChallenge} onSuccess={finish} />
}

type CredentialsProps = {
  error: string | null
  onError: (message: string | null) => void
  onChallenge: (challenge: string) => void
  onSuccess: () => void
}

function CredentialsForm({ error, onError, onChallenge, onSuccess }: CredentialsProps) {
  const { register, handleSubmit, formState } = useForm<LoginInput>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: '', password: '' },
  })

  const onSubmit = handleSubmit(async values => {
    onError(null)
    const result = await signIn('credentials', { ...values, redirect: false })

    if (result && !result.error) {
      onSuccess()

      return
    }

    const challenge = challengeFromError(result?.error)

    if (challenge) onChallenge(challenge)
    else onError(loginErrorMessage(result?.error))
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
