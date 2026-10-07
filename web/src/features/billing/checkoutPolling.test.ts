import { confirmationState } from './checkoutPolling'

describe('confirmationState', () => {
  it('confirmado en cuanto la suscripción está activa', () => {
    expect(confirmationState('active', 0, 1000)).toBe('confirmed')
  })

  it('espera hasta 60 s y luego avisa de que puede tardar', () => {
    expect(confirmationState('trialing', 0, 59_000)).toBe('waiting')
    expect(confirmationState('trialing', 0, 60_000)).toBe('slow')
  })
})
