import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { makeAccount, makePharmacy } from '@/test/fixtures'

import { PharmacyDetail } from './PharmacyDetail'

const get = vi.fn()
const del = vi.fn()
const push = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({
  useSession: () => ({
    data: { account: makeAccount({ permissions: ['pharmacies.view', 'pharmacies.delete'] }) },
    update: vi.fn(),
  }),
}))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }))
vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, delete: del }) }))
vi.mock('@/features/files/FileList', () => ({ FileList: () => null }))
vi.mock('@/features/users/UsersTable', () => ({ UsersTable: () => null }))

describe('PharmacyDetail (borrado con QueryClient real)', () => {
  it('tras borrar no vuelve a pedir la farmacia', async () => {
    get.mockResolvedValue({ data: { data: makePharmacy({ id: 10 }) } })
    del.mockResolvedValue({})
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })

    const tree = () => (
      <QueryClientProvider client={client}>
        <PharmacyDetail id={10} />
      </QueryClientProvider>
    )
    const { rerender } = render(tree())
    await screen.findByRole('heading', { name: 'Farmacia Centro' })
    expect(get).toHaveBeenCalledTimes(1)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    await waitFor(() => expect(push).toHaveBeenCalledWith('/farmacias'))
    // Cualquier render posterior (navegación, sesión) no debe reconstruir la query borrada.
    rerender(tree())
    await new Promise(resolve => setTimeout(resolve, 50))
    expect(get).toHaveBeenCalledTimes(1)
  })
})
