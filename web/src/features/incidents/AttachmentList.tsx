'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import InsertDriveFileOutlined from '@mui/icons-material/InsertDriveFileOutlined'
import { Box, Button, Card, CardActionArea, CircularProgress, Grid, IconButton, Stack, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { useFileUrl, useSignedFileUrl } from '@/features/files/api'
import { openUrl } from '@/features/files/openUrl'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { StoredFile } from '@/lib/api/types'
import { formatBytes } from '@/lib/format'

import { useDeleteIncidentAttachment } from './api'

const t = es.incidents.attachments

const isImage = (file: StoredFile) => file.mime.startsWith('image/')

/** Miniatura con la URL firmada (se renueva antes de caducar); al pulsarla se abre esa misma URL. */
function ImageThumb({ file }: { file: StoredFile }) {
  const url = useSignedFileUrl(file.id)

  return (
    <CardActionArea
      aria-label={t.openAria(file.original_name)}
      disabled={!url.data}
      onClick={() => {
        if (url.data) openUrl(url.data)
      }}
    >
      {url.data ? (
        <Box
          component="img"
          src={url.data}
          alt={file.original_name}
          sx={{ width: '100%', height: 120, objectFit: 'cover', display: 'block' }}
        />
      ) : (
        <Box sx={{ height: 120, display: 'grid', placeItems: 'center' }}>
          {url.isError ? (
            <Typography variant="caption" color="error">
              {t.loadError}
            </Typography>
          ) : (
            <CircularProgress size={24} aria-label={es.common.loading} />
          )}
        </Box>
      )}
    </CardActionArea>
  )
}

/** Documento (PDF, Word…): icono y nombre; al pulsarlo se pide su URL firmada y se abre. */
function DocumentTile({ file }: { file: StoredFile }) {
  const { enqueueSnackbar } = useSnackbar()
  const fileUrl = useFileUrl()

  const open = async () => {
    try {
      const url = await fileUrl.mutateAsync(file.id)

      // Tras un `await`, Safari o un bloqueador estricto pueden impedir la pestaña nueva: el aviso deja abrirla con un
      // clic directo (como `FileList`).
      openUrl(url)
      enqueueSnackbar(es.files.ready(file.original_name), {
        variant: 'info',
        action: () => (
          <Button color="inherit" size="small" component="a" href={url} target="_blank" rel="noopener noreferrer">
            {es.files.open}
          </Button>
        ),
      })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  return (
    <CardActionArea
      aria-label={t.openAria(file.original_name)}
      disabled={fileUrl.isPending}
      onClick={() => void open()}
      sx={{ height: 120, display: 'grid', placeItems: 'center', p: 1 }}
    >
      <Stack alignItems="center" spacing={0.5}>
        <InsertDriveFileOutlined color="action" />
        <Typography variant="caption" color="text.secondary">
          {formatBytes(file.size)}
        </Typography>
      </Stack>
    </CardActionArea>
  )
}

type Props = {
  incidentId: number
  files: StoredFile[]
  /** Regla de editar la incidencia (`abilities.update`) o el comentario (`can_edit`) del que cuelgan. */
  canDelete: boolean
}

/** Adjuntos de una incidencia o de un comentario (spec §6.4): imágenes con miniatura, el resto con icono y nombre. */
export function AttachmentList({ incidentId, files, canDelete }: Props) {
  const { enqueueSnackbar } = useSnackbar()
  const remove = useDeleteIncidentAttachment(incidentId)
  const [toDelete, setToDelete] = useState<StoredFile | null>(null)

  const confirmDelete = async () => {
    if (!toDelete) return

    try {
      await remove.mutateAsync(toDelete.id)
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    } finally {
      setToDelete(null)
    }
  }

  if (files.length === 0) return null

  return (
    <>
      <Grid container spacing={1.5} component="ul" sx={{ listStyle: 'none', p: 0, m: 0 }}>
        {files.map(file => (
          <Grid key={file.id} component="li" size={{ xs: 6, sm: 4, md: 3 }}>
            <Card variant="outlined">
              {isImage(file) ? <ImageThumb file={file} /> : <DocumentTile file={file} />}
              <Stack direction="row" alignItems="center" spacing={0.5} sx={{ px: 1, py: 0.5 }}>
                <Typography variant="caption" sx={{ flex: 1, minWidth: 0, wordBreak: 'break-all' }}>
                  {file.original_name}
                </Typography>
                {canDelete && (
                  <IconButton
                    size="small"
                    aria-label={t.deleteAria(file.original_name)}
                    onClick={() => setToDelete(file)}
                  >
                    <DeleteOutline fontSize="small" />
                  </IconButton>
                )}
              </Stack>
            </Card>
          </Grid>
        ))}
      </Grid>
      <ConfirmDialog
        open={toDelete !== null}
        title={t.deleteTitle}
        message={toDelete ? t.deleteConfirm(toDelete.original_name) : ''}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void confirmDelete()}
        onClose={() => setToDelete(null)}
      />
    </>
  )
}
