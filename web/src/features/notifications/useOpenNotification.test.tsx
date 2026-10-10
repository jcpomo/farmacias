import { renderHook } from '@testing-library/react'

import { makeNotification } from '@/test/fixtures'

import { useOpenNotification } from './useOpenNotification'

const push = vi.fn()
const mutate = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('./api', () => ({ useMarkNotificationRead: () => ({ mutate }) }))

describe('useOpenNotification', () => {
  beforeEach(() => vi.clearAllMocks())

  it('un aviso sin leer se marca como leído y se navega a su ruta', () => {
    const { result } = renderHook(() => useOpenNotification())

    const navigated = result.current(makeNotification({ id: 'abc', url: '/albaranes/12' }))

    expect(mutate).toHaveBeenCalledWith('abc')
    expect(push).toHaveBeenCalledWith('/albaranes/12')
    expect(navigated).toBe(true)
  })

  it('uno ya leído no se vuelve a marcar', () => {
    const { result } = renderHook(() => useOpenNotification())

    result.current(makeNotification({ read_at: '2026-10-10T09:00:00Z' }))

    expect(mutate).not.toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/albaranes/12')
  })

  it.each(['https://otro.sitio/x', '//otro.sitio', 'javascript:alert(1)', null])(
    'con url %j se marca como leído pero no se navega',
    url => {
      const { result } = renderHook(() => useOpenNotification())

      const navigated = result.current(makeNotification({ id: 'abc', url }))

      expect(mutate).toHaveBeenCalledWith('abc')
      expect(push).not.toHaveBeenCalled()
      expect(navigated).toBe(false)
    }
  )
})
