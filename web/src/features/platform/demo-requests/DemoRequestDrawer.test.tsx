import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { DemoRequest } from '@/lib/api/types'

import { DemoRequestDrawer } from './DemoRequestDrawer'

const mutateAsync = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({ useUpdateDemoRequest: () => ({ mutateAsync }) }))

const demo: DemoRequest = {
  id: 3,
  contact_name: 'Ana López',
  pharmacy_name: 'Farmacia Norte',
  email: 'ana@farmacia.com',
  phone: '600000000',
  province: null,
  num_pharmacies: null,
  message: null,
  status: 'new',
  internal_notes: null,
  tenant_id: null,
  created_at: '2026-10-01T10:00:00Z',
}

describe('DemoRequestDrawer', () => {
  beforeEach(() => {
    mutateAsync.mockReset()
    enqueueSnackbar.mockReset()
  })

  it('pinta los 422 de la API en su campo', async () => {
    mutateAsync.mockRejectedValue(
      new ApiError(422, 'VALIDATION_ERROR', 'Datos no válidos', { internal_notes: ['Las notas son demasiado largas.'] })
    )
    render(<DemoRequestDrawer demo={demo} onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(await screen.findByText('Las notas son demasiado largas.')).toBeInTheDocument()
    expect(enqueueSnackbar).not.toHaveBeenCalled()
  })

  it('muestra un aviso si el error no corresponde a ningún campo', async () => {
    mutateAsync.mockRejectedValue(new ApiError(409, 'INVALID_TRANSITION', 'Transición no permitida'))
    render(<DemoRequestDrawer demo={demo} onClose={vi.fn()} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    await vi.waitFor(() =>
      expect(enqueueSnackbar).toHaveBeenCalledWith('Transición no permitida', { variant: 'error' })
    )
  })

  it('muestra el estado actual en el select sin errores de MUI', () => {
    const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {})
    render(<DemoRequestDrawer demo={{ ...demo, status: 'contacted' }} onClose={vi.fn()} />)

    expect(screen.getByRole('combobox', { name: es.common.status })).toHaveTextContent(
      es.platform.demoRequests.status.contacted
    )
    expect(errorSpy).not.toHaveBeenCalled()
    errorSpy.mockRestore()
  })
})
