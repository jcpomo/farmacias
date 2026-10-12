'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import { Box, IconButton, Paper, Stack, Tooltip, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Incident, IncidentTimelineEntry } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'
import { formatRelative } from '@/lib/relativeTime'

import { useDeleteIncidentComment } from './api'
import { AttachmentList } from './AttachmentList'
import { EditCommentDialog } from './dialogs/EditCommentDialog'
import { RichTextView } from './editor/RichTextView'
import { statusLabel } from './labels'

const t = es.incidents.timeline

/** Hora relativa; la fecha completa la describe (`describeChild`: tooltip y `title`) sin sustituir su texto. */
function When({ iso }: { iso: string }) {
  return (
    <Tooltip title={formatDateTime(iso)} describeChild>
      <Typography component="time" dateTime={iso} variant="body2" color="text.secondary">
        {formatRelative(iso)}
      </Typography>
    </Tooltip>
  )
}

/** Texto de una entrada de estado: «Luis Gil la pasó a en curso», «… la resolvió», «… la reabrió». */
export function statusEntryText(entry: IncidentTimelineEntry): string {
  if (entry.type === 'resolved') return t.resolved(entry.author.name)
  if (entry.type === 'reopened') return t.reopened(entry.author.name)

  return t.statusChanged(entry.author.name, entry.status_to ? statusLabel(entry.status_to).toLowerCase() : '')
}

type CommentProps = {
  incidentId: number
  entry: IncidentTimelineEntry
  onEdit: (entry: IncidentTimelineEntry) => void
  onDelete: (entry: IncidentTimelineEntry) => void
}

function CommentEntry({ incidentId, entry, onEdit, onDelete }: CommentProps) {
  return (
    <Paper variant="outlined" sx={{ p: 2 }}>
      <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
        <Typography fontWeight={600}>{entry.author.name}</Typography>
        <When iso={entry.created_at} />
        {entry.edited_at && (
          <Typography variant="body2" color="text.secondary">
            {t.edited}
          </Typography>
        )}
        <Box sx={{ flex: 1 }} />
        {entry.can_edit && (
          <IconButton size="small" aria-label={t.editAria(entry.author.name)} onClick={() => onEdit(entry)}>
            <EditOutlined fontSize="small" />
          </IconButton>
        )}
        {entry.can_delete && (
          <IconButton size="small" aria-label={t.deleteAria(entry.author.name)} onClick={() => onDelete(entry)}>
            <DeleteOutline fontSize="small" />
          </IconButton>
        )}
      </Stack>
      {entry.body && <RichTextView html={entry.body} />}
      <AttachmentList incidentId={incidentId} files={entry.attachments} canDelete={entry.can_edit} />
    </Paper>
  )
}

function StatusEntry({ entry }: { entry: IncidentTimelineEntry }) {
  return (
    <Box sx={{ pl: 2, borderLeft: 3, borderColor: entry.type === 'resolved' ? 'success.main' : 'divider' }}>
      <Stack direction="row" spacing={1} alignItems="baseline" flexWrap="wrap" useFlexGap>
        <Typography variant="body2">{statusEntryText(entry)}</Typography>
        <When iso={entry.created_at} />
      </Stack>
      {/* Cada resolución guarda sus notas: al reabrir y volver a resolver no se pierden las anteriores. */}
      {entry.type === 'resolved' && entry.body && (
        <Box aria-label={t.notesOf(entry.author.name)} role="group">
          <RichTextView html={entry.body} />
        </Box>
      )}
    </Box>
  )
}

/**
 * Línea de tiempo (spec §6.4): comentarios y cambios de estado en orden de creación. Editar y borrar un comentario
 * dependen de `can_edit`/`can_delete` (la API ya aplica la ventana de 15 minutos y el estado).
 */
export function IncidentTimeline({ incident }: { incident: Incident }) {
  const { enqueueSnackbar } = useSnackbar()
  const remove = useDeleteIncidentComment(incident.id)
  const [editing, setEditing] = useState<IncidentTimelineEntry | null>(null)
  const [deleting, setDeleting] = useState<IncidentTimelineEntry | null>(null)

  const confirmDelete = async () => {
    if (!deleting) return

    try {
      await remove.mutateAsync(deleting.id)
      enqueueSnackbar(es.incidents.comments.deleted, { variant: 'success' })
    } catch (error) {
      // 403 FORBIDDEN con el motivo de los 15 minutos, o 422 INVALID_TRANSITION si se resolvió entre medias.
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    } finally {
      setDeleting(null)
    }
  }

  return (
    <Stack spacing={2}>
      {incident.timeline.length === 0 ? (
        <Typography color="text.secondary">{t.empty}</Typography>
      ) : (
        <Stack component="ol" aria-label={t.title} spacing={2} sx={{ listStyle: 'none', p: 0, m: 0 }}>
          {incident.timeline.map(entry => (
            <li key={entry.id}>
              {entry.type === 'comment' ? (
                <CommentEntry incidentId={incident.id} entry={entry} onEdit={setEditing} onDelete={setDeleting} />
              ) : (
                <StatusEntry entry={entry} />
              )}
            </li>
          ))}
        </Stack>
      )}
      {editing && (
        <EditCommentDialog
          key={editing.id}
          incidentId={incident.id}
          centerId={incident.center.id}
          entry={editing}
          onClose={() => setEditing(null)}
        />
      )}
      <ConfirmDialog
        open={deleting !== null}
        title={es.incidents.comments.deleteTitle}
        message={es.incidents.comments.deleteConfirm}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void confirmDelete()}
        onClose={() => setDeleting(null)}
      />
    </Stack>
  )
}
