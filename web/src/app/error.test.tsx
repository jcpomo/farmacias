import { render } from '@testing-library/react'

import ErrorPage from './error'
import GlobalError from './global-error'

const reportClientError = vi.fn()

vi.mock('@/lib/monitoring/reportClientError', () => ({
  reportClientError: (...args: unknown[]) => reportClientError(...args),
}))

beforeEach(() => {
  reportClientError.mockReset()
  vi.spyOn(console, 'error').mockImplementation(() => undefined)
  window.history.replaceState(null, '', '/centros/3?paso=2')
})

afterEach(() => {
  vi.restoreAllMocks()
})

describe.each([
  ['error.tsx', ErrorPage],
  ['global-error.tsx', GlobalError],
])('%s', (_name, Component) => {
  it('avisa a la API del error con la ruta, sin la consulta', () => {
    const error = new Error('Fallo al pintar')

    render(<Component error={error} retry={() => undefined} />)

    expect(reportClientError).toHaveBeenCalledWith({
      source: 'web-browser',
      message: 'Fallo al pintar',
      stack: error.stack,
      path: '/centros/3',
    })
  })

  it('no avisa de un error del servidor (con digest): ya lo avisó onRequestError', () => {
    const error = Object.assign(new Error('An error occurred in the Server Components render.'), { digest: '123' })

    render(<Component error={error} retry={() => undefined} />)

    expect(reportClientError).not.toHaveBeenCalled()
  })
})
