import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import type { Role } from '@/lib/api/types'
import { makeAccount } from '@/test/fixtures'

import { RoleEditor } from './RoleEditor'

const get = vi.fn()
const del = vi.fn()
const push = vi.fn()

const role: Role = {
  id: 2,
  name: 'Farmacéutico',
  protected: false,
  users_count: 0,
  assignable: true,
  centers_assigned_only: false,
  permissions: [],
}

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({
  useSession: () => ({ data: { account: makeAccount({ permissions: ['roles.manage'] }) }, update: vi.fn() }),
}))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }))
vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, delete: del }) }))

const roleRequests = () => get.mock.calls.filter(([url]) => url === '/roles/2').length

describe('RoleEditor (borrado con QueryClient real)', () => {
  it('tras borrar no vuelve a pedir el rol', async () => {
    get.mockImplementation(async (url: string) => ({ data: { data: url === '/roles/2' ? role : [] } }))
    del.mockResolvedValue({})
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })

    const tree = () => (
      <QueryClientProvider client={client}>
        <RoleEditor id={2} />
      </QueryClientProvider>
    )
    const { rerender } = render(tree())
    await screen.findByRole('heading', { name: 'Farmacéutico' })
    expect(roleRequests()).toBe(1)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    await waitFor(() => expect(push).toHaveBeenCalledWith('/roles'))
    // Cualquier render posterior (navegación, sesión) no debe reconstruir la query borrada.
    rerender(tree())
    await new Promise(resolve => setTimeout(resolve, 50))
    expect(roleRequests()).toBe(1)
  })
})
