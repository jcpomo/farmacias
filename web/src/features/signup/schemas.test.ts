import { emptySignup, signupSchema } from './schemas'

describe('signupSchema', () => {
  it('exige condiciones, privacidad y datos mínimos', () => {
    const result = signupSchema.safeParse(emptySignup)
    const paths = result.error?.issues.map(i => i.path.join('.'))

    expect(paths).toEqual(
      expect.arrayContaining([
        'tenant.name',
        'pharmacy.name',
        'owner.name',
        'owner.email',
        'accept_terms',
        'accept_privacy',
        'captcha_token',
      ])
    )
  })

  it('acepta un alta completa', () => {
    expect(
      signupSchema.safeParse({
        ...emptySignup,
        tenant: { name: 'Farmacia Sol', cif: '' },
        pharmacy: { name: 'Farmacia Sol', province: 'Valencia', phone: '' },
        owner: { name: 'Ana', last_name: '', email: 'ana@sol.es' },
        accept_terms: true,
        accept_privacy: true,
        captcha_token: 'captcha-ok',
      }).success
    ).toBe(true)
  })
})
