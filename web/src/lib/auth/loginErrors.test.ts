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
    ['CredentialsSignin', es.auth.errors.generic],
    [undefined, es.auth.errors.generic],
  ])('%s → mensaje en español', (code, expected) => {
    expect(loginErrorMessage(code)).toBe(expected)
  })
})
