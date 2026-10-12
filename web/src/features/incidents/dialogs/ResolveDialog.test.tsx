import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { ResolveDialog } from './ResolveDialog'

const transition = vi.fn()
const enqueueSnackbar = vi.fn()
const onClose = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('../api', () => ({
  useIncidentTransition: () => ({ mutateAsync: transition }),
  useMentionCandidates: () => ({ data: [], isPending: false, isFetching: false }),
}))

const t = es.incidents

describe('ResolveDialog', () => {
  beforeEach(() => vi.clearAllMocks())

  it('exige notas y resuelve con ellas', async () => {
    transition.mockResolvedValue(makeIncident({ status: 'resolved' }))
    render(<ResolveDialog incident={makeIncident()} onClose={onClose} />)
    const dialog = screen.getByRole('dialog', { name: t.resolveTitle })
    const notes = await within(dialog).findByRole('textbox', { name: startsWith(t.resolutionNotes) })

    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.resolve }))
    expect(transition).not.toHaveBeenCalled()
    await waitFor(() => expect(notes).toHaveAttribute('aria-invalid', 'true'))
    await waitFor(() => expect(notes).toHaveFocus())

    await userEvent.click(notes)
    await userEvent.type(notes, 'Cambiado el termostato')
    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.resolve }))

    await waitFor(() =>
      expect(transition).toHaveBeenCalledWith({
        action: 'resolve',
        body: { resolution_notes: '<p>Cambiado el termostato</p>' },
      })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.resolve, { variant: 'success' })
    expect(onClose).toHaveBeenCalled()
  })

  it('las notas no ofrecen menciones', async () => {
    render(<ResolveDialog incident={makeIncident()} onClose={onClose} />)
    const notes = await screen.findByRole('textbox', { name: startsWith(t.resolutionNotes) })

    await userEvent.click(notes)
    await userEvent.type(notes, '@')

    expect(screen.queryByText(t.editor.chooseCenterFirst)).not.toBeInTheDocument()
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
  })

  it('al abrirse el cursor está en las notas', async () => {
    render(<ResolveDialog incident={makeIncident()} onClose={onClose} />)
    const notes = await screen.findByRole('textbox', { name: startsWith(t.resolutionNotes) })

    await waitFor(() => expect(notes).toHaveFocus())
  })

  it('un INVALID_TRANSITION avisa con el mensaje y cierra el diálogo', async () => {
    transition.mockRejectedValue(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia ya está resuelta.'))
    render(<ResolveDialog incident={makeIncident()} onClose={onClose} />)
    const notes = await screen.findByRole('textbox', { name: startsWith(t.resolutionNotes) })
    await userEvent.click(notes)
    await userEvent.type(notes, 'Hecho')

    await userEvent.click(screen.getByRole('button', { name: t.actions.resolve }))

    await waitFor(() =>
      expect(enqueueSnackbar).toHaveBeenCalledWith('La incidencia ya está resuelta.', { variant: 'error' })
    )
    expect(onClose).toHaveBeenCalled()
  })
})
