import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { TenantUser } from '@/lib/api/types'
import { makeCenter, makeUser } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { TechniciansDialog } from './TechniciansDialog'

const save = vi.fn()
const onClose = vi.fn()
const enqueueSnackbar = vi.fn()
let candidates: TenantUser[] = []

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useTechnicianCandidates: () => ({
    data: candidates,
    isPending: false,
    isError: false,
    error: null,
    refetch: vi.fn(),
  }),
  useUpdateCenterTechnicians: () => ({ mutateAsync: save, isPending: false }),
}))

const t = es.centers.technicians
const eva = makeUser({ id: 3, name: 'Eva', last_name: 'Torres', email: 'eva@farmacia.com', role: 'Técnico' })
const raul = makeUser({ id: 4, name: 'Raúl', last_name: 'Mora', email: 'raul@farmacia.com', role: 'Técnico' })

describe('TechniciansDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    candidates = [eva, raul]
  })

  it('parte de los técnicos actuales y guarda la lista completa', async () => {
    save.mockResolvedValue(makeCenter())
    render(<TechniciansDialog center={makeCenter()} onClose={onClose} />)

    expect(screen.getByRole('checkbox', { name: startsWith('Eva Torres') })).toBeChecked()
    await userEvent.click(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') }))
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith([3, 4])
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.saved, { variant: 'success' })
    expect(onClose).toHaveBeenCalled()
  })

  it('muestra cada 422 (llegan todos a la vez) junto al usuario que lo provoca y no cierra', async () => {
    const sara = makeUser({ id: 6, name: 'Sara', last_name: 'Gil', email: 'sara@farmacia.com', role: 'Técnico' })
    candidates = [eva, raul, sara]
    const raulError = 'Ninguna farmacia de Raúl Mora atiende este centro.'
    const saraError = 'Ninguna farmacia de Sara Gil atiende este centro.'
    save.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos', { 'user_ids.1': [raulError], 'user_ids.2': [saraError] })
    )
    render(<TechniciansDialog center={makeCenter()} onClose={onClose} />)

    await userEvent.click(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') }))
    await userEvent.click(screen.getByRole('checkbox', { name: startsWith('Sara Gil') }))
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith([3, 4, 6])
    expect(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') })).toHaveAccessibleDescription(raulError)
    expect(screen.getByRole('checkbox', { name: startsWith('Sara Gil') })).toHaveAccessibleDescription(saraError)
    expect(screen.getByRole('checkbox', { name: startsWith('Eva Torres') })).not.toHaveAccessibleDescription()
    expect(onClose).not.toHaveBeenCalled()
  })

  it('un error sin usuario concreto se avisa dentro del diálogo', async () => {
    save.mockRejectedValue(
      new ApiError(403, 'FORBIDDEN', 'No puedes gestionar a un usuario con permisos que tú no tienes.')
    )
    render(<TechniciansDialog center={makeCenter()} onClose={onClose} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(screen.getByRole('alert')).toHaveTextContent(
      'No puedes gestionar a un usuario con permisos que tú no tienes.'
    )
  })

  it('busca por nombre o email y mantiene a los asignados que ya no son candidatos', async () => {
    candidates = [raul]
    render(<TechniciansDialog center={makeCenter()} onClose={onClose} />)

    expect(screen.getByRole('checkbox', { name: startsWith('Eva Torres') })).toBeChecked()

    await userEvent.type(screen.getByRole('searchbox', { name: es.common.search }), 'raul@')

    expect(screen.queryByRole('checkbox', { name: startsWith('Eva Torres') })).not.toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') })).toBeInTheDocument()
  })

  it('un técnico que quien asigna no puede gestionar no se puede quitar y se reenvía', async () => {
    save.mockResolvedValue(makeCenter())
    render(
      <TechniciansDialog
        center={makeCenter({
          technicians: [{ id: 3, name: 'Eva Torres', email: 'eva@farmacia.com', removable: false }],
        })}
        onClose={onClose}
      />
    )

    const locked = screen.getByRole('checkbox', { name: startsWith('Eva Torres') })
    expect(locked).toBeChecked()
    expect(locked).toBeDisabled()
    expect(locked).toHaveAccessibleDescription(t.notRemovable)

    await userEvent.click(screen.getByRole('checkbox', { name: startsWith('Raúl Mora') }))
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith([3, 4])
  })

  it('sin candidatos ni técnicos lo explica', () => {
    candidates = []
    render(<TechniciansDialog center={makeCenter({ technicians: [] })} onClose={onClose} />)

    expect(screen.getByText(t.none)).toBeInTheDocument()
  })
})
