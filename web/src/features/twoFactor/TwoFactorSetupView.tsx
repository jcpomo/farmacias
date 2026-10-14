'use client'

import { Button, Stack } from '@mui/material'
import { useRouter } from 'next/navigation'
import { signOut } from 'next-auth/react'

import { es } from '@/i18n/es'

import { TwoFactorSetupFlow } from './TwoFactorSetupFlow'

/**
 * `/configurar-verificacion`: sin menú ni campana (el token aún no abre nada más). Al terminar va a su inicio; el
 * layout de destino ya ve la sesión con la verificación activada.
 */
export function TwoFactorSetupView({ home }: { home: string }) {
  const router = useRouter()

  return (
    <Stack spacing={2}>
      <TwoFactorSetupFlow
        onDone={() => {
          router.replace(home)
          router.refresh()
        }}
      />
      <Button color="inherit" onClick={() => void signOut({ callbackUrl: '/login' })}>
        {es.common.logout}
      </Button>
    </Stack>
  )
}
