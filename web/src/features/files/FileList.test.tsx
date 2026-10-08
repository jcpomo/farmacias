import { fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { StoredFile } from '@/lib/api/types'

import { FileList } from './FileList'
import { MAX_FILE_BYTES } from './rules'

const filesState = vi.fn()
const upload = vi.fn()
const remove = vi.fn()
const getUrl = vi.fn()
const openUrl = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./openUrl', () => ({ openUrl: (url: string) => openUrl(url) }))
vi.mock('./api', () => ({
  useFiles: () => filesState(),
  useUploadFile: () => ({ mutateAsync: upload, isPending: false }),
  useDeleteFile: () => ({ mutateAsync: remove, isPending: false }),
  useFileUrl: () => ({ mutateAsync: getUrl, isPending: false }),
}))

const t = es.files

const stored: StoredFile = {
  id: 4,
  category: 'document',
  original_name: 'contrato.pdf',
  mime: 'application/pdf',
  size: 1536,
  uploaded_by: { id: 1, name: 'Ana López' },
  created_at: '2026-10-08T10:00:00Z',
}

const pdf = (name = 'receta.pdf') => new File(['%PDF'], name, { type: 'application/pdf' })

describe('FileList', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    filesState.mockReturnValue({ isPending: false, isError: false, error: null, data: [stored], refetch: vi.fn() })
  })

  it('lista nombre, tamaño, fecha y quién lo subió', () => {
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    expect(screen.getByText('contrato.pdf')).toBeInTheDocument()
    expect(screen.getByText(/1,5 KB/)).toHaveTextContent('Ana López')
  })

  it('descarga pidiendo la URL firmada y abriéndola', async () => {
    getUrl.mockResolvedValue('https://files.test/firmada')
    render(<FileList endpoint="/pharmacies/5/files" canUpload={false} canDelete={false} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadAria('contrato.pdf') }))

    expect(getUrl).toHaveBeenCalledWith(4)
    expect(openUrl).toHaveBeenCalledWith('https://files.test/firmada')
  })

  it('avisa con un enlace «Abrir» por si el navegador bloquea la pestaña', async () => {
    getUrl.mockResolvedValue('https://files.test/firmada')
    render(<FileList endpoint="/pharmacies/5/files" canUpload={false} canDelete={false} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadAria('contrato.pdf') }))

    const [message, options] = enqueueSnackbar.mock.calls[0]
    expect(message).toContain(t.ready('contrato.pdf'))
    render(<>{options.action('key')}</>)
    const link = screen.getByRole('link', { name: t.open })
    expect(link).toHaveAttribute('href', 'https://files.test/firmada')
    expect(link).toHaveAttribute('target', '_blank')
    expect(link).toHaveAttribute('rel', 'noopener noreferrer')
  })

  it('muestra el error si falla la descarga', async () => {
    getUrl.mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'No existe'))
    render(<FileList endpoint="/pharmacies/5/files" canUpload={false} canDelete={false} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadAria('contrato.pdf') }))

    expect(openUrl).not.toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith('No existe', { variant: 'error' })
  })

  it('muestra el error si falla el borrado', async () => {
    remove.mockRejectedValue(new ApiError(403, 'FORBIDDEN', 'Sin permiso'))
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('contrato.pdf') }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: es.common.delete }))

    expect(enqueueSnackbar).toHaveBeenCalledWith('Sin permiso', { variant: 'error' })
  })

  it.each(['{Enter}', ' '])('el botón «Elegir archivo» abre el selector con el teclado (%s)', async key => {
    const click = vi.spyOn(HTMLInputElement.prototype, 'click').mockImplementation(() => {})
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    screen.getByRole('button', { name: t.choose }).focus()
    await userEvent.keyboard(key)

    expect(click).toHaveBeenCalledTimes(1)
    click.mockRestore()
  })

  it('sube el archivo elegido y avisa del éxito', async () => {
    upload.mockResolvedValue({ ...stored, id: 5, original_name: 'receta.pdf' })
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    const file = pdf()
    await userEvent.upload(screen.getByLabelText(t.choose), file)

    expect(upload).toHaveBeenCalledWith(file)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.uploaded('receta.pdf'), { variant: 'success' })
  })

  it('al soltar varios archivos rechaza en el navegador los no permitidos y sube los válidos', () => {
    upload.mockResolvedValue(stored)
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    const big = pdf('grande.pdf')
    Object.defineProperty(big, 'size', { value: MAX_FILE_BYTES + 1 })
    const exe = new File(['x'], 'virus.exe')
    const ok = pdf('bueno.pdf')

    fireEvent.drop(screen.getByRole('region', { name: t.dropZone }), { dataTransfer: { files: [exe, big, ok] } })

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.invalidType('virus.exe'), { variant: 'error' })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.tooLarge('grande.pdf'), { variant: 'error' })
    expect(upload).toHaveBeenCalledTimes(1)
    expect(upload).toHaveBeenCalledWith(ok)
  })

  it('muestra el error de la API al subir (tipo real no permitido)', async () => {
    upload.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'x', { file: ['El tipo de archivo no está permitido.'] })
    )
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    await userEvent.upload(screen.getByLabelText(t.choose), pdf())

    expect(enqueueSnackbar).toHaveBeenCalledWith('El tipo de archivo no está permitido.', { variant: 'error' })
  })

  it('borra tras confirmar', async () => {
    remove.mockResolvedValue(undefined)
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('contrato.pdf') }))
    const dialog = screen.getByRole('dialog')
    expect(dialog).toHaveTextContent(t.deleteConfirm('contrato.pdf'))
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    expect(remove).toHaveBeenCalledWith(4)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted, { variant: 'success' })
  })

  it('sin permisos solo deja descargar', () => {
    render(<FileList endpoint="/pharmacies/5/files" canUpload={false} canDelete={false} />)

    expect(screen.queryByLabelText(t.choose)).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.deleteAria('contrato.pdf') })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.downloadAria('contrato.pdf') })).toBeInTheDocument()
  })

  it('si la API niega el acceso al listado (403) no pinta la sección', () => {
    filesState.mockReturnValue({
      isPending: false,
      isError: true,
      error: new ApiError(403, 'FORBIDDEN', 'Solo un Titular puede gestionar a otro Titular.'),
      data: undefined,
      refetch: vi.fn(),
    })
    const { container } = render(<FileList endpoint="/users/1/files" canUpload canDelete />)

    expect(container).toBeEmptyDOMElement()
    expect(screen.queryByRole('region', { name: t.dropZone })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: es.common.retry })).not.toBeInTheDocument()
  })

  it('si falla el listado ofrece reintentar', () => {
    filesState.mockReturnValue({
      isPending: false,
      isError: true,
      error: new ApiError(500, 'SERVER_ERROR', 'Fallo'),
      data: undefined,
      refetch: vi.fn(),
    })
    render(<FileList endpoint="/pharmacies/5/files" canUpload canDelete />)

    expect(screen.getByText('Fallo')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })
})
