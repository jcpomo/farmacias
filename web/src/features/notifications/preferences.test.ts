import { toPreferencesPayload } from './preferences'

describe('toPreferencesPayload', () => {
  it('un Titular envía los tres grupos con el cambio aplicado', () => {
    expect(toPreferencesPayload({ shipments: true, billing: true, incidents: true }, 'billing', false)).toStrictEqual({
      shipments: true,
      billing: false,
      incidents: true,
    })
  })

  it('quien no es Titular (billing null) no envía billing', () => {
    expect(toPreferencesPayload({ shipments: true, billing: null, incidents: true }, 'shipments', false)).toStrictEqual(
      { shipments: false, incidents: true }
    )
  })

  it('cambia «Incidencias»', () => {
    expect(toPreferencesPayload({ shipments: true, billing: null, incidents: true }, 'incidents', false)).toStrictEqual(
      { shipments: true, incidents: false }
    )
  })

  it('sin incidents.view (incidents null) no envía incidents', () => {
    expect(toPreferencesPayload({ shipments: true, billing: null, incidents: null }, 'shipments', false)).toStrictEqual(
      { shipments: false }
    )
  })
})
