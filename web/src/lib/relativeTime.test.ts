import { formatRelative } from './relativeTime'

const NOW = new Date('2026-10-10T09:00:00Z')
const ago = (ms: number) => new Date(NOW.getTime() - ms).toISOString()
const MIN = 60_000
const HOUR = 60 * MIN
const DAY = 24 * HOUR

describe('formatRelative', () => {
  it.each([
    [ago(0), 'ahora'],
    [ago(59_000), 'ahora'],
    [ago(MIN), 'hace 1 min'],
    [ago(5 * MIN), 'hace 5 min'],
    [ago(59 * MIN), 'hace 59 min'],
    [ago(3 * HOUR), 'hace 3 h'],
    [ago(DAY), 'hace 1 día'],
    [ago(6 * DAY), 'hace 6 días'],
  ])('%s -> %s', (iso, expected) => {
    expect(formatRelative(iso, NOW)).toBe(expected)
  })

  it('a partir de una semana pinta la fecha', () => {
    expect(formatRelative('2026-10-01T10:00:00Z', NOW)).toBe('01/10/2026')
  })

  it('una fecha futura (reloj del navegador atrasado) cuenta como «ahora»', () => {
    expect(formatRelative('2026-10-10T09:03:00Z', NOW)).toBe('ahora')
  })

  it('sin fecha o con una fecha inválida pinta el guion', () => {
    expect(formatRelative(null, NOW)).toBe('—')
    expect(formatRelative('no-es-fecha', NOW)).toBe('—')
  })
})
