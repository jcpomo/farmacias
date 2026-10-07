import { act, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { SubscriptionView } from './SubscriptionView'

const summary = vi.fn()
const checkout = vi.fn()
const portal = vi.fn()
vi.mock('./api', () => ({
  useBillingSummary: (options: unknown) => summary(options),
  usePricing: () => ({ data: undefined, error: null }),
  useCheckout: () => ({ mutateAsync: checkout, isPending: false }),
  useChangePlan: () => ({ mutateAsync: vi.fn(), isPending: false }),
  usePortal: () => ({ mutateAsync: portal, isPending: false }),
}))
vi.mock('next-auth/react', () => ({ useSession: () => ({ update: vi.fn() }) }))

const base = {
  trial_ends_at: null,
  billing_blocked_at: null,
  purge_scheduled_at: null,
  limits: { pharmacies: 2, centers: 2, users: 4 },
  usage: { pharmacies: 1, centers: 0, users: 2 },
  card: null,
  upcoming_invoice: null,
}

const present = (data: object) => summary.mockReturnValue({ data: { ...base, ...data }, isPending: false })

describe('SubscriptionView', () => {
  beforeEach(() => {
    summary.mockReset()
    checkout.mockReset()
    portal.mockReset()
  })

  it('en prueba muestra el uso y el botón de activar, que redirige a Checkout', async () => {
    present({
      status: 'trialing',
      has_subscription: false,
      can_checkout: true,
      can_change_plan: false,
      trial_ends_at: '2099-01-01T00:00:00Z',
    })
    checkout.mockResolvedValue('https://checkout.stripe.test/x')
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })

    render(<SubscriptionView checkoutResult={null} />)

    expect(screen.getByText('1 / 2')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.subscription.changePlan })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.subscription.manageBilling })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.subscription.activate }))
    await userEvent.click(await screen.findByRole('button', { name: es.subscription.confirmPlan }))
    expect(checkout).toHaveBeenCalledWith({ pharmacies: 2, centers: 2, users: 4 })
    expect(assign).toHaveBeenCalledWith('https://checkout.stripe.test/x')
    vi.unstubAllGlobals()
  })

  it('con suscripción activa ofrece cambiar plan y el portal, pero no activar', () => {
    present({
      status: 'active',
      has_subscription: true,
      can_checkout: false,
      can_change_plan: true,
      card: { brand: 'visa', last4: '4242' },
    })

    render(<SubscriptionView checkoutResult={null} />)

    expect(screen.getByRole('button', { name: es.subscription.changePlan })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.subscription.manageBilling })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.subscription.activate })).not.toBeInTheDocument()
    expect(screen.getByText(/4242/)).toBeInTheDocument()
  })

  it('con pago pendiente y suscripción viva solo ofrece el portal y pide actualizar el método de pago', () => {
    present({ status: 'past_due', has_subscription: true, can_checkout: false, can_change_plan: false })

    render(<SubscriptionView checkoutResult={null} />)

    expect(screen.getByRole('button', { name: es.subscription.manageBilling })).toBeInTheDocument()
    expect(screen.getByText(es.subscription.updatePaymentMethod)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.subscription.activate })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.subscription.changePlan })).not.toBeInTheDocument()
  })

  it('bloqueada sin suscripción ni tarjeta ofrece activar si la API lo permite', () => {
    present({ status: 'expired', has_subscription: false, can_checkout: true, can_change_plan: false })

    render(<SubscriptionView checkoutResult={null} />)

    expect(screen.getByRole('button', { name: es.subscription.activate })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.subscription.manageBilling })).not.toBeInTheDocument()
  })

  it('sin suscripción pero con tarjeta guardada ofrece el portal', () => {
    present({
      status: 'expired',
      has_subscription: false,
      can_checkout: true,
      can_change_plan: false,
      card: { brand: 'visa', last4: '4242' },
    })

    render(<SubscriptionView checkoutResult={null} />)

    expect(screen.getByRole('button', { name: es.subscription.manageBilling })).toBeInTheDocument()
  })

  it('en cortesía solo muestra el aviso, sin botones de pago', () => {
    present({ status: 'complimentary', has_subscription: false, can_checkout: false, can_change_plan: false })

    render(<SubscriptionView checkoutResult={null} />)

    expect(screen.getByText(es.subscription.complimentary)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.subscription.activate })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.subscription.changePlan })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.subscription.manageBilling })).not.toBeInTheDocument()
    expect(screen.queryByText(es.subscription.updatePaymentMethod)).not.toBeInTheDocument()
  })

  it('al volver de Checkout sin webhook aún muestra que se está confirmando', () => {
    present({ status: 'trialing', has_subscription: false, can_checkout: true, can_change_plan: false })

    render(<SubscriptionView checkoutResult="success" />)

    expect(screen.getByText(es.subscription.confirming)).toBeInTheDocument()
  })

  it('deja de consultar la API pasados 60 s desde que se cargó la página', () => {
    vi.useFakeTimers()
    present({ status: 'trialing', has_subscription: false, can_checkout: true, can_change_plan: false })

    render(<SubscriptionView checkoutResult="success" />)

    expect(summary).toHaveBeenLastCalledWith({ pollWhilePending: true })
    act(() => {
      vi.advanceTimersByTime(60_000)
    })
    expect(summary).toHaveBeenLastCalledWith({ pollWhilePending: false })
    expect(screen.getByText(es.subscription.confirmingSlow)).toBeInTheDocument()
    vi.useRealTimers()
  })
})
