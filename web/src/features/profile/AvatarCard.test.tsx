import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { makeUser } from '@/test/fixtures'

import { AvatarCard } from './AvatarCard'

const upload = vi.fn()
const remove = vi.fn()
const enqueueSnackbar = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useUploadAvatar: () => ({ mutateAsync: upload, isPending: false }),
  useDeleteAvatar: () => ({ mutateAsync: remove, isPending: false }),
}))

const t = es.profile

describe('AvatarCard', () => {
  beforeAll(() => {
    // jsdom no implementa las URL de objeto.
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: vi.fn(() => 'blob:preview') })
    Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: vi.fn() })
  })

  beforeEach(() => vi.clearAllMocks())

  it.each(['{Enter}', ' '])('el botón «Cambiar foto» abre el selector con el teclado (%s)', async key => {
    const click = vi.spyOn(HTMLInputElement.prototype, 'click').mockImplementation(() => {})
    render(<AvatarCard user={makeUser()} />)

    screen.getByRole('button', { name: t.changeAvatar }).focus()
    await userEvent.keyboard(key)

    expect(click).toHaveBeenCalledTimes(1)
    click.mockRestore()
  })

  it('muestra la vista previa y la guarda', async () => {
    upload.mockResolvedValue(makeUser({ avatar_url: 'https://files.test/a.png' }))
    render(<AvatarCard user={makeUser()} />)

    const file = new File(['png'], 'yo.png', { type: 'image/png' })
    await userEvent.upload(screen.getByLabelText(t.changeAvatar), file)

    expect(screen.getByRole('img', { name: t.avatarAlt('Luis Pérez') })).toHaveAttribute('src', 'blob:preview')
    await userEvent.click(screen.getByRole('button', { name: t.saveAvatar }))

    expect(upload).toHaveBeenCalledWith(file)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.avatarSaved, { variant: 'success' })
  })

  it('rechaza imágenes de más de 2 MB sin subirlas', async () => {
    render(<AvatarCard user={makeUser()} />)

    const big = new File(['png'], 'grande.png', { type: 'image/png' })
    Object.defineProperty(big, 'size', { value: 3 * 1024 * 1024 })
    await userEvent.upload(screen.getByLabelText(t.changeAvatar), big)

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.avatarInvalid, { variant: 'error' })
    expect(screen.queryByRole('button', { name: t.saveAvatar })).not.toBeInTheDocument()
  })

  it('quita la foto actual', async () => {
    remove.mockResolvedValue(makeUser())
    render(<AvatarCard user={makeUser({ avatar_url: 'https://files.test/a.png' })} />)

    await userEvent.click(screen.getByRole('button', { name: t.removeAvatar }))

    expect(remove).toHaveBeenCalled()
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.avatarRemoved, { variant: 'success' })
  })
})
