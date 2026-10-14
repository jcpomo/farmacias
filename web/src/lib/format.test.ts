import { formatBytes, formatDate, formatDateTime, formatMoney, formatTime, fullName } from './format'

describe('format', () => {
  it('formatea en horario de Madrid', () => {
    expect(formatDateTime('2026-07-01T10:30:00Z')).toBe('01/07/2026, 12:30')
    expect(formatDate('2026-01-15T23:30:00Z')).toBe('16/01/2026')
    expect(formatTime('2026-10-13T07:05:00Z')).toBe('09:05')
  })

  it('devuelve un guion si no hay fecha', () => {
    expect(formatDateTime(null)).toBe('—')
    expect(formatDate(undefined)).toBe('—')
    expect(formatTime(null)).toBe('—')
  })
})

describe('formatMoney', () => {
  it('formatea céntimos en euros es-ES', () => {
    expect(formatMoney(23668, 'eur')).toBe('236,68\u00a0€')
    expect(formatMoney(0, 'eur')).toBe('0,00\u00a0€')
  })
})

describe('formatBytes', () => {
  it('muestra bytes, KB y MB con coma decimal', () => {
    expect(formatBytes(500)).toBe('500 B')
    expect(formatBytes(1536)).toBe('1,5 KB')
    expect(formatBytes(10 * 1024 * 1024)).toBe('10 MB')
  })

  it('fullName une nombre y apellidos sin huecos', () => {
    expect(fullName({ name: 'Ana', last_name: 'López' })).toBe('Ana López')
    expect(fullName({ name: 'Ana', last_name: null })).toBe('Ana')
  })
})
