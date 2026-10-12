import { Editor } from '@tiptap/core'

import { normalizeLink, richTextExtensions } from './extensions'
import { htmlText } from './html'

describe('normalizeLink', () => {
  it.each([
    ['https://gesfar.es/a?b=1', 'https://gesfar.es/a?b=1'],
    ['http://gesfar.es', 'http://gesfar.es'],
    ['  www.gesfar.es ', 'https://www.gesfar.es'],
    ['mailto:info@gesfar.es', 'mailto:info@gesfar.es'],
    ['ana@gesfar.es', 'mailto:ana@gesfar.es'],
    [' ana.gil+inc@farmacia.example.com ', 'mailto:ana.gil+inc@farmacia.example.com'],
  ])('%s → %s', (input, expected) => {
    expect(normalizeLink(input)).toBe(expected)
  })

  it.each([
    'javascript:alert(1)',
    'data:text/html,x',
    'ftp://gesfar.es',
    'mailto:nadie',
    '',
    'https://con espacio',
    '//evil.example',
    '/ruta',
    'ana@',
    '@gesfar.es',
  ])('rechaza %s', input => {
    expect(normalizeLink(input)).toBeNull()
  })
})

describe('htmlText', () => {
  it('vacío, párrafos vacíos y espacios no tienen texto', () => {
    expect(htmlText('')).toBe('')
    expect(htmlText('<p></p>')).toBe('')
    expect(htmlText('<p>   </p><p><br></p>')).toBe('')
  })

  it('el texto y las menciones cuentan', () => {
    expect(htmlText('<p><strong>Hola</strong></p>')).toBe('Hola')
    expect(htmlText('<p><span data-type="mention" data-id="7" data-label="Luis Gil">@Luis Gil</span></p>')).toBe(
      '@Luis Gil'
    )
  })
})

describe('richTextExtensions', () => {
  it('solo admite lo que conserva el saneado de la API: p, br, strong, em, ul, ol, li, a y mención', () => {
    const editor = new Editor({ extensions: richTextExtensions() })

    expect(Object.keys(editor.schema.nodes).sort()).toEqual(
      ['bulletList', 'doc', 'hardBreak', 'listItem', 'mention', 'orderedList', 'paragraph', 'text'].sort()
    )
    expect(Object.keys(editor.schema.marks).sort()).toEqual(['bold', 'italic', 'link'])
    editor.destroy()
  })

  it('al cargar HTML con elementos no admitidos conserva el texto sin su formato', () => {
    const editor = new Editor({
      extensions: richTextExtensions(),
      content: '<h1>Título</h1><blockquote>Cita</blockquote><p><s>tachado</s> <code>x</code> <u>sub</u></p><hr>',
    })

    expect(editor.getHTML()).toBe('<p>Título</p><p>Cita</p><p>tachado x sub</p>')
    editor.destroy()
  })
})
