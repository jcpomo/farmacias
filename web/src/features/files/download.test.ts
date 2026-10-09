import { filenameFrom, saveBlob } from './download'

describe('filenameFrom', () => {
  it('lee filename y filename* de Content-Disposition', () => {
    expect(filenameFrom('attachment; filename="informe-centro-olivos-2026-10-09.pdf"', 'x.pdf')).toBe(
      'informe-centro-olivos-2026-10-09.pdf'
    )
    expect(filenameFrom("attachment; filename*=UTF-8''informe%20%C3%A1.pdf", 'x.pdf')).toBe('informe á.pdf')
    expect(filenameFrom('attachment; filename=informe.pdf', 'x.pdf')).toBe('informe.pdf')
  })

  it('sin cabecera (CORS no la expone) usa el nombre de reserva', () => {
    expect(filenameFrom(undefined, 'informe-centro-5.pdf')).toBe('informe-centro-5.pdf')
    expect(filenameFrom('attachment', 'informe-centro-5.pdf')).toBe('informe-centro-5.pdf')
  })
})

describe('saveBlob', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    URL.createObjectURL = vi.fn(() => 'blob:informe')
    URL.revokeObjectURL = vi.fn()
  })
  afterEach(() => vi.useRealTimers())

  it('descarga el blob con su nombre y libera la URL después', () => {
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined)

    saveBlob(new Blob(['%PDF']), 'informe.pdf')

    const link = click.mock.contexts[0] as HTMLAnchorElement
    expect(link.download).toBe('informe.pdf')
    expect(link.href).toBe('blob:informe')
    expect(document.querySelector('a[download]')).toBeNull()
    expect(URL.revokeObjectURL).not.toHaveBeenCalled()

    vi.runAllTimers()
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:informe')
    click.mockRestore()
  })
})
