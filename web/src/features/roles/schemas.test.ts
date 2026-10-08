import { es } from '@/i18n/es'

import { roleSchema } from './schemas'

describe('esquema de rol', () => {
  it('exige nombre y no admite el del rol Titular, sin importar mayúsculas', () => {
    expect(roleSchema.safeParse({ name: 'Auxiliar', permissions: [] }).success).toBe(true)
    expect(roleSchema.safeParse({ name: '  ', permissions: [] }).error?.issues[0]?.message).toBe(es.validation.required)
    expect(roleSchema.safeParse({ name: ' titular ', permissions: [] }).error?.issues[0]?.message).toBe(
      es.roles.reservedName
    )
  })
})
