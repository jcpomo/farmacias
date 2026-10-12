'use client'

import { Box } from '@mui/material'
import { EditorContent, useEditor } from '@tiptap/react'
import { useEffect, useState } from 'react'

import { richTextExtensions } from './extensions'

// Tiptap marca el editor como `textbox`: aquí es texto para leer. Constante de módulo (como las extensiones, fijadas al
// montar) para que `useEditor` no vea opciones nuevas en cada render y no reconfigure el editor.
const VIEW_EDITOR_PROPS = { attributes: { role: 'presentation' } }

/**
 * HTML guardado (descripción, comentario, notas) en solo lectura, sin `dangerouslySetInnerHTML`: Tiptap lo vuelve a
 * leer con el mismo esquema que el editor, así que lo que no está en él (scripts, imágenes, atributos de evento) no se
 * pinta. Los enlaces abren en otra pestaña con `rel="noopener noreferrer"`.
 */
export function RichTextView({ html }: { html: string }) {
  const [extensions] = useState(() => richTextExtensions())
  const editor = useEditor({
    immediatelyRender: false,
    editable: false,
    extensions,
    content: html,
    editorProps: VIEW_EDITOR_PROPS,
  })

  useEffect(() => {
    if (editor && html !== editor.getHTML()) editor.commands.setContent(html, { emitUpdate: false })
  }, [editor, html])

  return (
    <Box
      sx={{
        '& .ProseMirror': { outline: 'none' },
        '& .ProseMirror p': { my: 0.5 },
        '& [data-type="mention"]': { color: 'primary.main', fontWeight: 500 },
        wordBreak: 'break-word',
      }}
    >
      <EditorContent editor={editor} />
    </Box>
  )
}
