import { Editor } from '@tiptap/core'
import { render, screen } from '@testing-library/react'

import { RichTextView } from './RichTextView'

const SAVED =
  '<p>No enfría desde <strong>anoche</strong>. <span data-type="mention" data-id="7" data-label="Luis Gil">&#64;Luis Gil</span></p>' +
  '<p><a href="https://gesfar.es" target="_blank" rel="noopener noreferrer">manual</a></p>'

describe('RichTextView', () => {
  it('pinta el HTML guardado en solo lectura: formato, mención y enlace seguro', async () => {
    const { container } = render(<RichTextView html={SAVED} />)

    expect(await screen.findByText('anoche')).toContainHTML('anoche')
    expect(screen.getByText('anoche').tagName).toBe('STRONG')
    expect(screen.getByText('@Luis Gil')).toHaveAttribute('data-type', 'mention')
    const link = screen.getByRole('link', { name: 'manual' })
    expect(link).toHaveAttribute('href', 'https://gesfar.es')
    expect(link).toHaveAttribute('target', '_blank')
    expect(link).toHaveAttribute('rel', 'noopener noreferrer')
    expect(container.querySelector('[contenteditable="true"]')).toBeNull()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
  })

  it('lo que no está en el esquema del editor no se pinta (scripts, imágenes, eventos)', async () => {
    const { container } = render(
      <RichTextView html={'<p>Hola<script>alert(1)</script><img src="x" onerror="alert(1)"></p><h1>Grande</h1>'} />
    )

    expect(await screen.findByText('Hola')).toBeInTheDocument()
    expect(container.querySelector('script')).toBeNull()
    expect(container.querySelector('img')).toBeNull()
    expect(container.querySelector('h1')).toBeNull()
    expect(container.innerHTML).not.toContain('onerror')
  })

  it('un enlace javascript: o //host se queda en texto, sin href', async () => {
    const { container } = render(
      <RichTextView html={'<p><a href="javascript:alert(1)">uno</a> <a href="//evil.example/x">dos</a></p>'} />
    )

    expect(await screen.findByText(/uno/)).toBeInTheDocument()
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
    expect(container.innerHTML).not.toContain('javascript:')
    expect(container.innerHTML).not.toContain('evil.example')
  })

  it('se actualiza si cambia el HTML (comentario editado)', async () => {
    const { rerender } = render(<RichTextView html="<p>Antes</p>" />)
    expect(await screen.findByText('Antes')).toBeInTheDocument()

    rerender(<RichTextView html="<p>Después</p>" />)

    expect(await screen.findByText('Después')).toBeInTheDocument()
    expect(screen.queryByText('Antes')).not.toBeInTheDocument()
  })

  it('volver a pintar con el mismo HTML no reconfigura el editor (extensiones y editorProps estables)', async () => {
    const { rerender } = render(<RichTextView html={SAVED} />)
    await screen.findByText('anoche')
    const setOptions = vi.spyOn(Editor.prototype, 'setOptions')

    rerender(<RichTextView html={SAVED} />)
    rerender(<RichTextView html={SAVED} />)

    expect(setOptions).not.toHaveBeenCalled()
    setOptions.mockRestore()
  })
})
