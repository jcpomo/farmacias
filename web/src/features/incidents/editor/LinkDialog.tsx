'use client'

import { Button, Dialog, DialogActions, DialogContent, DialogTitle, TextField } from '@mui/material'
import type { Editor } from '@tiptap/react'
import { useState } from 'react'

import { es } from '@/i18n/es'

import { normalizeLink } from './extensions'

const t = es.incidents.editor

/**
 * Enlace del texto seleccionado (o del enlace en el que está el cursor). Sin selección, inserta la dirección como
 * texto enlazado. Vacío quita el enlace. Solo `http(s)` y `mailto` (lo que conserva la API).
 */
export function LinkDialog({ editor, onClose }: { editor: Editor; onClose: () => void }) {
  const current = editor.getAttributes('link') as { href?: string }
  const [value, setValue] = useState(current.href ?? '')
  const [invalid, setInvalid] = useState(false)

  const apply = () => {
    if (value.trim() === '') {
      editor.chain().focus().extendMarkRange('link').unsetLink().run()
      onClose()
      return
    }

    const href = normalizeLink(value)

    if (href === null) {
      setInvalid(true)
      return
    }

    if (editor.state.selection.empty && !editor.isActive('link')) {
      editor
        .chain()
        .focus()
        .insertContent({ type: 'text', text: href, marks: [{ type: 'link', attrs: { href } }] })
        .run()
    } else {
      editor.chain().focus().extendMarkRange('link').setLink({ href }).run()
    }

    onClose()
  }

  return (
    <Dialog open onClose={onClose} maxWidth="xs" fullWidth>
      <form
        noValidate
        onSubmit={event => {
          event.preventDefault()
          event.stopPropagation()
          apply()
        }}
      >
        <DialogTitle>{t.linkTitle}</DialogTitle>
        <DialogContent>
          <TextField
            autoFocus
            fullWidth
            margin="dense"
            label={t.linkUrl}
            value={value}
            onChange={event => {
              setValue(event.target.value)
              setInvalid(false)
            }}
            error={invalid}
            helperText={invalid ? t.linkInvalid : undefined}
          />
        </DialogContent>
        <DialogActions>
          {current.href && (
            <Button
              color="error"
              onClick={() => {
                editor.chain().focus().extendMarkRange('link').unsetLink().run()
                onClose()
              }}
            >
              {t.linkRemove}
            </Button>
          )}
          <Button onClick={onClose}>{es.common.cancel}</Button>
          <Button type="submit" variant="contained">
            {t.linkApply}
          </Button>
        </DialogActions>
      </form>
    </Dialog>
  )
}
