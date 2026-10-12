import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { IncidentForm } from './IncidentForm'
import { emptyIncidentForm, incidentToForm } from './schemas'

const create = vi.fn()
const update = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
const guard = vi.fn()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('@/features/centers/useUnsavedChangesGuard', () => ({
  useUnsavedChangesGuard: (active: boolean, message: string) => guard(active, message),
}))
vi.mock('./api', () => ({
  useCreateIncident: () => ({ mutateAsync: create }),
  useUpdateIncident: () => ({ mutateAsync: update }),
  useMentionCandidates: () => ({ data: [{ id: 7, name: 'Luis Gil' }], isPending: false, isFetching: false }),
}))

const t = es.incidents
const f = t.fields
const CENTERS = [
  { id: 4, nombre_centro: 'Residencia Los Olivos' },
  { id: 5, nombre_centro: 'Clínica Sur' },
]

async function fillRequired(options: { center?: boolean } = {}) {
  if (options.center !== false) {
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.center_id) }))
    await userEvent.click(screen.getByRole('option', { name: 'Residencia Los Olivos' }))
  }
  await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.title) }), 'Nevera sin frío')
  const description = await screen.findByRole('textbox', { name: startsWith(f.description) })
  await userEvent.click(description)
  await userEvent.type(description, 'No enfría')
}

describe('IncidentForm', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.useFakeTimers({ now: new Date('2026-10-12T10:00:00Z'), toFake: ['Date'] })
    create.mockResolvedValue(makeIncident())
    update.mockResolvedValue(makeIncident())
  })
  afterEach(() => vi.useRealTimers())

  it('alta: fecha de hoy, ayuda del título y envío con adjuntos', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)

    expect(screen.getByLabelText(startsWith(f.incident_date))).toHaveValue('2026-10-12')
    expect(screen.getByLabelText(startsWith(f.incident_date))).toHaveAttribute('max', '2026-10-12')
    expect(screen.getByText(f.titleHelp)).toBeInTheDocument()
    await fillRequired()
    const file = new File(['%PDF'], 'parte.pdf', { type: 'application/pdf' })
    await userEvent.upload(screen.getByLabelText(t.attachments.choose, { selector: 'input' }), file)
    expect(screen.getByText(/^parte\.pdf/)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    await waitFor(() => expect(create).toHaveBeenCalled())
    expect(create).toHaveBeenCalledWith({
      center_id: 4,
      incident_date: '2026-10-12',
      title: 'Nevera sin frío',
      description: '<p>No enfría</p>',
      attachments: [file],
    })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.created('INC-2026-0003'), { variant: 'success' })
    expect(push).toHaveBeenCalledWith('/incidencias/12')
  })

  it('avisa de cambios sin guardar solo cuando hay cambios, y deja de avisar al guardar', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    expect(guard).toHaveBeenLastCalledWith(false, t.unsavedConfirm)

    await fillRequired()
    expect(guard).toHaveBeenLastCalledWith(true, t.unsavedConfirm)

    await userEvent.click(screen.getByRole('button', { name: t.create }))
    await waitFor(() => expect(push).toHaveBeenCalled())
    expect(guard).toHaveBeenLastCalledWith(false, t.unsavedConfirm)
  })

  it('aplicar un enlace en la descripción no envía el formulario', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    await fillRequired()
    await userEvent.keyboard('{Control>}a{/Control}')

    await userEvent.click(screen.getByRole('button', { name: t.editor.link }))
    const dialog = screen.getByRole('dialog', { name: t.editor.linkTitle })
    await userEvent.type(within(dialog).getByRole('textbox', { name: startsWith(t.editor.linkUrl) }), 'gesfar.es')
    await userEvent.click(within(dialog).getByRole('button', { name: t.editor.linkApply }))

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(create).not.toHaveBeenCalled()
    expect(screen.getByRole('link', { name: 'No enfría' })).toHaveAttribute('href', 'https://gesfar.es')
  })

  it('el centro de la URL llega elegido', () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(5, '2026-10-12')} />)

    expect(screen.getByRole('combobox', { name: startsWith(f.center_id) })).toHaveTextContent('Clínica Sur')
  })

  it('valida en el cliente y lleva el foco al primer campo con error', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    const description = await screen.findByRole('textbox', { name: startsWith(f.description) })

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(create).not.toHaveBeenCalled()
    const center = screen.getByRole('combobox', { name: startsWith(f.center_id) })
    await waitFor(() => expect(center).toHaveFocus())
    expect(screen.getByRole('textbox', { name: startsWith(f.title) })).toHaveAttribute('aria-invalid', 'true')
    expect(description).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText(t.validation.textRequired)).toBeInTheDocument()
  })

  it('sin centro, la @ de la descripción pide elegir uno', async () => {
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    const description = await screen.findByRole('textbox', { name: startsWith(f.description) })

    await userEvent.click(description)
    await userEvent.type(description, '@')

    expect(await screen.findByText(t.editor.chooseCenterFirst)).toBeInTheDocument()
  })

  it('pinta los 422 de la API en sus campos (mención no válida y adjunto) y enfoca el primero', async () => {
    create.mockRejectedValueOnce(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
        description: ['No puedes mencionar a este usuario'],
        'attachments.0': ['El tipo de archivo no está permitido.'],
      })
    )
    render(<IncidentForm centers={CENTERS} defaultValues={emptyIncidentForm(null, '2026-10-12')} />)
    await fillRequired()
    await userEvent.upload(
      screen.getByLabelText(t.attachments.choose, { selector: 'input' }),
      new File(['x'], 'foto.png', { type: 'image/png' })
    )

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(await screen.findByText('No puedes mencionar a este usuario')).toBeInTheDocument()
    expect(screen.getByText('«foto.png»: El tipo de archivo no está permitido.')).toBeInTheDocument()
    await waitFor(() => expect(screen.getByRole('textbox', { name: startsWith(f.description) })).toHaveFocus())
    expect(push).not.toHaveBeenCalled()
  })

  it('edición: sin selector de centro ni adjuntos; un INVALID_TRANSITION se avisa', async () => {
    update.mockRejectedValueOnce(new ApiError(422, 'INVALID_TRANSITION', 'La incidencia ya está resuelta.'))
    const incident = makeIncident()
    render(<IncidentForm incident={incident} defaultValues={incidentToForm(incident)} />)

    expect(screen.queryByRole('combobox', { name: startsWith(f.center_id) })).not.toBeInTheDocument()
    expect(screen.getByText('Residencia Los Olivos')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.attachments.choose })).not.toBeInTheDocument()
    await screen.findByRole('textbox', { name: startsWith(f.description) })
    await userEvent.clear(screen.getByRole('textbox', { name: startsWith(f.title) }))
    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.title) }), 'Nevera averiada')

    await userEvent.click(screen.getByRole('button', { name: t.saveChanges }))

    await waitFor(() =>
      expect(update).toHaveBeenCalledWith({
        incident_date: '2026-10-12',
        title: 'Nevera averiada',
        description: '<p>No enfría desde <strong>anoche</strong>.</p>',
      })
    )
    expect(enqueueSnackbar).toHaveBeenCalledWith('La incidencia ya está resuelta.', { variant: 'error' })
  })
})
