import { act, renderHook } from '@testing-library/react'

import { SEARCH_DEBOUNCE_MS, useServerList } from './useServerList'

describe('useServerList', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  it('empieza en la página 1, con 25 por página y por fecha de alta descendente', () => {
    const { result } = renderHook(() => useServerList({ filters: { status: '' } }))

    expect(result.current.params).toEqual({
      page: 1,
      perPage: 25,
      search: '',
      sort: '-created_at',
      filters: { status: '' },
    })
  })

  it('aplica la búsqueda recortada tras el debounce y vuelve a la primera página', () => {
    const { result } = renderHook(() => useServerList())

    act(() => result.current.setPagination({ page: 3, pageSize: 25 }))
    act(() => result.current.setSearch('  ana '))

    expect(result.current.search).toBe('  ana ')
    expect(result.current.params).toMatchObject({ search: '', page: 4 })

    act(() => vi.advanceTimersByTime(SEARCH_DEBOUNCE_MS - 1))
    expect(result.current.params.search).toBe('')

    act(() => vi.advanceTimersByTime(1))
    expect(result.current.params).toMatchObject({ search: 'ana', page: 1 })
  })

  it('si se teclea seguido solo aplica el último término', () => {
    const { result } = renderHook(() => useServerList())

    act(() => result.current.setSearch('a'))
    act(() => vi.advanceTimersByTime(100))
    act(() => result.current.setSearch('an'))
    act(() => vi.advanceTimersByTime(SEARCH_DEBOUNCE_MS))

    expect(result.current.params.search).toBe('an')
  })

  it('cambiar un filtro o la ordenación vuelve a la primera página', () => {
    const { result } = renderHook(() => useServerList({ filters: { status: '' } }))

    act(() => result.current.setPagination({ page: 2, pageSize: 25 }))
    act(() => result.current.setFilter('status', 'active'))
    expect(result.current.params).toMatchObject({ page: 1, filters: { status: 'active' } })

    act(() => result.current.setPagination({ page: 2, pageSize: 25 }))
    act(() => result.current.setSortModel([{ field: 'name', sort: 'asc' }]))
    expect(result.current.params).toMatchObject({ page: 1, sort: 'name' })
  })

  it('no deja temporizadores pendientes al desmontar', () => {
    const { result, unmount } = renderHook(() => useServerList())

    act(() => result.current.setSearch('ana'))
    unmount()

    expect(vi.getTimerCount()).toBe(0)
  })
})
