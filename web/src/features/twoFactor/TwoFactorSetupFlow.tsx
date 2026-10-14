'use client'

import ContentCopyOutlined from '@mui/icons-material/ContentCopyOutlined'
import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Box, Button, Stack, TextField, Typography } from '@mui/material'
import { signOut, useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { useForm } from 'react-hook-form'

import { totpCodeSchema, type TwoFactorCodeInput } from '@/features/auth/schemas'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import { copyText } from '@/lib/clipboard'

import { useConfirmTwoFactor, useStartTwoFactor, type TwoFactorSetupWithQr } from './api'
import { formatSecret } from './qr'
import { RecoveryCodes } from './RecoveryCodes'

const t = es.twoFactor

/**
 * Lleva el foco al elemento al montarse (referencia estable: React solo la llama al montar y desmontar). Al pasar de
 * paso, el botón pulsado desaparece y el foco se perdería; así el lector de pantalla lee primero las instrucciones.
 */
const focusOnMount = (node: HTMLElement | null) => node?.focus()

type Props = {
  /** Tras ver los códigos de recuperación («He guardado los códigos»). */
  onDone: () => void
  /** Solo antes de confirmar (perfil); la página obligatoria no lo ofrece. */
  onCancel?: () => void
}

/**
 * Activar la verificación (spec §4.6): QR y clave, código de la app y, una sola vez, los códigos de recuperación.
 * Al confirmar refresca la sesión; si la API devuelve un token nuevo (se confirmó con el de solo configuración), la
 * sesión pasa a usarlo con `update({accessToken})`.
 */
export function TwoFactorSetupFlow({ onDone, onCancel }: Props) {
  const { update } = useSession()
  const { enqueueSnackbar } = useSnackbar()
  const start = useStartTwoFactor()
  const confirm = useConfirmTwoFactor()
  const [setup, setSetup] = useState<TwoFactorSetupWithQr | null>(null)
  const [codes, setCodes] = useState<string[] | null>(null)
  const [sessionLost, setSessionLost] = useState(false)
  const form = useForm<TwoFactorCodeInput>({ resolver: zodResolver(totpCodeSchema), defaultValues: { code: '' } })

  const { ref, ...codeField } = form.register('code')

  const begin = async () => {
    try {
      setSetup(await start.mutateAsync())
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.message, { variant: 'error' })
      // 422 INVALID_TRANSITION: ya estaba activada (otra pestaña); la sesión lo refleja al refrescarse.
      if (apiError.code === 'INVALID_TRANSITION') await update()
    }
  }

  const onConfirm = form.handleSubmit(async ({ code }) => {
    try {
      const result = await confirm.mutateAsync(code)
      // Los códigos solo viven en este estado (nunca en la caché ni en el almacenamiento) y se guardan ya: la
      // verificación está activa y la API no los vuelve a enseñar, pase lo que pase con la sesión.
      setCodes(result.recovery_codes)
      try {
        if (result.token) {
          // La API ya borró el token de solo configuración: si la sesión no pasa al nuevo, se cerrará en el siguiente
          // refresco. Se comprueba el resultado (un fallo transitorio de /auth/me deja el token viejo) y se reintenta.
          const token = result.token
          const swapped = async () => {
            try {
              const session = await update({ accessToken: token })

              return session?.accessToken === token && session.account?.two_factor?.enabled === true
            } catch {
              return false
            }
          }

          if (!(await swapped()) && !(await swapped())) setSessionLost(true)
        } else {
          await update()
        }
      } catch {
        // Con un token normal el refresco falla sin consecuencias: la sesión se refresca sola en 5 minutos.
      }
    } catch (error) {
      const apiError = toApiError(error)

      if (applyFieldErrors(apiError, form.setError, ['code'])) {
        form.setFocus('code')

        return
      }
      // «Primero genera el código QR…»: el secreto ya no vale (se generó otro en otra pestaña); se vuelve a empezar.
      if (apiError.code === 'INVALID_TRANSITION') setSetup(null)
      enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  const copySecret = async (secret: string) => {
    if (await copyText(secret)) enqueueSnackbar(t.keyCopied, { variant: 'success' })
    else enqueueSnackbar(t.copyFailed, { variant: 'warning' })
  }

  if (codes) {
    return (
      <Stack spacing={2}>
        <Alert severity={sessionLost ? 'error' : 'success'}>{sessionLost ? t.sessionLost : t.enabledDone}</Alert>
        <Typography variant="h3" component="h2" tabIndex={-1} ref={focusOnMount} sx={{ outline: 'none' }}>
          {t.codesTitle}
        </Typography>
        <RecoveryCodes codes={codes} />
        <Button variant="contained" onClick={sessionLost ? () => void signOut({ callbackUrl: '/login' }) : onDone}>
          {sessionLost ? t.codesSavedRelogin : t.codesSaved}
        </Button>
      </Stack>
    )
  }

  if (!setup) {
    return (
      <Stack spacing={2}>
        <Typography>{t.intro}</Typography>
        <Stack direction="row" spacing={1}>
          <Button variant="contained" onClick={() => void begin()} disabled={start.isPending}>
            {t.start}
          </Button>
          {onCancel && <Button onClick={onCancel}>{es.common.cancel}</Button>}
        </Stack>
      </Stack>
    )
  }

  return (
    <Stack component="form" spacing={2} onSubmit={onConfirm} noValidate>
      <Typography tabIndex={-1} ref={focusOnMount} sx={{ outline: 'none' }}>
        {t.scanStep}
      </Typography>
      <Box component="img" src={setup.qr} alt={t.qrAlt} sx={{ width: 200, height: 200, alignSelf: 'center' }} />
      <Typography variant="body2" color="text.secondary">
        {t.manualKey}
      </Typography>
      <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
        <Typography fontFamily="monospace" fontSize="1.05rem" sx={{ wordBreak: 'break-all' }}>
          {formatSecret(setup.secret)}
        </Typography>
        <Button size="small" startIcon={<ContentCopyOutlined />} onClick={() => void copySecret(setup.secret)}>
          {t.copyKey}
        </Button>
      </Stack>
      <Typography>{t.codeStep}</Typography>
      <TextField
        label={t.codeLabel}
        autoComplete="one-time-code"
        slotProps={{ htmlInput: { inputMode: 'numeric' } }}
        {...codeField}
        inputRef={ref}
        error={!!form.formState.errors.code}
        helperText={form.formState.errors.code?.message}
      />
      <Stack direction="row" spacing={1}>
        <Button type="submit" variant="contained" disabled={form.formState.isSubmitting}>
          {t.confirm}
        </Button>
        {onCancel && <Button onClick={onCancel}>{es.common.cancel}</Button>}
      </Stack>
    </Stack>
  )
}
