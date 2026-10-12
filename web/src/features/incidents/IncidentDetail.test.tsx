import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { Incident } from '@/lib/api/types'
import { makeIncident, NO_INCIDENT_ABILITIES } from '@/test/fixtures'

import { IncidentDetail } from './IncidentDetail'

const transition = vi.fn()
const remove = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
let incident: Incident = makeIncident()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useIncident: () => ({ data: incident, isPending: false, error: null, refetch: vi.fn() }),
  useIncidentTransition: () => ({ mutateAsync: transition, isPending: false }),
  useDeleteIncident: () => ({ mutateAsync: remove, isPending: false }),
}))
vi.mock('./dialogs/ResolveDialog', () => ({ ResolveDialog: () => <div>dialog:resolve</div> }))
vi.mock('./IncidentAttachments', () => ({ IncidentAttachments: () => <div>adjuntos</div> }))
vi.mock('./IncidentTimeline', () => ({ IncidentTimeline: () => <div>línea de tiempo</div> }))
vi.mock('./CommentBox', () => ({ CommentBox: () => <div>caja de comentario</div> }))

const t = es.incidents

describe('IncidentDetail', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    incident = makeIncident()
  })

  it('cabecera: código, estado, título, centro enlazado, fecha y autor; botones de una abierta', async () => {
    render(<IncidentDetail id={12} />)

    expect(screen.getByRole('heading', { level: 1, name: 'INC-2026-0003' })).toBeInTheDocument()
    expect(screen.getByText(t.statuses.open)).toBeInTheDocument()
    expect(screen.getByText('Nevera de la planta 2 sin frío')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Residencia Los Olivos' })).toHaveAttribute('href', '/centros/4')
    expect(screen.getByText(/12\/10\/2026 · Creada por Ana Ruiz/)).toBeInTheDocument()
    expect(await screen.findByText('anoche')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.start })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.actions.resolve })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.actions.reopen })).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: es.common.edit })).toHaveAttribute('href', '/incidencias/12/editar')
    expect(screen.getByRole('button', { name: es.common.delete })).toBeInTheDocument()
    expect(screen.getByText('caja de comentario')).toBeInTheDocument()
  })

  it('sin abilities no hay botones ni caja de comentario; un centro no visible no se enlaza', () => {
    incident = makeIncident({
      abilities: NO_INCIDENT_ABILITIES,
      center: { id: 4, name: 'Residencia Los Olivos', visible: false },
    })
    render(<IncidentDetail id={12} />)

    for (const name of [t.actions.start, t.actions.resolve, t.actions.reopen, es.common.delete])
      expect(screen.queryByRole('button', { name })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: es.common.edit })).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Residencia Los Olivos' })).not.toBeInTheDocument()
    expect(screen.getByText(/Residencia Los Olivos/)).toBeInTheDocument()
    expect(screen.queryByText('caja de comentario')).not.toBeInTheDocument()
  })

  it('resuelta: recuadro con las notas, quién y cuándo, «Reabrir» y aviso de que no admite comentarios', async () => {
    incident = makeIncident({
      status: 'resolved',
      resolution_notes: '<p>Cambiado el termostato.</p>',
      resolved_at: '2026-10-12T12:00:00+00:00',
      resolved_by: { id: 7, name: 'Luis Gil' },
      abilities: { ...NO_INCIDENT_ABILITIES, reopen: true },
    })
    render(<IncidentDetail id={12} />)

    const box = screen.getByRole('region', { name: t.resolution.title })
    expect(await within(box).findByText('Cambiado el termostato.')).toBeInTheDocument()
    expect(box).toHaveTextContent(t.resolution.meta('Luis Gil', '12/10/2026, 14:00'))
    expect(screen.getByText(t.comments.closed)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.actions.reopen }))
    const dialog = screen.getByRole('dialog', { name: t.reopenTitle })
    await userEvent.click(within(dialog).getByRole('button', { name: t.actions.reopen }))

    expect(transition).toHaveBeenCalledWith({ action: 'reopen' })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.reopen, { variant: 'success' })
  })

  it('pasar a en curso; un INVALID_TRANSITION muestra el mensaje de la API', async () => {
    transition.mockResolvedValueOnce(makeIncident({ status: 'in_progress' }))
    transition.mockRejectedValueOnce(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia ya está en curso.'))
    render(<IncidentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.start }))
    expect(transition).toHaveBeenCalledWith({ action: 'start' })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.done.start, { variant: 'success' })

    await userEvent.click(screen.getByRole('button', { name: t.actions.start }))
    expect(enqueueSnackbar).toHaveBeenLastCalledWith('La incidencia ya está en curso.', { variant: 'error' })
  })

  it('«Resolver» abre su diálogo', async () => {
    render(<IncidentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: t.actions.resolve }))

    expect(screen.getByText('dialog:resolve')).toBeInTheDocument()
  })

  it('borrar avisa de que no se puede deshacer y vuelve al listado', async () => {
    render(<IncidentDetail id={12} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.delete }))
    const dialog = screen.getByRole('dialog', { name: t.deleteTitle })
    expect(dialog).toHaveTextContent(t.deleteConfirm('INC-2026-0003'))
    await userEvent.click(within(dialog).getByRole('button', { name: es.common.delete }))

    expect(remove).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/incidencias')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.deleted('INC-2026-0003'), { variant: 'success' })
  })
})
