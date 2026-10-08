import { ApiError } from './errors'
import { shouldRetry } from './retry'

describe('shouldRetry', () => {
  it('reintenta hasta 2 veces los fallos de red y los 5xx', () => {
    expect(shouldRetry(0, new ApiError(0, 'NETWORK_ERROR', 'x'))).toBe(true)
    expect(shouldRetry(1, new ApiError(503, 'HTTP_ERROR', 'x'))).toBe(true)
    expect(shouldRetry(2, new ApiError(503, 'HTTP_ERROR', 'x'))).toBe(false)
  })

  it('no reintenta los 4xx ni las peticiones canceladas', () => {
    expect(shouldRetry(0, new ApiError(404, 'NOT_FOUND', 'x'))).toBe(false)
    expect(shouldRetry(0, new ApiError(422, 'VALIDATION_FAILED', 'x'))).toBe(false)
    expect(shouldRetry(0, new ApiError(0, 'CANCELED', 'x'))).toBe(false)
  })

  it('reintenta los errores que no son de la API', () => {
    expect(shouldRetry(0, new Error('x'))).toBe(true)
  })
})
