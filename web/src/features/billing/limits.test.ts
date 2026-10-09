import { makeAccount } from '@/test/fixtures'

import { centerLimitReached, pharmacyLimitReached } from './limits'

const twoPharmacies = [
  { id: 10, name: 'Farmacia Centro' },
  { id: 11, name: 'Farmacia Norte' },
]

describe('pharmacyLimitReached', () => {
  it('con pharmacies.access_all compara las farmacias de la sesión con el límite', () => {
    const permissions = ['pharmacies.access_all']

    expect(pharmacyLimitReached(makeAccount({ permissions }))).toBe(false)
    expect(pharmacyLimitReached(makeAccount({ permissions, pharmacies: twoPharmacies }))).toBe(true)
  })

  it('sin pharmacies.access_all no lo sabe y deja decidir a la API', () => {
    expect(pharmacyLimitReached(makeAccount({ pharmacies: twoPharmacies }))).toBe(false)
  })

  it('sin sesión o sin datos de cobro no bloquea', () => {
    expect(pharmacyLimitReached(undefined)).toBe(false)
    expect(pharmacyLimitReached(makeAccount({ permissions: ['pharmacies.access_all'], billing: null }))).toBe(false)
  })
})

describe('centerLimitReached', () => {
  const withActive = (centers: number) =>
    makeAccount({
      permissions: ['centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 3, users: 5 },
        usage: { pharmacies: 1, centers, users: 1 },
      },
    })

  it('compara los centros activos del cliente (uso de la sesión) con el límite, sin mirar la visibilidad', () => {
    expect(centerLimitReached(withActive(2))).toBe(false)
    expect(centerLimitReached(withActive(3))).toBe(true)
    expect(centerLimitReached(withActive(4))).toBe(true)
  })

  it('sin facturación en la sesión deja decidir a la API', () => {
    expect(centerLimitReached(makeAccount({ billing: null }))).toBe(false)
    expect(centerLimitReached(undefined)).toBe(false)
  })
})
