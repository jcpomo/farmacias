import type { Metadata } from 'next'

import { AuthCard } from '@/features/auth/AuthCard'
import { LoginForm } from '@/features/auth/LoginForm'
import { es } from '@/i18n/es'
import { safeCallbackUrl } from '@/lib/auth/safeCallbackUrl'
import { redirectIfAuthenticated } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.auth.login.submit }

export default async function LoginPage({
  searchParams,
}: {
  searchParams: Promise<{ callbackUrl?: string | string[] }>
}) {
  await redirectIfAuthenticated()
  const { callbackUrl } = await searchParams

  return (
    <AuthCard title={es.auth.login.title} subtitle={es.auth.login.subtitle}>
      <LoginForm callbackUrl={safeCallbackUrl(callbackUrl)} />
    </AuthCard>
  )
}
