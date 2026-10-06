import { AuthCard } from '@/features/auth/AuthCard'
import { ForgotPasswordForm } from '@/features/auth/ForgotPasswordForm'
import { es } from '@/i18n/es'

export default function ForgotPasswordPage() {
  return (
    <AuthCard title={es.auth.forgot.title} subtitle={es.auth.forgot.subtitle}>
      <ForgotPasswordForm />
    </AuthCard>
  )
}
