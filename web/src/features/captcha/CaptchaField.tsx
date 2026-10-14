'use client'

import { Turnstile } from '@marsidev/react-turnstile'
import { FormHelperText, Stack } from '@mui/material'
import { useId } from 'react'

import { es } from '@/i18n/es'

/** Clave de pruebas de Cloudflare (siempre acepta). Solo sirve en local, donde la API no tiene secreto. */
export const TURNSTILE_TEST_SITE_KEY = '1x00000000000000000000AA'
export const TURNSTILE_SITE_KEY = process.env.NEXT_PUBLIC_TURNSTILE_SITE_KEY || TURNSTILE_TEST_SITE_KEY

type Props = {
  /** `null` mientras no hay token válido (cargando, caducado o con error). */
  onToken: (token: string | null) => void
  error?: string
}

/**
 * Cloudflare Turnstile (spec §4.6) para el alta y la invitación pública; el token viaja como `captcha_token`. Es de
 * un solo uso: tras cualquier error de la API quien lo monta cambia su `key` (widget nuevo, token nuevo).
 */
export function CaptchaField({ onToken, error }: Props) {
  const errorId = useId()

  return (
    <Stack spacing={0.5} role="group" aria-label={es.captcha.label} aria-describedby={error ? errorId : undefined}>
      <Turnstile
        siteKey={TURNSTILE_SITE_KEY}
        options={{ language: 'es', theme: 'light', size: 'flexible' }}
        onSuccess={token => onToken(token)}
        onExpire={() => onToken(null)}
        onError={() => onToken(null)}
      />
      {error && (
        <FormHelperText id={errorId} role="alert" error>
          {error}
        </FormHelperText>
      )}
    </Stack>
  )
}
