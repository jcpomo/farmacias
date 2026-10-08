import { es } from '@/i18n/es'
import { makeUser } from '@/test/fixtures'

import { isValidAvatar, passwordChangeSchema, profileToForm, toProfilePayload } from './schemas'

describe('esquemas del perfil', () => {
  it('el perfil no envía email, rol ni estado', () => {
    const payload = toProfilePayload(profileToForm(makeUser({ dni: '12345678Z' })))

    expect(payload).toEqual({
      name: 'Luis',
      last_name: 'Pérez',
      dni: '12345678Z',
      phone: null,
      address: null,
      city: null,
      province: null,
      zip_code: null,
    })
  })

  it('el cambio de contraseña exige la actual, la política y que coincidan', () => {
    const base = { current_password: 'Vieja1234', password: 'Nueva1234', password_confirmation: 'Nueva1234' }

    expect(passwordChangeSchema.safeParse(base).success).toBe(true)
    expect(passwordChangeSchema.safeParse({ ...base, current_password: '' }).error?.issues[0]).toMatchObject({
      path: ['current_password'],
      message: es.validation.required,
    })
    expect(
      passwordChangeSchema.safeParse({ ...base, password: 'corta', password_confirmation: 'corta' }).error?.issues[0]
        ?.message
    ).toBe(es.validation.passwordRules)
    expect(
      passwordChangeSchema.safeParse({ ...base, password_confirmation: 'Otra1234' }).error?.issues[0]
    ).toMatchObject({ path: ['password_confirmation'], message: es.validation.passwordMismatch })
  })

  it('el avatar es una imagen JPG, PNG o WEBP de 2 MB como máximo', () => {
    expect(isValidAvatar({ type: 'image/png', size: 1024 })).toBe(true)
    expect(isValidAvatar({ type: 'image/gif', size: 1024 })).toBe(false)
    expect(isValidAvatar({ type: 'image/jpeg', size: 2 * 1024 * 1024 + 1 })).toBe(false)
  })
})
