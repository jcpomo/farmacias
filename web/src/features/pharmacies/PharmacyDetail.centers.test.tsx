import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeCenterListItem, makeCenterOptions, makePharmacy } from '@/test/fixtures'

import { PharmacyDetail } from './PharmacyDetail'

const remove = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update: vi.fn() }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  usePharmacy: () => ({ data: makePharmacy(), isPending: false, error: null, refetch: vi.fn() }),
  useDeletePharmacy: () => ({ mutateAsync: remove, isPending: false }),
}))
vi.mock('@/features/files/FileList', () => ({ FileList: () => null }))
vi.mock('@/features/users/UsersTable', () => ({ UsersTable: () => null }))
vi.mock('@/features/centers/api', () => ({
  useCenterOptions: () => ({ data: makeCenterOptions() }),
  usePharmacyCenters: () => ({
    data: { data: [makeCenterListItem()], meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 } },
    isFetching: false,
    error: null,
    refetch: vi.fn(),
  }),
}))

const t = es.pharmacies

describe('PharmacyDetail y centros', () => {
  beforeEach(() => vi.clearAllMocks())

  it('con centers.view tiene la pestaña «Centros» con los centros de la farmacia', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'centers.view'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.centers }))

    expect(await screen.findByRole('link', { name: 'Residencia Los Olivos' })).toBeInTheDocument()
    // La columna de ordenación por defecto (`created_at`) no se pinta: no debe haber una «Fecha de alta» vacía.
    const fields = screen.getAllByRole('columnheader').map(header => header.getAttribute('data-field'))
    expect(fields).not.toContain('created_at')
    expect(screen.queryByText(es.common.createdAt)).not.toBeInTheDocument()
  })

  it('sin centers.view no hay pestaña «Centros»', () => {
    account = makeAccount({ permissions: ['pharmacies.view'] })
    render(<PharmacyDetail id={10} />)

    expect(screen.queryByRole('tab', { name: t.tabs.centers })).not.toBeInTheDocument()
  })

  it('si atiende en exclusiva algún centro, el borrado muestra el mensaje de la API y se queda', async () => {
    const message = 'Esta farmacia atiende en exclusiva a 2 centros. Asígnales otra farmacia o bórralos antes.'
    remove.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    account = makeAccount({ permissions: ['pharmacies.view', 'pharmacies.delete'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(enqueueSnackbar).not.toHaveBeenCalled()
  })

  it('si tiene albaranes sin cerrar, el borrado muestra el mensaje de la API', async () => {
    const message = 'Esta farmacia tiene 4 albaranes sin cerrar.'
    remove.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    account = makeAccount({ permissions: ['pharmacies.view', 'pharmacies.delete'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
  })
})
