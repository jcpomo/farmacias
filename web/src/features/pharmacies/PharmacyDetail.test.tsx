import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makePharmacy } from '@/test/fixtures'

import { PharmacyDetail } from './PharmacyDetail'

const usePharmacy = vi.fn()
const remove = vi.fn()
const push = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  usePharmacy: () => usePharmacy(),
  useDeletePharmacy: () => ({ mutateAsync: remove, isPending: false }),
}))
vi.mock('@/features/files/FileList', () => ({
  FileList: ({ endpoint, canUpload }: { endpoint: string; canUpload: boolean }) => (
    <div>{`files:${endpoint}:${canUpload ? 'rw' : 'r'}`}</div>
  ),
}))

vi.mock('@/features/users/UsersTable', () => ({
  UsersTable: ({ pharmacyId }: { pharmacyId: number }) => <div>{`users:${pharmacyId}`}</div>,
}))

const t = es.pharmacies

vi.mock('@/features/shipments/ShipmentsTable', () => ({
  ShipmentsTable: ({ fixed }: { fixed?: { pharmacyId?: number } }) => <div>{`shipments:${fixed?.pharmacyId}`}</div>,
}))

describe('PharmacyDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    usePharmacy.mockReturnValue({ data: makePharmacy(), isPending: false, error: null, refetch: vi.fn() })
    account = makeAccount({ permissions: ['pharmacies.view'] })
  })

  it('muestra el resumen por secciones', () => {
    render(<PharmacyDetail id={10} />)

    expect(screen.getByRole('heading', { name: 'Farmacia Centro' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: t.sections.robot })).toBeInTheDocument()
    expect(screen.getByText('B12345678')).toBeInTheDocument()
    expect(screen.getByText('12.5')).toBeInTheDocument()
    expect(screen.getByText('Nixfarma')).toBeInTheDocument()
  })

  it('sin permisos no ofrece editar ni eliminar y los documentos son de solo lectura', async () => {
    render(<PharmacyDetail id={10} />)

    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.documents }))
    expect(screen.getByText('files:/pharmacies/10/files:r')).toBeInTheDocument()
  })

  it('eliminar pide confirmación, refresca la sesión y vuelve al listado', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'pharmacies.update', 'pharmacies.delete'] })
    remove.mockResolvedValue(undefined)
    render(<PharmacyDetail id={10} />)

    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/farmacias/10/editar')
    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(remove).toHaveBeenCalled()
    expect(update).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/farmacias')
  })

  it('la última farmacia no se elimina: muestra el aviso de la API y se queda', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'pharmacies.delete'] })
    remove.mockRejectedValue(new ApiError(422, 'LAST_PHARMACY', 'No puedes eliminar la última farmacia de tu cuenta.'))
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('No puedes eliminar la última farmacia de tu cuenta.', {
      variant: 'error',
    })
    expect(push).not.toHaveBeenCalled()
  })

  it('si la farmacia no existe o no es visible muestra el error con reintentar', () => {
    usePharmacy.mockReturnValue({
      data: undefined,
      isPending: false,
      error: new ApiError(404, 'NOT_FOUND', 'No encontrado.'),
      refetch: vi.fn(),
    })
    render(<PharmacyDetail id={99} />)

    expect(screen.getByText('No encontrado.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })

  it('con users.view muestra la pestaña Usuarios con los usuarios de la farmacia', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'users.view'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.users }))

    expect(screen.getByText('users:10')).toBeInTheDocument()
  })

  it('cada pestaña controla su panel (aria-controls y tabpanel)', async () => {
    render(<PharmacyDetail id={10} />)

    const check = (name: string) => {
      const tab = screen.getByRole('tab', { name })
      const panel = screen.getByRole('tabpanel')
      expect(tab).toHaveAttribute('aria-controls', panel.id)
      expect(panel).toHaveAttribute('aria-labelledby', tab.id)
    }

    check(t.tabs.summary)
    await userEvent.click(screen.getByRole('tab', { name: t.tabs.documents }))
    check(t.tabs.documents)
  })

  it('sin users.view no hay pestaña Usuarios', () => {
    render(<PharmacyDetail id={10} />)

    expect(screen.queryByRole('tab', { name: t.tabs.users })).not.toBeInTheDocument()
  })

  it('con shipments.view tiene la pestaña «Albaranes» con el filtro de la farmacia', async () => {
    account = makeAccount({ permissions: ['pharmacies.view', 'shipments.view'] })
    render(<PharmacyDetail id={10} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.shipments }))

    expect(screen.getByText('shipments:10')).toBeInTheDocument()
  })

  it('sin shipments.view no hay pestaña «Albaranes»', () => {
    render(<PharmacyDetail id={10} />)

    expect(screen.queryByRole('tab', { name: t.tabs.shipments })).not.toBeInTheDocument()
  })
})
