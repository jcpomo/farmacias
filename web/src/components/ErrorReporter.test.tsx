import { render } from '@testing-library/react'

import { ApiError } from '@/lib/api/errors'

import { ErrorReporter } from './ErrorReporter'

const reportClientError = vi.fn()
const setClientErrorToken = vi.fn()
let session: { data: { accessToken?: string } | null } = { data: null }

vi.mock('next-auth/react', () => ({ useSession: () => session }))
vi.mock('@/lib/monitoring/reportClientError', () => ({
  reportClientError: (...args: unknown[]) => reportClientError(...args),
  setClientErrorToken: (...args: unknown[]) => setClientErrorToken(...args),
}))

function rejection(reason: unknown): Event {
  const event = new Event('unhandledrejection')
  Object.assign(event, { reason, promise: Promise.resolve() })

  return event
}

beforeEach(() => {
  reportClientError.mockReset()
  setClientErrorToken.mockReset()
  session = { data: null }
  window.history.replaceState(null, '', '/albaranes/4?tab=fotos')
})

describe('ErrorReporter', () => {
  it('guarda el token de la sesión para los avisos', () => {
    session = { data: { accessToken: 'tok-1' } }
    const { rerender } = render(<ErrorReporter />)
    expect(setClientErrorToken).toHaveBeenLastCalledWith('tok-1')

    session = { data: null }
    rerender(<ErrorReporter />)
    expect(setClientErrorToken).toHaveBeenLastCalledWith(null)
  })

  it('avisa de los errores sin capturar con la ruta actual', () => {
    render(<ErrorReporter />)
    const error = new Error('Boom')

    window.dispatchEvent(new ErrorEvent('error', { error, message: 'Boom' }))

    expect(reportClientError).toHaveBeenCalledWith({
      source: 'web-browser',
      message: 'Boom',
      stack: error.stack,
      path: '/albaranes/4',
    })
  })

  it('avisa de las promesas rechazadas sin capturar', () => {
    render(<ErrorReporter />)

    window.dispatchEvent(rejection(new TypeError('x is undefined')))
    window.dispatchEvent(rejection('texto'))

    expect(reportClientError).toHaveBeenCalledWith(expect.objectContaining({ message: 'x is undefined' }))
    expect(reportClientError).toHaveBeenCalledWith(
      expect.objectContaining({ message: 'Promesa rechazada sin capturar: texto', stack: null })
    )
  })

  it('ignora los errores de la API, los «Script error.» sin datos y los del ResizeObserver', () => {
    render(<ErrorReporter />)

    window.dispatchEvent(rejection(new ApiError(422, 'VALIDATION_ERROR', 'Datos no válidos')))
    window.dispatchEvent(new ErrorEvent('error', { message: 'Script error.' }))
    window.dispatchEvent(new ErrorEvent('error', { message: 'ResizeObserver loop limit exceeded' }))

    expect(reportClientError).not.toHaveBeenCalled()
  })

  it('deja de escuchar al desmontarse', () => {
    const { unmount } = render(<ErrorReporter />)
    unmount()

    // Sin el oyente del componente, el entorno de pruebas tomaría el evento por una excepción sin capturar.
    const swallow = (event: Event) => event.preventDefault()
    window.addEventListener('error', swallow)
    window.dispatchEvent(new ErrorEvent('error', { error: new Error('Tarde'), message: 'Tarde', cancelable: true }))
    window.removeEventListener('error', swallow)

    expect(reportClientError).not.toHaveBeenCalled()
  })
})
