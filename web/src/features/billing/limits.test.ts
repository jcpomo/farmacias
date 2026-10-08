import { makeAccount } from '@/test/fixtures'

import { pharmacyLimitReached } from './limits'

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
