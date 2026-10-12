import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { CommentBox } from './CommentBox'

const create = vi.fn()
const enqueueSnackbar = vi.fn()
const useMentionCandidates = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCreateIncidentComment: () => ({ mutateAsync: create }),
  useMentionCandidates: (centerId: number | null, search: string, enabled: boolean) =>
    useMentionCandidates(centerId, search, enabled),
}))

const t = es.incidents.comments

async function write(text: string) {
  const box = await screen.findByRole('textbox', { name: startsWith(t.label) })
  await userEvent.click(box)
  await userEvent.type(box, text)

  return box
}

describe('CommentBox', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useMentionCandidates.mockReturnValue({ data: [{ id: 7, name: 'Luis Gil' }], isPending: false, isFetching: false })
    create.mockResolvedValue(makeIncident())
  })

  it('publica el comentario con sus adjuntos y deja la caja vacía', async () => {
    render(<CommentBox incident={makeIncident()} />)
    const box = await write('Voy para allá')
    const file = new File(['x'], 'foto.png', { type: 'image/png' })
    await userEvent.upload(screen.getByLabelText(es.incidents.attachments.choose, { selector: 'input' }), file)

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    await waitFor(() => expect(create).toHaveBeenCalledWith({ body: '<p>Voy para allá</p>', attachments: [file] }))
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.added, { variant: 'success' })
    await waitFor(() => expect(box).not.toHaveTextContent('Voy para allá'))
    expect(screen.queryByText(/^foto\.png/)).not.toBeInTheDocument()
  })

  it('el formulario se llama «Añadir comentario», distinto del editor «Comentario»', async () => {
    render(<CommentBox incident={makeIncident()} />)

    expect(await screen.findByRole('form', { name: t.formLabel })).toBeInTheDocument()
    expect(screen.queryByRole('form', { name: t.label })).not.toBeInTheDocument()
    expect(t.formLabel).not.toBe(t.label)
  })

  it('las menciones buscan entre las personas del centro de la incidencia', async () => {
    render(<CommentBox incident={makeIncident()} />)

    await write('@lu')

    await waitFor(() => expect(useMentionCandidates).toHaveBeenLastCalledWith(4, 'lu', true))
  })

  it('vacío no se envía', async () => {
    render(<CommentBox incident={makeIncident()} />)
    const box = await screen.findByRole('textbox', { name: startsWith(t.label) })

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(create).not.toHaveBeenCalled()
    await waitFor(() => expect(box).toHaveAttribute('aria-invalid', 'true'))
  })

  it('una mención no válida se pinta en el editor; un INVALID_TRANSITION se avisa', async () => {
    create.mockRejectedValueOnce(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', { body: ['No puedes mencionar a este usuario'] })
    )
    create.mockRejectedValueOnce(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia está resuelta.'))
    render(<CommentBox incident={makeIncident()} />)
    await write('Hola')

    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(await screen.findByText('No puedes mencionar a este usuario')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    await waitFor(() =>
      expect(enqueueSnackbar).toHaveBeenCalledWith('La incidencia está resuelta.', { variant: 'error' })
    )
  })
})
