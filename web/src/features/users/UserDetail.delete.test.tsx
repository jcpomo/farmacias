import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { makeAccount, makeUser } from '@/test/fixtures'

import { UserDetail } from './UserDetail'

const get = vi.fn()
const del = vi.fn()
const push = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({
  useSession: () => ({
    data: { account: makeAccount({ permissions: ['users.view', 'users.update', 'users.delete'] }) },
  }),
}))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }))
vi.mock('@/lib/api/useApi', () => ({ useApi: () => ({ get, delete: del }) }))
vi.mock('@/features/files/FileList', () => ({ FileList: () => null }))

describe('UserDetail (borrado con QueryClient real)', () => {
  it('tras borrar no vuelve a pedir el usuario', async () => {
    get.mockResolvedValue({ data: { data: makeUser({ id: 5 }) } })
    del.mockResolvedValue({})
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })

    render(
      <QueryClientProvider client={client}>
        <UserDetail id={5} />
      </QueryClientProvider>
    )
    await screen.findByRole('heading', { name: 'Luis Pérez' })
    expect(get).toHaveBeenCalledTimes(1)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    await waitFor(() => expect(push).toHaveBeenCalledWith('/usuarios'))
    await new Promise(resolve => setTimeout(resolve, 50))
    expect(get).toHaveBeenCalledTimes(1)
  })
})
