import { formatDate, formatDateTime, formatMoney } from './format'

describe('format', () => {
  it('formatea en horario de Madrid', () => {
    expect(formatDateTime('2026-07-01T10:30:00Z')).toBe('01/07/2026, 12:30')
    expect(formatDate('2026-01-15T23:30:00Z')).toBe('16/01/2026')
  })

  it('devuelve un guion si no hay fecha', () => {
    expect(formatDateTime(null)).toBe('—')
    expect(formatDate(undefined)).toBe('—')
  })
})

describe('formatMoney', () => {
  it('formatea céntimos en euros es-ES', () => {
    expect(formatMoney(23668, 'eur')).toBe('236,68\u00a0€')
    expect(formatMoney(0, 'eur')).toBe('0,00\u00a0€')
  })
})
