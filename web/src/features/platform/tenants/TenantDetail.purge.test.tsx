import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { Tenant } from '@/lib/api/types'

import { TenantDetail } from './TenantDetail'

const get = vi.fn()
const post = vi.fn()
const push = vi.fn()

const tenant: Tenant = {
  id: 7,
  name: 'Farmacia Sol',
  cif: null,
  contact_email: 'sol@example.com',
  contact_phone: null,
  status: 'active',
  notes: null,
  suspended_at: null,
  cancelled_at: null,
  created_at: '2026-01-01T00:00:00Z',
  pharmacies_count: 1,
  users_count: 1,
  billing_status: 'expired',
  trial_ends_at: null,
  billing_blocked_at: null,
  purge_scheduled_at: null,
  limits: { pharmacies: 1, centers: 0, users: 1 },
  has_stripe_customer: false,
  stripe_customer_url: null,
}

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }))
vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, post }) }))

const b = es.platform.billing

describe('TenantDetail (purga con QueryClient real)', () => {
  it('tras purgar no vuelve a pedir el cliente', async () => {
    get.mockResolvedValue({ data: { data: tenant } })
    post.mockResolvedValue({ data: '' })
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })

    const tree = () => (
      <QueryClientProvider client={client}>
        <TenantDetail id={7} />
      </QueryClientProvider>
    )
    const { rerender } = render(tree())
    await screen.findByRole('heading', { name: 'Farmacia Sol' })
    expect(get).toHaveBeenCalledTimes(1)

    await userEvent.click(screen.getByRole('button', { name: b.actions.purge }))
    const dialog = screen.getByRole('dialog')
    await userEvent.type(within(dialog).getByLabelText(b.purgeTypeName), 'Farmacia Sol')
    await userEvent.click(within(dialog).getByRole('button', { name: b.purgeConfirm }))

    await waitFor(() => expect(push).toHaveBeenCalledWith('/platform/tenants'))
    // Cualquier render posterior (navegación, sesión) no debe reconstruir la query borrada.
    rerender(tree())
    await new Promise(resolve => setTimeout(resolve, 50))
    expect(get).toHaveBeenCalledTimes(1)
  })
})
