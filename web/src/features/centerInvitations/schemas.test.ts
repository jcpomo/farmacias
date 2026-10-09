import { es } from '@/i18n/es'

import { collapseIndexedErrors, emptyInvite, inviteSchema, toInvitePayload } from './schemas'

const t = es.centerInvitations

describe('inviteSchema', () => {
  it('exige al menos una farmacia', () => {
    const result = inviteSchema.safeParse({ pharmacy_ids: [], email: '' })

    expect(result.success).toBe(false)
    expect(result.error?.issues[0]?.message).toBe(t.pharmacyRequired)
  })

  it('acepta el email vacío o válido y rechaza uno inválido', () => {
    expect(inviteSchema.safeParse({ pharmacy_ids: [10], email: '' }).success).toBe(true)
    expect(inviteSchema.safeParse({ pharmacy_ids: [10], email: 'resi@centro.es' }).success).toBe(true)
    expect(inviteSchema.safeParse({ pharmacy_ids: [10], email: 'no-es-un-email' }).success).toBe(false)
  })
})

describe('emptyInvite', () => {
  it('preselecciona la farmacia si solo hay una', () => {
    expect(emptyInvite([{ id: 10 }])).toEqual({ pharmacy_ids: [10], email: '' })
    expect(emptyInvite([{ id: 10 }, { id: 20 }])).toEqual({ pharmacy_ids: [], email: '' })
  })
})

describe('toInvitePayload', () => {
  it('envía el email vacío como null', () => {
    expect(toInvitePayload({ pharmacy_ids: [10], email: '  ' })).toEqual({ pharmacy_ids: [10], email: null })
    expect(toInvitePayload({ pharmacy_ids: [10], email: 'resi@centro.es' })).toEqual({
      pharmacy_ids: [10],
      email: 'resi@centro.es',
    })
  })
})

describe('collapseIndexedErrors', () => {
  it('agrupa los errores de cada farmacia (pharmacy_ids.N) en el campo pharmacy_ids', () => {
    expect(collapseIndexedErrors({ 'pharmacy_ids.0': ['a'], 'pharmacy_ids.2': ['b'], email: ['c'] })).toEqual({
      pharmacy_ids: ['a', 'b'],
      email: ['c'],
    })
  })
})
