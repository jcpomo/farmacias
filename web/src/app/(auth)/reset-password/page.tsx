import type { Metadata } from 'next'

import { AuthCard } from '@/features/auth/AuthCard'
import { PasswordForm } from '@/features/auth/PasswordForm'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.auth.password.resetTitle }

export default async function ResetPasswordPage({
  searchParams,
}: {
  searchParams: Promise<{ token?: string; email?: string }>
}) {
  const { token, email } = await searchParams

  return (
    <AuthCard title={es.auth.password.resetTitle}>
      <PasswordForm type="reset" token={token} email={email} />
    </AuthCard>
  )
}
