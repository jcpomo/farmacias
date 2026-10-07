import MockAdapter from 'axios-mock-adapter'

import { createApiClient } from './client'

describe('createApiClient', () => {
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
})
