import { filtersFromSearchParams, hrefWithQuery } from './urlFilters'

type Filters = { status: string; pharmacy_id: string; date_from: string; date_to: string; trashed: string }

const rules = {
  status: ['pending', 'in_transit'],
  pharmacy_id: ['10', '11'],
  date_from: 'date',
  date_to: 'date',
} as const

describe('filtersFromSearchParams', () => {
  it('lee solo las claves con regla y los valores válidos', () => {
    expect(
      filtersFromSearchParams<Filters>(
        { status: 'pending', pharmacy_id: '11', date_from: '2026-10-12', date_to: '2026-10-18', trashed: 'only' },
        rules
      )
    ).toEqual({ status: 'pending', pharmacy_id: '11', date_from: '2026-10-12', date_to: '2026-10-18' })
  })

  it('ignora valores fuera de la lista, fechas imposibles, repetidos y vacíos', () => {
    expect(
      filtersFromSearchParams<Filters>(
        { status: 'borrado', pharmacy_id: ['10', '11'], date_from: '2026-02-31', date_to: '' },
        rules
      )
    ).toEqual({})
    expect(filtersFromSearchParams<Filters>({ pharmacy_id: '99', date_from: '12/10/2026' }, rules)).toEqual({})
  })

  it('un rango al revés suelta el «hasta»', () => {
    expect(
      filtersFromSearchParams<Filters>({ date_from: '2026-10-18', date_to: '2026-10-12' }, rules, [
        'date_from',
        'date_to',
      ])
    ).toEqual({ date_from: '2026-10-18' })
  })
})

describe('hrefWithQuery', () => {
  it('omite las claves vacías y codifica los valores', () => {
    expect(hrefWithQuery('/albaranes', { status: 'pending', pharmacy_id: 10, date_from: null, date_to: '' })).toBe(
      '/albaranes?status=pending&pharmacy_id=10'
    )
    expect(hrefWithQuery('/', { farmacia: undefined })).toBe('/')
    expect(hrefWithQuery('/auditoria', { search: 'a&b' })).toBe('/auditoria?search=a%26b')
  })
})
