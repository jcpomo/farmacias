import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { TwoFactorCard } from '@/features/twoFactor/TwoFactorCard'
import { es } from '@/i18n/es'
import { requirePlatformSession } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.account.security }

/** El Super-administrador no tiene perfil: aquí regenera sus códigos de recuperación. */
export default async function PlatformSecurityPage() {
  await requirePlatformSession()

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.account.security}</Typography>
      <TwoFactorCard />
    </Stack>
  )
}
