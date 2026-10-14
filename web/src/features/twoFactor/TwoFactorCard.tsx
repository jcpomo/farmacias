'use client'

import {
  Button,
  Card,
  CardContent,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Stack,
  Typography,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import type { ApiError } from '@/lib/api/errors'

import { useDisableTwoFactor, useRegenerateRecoveryCodes } from './api'
import { PasswordPromptDialog } from './PasswordPromptDialog'
import { RecoveryCodes } from './RecoveryCodes'
import { TwoFactorSetupFlow } from './TwoFactorSetupFlow'

const t = es.twoFactor

type Mode = 'idle' | 'setup' | 'regenerate' | 'disable'

/**
 * «Verificación en dos pasos» del perfil y de la seguridad de la plataforma (spec §4.6). El estado sale de la sesión
 * (`two_factor`), que se refresca tras cada cambio.
 */
export function TwoFactorCard() {
  const { data, update } = useSession()
  const { enqueueSnackbar } = useSnackbar()
  const regenerate = useRegenerateRecoveryCodes()
  const disable = useDisableTwoFactor()
  const [mode, setMode] = useState<Mode>('idle')
  const [codes, setCodes] = useState<string[] | null>(null)
  const status = data?.account?.two_factor

  if (!status) return null

  const failed = (error: ApiError) => {
    setMode('idle')
    enqueueSnackbar(error.message, { variant: 'error' })
    // 422 INVALID_TRANSITION (otra pestaña la cambió) o 403 (pasó a ser obligatoria): la sesión estaba desfasada.
    void update()
  }

  return (
    <Card>
      <CardContent>
        <Stack direction="row" spacing={1} alignItems="center" mb={2}>
          <Typography variant="h3">{t.title}</Typography>
          <StatusChip label={status.enabled ? t.on : t.off} color={status.enabled ? 'success' : 'default'} />
        </Stack>
        {mode === 'setup' ? (
          <TwoFactorSetupFlow
            onCancel={() => setMode('idle')}
            onDone={() => {
              setMode('idle')
              enqueueSnackbar(t.enabledDone, { variant: 'success' })
            }}
          />
        ) : status.enabled ? (
          <Stack spacing={2} alignItems="flex-start">
            <Typography color="text.secondary">{t.enabledHelp}</Typography>
            {status.required && <Typography color="text.secondary">{t.requiredHelp}</Typography>}
            <Stack direction="row" spacing={1}>
              <Button variant="outlined" onClick={() => setMode('regenerate')}>
                {t.regenerate}
              </Button>
              {!status.required && (
                <Button variant="outlined" color="error" onClick={() => setMode('disable')}>
                  {t.disable}
                </Button>
              )}
            </Stack>
          </Stack>
        ) : (
          <Stack spacing={2} alignItems="flex-start">
            <Typography color="text.secondary">{t.disabledHelp}</Typography>
            <Button variant="contained" onClick={() => setMode('setup')}>
              {t.activate}
            </Button>
          </Stack>
        )}
      </CardContent>
      {mode === 'regenerate' && (
        <PasswordPromptDialog
          title={t.regenerateTitle}
          message={t.regenerateMessage}
          confirmLabel={t.regenerate}
          onSubmit={async password => {
            setCodes(await regenerate.mutateAsync(password))
            setMode('idle')
          }}
          onFailure={failed}
          onClose={() => setMode('idle')}
        />
      )}
      {mode === 'disable' && (
        <PasswordPromptDialog
          title={t.disableTitle}
          message={t.disableMessage}
          confirmLabel={t.disable}
          color="error"
          onSubmit={async password => {
            await disable.mutateAsync(password)
            setMode('idle')
            enqueueSnackbar(t.disabledDone, { variant: 'success' })
            // El borrado ya se hizo: un fallo al refrescar la sesión no es un fallo de desactivar (se refresca sola).
            await update().catch(() => undefined)
          }}
          onFailure={failed}
          onClose={() => setMode('idle')}
        />
      )}
      <Dialog open={codes !== null} maxWidth="sm" fullWidth>
        <DialogTitle>{t.codesTitle}</DialogTitle>
        <DialogContent>{codes && <RecoveryCodes codes={codes} />}</DialogContent>
        <DialogActions>
          <Button variant="contained" onClick={() => setCodes(null)}>
            {t.codesSaved}
          </Button>
        </DialogActions>
      </Dialog>
    </Card>
  )
}
