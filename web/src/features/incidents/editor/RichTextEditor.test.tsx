import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'
import { flushSync } from 'react-dom'

import { es } from '@/i18n/es'
import type { NamedRef } from '@/lib/api/types'
import { startsWith } from '@/test/queries'

import { RichTextEditor } from './RichTextEditor'

const t = es.incidents.editor
const useMentionCandidates = vi.fn()

vi.mock('../api', () => ({
  useMentionCandidates: (centerId: number | null, search: string, enabled: boolean) =>
    useMentionCandidates(centerId, search, enabled),
}))

const candidates = (data: NamedRef[]) => ({ data, isPending: false, isFetching: false })

/** El editor controlado como lo usa un formulario: guarda lo que emite y lo vuelve a pasar. */
function Harness({
  initial = '',
  onChange = () => {},
  ...props
}: Partial<Parameters<typeof RichTextEditor>[0]> & { initial?: string }) {
  const [value, setValue] = useState(initial)

  return (
    <RichTextEditor
      label="Descripción"
      value={value}
      onChange={html => {
        setValue(html)
        onChange(html)
      }}
      debounceMs={0}
      {...props}
    />
  )
}

describe('RichTextEditor', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useMentionCandidates.mockReturnValue(candidates([{ id: 7, name: 'Luis Gil' }]))
  })

  it('tiene nombre accesible, barra de formato y emite el HTML al escribir', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)

    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    expect(box).toHaveAttribute('aria-multiline', 'true')
    expect(box).toHaveAttribute('aria-invalid', 'false')
    const toolbar = screen.getByRole('toolbar', { name: t.toolbar('Descripción') })
    for (const name of [t.bold, t.italic, t.bulletList, t.orderedList, t.link])
      expect(within(toolbar).getByRole('button', { name })).toBeInTheDocument()

    await userEvent.click(box)
    await userEvent.type(box, 'Nevera rota')

    expect(onChange).toHaveBeenLastCalledWith('<p>Nevera rota</p>')
  })

  it('la negrita y la lista se aplican desde la barra', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.click(screen.getByRole('button', { name: t.bold }))
    await userEvent.type(box, 'Urgente')
    expect(onChange).toHaveBeenLastCalledWith('<p><strong>Urgente</strong></p>')
    expect(screen.getByRole('button', { name: t.bold })).toHaveAttribute('aria-pressed', 'true')

    await userEvent.click(screen.getByRole('button', { name: t.bulletList }))
    expect(onChange).toHaveBeenLastCalledWith('<ul><li><p><strong>Urgente</strong></p></li></ul>')
  })

  it('vaciarlo emite cadena vacía (para «obligatorio»)', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, 'ab')
    expect(onChange).toHaveBeenLastCalledWith('<p>ab</p>')
    await userEvent.keyboard('{Control>}a{/Control}{Backspace}')

    expect(onChange).toHaveBeenLastCalledWith('')
  })

  it('con error marca aria-invalid y describe el control con el mensaje', async () => {
    const { rerender } = render(<RichTextEditor label="Descripción" value="" onChange={() => {}} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    expect(box).toHaveAttribute('aria-invalid', 'false')

    rerender(<RichTextEditor label="Descripción" value="" onChange={() => {}} error="Escribe el texto." />)

    await waitFor(() => expect(box).toHaveAttribute('aria-invalid', 'true'))
    expect(box).toHaveAccessibleDescription('Escribe el texto.')
  })

  it('un value nuevo desde fuera (reset del formulario) sustituye el contenido', async () => {
    const { rerender } = render(<RichTextEditor label="Comentario" value="<p>Hola</p>" onChange={() => {}} />)
    const box = await screen.findByRole('textbox', { name: 'Comentario' })
    expect(box).toHaveTextContent('Hola')

    rerender(<RichTextEditor label="Comentario" value="" onChange={() => {}} />)

    await waitFor(() => expect(box).not.toHaveTextContent('Hola'))
  })

  it('@ abre los candidatos del centro y al elegir uno inserta la marca de mención', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} mentionCenterId={4} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@lu')

    const list = await screen.findByRole('listbox', { name: t.mentions })
    await waitFor(() => expect(useMentionCandidates).toHaveBeenLastCalledWith(4, 'lu', true))
    await userEvent.click(within(list).getByRole('option', { name: 'Luis Gil' }))

    const html = onChange.mock.lastCall?.[0] as string
    expect(html).toContain('data-type="mention"')
    expect(html).toContain('data-id="7"')
    expect(html).toContain('data-label="Luis Gil"')
    expect(html).toContain('@Luis Gil')
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
  })

  it('las flechas e Intro eligen un candidato sin salir del editor', async () => {
    useMentionCandidates.mockReturnValue(
      candidates([
        { id: 7, name: 'Luis Gil' },
        { id: 3, name: 'Lucía Mora' },
      ])
    )
    const onChange = vi.fn()
    render(<Harness onChange={onChange} mentionCenterId={4} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@lu')
    await screen.findByRole('listbox', { name: t.mentions })
    await userEvent.keyboard('{ArrowDown}')
    expect(screen.getByRole('option', { name: 'Lucía Mora' })).toHaveAttribute('aria-selected', 'true')
    await userEvent.keyboard('{Enter}')

    expect(onChange.mock.lastCall?.[0]).toContain('data-id="3"')
    expect(box).toHaveFocus()
  })

  it('sin centro, la lista dice «Elige primero un centro» y no pide candidatos', async () => {
    render(<Harness mentionCenterId={null} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@')

    expect(await screen.findByText(t.chooseCenterFirst)).toBeInTheDocument()
    expect(useMentionCandidates).toHaveBeenLastCalledWith(null, '', true)
  })

  it('sin mentionCenterId (notas de resolución) la @ es texto normal', async () => {
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@lu')

    expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
    expect(useMentionCandidates).not.toHaveBeenCalledWith(expect.anything(), expect.anything(), true)
    expect(onChange).toHaveBeenLastCalledWith('<p>@lu</p>')
    expect(box).not.toHaveAttribute('aria-autocomplete')
    expect(box).not.toHaveAttribute('aria-controls')
    expect(screen.queryByText(t.mentionHelp)).not.toBeInTheDocument()
  })

  it('con menciones, la pista «Escribe @…» describe el editor; un error la sustituye', async () => {
    const { rerender } = render(
      <RichTextEditor label="Descripción" value="" onChange={() => {}} mentionCenterId={4} debounceMs={0} />
    )
    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    expect(box).toHaveAccessibleDescription(t.mentionHelp)

    rerender(
      <RichTextEditor
        label="Descripción"
        value=""
        onChange={() => {}}
        mentionCenterId={4}
        debounceMs={0}
        error="Escribe el texto."
      />
    )

    await waitFor(() => expect(box).toHaveAccessibleDescription('Escribe el texto.'))
    expect(screen.queryByText(t.mentionHelp)).not.toBeInTheDocument()
  })

  it('durante la mención el editor apunta a la lista y a la opción resaltada', async () => {
    useMentionCandidates.mockReturnValue(
      candidates([
        { id: 7, name: 'Luis Gil' },
        { id: 3, name: 'Lucía Mora' },
      ])
    )
    render(<Harness mentionCenterId={4} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    // ARIA 1.2 no admite `aria-expanded` en un `textbox`.
    expect(box).not.toHaveAttribute('aria-expanded')
    expect(box).toHaveAttribute('aria-autocomplete', 'list')
    expect(box).not.toHaveAttribute('aria-controls')
    expect(box).not.toHaveAttribute('aria-activedescendant')

    await userEvent.click(box)
    await userEvent.type(box, '@lu')
    const list = await screen.findByRole('listbox', { name: t.mentions })

    expect(box).not.toHaveAttribute('aria-expanded')
    expect(box).toHaveAttribute('aria-controls', list.id)
    expect(box).toHaveAttribute('aria-activedescendant', screen.getByRole('option', { name: 'Luis Gil' }).id)
    await userEvent.keyboard('{ArrowDown}')
    await waitFor(() =>
      expect(box).toHaveAttribute('aria-activedescendant', screen.getByRole('option', { name: 'Lucía Mora' }).id)
    )
  })

  it('Escape con la lista abierta la cierra sin llegar al contenedor (un diálogo); sin lista, sí llega', async () => {
    const onParentKeyDown = vi.fn()
    render(
      <div onKeyDown={event => onParentKeyDown(event.key)}>
        <Harness mentionCenterId={4} />
      </div>
    )
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.type(box, '@lu')
    await screen.findByRole('listbox', { name: t.mentions })
    onParentKeyDown.mockClear()
    await userEvent.keyboard('{Escape}')

    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
    expect(onParentKeyDown).not.toHaveBeenCalledWith('Escape')

    await userEvent.keyboard('{Escape}')
    expect(onParentKeyDown).toHaveBeenCalledWith('Escape')
  })

  it('Escape con la lista abierta no llega al contenedor aunque React vuelva a pintar antes de su manejador (navegador)', async () => {
    const onParentKeyDown = vi.fn()
    render(
      <div onKeyDown={event => onParentKeyDown(event.key)}>
        <Harness mentionCenterId={4} />
      </div>
    )
    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    // En el navegador, tras el listener nativo de ProseMirror (que cierra la sugerencia) hay un punto de microtareas y
    // React pinta el cierre antes de despachar el keydown a sus manejadores. jsdom no lo hace: se fuerza aquí con un
    // listener nativo entre el editor y la raíz de React.
    box.parentElement!.addEventListener('keydown', () => flushSync(() => {}))

    await userEvent.click(box)
    await userEvent.type(box, '@lu')
    await screen.findByRole('listbox', { name: t.mentions })
    onParentKeyDown.mockClear()
    await userEvent.keyboard('{Escape}')

    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument())
    expect(onParentKeyDown).not.toHaveBeenCalledWith('Escape')

    await userEvent.keyboard('{Escape}')
    expect(onParentKeyDown).toHaveBeenCalledWith('Escape')
  })

  it('al cambiar de centro con la lista abierta no enseña los candidatos del centro anterior', async () => {
    useMentionCandidates.mockImplementation((centerId: number | null) =>
      centerId === 4
        ? candidates([{ id: 7, name: 'Luis Gil' }])
        : { data: undefined, isPending: true, isFetching: true }
    )
    const { rerender } = render(
      <RichTextEditor label="Descripción" value="" onChange={() => {}} mentionCenterId={4} debounceMs={0} />
    )
    const box = await screen.findByRole('textbox', { name: 'Descripción' })
    await userEvent.click(box)
    await userEvent.type(box, '@lu')
    expect(await screen.findByRole('option', { name: 'Luis Gil' })).toBeInTheDocument()

    rerender(<RichTextEditor label="Descripción" value="" onChange={() => {}} mentionCenterId={5} debounceMs={0} />)

    expect(screen.queryByRole('option', { name: 'Luis Gil' })).not.toBeInTheDocument()
    expect(screen.getByText(t.searching)).toBeInTheDocument()
  })

  it('desactivado: sin tabindex, con aria-disabled y aria-readonly', async () => {
    render(<RichTextEditor label="Descripción" value="<p>Hola</p>" onChange={() => {}} disabled />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    expect(box).not.toHaveAttribute('tabindex')
    expect(box).toHaveAttribute('aria-disabled', 'true')
    expect(box).toHaveAttribute('aria-readonly', 'true')
    expect(box).toHaveAttribute('contenteditable', 'false')
    expect(screen.getByRole('button', { name: t.bold })).toBeDisabled()
  })

  it('con autoFocus pone el cursor en el editor al montar', async () => {
    render(<RichTextEditor label="Notas" value="" onChange={() => {}} autoFocus />)
    const box = await screen.findByRole('textbox', { name: 'Notas' })

    await waitFor(() => expect(box).toHaveFocus())
  })

  it('el enlace se añade a la selección y rechaza javascript:', async () => {
    const onChange = vi.fn()
    render(<Harness initial="<p>web</p>" onChange={onChange} />)
    const box = await screen.findByRole('textbox', { name: 'Descripción' })

    await userEvent.click(box)
    await userEvent.keyboard('{Control>}a{/Control}')
    await userEvent.click(screen.getByRole('button', { name: t.link }))
    const dialog = screen.getByRole('dialog', { name: t.linkTitle })
    const url = within(dialog).getByRole('textbox', { name: startsWith(t.linkUrl) })

    await userEvent.type(url, 'javascript:alert(1)')
    await userEvent.click(within(dialog).getByRole('button', { name: t.linkApply }))
    expect(within(dialog).getByText(t.linkInvalid)).toBeInTheDocument()

    await userEvent.clear(url)
    await userEvent.type(url, 'www.gesfar.es')
    await userEvent.click(within(dialog).getByRole('button', { name: t.linkApply }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(onChange.mock.lastCall?.[0]).toContain('href="https://www.gesfar.es"')
  })
})
