import { es } from '@/i18n/es'

export function loginErrorMessage(code: string | null | undefined): string {
  // `TOO_MANY_REQUESTS:<texto de la API>`: el bloqueo del segundo paso dura minutos y la API lo explica.
  if (code?.startsWith('TOO_MANY_REQUESTS:')) return code.slice('TOO_MANY_REQUESTS:'.length)

  switch (code) {
    case 'INVALID_CREDENTIALS':
    case 'VALIDATION_FAILED':
      return es.auth.errors.invalidCredentials
    case 'USER_DISABLED':
      return es.auth.errors.userDisabled
    case 'TENANT_SUSPENDED':
      return es.auth.errors.tenantSuspended
    case 'TOO_MANY_REQUESTS':
      return es.auth.errors.tooManyRequests
    case 'INVALID_TWO_FACTOR_CODE':
      return es.auth.errors.invalidCode
    case 'INVALID_RECOVERY_CODE':
      return es.auth.errors.invalidRecoveryCode
    case 'TWO_FACTOR_CHALLENGE_EXPIRED':
      return es.auth.errors.challengeExpired
    case 'NETWORK_ERROR':
      return es.errors.network
    default:
      return es.auth.errors.generic
  }
}
