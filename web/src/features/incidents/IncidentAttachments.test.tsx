import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { ReactNode } from 'react'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeAttachment, makeIncident, NO_INCIDENT_ABILITIES } from '@/test/fixtures'

import { IncidentAttachments } from './IncidentAttachments'

const add = vi.fn()
const remove = vi.fn()
const fileUrl = vi.fn()
const openUrl = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useAddIncidentAttachments: () => ({ mutateAsync: add, isPending: false }),
  useDeleteIncidentAttachment: () => ({ mutateAsync: remove, isPending: false }),
}))
vi.mock('@/features/files/api', () => ({
  useSignedFileUrl: (id: number) => ({ data: `https://files.test/${id}`, isError: false }),
  useFileUrl: () => ({ mutateAsync: fileUrl, isPending: false }),
}))
vi.mock('@/features/files/openUrl', () => ({ openUrl: (url: string) => openUrl(url) }))

const t = es.incidents.attachments
const PHOTO = makeAttachment({ id: 32, original_name: 'nevera.jpg', mime: 'image/jpeg' })

describe('IncidentAttachments', () => {
  beforeEach(() => vi.clearAllMocks())

  it('las imágenes con miniatura y el resto con icono; al pulsar se abren con la URL firmada', async () => {
    fileUrl.mockResolvedValue('https://files.test/firmada-31')
    render(<IncidentAttachments incident={makeIncident({ attachments: [makeAttachment(), PHOTO] })} />)

    expect(screen.getByRole('img', { name: 'nevera.jpg' })).toHaveAttribute('src', 'https://files.test/32')
    await userEvent.click(screen.getByRole('button', { name: t.openAria('nevera.jpg') }))
    expect(openUrl).toHaveBeenLastCalledWith('https://files.test/32')

    await userEvent.click(screen.getByRole('button', { name: t.openAria('parte.pdf') }))
    expect(fileUrl).toHaveBeenCalledWith(31)
    expect(openUrl).toHaveBeenLastCalledWith('https://files.test/firmada-31')
    // Por si el navegador bloquea la pestaña abierta tras el `await`: aviso con un enlace directo.
    const [message, options] = enqueueSnackbar.mock.lastCall as [string, { variant: string; action: () => ReactNode }]
    expect(message).toBe(es.files.ready('parte.pdf'))
    expect(options.variant).toBe('info')
    render(<>{options.action()}</>)
    expect(screen.getByRole('link', { name: es.files.open })).toHaveAttribute('href', 'https://files.test/firmada-31')
  })

  it('con abilities.update añade varios archivos en una petición', async () => {
    add.mockResolvedValue(makeIncident())
    render(<IncidentAttachments incident={makeIncident()} />)
    const files = [new File(['x'], 'a.pdf'), new File(['x'], 'b.png')]

    await userEvent.upload(screen.getByLabelText(t.add, { selector: 'input' }), files)

    expect(add).toHaveBeenCalledWith(files)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.added(2), { variant: 'success' })
  })

  it('un 422 de un adjunto se avisa con el nombre del archivo', async () => {
    add.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', { 'attachments.0': ['El tipo no está permitido.'] })
    )
    render(<IncidentAttachments incident={makeIncident()} />)

    await userEvent.upload(screen.getByLabelText(t.add, { selector: 'input' }), new File(['x'], 'raro.pdf'))

    expect(enqueueSnackbar).toHaveBeenCalledWith('«raro.pdf»: El tipo no está permitido.', { variant: 'error' })
  })

  it('si se eligen más archivos de los que caben, dice cuántos caben y no envía nada', async () => {
    const attachments = Array.from({ length: 9 }, (_, index) => makeAttachment({ id: 100 + index }))
    render(<IncidentAttachments incident={makeIncident({ attachments })} />)

    await userEvent.upload(screen.getByLabelText(t.add, { selector: 'input' }), [
      new File(['x'], 'a.pdf'),
      new File(['x'], 'b.pdf'),
    ])

    expect(add).not.toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.room(1), { variant: 'warning' })
  })

  it('con 10 adjuntos no deja añadir más', () => {
    const attachments = Array.from({ length: 10 }, (_, index) => makeAttachment({ id: 100 + index }))
    render(<IncidentAttachments incident={makeIncident({ attachments })} />)

    expect(screen.getByRole('button', { name: t.add })).toBeDisabled()
    expect(screen.getByText(t.full(10))).toBeInTheDocument()
  })

  it('borrar pide confirmación; sin abilities.update no hay ni añadir ni borrar', async () => {
    remove.mockResolvedValue(undefined)
    const { unmount } = render(<IncidentAttachments incident={makeIncident()} />)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('parte.pdf') }))
    const dialog = screen.getByRole('dialog', { name: t.deleteTitle })
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))
    expect(remove).toHaveBeenCalledWith(31)
    unmount()

    render(<IncidentAttachments incident={makeIncident({ abilities: NO_INCIDENT_ABILITIES })} />)
    expect(screen.queryByRole('button', { name: t.add })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.deleteAria('parte.pdf') })).not.toBeInTheDocument()
  })
})
