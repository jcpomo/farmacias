import { es } from '@/i18n/es'

import { forgotSchema, loginSchema, passwordSchema } from './schemas'

describe('auth schemas', () => {
  it('login exige email válido y contraseña', () => {
    expect(loginSchema.safeParse({ email: 'a@b.es', password: 'x' }).success).toBe(true)
    expect(loginSchema.safeParse({ email: 'no', password: '' }).success).toBe(false)
  })

  it('forgot recorta espacios del email', () => {
    expect(forgotSchema.parse({ email: '  a@b.es ' }).email).toBe('a@b.es')
  })

  it('password exige 8 caracteres con letras y números y que coincidan', () => {
    expect(passwordSchema.safeParse({ password: 'Clave1234', password_confirmation: 'Clave1234' }).success).toBe(true)

    const weak = passwordSchema.safeParse({ password: 'abcdefgh', password_confirmation: 'abcdefgh' })
    expect(weak.success).toBe(false)
    expect(weak.error?.issues[0]?.message).toBe(es.validation.passwordRules)

    const mismatch = passwordSchema.safeParse({ password: 'Clave1234', password_confirmation: 'Clave12345' })
    expect(mismatch.error?.issues[0]).toMatchObject({
      path: ['password_confirmation'],
      message: es.validation.passwordMismatch,
    })
  })

  it('valida el email con el mensaje en español', () => {
    expect(loginSchema.safeParse({ email: 'ana@', password: 'x' }).error?.issues[0]?.message).toBe(es.validation.email)
    expect(forgotSchema.safeParse({ email: '' }).error?.issues[0]?.message).toBe(es.validation.required)
  })
})
