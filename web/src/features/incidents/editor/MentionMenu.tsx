'use client'

import { List, ListItemButton, ListItemText, Paper, Popper, Typography } from '@mui/material'
import type { RefObject } from 'react'

import { es } from '@/i18n/es'
import type { NamedRef } from '@/lib/api/types'

const t = es.incidents.editor

export type MentionItem = NamedRef

/** Lo que Tiptap cuenta de la mención en curso: el texto tras la @, cómo insertarla y dónde está el cursor. */
export type MentionSession = {
  query: string
  command: (attributes: { id: string; label: string }) => void
  rect: (() => DOMRect | null) | null
}

type Props = {
  listId: string
  items: MentionItem[]
  /** Índice resaltado (-1 sin candidatos). */
  current: number
  /** «Elige primero un centro», «Buscando…» o «Nadie coincide»; `null` cuando hay lista. */
  status: string | null
  optionId: (item: MentionItem) => string
  rect: MentionSession['rect']
  anchor: RefObject<HTMLDivElement | null>
  onPick: (item: MentionItem) => void
}

/**
 * Lista de candidatos junto al cursor. El foco se queda en el editor (que apunta a la opción resaltada con
 * `aria-activedescendant`): las teclas las maneja el editor y el ratón no roba el foco (`onMouseDown` con
 * `preventDefault`).
 */
export function MentionMenu({ listId, items, current, status, optionId, rect, anchor, onPick }: Props) {
  const virtualAnchor = {
    getBoundingClientRect: () => rect?.() ?? anchor.current?.getBoundingClientRect() ?? new DOMRect(),
  }

  return (
    <Popper
      open
      anchorEl={virtualAnchor}
      placement="bottom-start"
      // Por encima de un diálogo (editar comentario) y sin capturar el foco.
      sx={{ zIndex: theme => theme.zIndex.modal + 1 }}
    >
      <Paper elevation={4} sx={{ minWidth: 220, maxHeight: 280, overflowY: 'auto' }}>
        {status ? (
          <Typography role="status" variant="body2" color="text.secondary" sx={{ px: 2, py: 1.5 }}>
            {status}
          </Typography>
        ) : (
          <List dense id={listId} role="listbox" aria-label={t.mentions}>
            {items.map((item, index) => (
              <ListItemButton
                key={item.id}
                id={optionId(item)}
                role="option"
                aria-selected={index === current}
                selected={index === current}
                tabIndex={-1}
                onMouseDown={event => event.preventDefault()}
                onClick={() => onPick(item)}
              >
                <ListItemText primary={item.name} />
              </ListItemButton>
            ))}
          </List>
        )}
      </Paper>
    </Popper>
  )
}
