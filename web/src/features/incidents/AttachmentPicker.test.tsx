import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'

import { AttachmentPicker } from './AttachmentPicker'

const enqueueSnackbar = vi.fn()
const onChange = vi.fn()

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))

const t = es.incidents.attachments
const pdf = (name: string) => new File(['x'], name, { type: 'application/pdf' })

describe('AttachmentPicker', () => {
  beforeEach(() => vi.clearAllMocks())

  it('añade los archivos válidos y avisa de los de tipo no permitido', async () => {
    render(<AttachmentPicker files={[]} onChange={onChange} />)

    await userEvent.upload(screen.getByLabelText(t.choose, { selector: 'input' }), [pdf('a.pdf'), pdf('b.exe')], {
      applyAccept: false,
    })

    expect(onChange).toHaveBeenCalledWith([expect.objectContaining({ name: 'a.pdf' })])
    expect(enqueueSnackbar).toHaveBeenCalledWith(es.files.invalidType('b.exe'), { variant: 'error' })
  })

  it('si se eligen más de los que caben, añade los que caben y dice cuántos eran', async () => {
    const chosen = Array.from({ length: 8 }, (_, index) => pdf(`f${index}.pdf`))
    render(<AttachmentPicker files={chosen} onChange={onChange} />)

    await userEvent.upload(screen.getByLabelText(t.choose, { selector: 'input' }), [
      pdf('x.pdf'),
      pdf('y.pdf'),
      pdf('z.pdf'),
    ])

    expect(onChange.mock.lastCall?.[0]).toHaveLength(10)
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.room(2), { variant: 'warning' })
  })

  it('quita un archivo elegido y marca el error en el botón', async () => {
    render(<AttachmentPicker files={[pdf('a.pdf'), pdf('b.pdf')]} onChange={onChange} error="Demasiados." />)

    expect(screen.getByRole('button', { name: t.choose })).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText('Demasiados.')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.remove('a.pdf') }))

    expect(onChange).toHaveBeenCalledWith([expect.objectContaining({ name: 'b.pdf' })])
  })
})
