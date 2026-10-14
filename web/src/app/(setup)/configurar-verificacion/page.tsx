import type { Metadata } from 'next'

import { AuthCard } from '@/features/auth/AuthCard'
import { TwoFactorSetupView } from '@/features/twoFactor/TwoFactorSetupView'
import { es } from '@/i18n/es'
import { requireTwoFactorSetupSession } from '@/lib/auth/session'
import { homePath } from '@/lib/auth/twoFactor'

export const metadata: Metadata = { title: es.twoFactor.setupTitle }

/** Fuera de `(app)` y de la plataforma: sus layouts traen aquí mientras la verificación obligatoria esté pendiente. */
export default async function TwoFactorSetupPage() {
  const { account } = await requireTwoFactorSetupSession()

  return (
    <AuthCard title={es.twoFactor.setupTitle} subtitle={es.twoFactor.setupSubtitle}>
      <TwoFactorSetupView home={homePath(account)} />
    </AuthCard>
  )
}
