import { es } from '@/i18n/es'
import { makePharmacy } from '@/test/fixtures'

import { emptyPharmacy, pharmacySchema, pharmacyToForm, toPharmacyPayload } from './schemas'

describe('esquema de farmacia', () => {
  it('con solo el nombre envía null en los vacíos y números de verdad', () => {
    const values = pharmacySchema.parse({
      ...emptyPharmacy,
      name: ' Farmacia Norte ',
      num_technicians: '3',
      robot_space_area: '12,5',
      pharmacy_systems: ['Nixfarma'],
    })

    expect(toPharmacyPayload(values)).toMatchObject({
      name: 'Farmacia Norte',
      nif: null,
      owner_email: null,
      num_technicians: 3,
      num_pharmacists: null,
      robot_space_area: 12.5,
      has_robot: false,
      pharmacy_systems: ['Nixfarma'],
    })
  })

  it('exige el nombre y valida emails y números', () => {
    const result = pharmacySchema.safeParse({
      ...emptyPharmacy,
      owner_email: 'no-es-email',
      num_pharmacists: 'dos',
    })

    expect(result.success).toBe(false)
    const messages = Object.fromEntries(
      (result.error?.issues ?? []).map(issue => [issue.path.join('.'), issue.message])
    )
    expect(messages).toMatchObject({
      name: es.validation.required,
      owner_email: es.validation.email,
      num_pharmacists: es.validation.integer,
    })
  })

  it('convierte la respuesta de la API en valores válidos del formulario', () => {
    const form = pharmacyToForm(makePharmacy({ pharmacy_systems: [] }))

    expect(form).toMatchObject({
      name: 'Farmacia Centro',
      website: '',
      num_technicians: '2',
      robot_space_area: '12.5',
      has_robot: true,
      pharmacy_systems: [],
    })
    expect(pharmacySchema.safeParse(form).success).toBe(true)
  })

  it('limita los sistemas a 20 y cada uno a 100 caracteres, con mensajes en español', () => {
    const tooMany = pharmacySchema.safeParse({
      ...emptyPharmacy,
      name: 'Farmacia Norte',
      pharmacy_systems: Array.from({ length: 21 }, (_, i) => `Sistema ${i}`),
    })
    const tooLong = pharmacySchema.safeParse({
      ...emptyPharmacy,
      name: 'Farmacia Norte',
      pharmacy_systems: ['x'.repeat(101)],
    })

    expect(tooMany.error?.issues[0]).toMatchObject({ path: ['pharmacy_systems'], message: es.validation.maxItems(20) })
    expect(tooLong.error?.issues[0]).toMatchObject({
      path: ['pharmacy_systems', 0],
      message: es.validation.itemMax(100),
    })
  })
})
