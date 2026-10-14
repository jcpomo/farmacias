'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Stack, TextField, Typography } from '@mui/material'
import { signIn } from 'next-auth/react'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { loginErrorMessage } from '@/lib/auth/loginErrors'

import { recoveryCodeSchema, totpCodeSchema, type TwoFactorCodeInput } from './schemas'

const t = es.auth.twoFactor

type Mode = 'app' | 'recovery'

type Props = {
  challenge: string
  onSuccess: () => void
  /** Vuelve al formulario de email y contraseña, con un aviso (reto caducado) o sin él («Volver al acceso»). */
  onRestart: (message: string | null) => void
}

/** Segundo paso del login (contrato 7A-1): código de la app o de recuperación contra `POST /auth/two-factor`. */
export function TwoFactorChallengeForm({ challenge, onSuccess, onRestart }: Props) {
  const [mode, setMode] = useState<Mode>('app')

  // Un formulario por modo (`key`): cada uno con su esquema y sin arrastrar lo escrito en el otro.
  return (
    <ChallengeCodeForm
      key={mode}
      mode={mode}
      challenge={challenge}
      onSuccess={onSuccess}
      onRestart={onRestart}
      onSwitch={setMode}
    />
  )
}

function ChallengeCodeForm({
  mode,
  challenge,
  onSuccess,
  onRestart,
  onSwitch,
}: Props & { mode: Mode; onSwitch: (mode: Mode) => void }) {
  const [error, setError] = useState<string | null>(null)
  const recovery = mode === 'recovery'
  const form = useForm<TwoFactorCodeInput>({
    resolver: zodResolver(recovery ? recoveryCodeSchema : totpCodeSchema),
    defaultValues: { code: '' },
  })

  const onSubmit = form.handleSubmit(async ({ code }) => {
    setError(null)
    const result = await signIn('two-factor', {
      challenge,
      ...(recovery ? { recovery_code: code } : { code }),
      redirect: false,
    })

    if (result && !result.error) {
      onSuccess()

      return
    }

    const failure = result?.error

    if (failure === 'TWO_FACTOR_CHALLENGE_EXPIRED') onRestart(loginErrorMessage(failure))
    else if (failure === 'INVALID_TWO_FACTOR_CODE' || failure === 'INVALID_RECOVERY_CODE')
      form.setError('code', { type: 'server', message: loginErrorMessage(failure) })
    else setError(loginErrorMessage(failure))
  })

  return (
    <Stack component="form" spacing={2} onSubmit={onSubmit} noValidate>
      {error && <Alert severity="error">{error}</Alert>}
      <Typography color="text.secondary">{recovery ? t.recoveryIntro : t.appIntro}</Typography>
      <TextField
        label={recovery ? t.recoveryLabel : t.codeLabel}
        autoComplete={recovery ? 'off' : 'one-time-code'}
        autoFocus
        slotProps={{
          htmlInput: recovery ? { autoCapitalize: 'characters', spellCheck: false } : { inputMode: 'numeric' },
        }}
        {...form.register('code')}
        error={!!form.formState.errors.code}
        helperText={form.formState.errors.code?.message}
      />
      <Button type="submit" variant="contained" size="large" disabled={form.formState.isSubmitting}>
        {t.submit}
      </Button>
      <Button onClick={() => onSwitch(recovery ? 'app' : 'recovery')}>{recovery ? t.useApp : t.useRecovery}</Button>
      <Button onClick={() => onRestart(null)} color="inherit">
        {t.back}
      </Button>
    </Stack>
  )
}
