import { es } from '@/i18n/es'

import { loginErrorMessage } from './loginErrors'

describe('loginErrorMessage', () => {
  it.each([
    ['INVALID_CREDENTIALS', es.auth.errors.invalidCredentials],
    ['USER_DISABLED', es.auth.errors.userDisabled],
    ['TENANT_SUSPENDED', es.auth.errors.tenantSuspended],
    ['TOO_MANY_REQUESTS', es.auth.errors.tooManyRequests],
    ['VALIDATION_FAILED', es.auth.errors.invalidCredentials],
    ['NETWORK_ERROR', es.errors.network],
    ['INVALID_TWO_FACTOR_CODE', es.auth.errors.invalidCode],
    ['INVALID_RECOVERY_CODE', es.auth.errors.invalidRecoveryCode],
    ['TWO_FACTOR_CHALLENGE_EXPIRED', es.auth.errors.challengeExpired],
    ['CredentialsSignin', es.auth.errors.generic],
    [undefined, es.auth.errors.generic],
  ])('%s → mensaje en español', (code, expected) => {
    expect(loginErrorMessage(code)).toBe(expected)
  })
})

describe('loginErrorMessage con texto de la API', () => {
  it('el 429 del segundo paso muestra el mensaje de la API', () => {
    expect(
      loginErrorMessage('TOO_MANY_REQUESTS:Demasiados intentos fallidos. Inténtalo de nuevo en unos minutos.')
    ).toBe('Demasiados intentos fallidos. Inténtalo de nuevo en unos minutos.')
  })
})
