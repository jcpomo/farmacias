import { makeAccount } from '@/test/fixtures'

import { challengeFromError, homePath, needsTwoFactorSetup } from './twoFactor'

describe('needsTwoFactorSetup', () => {
  it('solo si es obligatoria y no está activada', () => {
    expect(needsTwoFactorSetup(makeAccount({ two_factor: { required: true, enabled: false } }))).toBe(true)
    expect(needsTwoFactorSetup(makeAccount({ two_factor: { required: true, enabled: true } }))).toBe(false)
    expect(needsTwoFactorSetup(makeAccount({ two_factor: { required: false, enabled: false } }))).toBe(false)
  })

  it('una cookie anterior al hito 7 (sin two_factor) no rompe ni bloquea', () => {
    const legacy = { ...makeAccount(), two_factor: undefined } as unknown as ReturnType<typeof makeAccount>

    expect(needsTwoFactorSetup(legacy)).toBe(false)
  })
})

describe('homePath', () => {
  it('plataforma para el Super-administrador y el inicio para el resto', () => {
    expect(homePath(makeAccount())).toBe('/')
    expect(homePath(makeAccount({ user: { ...makeAccount().user, is_superadmin: true } }))).toBe('/platform')
  })
})

describe('challengeFromError', () => {
  it('extrae el reto del error de next-auth', () => {
    const challenge = 'a1'.repeat(32)

    expect(challengeFromError(`TWO_FACTOR_CHALLENGE:${challenge}`)).toBe(challenge)
  })

  it('cualquier otro error, vacío o con caracteres raros no es un reto', () => {
    expect(challengeFromError('INVALID_CREDENTIALS')).toBeNull()
    expect(challengeFromError(undefined)).toBeNull()
    expect(challengeFromError('TWO_FACTOR_CHALLENGE:')).toBeNull()
    expect(challengeFromError('TWO_FACTOR_CHALLENGE:abc/../x')).toBeNull()
  })
})
