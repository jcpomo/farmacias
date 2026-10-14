import { fromDateTimeLocal, toDateTimeLocal, todayDate, weekRange } from './dateTime'

describe('fechas de los campos datetime-local', () => {
  it('convierte la hora local del campo a ISO en UTC', () => {
    expect(fromDateTimeLocal('2026-10-10T08:30')).toBe(new Date(2026, 9, 10, 8, 30).toISOString())
    expect(fromDateTimeLocal('2026-10-10T08:30:15')).toBe(new Date(2026, 9, 10, 8, 30, 15).toISOString())
  })

  it('ida y vuelta sin mover la hora, también el día del cambio de hora', () => {
    for (const value of ['2026-10-10T08:30', '2026-03-29T03:15', '2026-10-25T02:45', '2026-12-31T23:59']) {
      expect(toDateTimeLocal(fromDateTimeLocal(value))).toBe(value)
    }
  })

  it('un ISO de la API se pinta en la hora local y vuelve al mismo instante', () => {
    const iso = '2026-10-10T06:00:00+00:00'

    expect(toDateTimeLocal(iso)).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/)
    expect(new Date(fromDateTimeLocal(toDateTimeLocal(iso)) ?? '').getTime()).toBe(new Date(iso).getTime())
  })

  it('vacío o inválido', () => {
    expect(fromDateTimeLocal('')).toBeNull()
    expect(fromDateTimeLocal('mañana')).toBeNull()
    expect(fromDateTimeLocal('2026-02-31T10:00')).toBeNull()
    expect(toDateTimeLocal(null)).toBe('')
    expect(toDateTimeLocal(undefined)).toBe('')
    expect(toDateTimeLocal('no es una fecha')).toBe('')
  })
})

describe('todayDate', () => {
  it('da la fecha de Madrid aunque en UTC aún sea el día anterior', () => {
    expect(todayDate(new Date('2026-10-11T22:30:00Z'))).toBe('2026-10-12')
    expect(todayDate(new Date('2026-10-12T21:59:00Z'))).toBe('2026-10-12')
  })
})

describe('weekRange', () => {
  it('va de lunes a domingo en Madrid', () => {
    // Martes 13 de octubre de 2026.
    expect(weekRange(new Date('2026-10-13T10:00:00Z'))).toEqual({ from: '2026-10-12', to: '2026-10-18' })
    // Lunes y domingo son de su propia semana.
    expect(weekRange(new Date('2026-10-12T08:00:00Z'))).toEqual({ from: '2026-10-12', to: '2026-10-18' })
    expect(weekRange(new Date('2026-10-18T20:00:00Z'))).toEqual({ from: '2026-10-12', to: '2026-10-18' })
  })

  it('el domingo a las 23:30 de Madrid (21:30 UTC) sigue en esa semana; a las 00:30 del lunes, en la siguiente', () => {
    expect(weekRange(new Date('2026-10-18T21:30:00Z'))).toEqual({ from: '2026-10-12', to: '2026-10-18' })
    expect(weekRange(new Date('2026-10-18T22:30:00Z'))).toEqual({ from: '2026-10-19', to: '2026-10-25' })
  })

  it('cruza meses y el cambio de hora', () => {
    expect(weekRange(new Date('2026-10-29T12:00:00Z'))).toEqual({ from: '2026-10-26', to: '2026-11-01' })
    expect(weekRange(new Date('2026-10-25T12:00:00Z'))).toEqual({ from: '2026-10-19', to: '2026-10-25' })
  })
})
