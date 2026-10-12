'use client'

import { Box } from '@mui/material'
import { EditorContent, useEditor } from '@tiptap/react'
import { useEffect } from 'react'

import { richTextExtensions } from './extensions'

/**
 * HTML guardado (descripción, comentario, notas) en solo lectura, sin `dangerouslySetInnerHTML`: Tiptap lo vuelve a
 * leer con el mismo esquema que el editor, así que lo que no está en él (scripts, imágenes, atributos de evento) no se
 * pinta. Los enlaces abren en otra pestaña con `rel="noopener noreferrer"`.
 */
export function RichTextView({ html }: { html: string }) {
  const editor = useEditor({
    immediatelyRender: false,
    editable: false,
    extensions: richTextExtensions(),
    content: html,
    // Tiptap marca el editor como `textbox`: aquí es texto para leer.
    editorProps: { attributes: { role: 'presentation' } },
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
