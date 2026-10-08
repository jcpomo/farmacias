import { es } from '@/i18n/es'
import { makeUser } from '@/test/fixtures'

import { buildUserSchema, emptyUser, toUserPayload, userToForm } from './schemas'

const valid = { ...emptyUser, name: 'Luis', email: ' luis@farmacia.com ', role: 'Técnico' }

describe('esquema de usuario', () => {
  it('sin pharmacies.access_all exige al menos una farmacia', () => {
    const result = buildUserSchema({ requirePharmacy: true }).safeParse(valid)

    expect(result.error?.issues[0]).toMatchObject({ path: ['pharmacy_ids'], message: es.users.pharmacyRequired })
    expect(buildUserSchema({ requirePharmacy: false }).safeParse(valid).success).toBe(true)
  })

  it('exige nombre, email válido y rol', () => {
    const result = buildUserSchema({ requirePharmacy: false }).safeParse({ ...emptyUser, email: 'luis@' })
    const paths = (result.error?.issues ?? []).map(issue => issue.path.join('.'))

    expect(paths).toEqual(expect.arrayContaining(['name', 'email', 'role']))
  })

  it('userToForm y toUserPayload: vacíos como null y farmacias como ids', () => {
    const form = userToForm(makeUser({ dni: '12345678Z' }))

    expect(form).toMatchObject({ name: 'Luis', last_name: 'Pérez', dni: '12345678Z', phone: '', pharmacy_ids: [10] })
    expect(toUserPayload(form)).toEqual({
      name: 'Luis',
      last_name: 'Pérez',
      email: 'luis@farmacia.com',
      dni: '12345678Z',
      phone: null,
      address: null,
      city: null,
      province: null,
      zip_code: null,
      role: 'Farmacéutico',
      pharmacy_ids: [10],
    })
  })
})
