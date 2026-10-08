import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { makeUser } from '@/test/fixtures'

import { ProfileForm } from './ProfileForm'

const save = vi.fn()
const update = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('next-auth/react', () => ({ useSession: () => ({ update }) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({ useUpdateProfile: () => ({ mutateAsync: save }) }))

const f = es.users.fields

describe('ProfileForm', () => {
  beforeEach(() => vi.clearAllMocks())

  it('guarda los datos y refresca la sesión; el email no se puede cambiar', async () => {
    save.mockResolvedValue(makeUser({ name: 'Luisa' }))
    render(<ProfileForm user={makeUser()} />)

    expect(screen.getByRole('textbox', { name: f.email })).toBeDisabled()
    const name = screen.getByRole('textbox', { name: f.name })
    await userEvent.clear(name)
    await userEvent.type(name, 'Luisa')
    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(save).toHaveBeenCalledWith({
      name: 'Luisa',
      last_name: 'Pérez',
      dni: null,
      phone: null,
      address: null,
      city: null,
      province: null,
      zip_code: null,
    })
    expect(update).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(es.profile.saved, { variant: 'success' })
  })

  it('pinta los 422 en su campo', async () => {
    save.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { dni: ['El DNI no es válido.'] }))
    render(<ProfileForm user={makeUser()} />)

    await userEvent.click(screen.getByRole('button', { name: es.common.save }))

    expect(await screen.findByText('El DNI no es válido.')).toBeInTheDocument()
    expect(update).not.toHaveBeenCalled()
  })
})
