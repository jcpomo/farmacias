import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makePharmacy } from '@/test/fixtures'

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
vi.mock('@/features/centers/PharmacyCentersTable', () => ({
  PharmacyCentersTable: ({ pharmacyId }: { pharmacyId: number }) => <div>{`centros:${pharmacyId}`}</div>,
}))

const t = es.pharmacies

describe('PharmacyDetail y centros', () => {
  beforeEach(() => vi.clearAllMocks())

  it('con centers.view tiene la pestaña «Centros» con los centros de la farmacia', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'centers.view'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.centers }))

    expect(screen.getByText('centros:10')).toBeInTheDocument()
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
})
