import { toPreferencesPayload } from './preferences'

describe('toPreferencesPayload', () => {
  it('un Titular envía los dos grupos con el cambio aplicado', () => {
    expect(toPreferencesPayload({ shipments: true, billing: true }, 'billing', false)).toStrictEqual({
      shipments: true,
      billing: false,
    })
  })

  it('quien no es Titular (billing null) no envía billing', () => {
    expect(toPreferencesPayload({ shipments: true, billing: null }, 'shipments', false)).toStrictEqual({
      shipments: false,
    })
  })
})
