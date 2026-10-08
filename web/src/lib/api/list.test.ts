import { toListQuery } from './list'

describe('toListQuery', () => {
  it('traduce los parámetros al formato de la API y omite los vacíos', () => {
    expect(
      toListQuery({
        page: 2,
        perPage: 25,
        search: '',
        sort: '-created_at',
        filters: { status: 'active', billing_status: '' },
      })
    ).toEqual({
      page: 2,
      per_page: 25,
      search: undefined,
      sort: '-created_at',
      'filter[status]': 'active',
      'filter[billing_status]': undefined,
    })
  })

  it('envía la búsqueda cuando la hay', () => {
    expect(toListQuery({ page: 1, perPage: 10, search: 'ana', sort: undefined, filters: {} })).toEqual({
      page: 1,
      per_page: 10,
      search: 'ana',
      sort: undefined,
    })
  })
})
