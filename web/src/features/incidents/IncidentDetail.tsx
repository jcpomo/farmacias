'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import { Button, Card, CardContent, CircularProgress, Link as MuiLink, Stack, Typography } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { formatDate, formatDateTime } from '@/lib/format'

import { useDeleteIncident, useIncident, useIncidentTransition, type IncidentAction } from './api'
import { CommentBox } from './CommentBox'
import { ResolveDialog } from './dialogs/ResolveDialog'
import { RichTextView } from './editor/RichTextView'
import { IncidentAttachments } from './IncidentAttachments'
import { IncidentTimeline } from './IncidentTimeline'
import { STATUS_COLORS, statusLabel } from './labels'

const t = es.incidents

type OpenDialog = 'resolve' | 'reopen' | 'delete' | null

/** Ficha de la incidencia (spec §6.4). Los botones salen solo de `abilities`. */
export function IncidentDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const [deleted, setDeleted] = useState(false)
  const { data: incident, isPending, error, refetch } = useIncident(id, !deleted)
  const transition = useIncidentTransition(id)
  const remove = useDeleteIncident(id)
  const [dialog, setDialog] = useState<OpenDialog>(null)

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  if (error || !incident) return <LoadError error={error} onRetry={refetch} />

  const can = incident.abilities
  const close = () => setDialog(null)

  /** En curso y reabrir no piden datos. Un 422 `INVALID_TRANSITION` se avisa; la ficha se vuelve a pedir sola. */
  const runTransition = async (action: Exclude<IncidentAction, 'resolve'>) => {
    try {
      await transition.mutateAsync({ action })
      enqueueSnackbar(t.done[action], { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      close()
    }
  }

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/incidencias')
      enqueueSnackbar(t.deleted(incident.code), { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      close()
    }
  }

  const center = incident.center.visible ? (
    <MuiLink component={Link} href={`/centros/${incident.center.id}`}>
      {incident.center.name}
    </MuiLink>
  ) : (
    incident.center.name
  )

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', md: 'row' }}
        justifyContent="space-between"
        alignItems={{ md: 'flex-start' }}
        spacing={2}
      >
        <Stack spacing={0.5}>
          <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
            <Typography variant="h1">{incident.code}</Typography>
            <StatusChip label={statusLabel(incident.status)} color={STATUS_COLORS[incident.status]} />
          </Stack>
          <Typography variant="h2" component="p">
            {incident.title}
          </Typography>
          <Typography variant="body2" color="text.secondary">
            {center}
            {` · ${formatDate(incident.incident_date)} · ${t.createdBy(incident.created_by.name)}`}
          </Typography>
        </Stack>
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          {can.start && (
            <Button variant="contained" disabled={transition.isPending} onClick={() => void runTransition('start')}>
              {t.actions.start}
            </Button>
          )}
          {can.resolve && (
            <Button variant="contained" color="success" onClick={() => setDialog('resolve')}>
              {t.actions.resolve}
            </Button>
          )}
          {can.reopen && (
            <Button variant="outlined" color="warning" onClick={() => setDialog('reopen')}>
              {t.actions.reopen}
            </Button>
          )}
          {can.update && (
            <Button component={Link} href={`/incidencias/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {can.delete && (
            <Button variant="outlined" color="error" startIcon={<DeleteOutline />} onClick={() => setDialog('delete')}>
              {es.common.delete}
            </Button>
          )}
        </Stack>
      </Stack>
      {incident.status === 'resolved' && incident.resolution_notes && (
        <Card
          component="section"
          aria-labelledby="incident-resolution-title"
          sx={{ borderLeft: 4, borderColor: 'success.main' }}
        >
          <CardContent>
            <Typography id="incident-resolution-title" variant="h3" component="h2" mb={1}>
              {t.resolution.title}
            </Typography>
            <RichTextView html={incident.resolution_notes} />
            <Typography variant="body2" color="text.secondary" mt={1}>
              {t.resolution.meta(incident.resolved_by?.name ?? es.common.empty, formatDateTime(incident.resolved_at))}
            </Typography>
          </CardContent>
        </Card>
      )}
      <Card component="section" aria-labelledby="incident-description-title">
        <CardContent>
          <Typography id="incident-description-title" variant="h3" component="h2" mb={1}>
            {t.description}
          </Typography>
          <RichTextView html={incident.description} />
        </CardContent>
      </Card>
      <IncidentAttachments incident={incident} />
      <Card component="section" aria-labelledby="incident-timeline-title">
        <CardContent>
          <Stack spacing={2}>
            <Typography id="incident-timeline-title" variant="h3" component="h2">
              {t.timeline.title}
            </Typography>
            <IncidentTimeline incident={incident} />
            {can.comment ? (
              <CommentBox key={incident.id} incident={incident} />
            ) : (
              incident.status === 'resolved' && (
                <Typography variant="body2" color="text.secondary">
                  {t.comments.closed}
                </Typography>
              )
            )}
          </Stack>
        </CardContent>
      </Card>
      {dialog === 'resolve' && <ResolveDialog incident={incident} onClose={close} />}
      <ConfirmDialog
        open={dialog === 'reopen'}
        title={t.reopenTitle}
        message={t.reopenConfirm(incident.code)}
        confirmLabel={t.actions.reopen}
        color="warning"
        loading={transition.isPending}
        onConfirm={() => void runTransition('reopen')}
        onClose={close}
      />
      <ConfirmDialog
        open={dialog === 'delete'}
        title={t.deleteTitle}
        message={t.deleteConfirm(incident.code)}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void onDelete()}
        onClose={close}
      />
    </Stack>
  )
}
