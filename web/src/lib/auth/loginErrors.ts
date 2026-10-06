import { es } from '@/i18n/es'

export function loginErrorMessage(code: string | null | undefined): string {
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
    case 'NETWORK_ERROR':
      return es.errors.network
    default:
      return es.auth.errors.generic
  }
}
