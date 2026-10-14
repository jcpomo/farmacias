import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { RecoveryCodes, recoveryCodesText } from './RecoveryCodes'

const saveBlob = vi.fn()
const enqueueSnackbar = vi.fn()
vi.mock('@/features/files/download', () => ({ saveBlob: (...args: unknown[]) => saveBlob(...args) }))
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))

const t = es.twoFactor
const CODES = ['K7MXQ2RT9P', 'A1B2C3D4E5']

describe('RecoveryCodes', () => {
  beforeEach(() => vi.clearAllMocks())

  it('lista los códigos y los copia todos, uno por línea', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    render(<RecoveryCodes codes={CODES} />)

    expect(screen.getByRole('list', { name: t.codesListLabel })).toHaveTextContent('K7MXQ2RT9PA1B2C3D4E5')
    await userEvent.click(screen.getByRole('button', { name: t.copyCodes }))

    expect(writeText).toHaveBeenCalledWith('K7MXQ2RT9P\nA1B2C3D4E5')
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.codesCopied, { variant: 'success' })
  })

  it('sin portapapeles avisa de copiarlos a mano', async () => {
    Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true })
    render(<RecoveryCodes codes={CODES} />)

    await userEvent.click(screen.getByRole('button', { name: t.copyCodes }))

    expect(enqueueSnackbar).toHaveBeenCalledWith(t.copyFailed, { variant: 'warning' })
  })

  it('los descarga en un .txt con su cabecera', async () => {
    render(<RecoveryCodes codes={CODES} />)

    await userEvent.click(screen.getByRole('button', { name: t.downloadCodes }))

    const [blob, name] = saveBlob.mock.calls[0] as [Blob, string]
    expect(name).toBe(t.codesFileName)
    expect(await blob.text()).toBe(recoveryCodesText(CODES))
    expect(recoveryCodesText(CODES)).toBe(`${t.codesFileHeader}\n\nK7MXQ2RT9P\nA1B2C3D4E5\n`)
  })
})
