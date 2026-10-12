import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { Center, SessionData } from '@/lib/api/types'
import { makeAccount, makeCenter, makeCenterOptions } from '@/test/fixtures'

import { CenterDetail } from './CenterDetail'

const remove = vi.fn()
const report = vi.fn()
const upload = vi.fn()
const removeAvatar = vi.fn()
const saveBlob = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let center: Center = makeCenter()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account } }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCenter: () => ({ data: center, isPending: false, error: null, refetch: vi.fn() }),
  useCenterOptions: () => ({ data: makeCenterOptions() }),
  useDeleteCenter: () => ({ mutateAsync: remove, isPending: false }),
  useDownloadCenterReport: () => ({ mutateAsync: report, isPending: false }),
  useUploadCenterAvatar: () => ({ mutateAsync: upload, isPending: false }),
  useDeleteCenterAvatar: () => ({ mutateAsync: removeAvatar, isPending: false }),
}))
vi.mock('@/features/files/download', () => ({ saveBlob: (...args: unknown[]) => saveBlob(...args) }))
vi.mock('./CenterLocationCard', () => ({ CenterLocationCard: () => <div>ubicación</div> }))
vi.mock('@/features/files/FileList', () => ({
  FileList: ({ endpoint, canUpload }: { endpoint: string; canUpload: boolean }) => (
    <div>{`files:${endpoint}:${canUpload ? 'rw' : 'r'}`}</div>
  ),
}))

vi.mock('@/features/incidents/IncidentsTable', () => ({
  IncidentsTable: ({ centerId }: { centerId?: number }) => <div>{`incidents:${centerId}`}</div>,
}))

vi.mock('@/features/shipments/ShipmentsTable', () => ({
  ShipmentsTable: ({ fixed }: { fixed?: { centerId?: number } }) => <div>{`shipments:${fixed?.centerId}`}</div>,
}))

const t = es.centers
const noAbilities = { update: false, delete: false, manage_documents: false, download_report: false }

describe('CenterDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    center = makeCenter()
    account = makeAccount({ permissions: ['centers.view', 'pharmacies.view'] })
  })

  it('muestra la cabecera y el resumen con un enlace para editar cada paso', () => {
    render(<CenterDetail id={5} />)

    expect(screen.getByRole('heading', { level: 1, name: 'Residencia Los Olivos' })).toBeInTheDocument()
    expect(screen.getByText(t.occupancy('40', '50'))).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: t.stepTitles[4] })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.editStepAria(t.stepTitles[1]) })).toHaveAttribute(
      'href',
      '/centros/5/editar?paso=2'
    )
    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/centros/5/editar')
    expect(screen.getByText('ubicación')).toBeInTheDocument()
  })

  it('sin permisos sobre el centro no ofrece editar, informe, eliminar ni cambiar la foto', async () => {
    center = makeCenter({ can: noAbilities })
    render(<CenterDetail id={5} />)

    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: t.editStepAria(t.stepTitles[0]) })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.downloadReport })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.delete })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.photo.change })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.documents }))
    expect(screen.getByText('files:/centers/5/files:r')).toBeInTheDocument()
  })

  it('descarga el informe en PDF con el cliente autenticado', async () => {
    const blob = new Blob(['%PDF'])
    report.mockResolvedValue({ blob, filename: 'informe-centro-olivos-2026-10-09.pdf' })
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadReport }))

    expect(saveBlob).toHaveBeenCalledWith(blob, 'informe-centro-olivos-2026-10-09.pdf')
  })

  it('si el informe falla lo avisa', async () => {
    report.mockRejectedValue(new ApiError(500, 'HTTP_ERROR', 'Fallo'))
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadReport }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.reportError, { variant: 'error' })
    expect(saveBlob).not.toHaveBeenCalled()
  })

  it('elimina tras confirmar y vuelve al listado', async () => {
    remove.mockResolvedValue(undefined)
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    const dialog = screen.getByRole('dialog')
    expect(dialog).toHaveTextContent(t.deleteConfirm('Residencia Los Olivos'))
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    await waitFor(() => expect(push).toHaveBeenCalledWith('/centros'))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted, { variant: 'success' })
  })

  it('la pestaña Farmacias enlaza a cada farmacia y lleva al paso 6 para cambiarlas', async () => {
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('tab', { name: t.tabs.pharmacies }))

    expect(screen.getByRole('link', { name: 'Farmacia Centro' })).toHaveAttribute('href', '/farmacias/10')
    expect(screen.getByRole('link', { name: t.editPharmacies })).toHaveAttribute('href', '/centros/5/editar?paso=6')
  })

  it('cambia la foto con una imagen válida y rechaza las demás sin llamar a la API', async () => {
    // Sin `applyAccept`, el GIF llega al componente aunque el `accept` del input no lo admita (como al arrastrarlo).
    const user = userEvent.setup({ applyAccept: false })
    upload.mockResolvedValue(makeCenter())
    render(<CenterDetail id={5} />)
    const input = screen.getByLabelText(t.photo.change, { selector: 'input' })

    await user.upload(input, new File(['x'], 'logo.png', { type: 'image/png' }))
    expect(upload).toHaveBeenCalledTimes(1)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.photo.saved, { variant: 'success' })

    await user.upload(input, new File(['x'], 'logo.gif', { type: 'image/gif' }))
    expect(upload).toHaveBeenCalledTimes(1)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.photo.invalid, { variant: 'error' })
  })

  it('la pestaña «Técnicos» solo aparece con users.view (sin él la API no envía técnicos)', () => {
    const { unmount } = render(<CenterDetail id={5} />)
    expect(screen.queryByRole('tab', { name: t.tabs.technicians })).not.toBeInTheDocument()
    unmount()

    account = makeAccount({ permissions: ['centers.view', 'users.view'] })
    render(<CenterDetail id={5} />)
    expect(screen.getByRole('tab', { name: t.tabs.technicians })).toBeInTheDocument()
  })

  it('la pestaña «Albaranes» solo aparece con shipments.view y lista los del centro', async () => {
    const { unmount } = render(<CenterDetail id={5} />)
    expect(screen.queryByRole('tab', { name: t.tabs.shipments })).not.toBeInTheDocument()
    unmount()

    account = makeAccount({ permissions: ['centers.view', 'shipments.view'] })
    render(<CenterDetail id={5} />)
    await userEvent.click(screen.getByRole('tab', { name: t.tabs.shipments }))

    expect(screen.getByText('shipments:5')).toBeInTheDocument()
  })

  it('la pestaña «Incidencias» solo aparece con incidents.view y lista las del centro', async () => {
    const { unmount } = render(<CenterDetail id={5} />)
    expect(screen.queryByRole('tab', { name: t.tabs.incidents })).not.toBeInTheDocument()
    unmount()

    account = makeAccount({ permissions: ['centers.view', 'incidents.view'] })
    render(<CenterDetail id={5} />)
    await userEvent.click(screen.getByRole('tab', { name: t.tabs.incidents }))

    expect(screen.getByText('incidents:5')).toBeInTheDocument()
  })

  it('si tiene albaranes sin cerrar, el borrado muestra el mensaje de la API y se queda', async () => {
    const message = 'Este centro tiene 2 albaranes sin cerrar.'
    remove.mockRejectedValue(new ApiError(409, 'RESOURCE_IN_USE', message))
    render(<CenterDetail id={5} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(enqueueSnackbar).not.toHaveBeenCalled()
    expect(push).not.toHaveBeenCalled()
  })
})
