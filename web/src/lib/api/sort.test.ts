import { toSortParam } from './sort'

describe('toSortParam', () => {
  it('devuelve undefined si no hay ordenación', () => {
    expect(toSortParam([])).toBeUndefined()
  })

  it('ordena ascendente con el nombre del campo', () => {
    expect(toSortParam([{ field: 'name', sort: 'asc' }])).toBe('name')
  })

  it('ordena descendente con el prefijo -', () => {
    expect(toSortParam([{ field: 'created_at', sort: 'desc' }])).toBe('-created_at')
  })

  it('ignora una ordenación sin dirección', () => {
    expect(toSortParam([{ field: 'name', sort: null }])).toBeUndefined()
  })

  it('usa solo la primera columna', () => {
    expect(
      toSortParam([
        { field: 'status', sort: 'desc' },
        { field: 'name', sort: 'asc' },
      ])
    ).toBe('-status')
  })
})
