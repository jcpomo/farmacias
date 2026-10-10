import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { SessionData } from '@/lib/api/types'
import { makeAccount, makeCenter, makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { CenterWizard } from './CenterWizard'
import { draftKey, parseDraft } from './draft'
import { toCenterPayload } from './schemas'
import { centerToForm } from './schemas/form'

const create = vi.fn()
const push = vi.fn()
const enqueueSnackbar = vi.fn()
const update = vi.fn()
let account: SessionData = makeAccount()

vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))
vi.mock('next-auth/react', () => ({ useSession: () => ({ data: { account }, update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useCenterOptions: () => ({ data: makeCenterOptions(), isPending: false, error: null, refetch: vi.fn() }),
  useCreateCenter: () => ({ mutateAsync: create, isPending: false }),
}))

const t = es.centers
const f = t.fields
const KEY = draftKey(1, 1)
const title = (step: number) => screen.getByRole('heading', { name: t.stepTitles[step - 1] })
const yes = (label: string) =>
  userEvent.click(within(screen.getByRole('radiogroup', { name: startsWith(label) })).getByLabelText(es.common.yes))

function storeDraft(step: number) {
  sessionStorage.setItem(KEY, JSON.stringify({ step, values: centerToForm(makeCenter()) }))
}

async function fillStep1() {
  await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) }), 'Residencia Sol')
  await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.zip) }), '46001')
  await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.tipos_centro) }))
  await userEvent.click(screen.getByRole('option', { name: 'Residencia' }))
  await userEvent.keyboard('{Escape}')
  await userEvent.click(
    within(screen.getByRole('radiogroup', { name: startsWith(f.gestion) })).getByLabelText('Pública')
  )
  await userEvent.click(
    within(screen.getByRole('radiogroup', { name: startsWith(f.titularidad) })).getByLabelText('Pública')
  )
  for (const name of [f.plazas_autorizadas, f.media_ocupacion, f.plazas_ocupadas]) {
    await userEvent.type(screen.getByRole('textbox', { name: startsWith(name) }), '30')
  }
  await yes(f.actividad_sanitaria)
  await yes(f.deposito_medicamentos)
  await yes(f.servicio_farmacia)
}

describe('CenterWizard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    sessionStorage.clear()
    // Con plazas de centros libres (el `makeAccount()` por defecto tiene 0 de 0): el caso sin plazas tiene su prueba.
    account = makeAccount({
      permissions: ['centers.view', 'centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 3, users: 5 },
        usage: { pharmacies: 1, centers: 0, users: 1 },
      },
    })
  })

  it('«Continuar» valida el paso y «Atrás» no pierde lo escrito', async () => {
    render(<CenterWizard />)

    expect(screen.getByRole('combobox', { name: startsWith(f.status) })).toHaveTextContent('Activo')
    expect(screen.queryByText(t.limitStartsPending)).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.next }))
    expect(title(1)).toBeInTheDocument()
    expect(screen.getAllByText(es.validation.required).length).toBeGreaterThan(0)

    await fillStep1()
    await userEvent.click(screen.getByRole('button', { name: t.next }))
    expect(title(2)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.back }))
    expect(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) })).toHaveValue('Residencia Sol')
  })

  it('recupera el borrador y crea el centro con un único POST', async () => {
    storeDraft(7)
    create.mockResolvedValue(makeCenter({ id: 9 }))
    render(<CenterWizard />)

    expect(screen.getByText(t.draftFound)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    expect(title(7)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(create).toHaveBeenCalledTimes(1)
    expect(create).toHaveBeenCalledWith(toCenterPayload(centerToForm(makeCenter()), 'internal'))
    expect(push).toHaveBeenCalledWith('/centros/9')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.created, { variant: 'success' })
    expect(sessionStorage.getItem(KEY)).toBeNull()
  })

  it('«Empezar de cero» descarta el borrador', async () => {
    storeDraft(4)
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftDiscard }))

    expect(screen.queryByText(t.draftFound)).not.toBeInTheDocument()
    expect(sessionStorage.getItem(KEY)).toBeNull()
    expect(title(1)).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) })).toHaveValue('')
  })

  it('un 422 lleva al primer paso con error y lo pinta en su campo', async () => {
    storeDraft(7)
    create.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
        'medicos.0.nombre': ['Falta el nombre.'],
        zip: ['El código postal no es válido.'],
      })
    )
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(title(1)).toBeInTheDocument()
    expect(screen.getByText('El código postal no es válido.')).toBeInTheDocument()
    expect(push).not.toHaveBeenCalled()
  })

  it('si la API dice que no quedan plazas, vuelve al estado con el aviso del plan', async () => {
    storeDraft(7)
    create.mockRejectedValue(new ApiError(422, 'PLAN_LIMIT_REACHED', 'Límite'))
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    await userEvent.click(screen.getByRole('button', { name: t.create }))

    expect(title(1)).toBeInTheDocument()
    expect(screen.getByRole('alert')).toHaveTextContent(es.plan.centersReached)
    expect(screen.getByText(t.validation.statusLimit)).toBeInTheDocument()
    expect(update).toHaveBeenCalled()
  })

  it('sin plazas de centros activos empieza como «Pendiente» y lo explica', () => {
    // El uso de la sesión cuenta los activos de todo el cliente: vale aunque quien crea no vea todas las farmacias.
    account = makeAccount({
      permissions: ['centers.view', 'centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 2, users: 5 },
        usage: { pharmacies: 1, centers: 2, users: 1 },
      },
    })
    render(<CenterWizard />)

    expect(screen.getByRole('combobox', { name: startsWith(f.status) })).toHaveTextContent('Pendiente')
    expect(screen.getByText(t.limitStartsPending)).toBeInTheDocument()
  })

  it('sin plazas y sin tocar nada, salir por «Cancelar» no pregunta', async () => {
    account = makeAccount({
      permissions: ['centers.view', 'centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 2, users: 5 },
        usage: { pharmacies: 1, centers: 2, users: 1 },
      },
    })
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    render(<CenterWizard />)

    expect(screen.getByRole('combobox', { name: startsWith(f.status) })).toHaveTextContent('Pendiente')
    // Sin cambios no hay aviso y el enlace navega: jsdom no implementa la navegación, se cancela el clic en captura.
    const cancelNavigation = (event: Event) => event.preventDefault()
    document.addEventListener('click', cancelNavigation, true)
    try {
      await userEvent.click(screen.getByRole('link', { name: es.common.cancel }))
    } finally {
      document.removeEventListener('click', cancelNavigation, true)
    }

    expect(confirm).not.toHaveBeenCalled()
    confirm.mockRestore()
  })

  it('sin plazas, si la primera edición es elegir «Activo», se respeta la elección', async () => {
    account = makeAccount({
      permissions: ['centers.view', 'centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 2, users: 5 },
        usage: { pharmacies: 1, centers: 2, users: 1 },
      },
    })
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.status) }))
    await userEvent.click(screen.getByRole('option', { name: 'Activo' }))

    expect(screen.getByRole('combobox', { name: startsWith(f.status) })).toHaveTextContent('Activo')
  })

  it('con cambios sin guardar pregunta antes de salir por «Cancelar»', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    render(<CenterWizard />)

    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) }), 'Res')
    await userEvent.click(screen.getByRole('link', { name: es.common.cancel }))

    expect(confirm).toHaveBeenCalledWith(t.unsavedConfirm)
    confirm.mockRestore()
  })

  it('no vuelve a guardar el borrador tras crear, aunque la sesión se quede sin plazas', async () => {
    storeDraft(7)
    create.mockResolvedValue(makeCenter({ id: 9 }))
    const { rerender } = render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    await userEvent.click(screen.getByRole('button', { name: t.create }))
    expect(sessionStorage.getItem(KEY)).toBeNull()

    account = makeAccount({
      permissions: ['centers.view', 'centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 3, users: 5 },
        usage: { pharmacies: 1, centers: 3, users: 1 },
      },
    })
    rerender(<CenterWizard />)

    expect(sessionStorage.getItem(KEY)).toBeNull()
  })

  it('guarda el borrador al escribir y al cambiar de paso', async () => {
    render(<CenterWizard />)

    await fillStep1()
    await userEvent.click(screen.getByRole('button', { name: t.next }))

    const saved = parseDraft(sessionStorage.getItem(KEY))
    expect(saved?.step).toBe(2)
    expect(saved?.values.nombre_centro).toBe('Residencia Sol')
  })

  it('no pisa un borrador anterior mientras se decide qué hacer con él', async () => {
    storeDraft(4)
    const before = sessionStorage.getItem(KEY)
    render(<CenterWizard />)

    await userEvent.type(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) }), 'Nuevo')

    expect(sessionStorage.getItem(KEY)).toBe(before)
  })

  it('tras recuperar el borrador el aviso de salida sigue activo', async () => {
    storeDraft(4)
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    await userEvent.click(screen.getByRole('link', { name: es.common.cancel }))

    expect(confirm).toHaveBeenCalledWith(t.unsavedConfirm)
    confirm.mockRestore()
  })

  it('sin plazas, un borrador recuperado «Activo» pasa a «Pendiente»', async () => {
    account = makeAccount({
      permissions: ['centers.view', 'centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 2, users: 5 },
        usage: { pharmacies: 1, centers: 2, users: 1 },
      },
    })
    storeDraft(1)
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))

    expect(screen.getByRole('combobox', { name: startsWith(f.status) })).toHaveTextContent('Pendiente')
    expect(screen.getByText(t.limitStartsPending)).toBeInTheDocument()
  })

  it('muestra «Paso N de 7» donde el Stepper está oculto', async () => {
    render(<CenterWizard />)

    expect(screen.getByText(t.stepCaption(1, 7, t.steps[0]))).toBeInTheDocument()

    await fillStep1()
    await userEvent.click(screen.getByRole('button', { name: t.next }))

    expect(screen.getByText(t.stepCaption(2, 7, t.steps[1]))).toBeInTheDocument()
  })

  it('con un campo obligatorio vacío, «Continuar» enfoca el primer campo con error', async () => {
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.next }))

    const name = screen.getByRole('textbox', { name: startsWith(f.nombre_centro) })
    await waitFor(() => expect(name).toHaveFocus())
    expect(name).toHaveAttribute('aria-invalid', 'true')
  })

  it('al cambiar de paso el foco pasa al título del paso nuevo', async () => {
    render(<CenterWizard />)

    await fillStep1()
    await userEvent.click(screen.getByRole('button', { name: t.next }))
    await waitFor(() => expect(title(2)).toHaveFocus())

    await userEvent.click(screen.getByRole('button', { name: t.back }))
    await waitFor(() => expect(title(1)).toHaveFocus())
  })

  it('un 422 enfoca el campo con error del paso al que vuelve', async () => {
    storeDraft(7)
    create.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { zip: ['El código postal no es válido.'] }))
    render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    await userEvent.click(screen.getByRole('button', { name: t.create }))

    await waitFor(() => expect(screen.getByRole('textbox', { name: startsWith(f.zip) })).toHaveFocus())
  })

  it('si la sesión se queda sin plazas tras el aviso de límite, pasa a «Pendiente» y quita ese error', async () => {
    storeDraft(7)
    create.mockRejectedValue(new ApiError(422, 'PLAN_LIMIT_REACHED', 'Límite'))
    const { rerender } = render(<CenterWizard />)

    await userEvent.click(screen.getByRole('button', { name: t.draftRestore }))
    await userEvent.click(screen.getByRole('button', { name: t.create }))
    expect(screen.getByText(t.validation.statusLimit)).toBeInTheDocument()

    account = makeAccount({
      permissions: ['centers.view', 'centers.create'],
      billing: {
        status: 'active',
        trial_ends_at: null,
        purge_scheduled_at: null,
        limits: { pharmacies: 2, centers: 3, users: 5 },
        usage: { pharmacies: 1, centers: 3, users: 1 },
      },
    })
    rerender(<CenterWizard />)

    expect(screen.getByRole('combobox', { name: startsWith(f.status) })).toHaveTextContent('Pendiente')
    expect(screen.queryByText(t.validation.statusLimit)).not.toBeInTheDocument()
  })
})
