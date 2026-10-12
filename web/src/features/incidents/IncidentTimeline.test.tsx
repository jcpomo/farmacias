import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { formatDateTime } from '@/lib/format'
import { makeAttachment, makeIncident, makeIncidentEntry } from '@/test/fixtures'

import { IncidentTimeline } from './IncidentTimeline'

const removeComment = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useDeleteIncidentComment: () => ({ mutateAsync: removeComment, isPending: false }),
  useDeleteIncidentAttachment: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))
vi.mock('@/features/files/api', () => ({
  useSignedFileUrl: () => ({ data: 'https://files.test/x', isError: false }),
  useFileUrl: () => ({ mutateAsync: vi.fn(), isPending: false }),
}))
vi.mock('./dialogs/EditCommentDialog', () => ({
  EditCommentDialog: ({ entry }: { entry: { id: number } }) => <div>{`dialog:edit:${entry.id}`}</div>,
}))

const t = es.incidents.timeline

const TIMELINE = [
  makeIncidentEntry({
    id: 40,
    body: '<p>Voy para &#64;allá.</p>',
    edited_at: '2026-10-12T10:35:00+00:00',
    attachments: [makeAttachment({ id: 50, original_name: 'nevera.jpg', mime: 'image/jpeg' })],
    can_edit: true,
    can_delete: true,
  }),
  makeIncidentEntry({ id: 41, type: 'status_changed', body: null, status_from: 'open', status_to: 'in_progress' }),
  makeIncidentEntry({
    id: 42,
    type: 'resolved',
    body: '<p>Cambiado el termostato.</p>',
    status_from: 'in_progress',
    status_to: 'resolved',
  }),
  makeIncidentEntry({
    id: 43,
    type: 'reopened',
    author: { id: 9, name: 'Ana Ruiz' },
    body: null,
    status_from: 'resolved',
    status_to: 'open',
  }),
]

describe('IncidentTimeline', () => {
  beforeEach(() => vi.clearAllMocks())

  it('comentarios con autor, «(editado)», texto y adjuntos; entradas de estado como líneas breves', async () => {
    render(<IncidentTimeline incident={makeIncident({ timeline: TIMELINE })} />)

    // Solo las entradas (hijas directas): los adjuntos de un comentario son otra lista dentro.
    const items = Array.from(screen.getByRole('list', { name: t.title }).children) as HTMLElement[]
    expect(items).toHaveLength(4)
    expect(items[0]).toHaveTextContent('Luis Gil')
    expect(items[0]).toHaveTextContent(t.edited)
    expect(await within(items[0]).findByText('Voy para @allá.')).toBeInTheDocument()
    expect(within(items[0]).getByRole('img', { name: 'nevera.jpg' })).toHaveAttribute('src', 'https://files.test/x')
    expect(items[1]).toHaveTextContent(t.statusChanged('Luis Gil', 'en curso'))
    expect(items[2]).toHaveTextContent(t.resolved('Luis Gil'))
    expect(await within(items[2]).findByText('Cambiado el termostato.')).toBeInTheDocument()
    expect(items[3]).toHaveTextContent(t.reopened('Ana Ruiz'))
  })

  it('Editar y Borrar solo con can_edit / can_delete', () => {
    render(
      <IncidentTimeline
        incident={makeIncident({ timeline: [makeIncidentEntry({ can_edit: false, can_delete: false })] })}
      />
    )

    expect(screen.queryByRole('button', { name: t.editAria('Luis Gil') })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.deleteAria('Luis Gil') })).not.toBeInTheDocument()
  })

  it('Editar abre el diálogo de ese comentario', async () => {
    render(<IncidentTimeline incident={makeIncident({ timeline: TIMELINE })} />)

    await userEvent.click(screen.getByRole('button', { name: t.editAria('Luis Gil') }))

    expect(screen.getByText('dialog:edit:40')).toBeInTheDocument()
  })

  it('borrar pide confirmación; fuera de los 15 minutos avisa con el motivo de la API', async () => {
    removeComment.mockRejectedValueOnce(
      new ApiError(
        403,
        'FORBIDDEN',
        'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.'
      )
    )
    render(<IncidentTimeline incident={makeIncident({ timeline: TIMELINE })} />)

    await userEvent.click(screen.getByRole('button', { name: t.deleteAria('Luis Gil') }))
    const dialog = screen.getByRole('dialog', { name: es.incidents.comments.deleteTitle })
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    expect(removeComment).toHaveBeenCalledWith(40)
    expect(enqueueSnackbar).toHaveBeenCalledWith(
      'Solo puedes editar o borrar tu comentario durante los 15 minutos siguientes a publicarlo.',
      { variant: 'error' }
    )
  })

  it('la hora relativa conserva su texto y el tooltip con la fecha completa la describe, no la renombra', () => {
    const { container } = render(<IncidentTimeline incident={makeIncident({ timeline: TIMELINE })} />)
    const times = container.querySelectorAll('time')

    expect(times.length).toBeGreaterThan(0)
    for (const time of times) {
      expect(time).not.toHaveAttribute('aria-label')
      expect(time).toHaveAttribute('title', formatDateTime(time.getAttribute('datetime')))
    }
  })

  it('sin entradas lo dice', () => {
    render(<IncidentTimeline incident={makeIncident({ timeline: [] })} />)

    expect(screen.getByText(t.empty)).toBeInTheDocument()
  })
})
