import MockAdapter from 'axios-mock-adapter'

import { createApiClient } from './client'
import { handleUnauthorized, resetUnauthorized } from './unauthorized'

describe('createApiClient', () => {
  it('en producción sin configuración no envía nada', async () => {
    vi.stubEnv('NODE_ENV', 'production')
    const client = createApiClient({ token: 't' })
    const mock = new MockAdapter(client)
    mock.onAny().reply(200, {})

    try {
      await expect(client.get('/me')).rejects.toBeTruthy()
      expect(mock.history.get).toHaveLength(0)
    } finally {
      vi.unstubAllEnvs()
    }
  })

  it('resuelve la URL de la API en cada petición (configuración en ejecución)', async () => {
    const client = createApiClient()
    const mock = new MockAdapter(client)
    mock.onGet('/ping').reply(config => [200, { baseURL: config.baseURL }])

    await expect(client.get('/ping')).resolves.toMatchObject({ data: { baseURL: 'http://localhost:8001/api' } })

    window.__GESFAR_ENV__ = { apiUrl: 'https://api.gesfar.test/api', turnstileSiteKey: 'k', release: null }
    try {
      await expect(client.get('/ping')).resolves.toMatchObject({ data: { baseURL: 'https://api.gesfar.test/api' } })
    } finally {
      delete window.__GESFAR_ENV__
    }
  })

  it('llama a onSubscriptionRequired con un 402 SUBSCRIPTION_REQUIRED y token', async () => {
    const onSubscriptionRequired = vi.fn()
    const client = createApiClient({ token: 't', onSubscriptionRequired })
    new MockAdapter(client).onGet('/account').reply(402, { message: 'x', code: 'SUBSCRIPTION_REQUIRED' })

    await expect(client.get('/account')).rejects.toMatchObject({ status: 402, code: 'SUBSCRIPTION_REQUIRED' })
    expect(onSubscriptionRequired).toHaveBeenCalledTimes(1)
  })

  it('envía el Bearer y llama a onUnauthorized solo con token', async () => {
    const onUnauthorized = vi.fn()
    const client = createApiClient({ token: 't', onUnauthorized })
    const mock = new MockAdapter(client)
    mock.onGet('/me').reply(config => [config.headers?.Authorization === 'Bearer t' ? 401 : 500, {}])

    await expect(client.get('/me')).rejects.toMatchObject({ status: 401 })
    expect(onUnauthorized).toHaveBeenCalledTimes(1)

    const anonymous = createApiClient({ onUnauthorized })
    new MockAdapter(anonymous).onGet('/me').reply(401, {})
    await expect(anonymous.get('/me')).rejects.toMatchObject({ status: 401 })
    expect(onUnauthorized).toHaveBeenCalledTimes(1)
  })

  it('sin token no envía la cabecera Authorization', async () => {
    const client = createApiClient()
    new MockAdapter(client).onGet('/x').reply(config => [200, { auth: config.headers?.Authorization ?? null }])

    await expect(client.get('/x')).resolves.toMatchObject({ data: { auth: null } })
  })

  it('varios 401 a la vez cierran la sesión una sola vez', async () => {
    resetUnauthorized()
    const signOut = vi.fn().mockResolvedValue(undefined)
    const client = createApiClient({ token: 't', onUnauthorized: () => handleUnauthorized(signOut) })
    new MockAdapter(client).onGet('/me').reply(401, {})

    await Promise.allSettled([client.get('/me'), client.get('/me'), client.get('/me')])

    expect(signOut).toHaveBeenCalledTimes(1)
  })

  it('una petición cancelada no es un error de red ni cierra la sesión', async () => {
    const onUnauthorized = vi.fn()
    const client = createApiClient({ token: 't', onUnauthorized })
    new MockAdapter(client).onGet('/lenta').reply(200, {})
    const controller = new AbortController()
    controller.abort()

    await expect(client.get('/lenta', { signal: controller.signal })).rejects.toMatchObject({
      status: 0,
      code: 'CANCELED',
    })
    expect(onUnauthorized).not.toHaveBeenCalled()
  })
})
