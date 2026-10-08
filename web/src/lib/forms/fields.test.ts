import { es } from '@/i18n/es'

import {
  decimalString,
  emptyToNull,
  fieldError,
  integerString,
  optionalEmail,
  requiredEmail,
  toNumberOrNull,
} from './fields'

describe('campos de formulario', () => {
  it('requiredEmail recorta, exige valor y valida el formato', () => {
    expect(requiredEmail.parse('  ana@farmacia.com ')).toBe('ana@farmacia.com')
    expect(requiredEmail.safeParse('').error?.issues[0]?.message).toBe(es.validation.required)
    expect(requiredEmail.safeParse('ana@').error?.issues[0]?.message).toBe(es.validation.email)
  })

  it('optionalEmail admite vacío pero no un email mal escrito', () => {
    expect(optionalEmail.parse('   ')).toBe('')
    expect(optionalEmail.safeParse('ana').error?.issues[0]?.message).toBe(es.validation.email)
  })

  it('integerString y decimalString aceptan vacío y números', () => {
    expect(integerString.safeParse('').success).toBe(true)
    expect(integerString.safeParse('12').success).toBe(true)
    expect(integerString.safeParse('1.5').error?.issues[0]?.message).toBe(es.validation.integer)
    expect(decimalString.safeParse('12,5').success).toBe(true)
    expect(decimalString.safeParse('12.50').success).toBe(true)
    expect(decimalString.safeParse('12.505').error?.issues[0]?.message).toBe(es.validation.decimal)
  })

  it('convierte los vacíos en null y los números con coma', () => {
    expect(emptyToNull('   ')).toBeNull()
    expect(emptyToNull(' Valencia ')).toBe('Valencia')
    expect(toNumberOrNull('')).toBeNull()
    expect(toNumberOrNull('12,5')).toBe(12.5)
    expect(toNumberOrNull('3')).toBe(3)
  })

  it('fieldError lee rutas con puntos de los errores de RHF', () => {
    expect(fieldError({ owner: { email: { message: 'Mal' } } }, 'owner.email')).toBe('Mal')
    expect(fieldError({}, 'owner.email')).toBeUndefined()
  })
})
