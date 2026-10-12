'use client'

import FormatBold from '@mui/icons-material/FormatBold'
import FormatItalic from '@mui/icons-material/FormatItalic'
import FormatListBulleted from '@mui/icons-material/FormatListBulleted'
import FormatListNumbered from '@mui/icons-material/FormatListNumbered'
import InsertLink from '@mui/icons-material/InsertLink'
import { Box, FormControl, FormHelperText, FormLabel, IconButton, Stack, Tooltip } from '@mui/material'
import { Selection } from '@tiptap/pm/state'
import { EditorContent, useEditor, useEditorState, type Editor } from '@tiptap/react'
import { useEffect, useId, useMemo, useRef, useState, type ReactNode } from 'react'

import { SEARCH_DEBOUNCE_MS } from '@/components/data/useServerList'
import { es } from '@/i18n/es'

import { useMentionCandidates } from '../api'

import { richTextExtensions, type MentionSuggestion } from './extensions'
import { LinkDialog } from './LinkDialog'
import { MentionMenu, type MentionItem, type MentionSession } from './MentionMenu'

const t = es.incidents.editor

type Props = {
  label: string
  value: string
  onChange: (html: string) => void
  onBlur?: () => void
  error?: string
  helperText?: string
  required?: boolean
  disabled?: boolean
  /**
   * Menciones con @ (spec §6.3): el id del centro elegido, o `null` si aún no hay centro («Elige primero un centro»).
   * Sin la prop (`undefined`), el editor no ofrece menciones (notas de resolución).
   */
  mentionCenterId?: number | null
  /** Espera antes de pedir candidatos mientras se escribe tras la @. */
  debounceMs?: number
  /** Pone el cursor al final en cuanto el editor existe (diálogos de resolver y editar comentario). */
  autoFocus?: boolean
}

type EditorAttributes = Record<string, string>

type AttributeOptions = {
  labelId: string
  describedBy: string | undefined
  invalid: boolean
  required: boolean
  disabled: boolean
  /** El editor ofrece menciones: solo entonces es un textbox con autocompletado en lista. */
  mentions: boolean
  /** Sesión de mención abierta: la lista (`listId`) y la opción resaltada (`activeId`). */
  listId: string | null
  activeId: string | null
}

/**
 * Atributos del `contenteditable`. Con menciones es un textbox con autocompletado en lista (`aria-autocomplete`); con la
 * lista abierta apunta a ella y a la opción resaltada (`aria-controls`, `aria-activedescendant`): el foco se queda en el
 * editor y el lector anuncia la opción. Sin `aria-expanded`, que ARIA 1.2 no admite en un `textbox`.
 */
function editorAttributes(options: AttributeOptions): EditorAttributes {
  const attributes: EditorAttributes = {
    role: 'textbox',
    'aria-multiline': 'true',
    'aria-labelledby': options.labelId,
    'aria-invalid': String(options.invalid),
    'aria-required': String(options.required),
  }

  if (options.disabled) {
    attributes['aria-disabled'] = 'true'
    attributes['aria-readonly'] = 'true'
  } else {
    // `useStepFocus` solo enfoca controles con `tabindex`: el contenteditable lo declara (no si está desactivado).
    attributes.tabindex = '0'
  }
  if (options.describedBy) attributes['aria-describedby'] = options.describedBy
  if (options.mentions) attributes['aria-autocomplete'] = 'list'
  if (options.listId) attributes['aria-controls'] = options.listId
  if (options.activeId) attributes['aria-activedescendant'] = options.activeId

  return attributes
}

/** El valor de un editor sin texto es `''` (no `<p></p>`), para que «obligatorio» funcione igual que en un input. */
const htmlOf = (editor: Editor): string => (editor.isEmpty ? '' : editor.getHTML())

function ToolbarButton({
  label,
  active,
  disabled,
  onClick,
  children,
}: {
  label: string
  active: boolean
  disabled: boolean
  onClick: () => void
  children: ReactNode
}) {
  return (
    <Tooltip title={label}>
      <span>
        <IconButton
          size="small"
          aria-label={label}
          aria-pressed={active}
          disabled={disabled}
          color={active ? 'primary' : 'default'}
          // Sin robar el foco al editor: la selección sigue donde estaba.
          onMouseDown={event => event.preventDefault()}
          onClick={onClick}
        >
          {children}
        </IconButton>
      </span>
    </Tooltip>
  )
}

/**
 * Editor de texto con formato (Tiptap 3) para descripción, comentarios y notas. Devuelve HTML (`''` si está vacío) que
 * la API sanea de nuevo. Las menciones abren una lista con los candidatos del centro (`GET
 * /incidents/mention-candidates`) tras un debounce; las flechas, Intro/Tab y Escape la manejan desde el teclado.
 */
export function RichTextEditor({
  label,
  value,
  onChange,
  onBlur,
  error,
  helperText,
  required = false,
  disabled = false,
  mentionCenterId,
  debounceMs = SEARCH_DEBOUNCE_MS,
  autoFocus = false,
}: Props) {
  const labelId = useId()
  const helpId = useId()
  const hintId = useId()
  const message = error ?? helperText
  const mentionsEnabled = mentionCenterId !== undefined
  // El mensaje (error o ayuda) sustituye a la pista de las menciones, y el editor se describe con el que se ve.
  const describedBy = message ? helpId : mentionsEnabled ? hintId : undefined
  const containerRef = useRef<HTMLDivElement>(null)
  const onChangeRef = useRef(onChange)
  const onBlurRef = useRef(onBlur)
  const [mention, setMention] = useState<MentionSession | null>(null)
  const [search, setSearch] = useState('')
  const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)
  // Se pone en un efecto: maneja las teclas de la lista con los candidatos y el resaltado actuales.
  const keyHandlerRef = useRef<(event: KeyboardEvent) => boolean>(() => false)
  // El Escape que ha cerrado la lista (el mismo objeto de evento): no debe llegar al diálogo que contiene el editor.
  const consumedEscapeRef = useRef<KeyboardEvent | null>(null)
  const [highlight, setHighlight] = useState(0)
  const [linkOpen, setLinkOpen] = useState(false)
  const listId = useId()
  const centerId = mentionCenterId ?? null
  const candidates = useMentionCandidates(centerId, search, mentionsEnabled && mention !== null)
  const items = useMemo(() => (centerId === null ? [] : (candidates.data ?? [])), [centerId, candidates.data])
  const current = items.length === 0 ? -1 : Math.min(highlight, items.length - 1)
  const optionId = (item: MentionItem) => `${listId}-option-${item.id}`
  const mentionStatus =
    centerId === null
      ? t.chooseCenterFirst
      : candidates.isPending || (candidates.isFetching && items.length === 0)
        ? t.searching
        : items.length === 0
          ? t.noMatches
          : null
  const listOpen = mention !== null && mentionStatus === null

  useEffect(() => {
    onChangeRef.current = onChange
    onBlurRef.current = onBlur
  }, [onChange, onBlur])

  useEffect(() => {
    const pending = timer

    return () => clearTimeout(pending.current)
  }, [])

  // Tiptap compara las opciones en cada render y, si cambian, las vuelve a aplicar y redibuja el editor (se perdería la
  // tecla que ProseMirror aún no ha leído). Por eso extensiones y contenido inicial se fijan al montar y `editorProps`
  // solo cambia cuando cambian los atributos ARIA.
  const [extensions] = useState(() =>
    richTextExtensions(
      mentionsEnabled
        ? ({
            char: '@',
            allowSpaces: false,
            // Los candidatos los pide `MentionMenu` con React Query: aquí solo se sigue lo escrito tras la @.
            items: () => [],
            render: () => {
              const follow = (session: MentionSession) => {
                setMention(session)
                clearTimeout(timer.current)
                timer.current = setTimeout(() => setSearch(session.query), debounceMs)
              }

              return {
                onStart: props => {
                  setHighlight(0)
                  follow({ query: props.query, command: props.command, rect: props.clientRect ?? null })
                },
                onUpdate: props =>
                  follow({ query: props.query, command: props.command, rect: props.clientRect ?? null }),
                onExit: () => {
                  clearTimeout(timer.current)
                  setMention(null)
                  setSearch('')
                },
                onKeyDown: ({ event }) => keyHandlerRef.current(event),
              }
            },
          } satisfies MentionSuggestion)
        : undefined
    )
  )
  const [initialContent] = useState(value)
  const invalid = error !== undefined
  const activeId = listOpen && current >= 0 ? optionId(items[current]) : null
  const editorProps = useMemo(
    () => ({
      attributes: editorAttributes({
        labelId,
        describedBy,
        invalid,
        required,
        disabled,
        mentions: mentionsEnabled,
        listId: listOpen ? listId : null,
        activeId,
      }),
    }),
    [labelId, describedBy, invalid, required, disabled, mentionsEnabled, listOpen, listId, activeId]
  )

  const editor = useEditor({
    // Next renderiza en el servidor: el editor se crea al montar en el cliente.
    immediatelyRender: false,
    extensions,
    content: initialContent,
    editable: !disabled,
    editorProps,
    onUpdate: ({ editor: current }) => onChangeRef.current(htmlOf(current)),
    onBlur: () => onBlurRef.current?.(),
  })

  const active = useEditorState({
    editor,
    selector: ({ editor: current }) => ({
      bold: current?.isActive('bold') ?? false,
      italic: current?.isActive('italic') ?? false,
      bulletList: current?.isActive('bulletList') ?? false,
      orderedList: current?.isActive('orderedList') ?? false,
      link: current?.isActive('link') ?? false,
    }),
  })

  // Un `reset()` del formulario (comentario publicado) cambia `value` desde fuera. Mientras se escribe no se toca: el
  // render con el `value` nuevo llega cuando ProseMirror ya ha leído la tecla siguiente, y recargarlo la borraría.
  useEffect(() => {
    if (editor && !editor.isFocused && value !== htmlOf(editor))
      editor.commands.setContent(value, { emitUpdate: false })
  }, [editor, value])

  useEffect(() => {
    editor?.setEditable(!disabled, false)
  }, [editor, disabled])

  // No se usa `autofocus` de Tiptap: su `focus()` aplaza `view.focus()` a un requestAnimationFrame, que Chrome no ejecuta
  // con la ventana tapada o la pestaña oculta, y el cursor no llegaba al editor del diálogo. Aquí el foco es síncrono
  // (`view.focus()` de ProseMirror) y va en un `setTimeout(0)`: el `FocusTrap` del diálogo enfoca su contenedor en sus
  // efectos de montaje, y en desarrollo StrictMode los deshace y repite después de este efecto (restaura el foco anterior
  // y vuelve a enfocar el contenedor). La tarea siguiente llega cuando ya han terminado todos; como el editor está dentro
  // de la trampa, esta no lo recupera.
  useEffect(() => {
    if (!autoFocus || !editor) return

    const timeout = setTimeout(() => {
      if (editor.isDestroyed) return

      const { state, view } = editor
      view.dispatch(state.tr.setSelection(Selection.atEnd(state.doc)).scrollIntoView())
      view.focus()
    }, 0)

    return () => clearTimeout(timeout)
  }, [editor, autoFocus])

  const pick = (item: MentionItem) => {
    mention?.command({ id: String(item.id), label: item.name })
  }

  useEffect(() => {
    keyHandlerRef.current = event => {
      if (event.key === 'Escape') {
        consumedEscapeRef.current = event
        setMention(null)
        return true
      }
      if (current < 0) return false
      if (event.key === 'ArrowDown') {
        setHighlight((current + 1) % items.length)
        return true
      }
      if (event.key === 'ArrowUp') {
        setHighlight((current - 1 + items.length) % items.length)
        return true
      }
      if (event.key === 'Enter' || event.key === 'Tab') {
        mention?.command({ id: String(items[current].id), label: items[current].name })
        return true
      }

      return false
    }
  }, [items, current, mention])

  const toolbarDisabled = disabled || !editor

  return (
    <FormControl error={invalid} required={required} fullWidth>
      <FormLabel id={labelId} sx={{ mb: 0.5 }}>
        {label}
      </FormLabel>
      <Box
        ref={containerRef}
        sx={{
          border: 1,
          borderColor: invalid ? 'error.main' : 'divider',
          borderRadius: 1,
          '&:focus-within': { borderColor: invalid ? 'error.main' : 'primary.main' },
          opacity: disabled ? 0.6 : 1,
        }}
      >
        <Stack
          direction="row"
          spacing={0.5}
          role="toolbar"
          aria-label={t.toolbar(label)}
          sx={{ px: 1, py: 0.5, borderBottom: 1, borderColor: 'divider' }}
        >
          <ToolbarButton
            label={t.bold}
            active={active?.bold ?? false}
            disabled={toolbarDisabled}
            onClick={() => editor?.chain().focus().toggleBold().run()}
          >
            <FormatBold fontSize="small" />
          </ToolbarButton>
          <ToolbarButton
            label={t.italic}
            active={active?.italic ?? false}
            disabled={toolbarDisabled}
            onClick={() => editor?.chain().focus().toggleItalic().run()}
          >
            <FormatItalic fontSize="small" />
          </ToolbarButton>
          <ToolbarButton
            label={t.bulletList}
            active={active?.bulletList ?? false}
            disabled={toolbarDisabled}
            onClick={() => editor?.chain().focus().toggleBulletList().run()}
          >
            <FormatListBulleted fontSize="small" />
          </ToolbarButton>
          <ToolbarButton
            label={t.orderedList}
            active={active?.orderedList ?? false}
            disabled={toolbarDisabled}
            onClick={() => editor?.chain().focus().toggleOrderedList().run()}
          >
            <FormatListNumbered fontSize="small" />
          </ToolbarButton>
          <ToolbarButton
            label={t.link}
            active={active?.link ?? false}
            disabled={toolbarDisabled}
            onClick={() => setLinkOpen(true)}
          >
            <InsertLink fontSize="small" />
          </ToolbarButton>
        </Stack>
        <Box
          // Escape con la lista de menciones abierta solo cierra la lista: no llega al diálogo que contiene el editor. No
          // basta con mirar `mention`: la sugerencia se cierra en el listener nativo de ProseMirror y, en el navegador,
          // React pinta ese cierre (punto de microtareas) antes de despachar este keydown, así que aquí ya sería `null`.
          onKeyDown={event => {
            if (event.key !== 'Escape') return
            if (mention || event.nativeEvent === consumedEscapeRef.current) event.stopPropagation()
            consumedEscapeRef.current = null
          }}
          sx={{
            px: 1.5,
            '& .ProseMirror': { minHeight: 120, py: 1, outline: 'none' },
            '& .ProseMirror p': { my: 0.5 },
            '& [data-type="mention"]': { color: 'primary.main', fontWeight: 500 },
          }}
        >
          <EditorContent editor={editor} />
        </Box>
      </Box>
      {message && <FormHelperText id={helpId}>{message}</FormHelperText>}
      {mentionsEnabled && !message && <FormHelperText id={hintId}>{t.mentionHelp}</FormHelperText>}
      {mentionsEnabled && mention && (
        <MentionMenu
          listId={listId}
          items={items}
          current={current}
          status={mentionStatus}
          optionId={optionId}
          rect={mention.rect}
          anchor={containerRef}
          onPick={pick}
        />
      )}
      {linkOpen && editor && <LinkDialog editor={editor} onClose={() => setLinkOpen(false)} />}
    </FormControl>
  )
}
