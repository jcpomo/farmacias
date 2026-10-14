import {
  activeCentersHref,
  activeUsersHref,
  incidentsHref,
  periodRange,
  pharmacyFromQuery,
  shipmentsHref,
} from './links'

// Martes 13 de octubre de 2026, 23:30 en Madrid (21:30 UTC).
const now = new Date('2026-10-13T21:30:00Z')

describe('enlaces del panel', () => {
  it('«Hoy» y «Esta semana» son fechas de Madrid, de lunes a domingo', () => {
    expect(periodRange('today', now)).toEqual({ from: '2026-10-13', to: '2026-10-13' })
    expect(periodRange('week', now)).toEqual({ from: '2026-10-12', to: '2026-10-18' })
  })

  it('albaranes con estado, farmacia y rango; sin farmacia ni rango, solo el estado', () => {
    expect(shipmentsHref({ pharmacyId: 10, status: 'pending', range: periodRange('week', now) })).toBe(
      '/albaranes?status=pending&pharmacy_id=10&date_from=2026-10-12&date_to=2026-10-18'
    )
    expect(shipmentsHref({ pharmacyId: null, status: 'in_transit' })).toBe('/albaranes?status=in_transit')
    expect(shipmentsHref({ pharmacyId: null, range: periodRange('today', now) })).toBe(
      '/albaranes?date_from=2026-10-13&date_to=2026-10-13'
    )
  })

  it('incidencias, centros y usuarios con las claves de filtro de cada listado', () => {
    expect(incidentsHref({ pharmacyId: 10, status: 'open' })).toBe('/incidencias?status=open&pharmacy_id=10')
    expect(incidentsHref({ pharmacyId: null })).toBe('/incidencias')
    expect(activeCentersHref(10)).toBe('/centros?status=active&pharmacy=10')
    expect(activeCentersHref(null)).toBe('/centros?status=active')
    expect(activeUsersHref(10)).toBe('/usuarios?active=true&pharmacy=10')
  })

  it('?farmacia= solo vale si es una de las farmacias de la sesión y hay más de una', () => {
    const two = [{ id: 10 }, { id: 11 }]

    expect(pharmacyFromQuery('11', two)).toBe(11)
    expect(pharmacyFromQuery('12', two)).toBeNull()
    expect(pharmacyFromQuery('abc', two)).toBeNull()
    expect(pharmacyFromQuery(['10', '11'], two)).toBeNull()
    expect(pharmacyFromQuery(undefined, two)).toBeNull()
    expect(pharmacyFromQuery('10', [{ id: 10 }])).toBeNull()
  })
})
