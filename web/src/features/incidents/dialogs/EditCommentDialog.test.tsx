import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { StrictMode } from 'react'
import { flushSync } from 'react-dom'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeIncident, makeIncidentEntry } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { EditCommentDialog } from './EditCommentDialog'

const updateComment = vi.fn()
const enqueueSnackbar = vi.fn()
const onClose = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('../api', () => ({
  useUpdateIncidentComment: () => ({ mutateAsync: updateComment }),
  useMentionCandidates: () => ({ data: [], isPending: false, isFetching: false }),
}))

const t = es.incidents

describe('EditCommentDialog', () => {
  beforeEach(() => vi.clearAllMocks())

  it('en StrictMode y con la ventana sin pintar (requestAnimationFrame parado) el cursor queda al final del texto', async () => {
    const raf = vi.spyOn(window, 'requestAnimationFrame').mockImplementation(() => 0)
    onTestFinished(() => raf.mockRestore())
    const outside = document.createElement('button')
    document.body.append(outside)
    onTestFinished(() => outside.remove())
    outside.focus()
    render(
      <StrictMode>
        <EditCommentDialog incidentId={12} centerId={4} entry={makeIncidentEntry()} onClose={onClose} />
      </StrictMode>
    )
    const body = await screen.findByRole('textbox', { name: startsWith(t.comments.label) })

    await waitFor(() => expect(body).toHaveFocus())
    await userEvent.keyboard(' Ya estoy')
    expect(body).toHaveTextContent('Voy para allá. Ya estoy')
  })

  it('Escape con la lista de menciones abierta solo cierra la lista; el siguiente cierra el diálogo', async () => {
    render(<EditCommentDialog incidentId={12} centerId={4} entry={makeIncidentEntry()} onClose={onClose} />)
    const body = await screen.findByRole('textbox', { name: startsWith(t.comments.label) })
    // Orden real del navegador: React pinta el cierre de la sugerencia antes de despachar el keydown al Modal.
    body.parentElement!.addEventListener('keydown', () => flushSync(() => {}))
    await waitFor(() => expect(body).toHaveFocus())

    await userEvent.keyboard(' Aviso a @An')
    expect(await screen.findByText(t.editor.noMatches)).toBeInTheDocument()
    await userEvent.keyboard('{Escape}')

    await waitFor(() => expect(screen.queryByText(t.editor.noMatches)).not.toBeInTheDocument())
    expect(onClose).not.toHaveBeenCalled()
    expect(screen.getByRole('dialog', { name: t.comments.editTitle })).toBeInTheDocument()

    await userEvent.keyboard('{Escape}')
    expect(onClose).toHaveBeenCalled()
  })

  it('parte del texto guardado y guarda el cambio', async () => {
    updateComment.mockResolvedValue(makeIncident())
    render(<EditCommentDialog incidentId={12} centerId={4} entry={makeIncidentEntry()} onClose={onClose} />)
    const body = await screen.findByRole('textbox', { name: startsWith(t.comments.label) })
    expect(body).toHaveTextContent('Voy para allá.')

    await waitFor(() => expect(body).toHaveFocus())
    await userEvent.type(body, ' Ya estoy')
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    await waitFor(() =>
      expect(updateComment).toHaveBeenCalledWith({ commentId: 40, body: '<p>Voy para allá. Ya estoy</p>' })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.comments.updated, { variant: 'success' })
    expect(onClose).toHaveBeenCalled()
  })

  it('Escape con la lista de menciones abierta no cierra el diálogo', async () => {
    render(<EditCommentDialog incidentId={12} centerId={4} entry={makeIncidentEntry()} onClose={onClose} />)
    const body = await screen.findByRole('textbox', { name: startsWith(t.comments.label) })
    await userEvent.click(body)
    await userEvent.type(body, ' @lu')
    expect(await screen.findByText(t.editor.noMatches)).toBeInTheDocument()

    await userEvent.keyboard('{Escape}')

    await waitFor(() => expect(screen.queryByText(t.editor.noMatches)).not.toBeInTheDocument())
    expect(onClose).not.toHaveBeenCalled()
    expect(screen.getByRole('dialog', { name: t.comments.editTitle })).toBeInTheDocument()
  })

  it('fuera de los 15 minutos avisa con el motivo de la API y cierra el diálogo', async () => {
    updateComment.mockRejectedValue(
      new ApiError(
        403,
        'FORBIDDEN',
        'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.'
      )
    )
    render(<EditCommentDialog incidentId={12} centerId={4} entry={makeIncidentEntry()} onClose={onClose} />)
    await screen.findByRole('textbox', { name: startsWith(t.comments.label) })

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    await waitFor(() =>
      expect(enqueueSnackbar).toHaveBeenCalledWith(
        'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.',
        { variant: 'error' }
      )
    )
    expect(onClose).toHaveBeenCalled()
  })
})
