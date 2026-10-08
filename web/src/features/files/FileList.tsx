'use client'

import CloudUploadOutlined from '@mui/icons-material/CloudUploadOutlined'
import DeleteOutline from '@mui/icons-material/DeleteOutline'
import DownloadOutlined from '@mui/icons-material/DownloadOutlined'
import InsertDriveFileOutlined from '@mui/icons-material/InsertDriveFileOutlined'
import {
  Box,
  Button,
  Card,
  CardContent,
  CircularProgress,
  IconButton,
  LinearProgress,
  List,
  ListItem,
  ListItemIcon,
  ListItemText,
  Stack,
  Typography,
} from '@mui/material'
import { useSnackbar } from 'notistack'
import { useRef, useState, type DragEvent } from 'react'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { StoredFile } from '@/lib/api/types'
import { formatBytes, formatDateTime } from '@/lib/format'

import { useDeleteFile, useFiles, useFileUrl, useUploadFile } from './api'
import { openUrl } from './openUrl'
import { ACCEPT_ATTRIBUTE, checkFile } from './rules'

const t = es.files

type Props = { endpoint: string; canUpload: boolean; canDelete: boolean; title?: string }

export function FileList({ endpoint, canUpload, canDelete, title = t.title }: Props) {
  const { enqueueSnackbar } = useSnackbar()
  const files = useFiles(endpoint)
  const upload = useUploadFile(endpoint)
  const remove = useDeleteFile(endpoint)
  const fileUrl = useFileUrl()
  const [dragging, setDragging] = useState(false)
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)
  const [toDelete, setToDelete] = useState<StoredFile | null>(null)
  const [downloadingId, setDownloadingId] = useState<number | null>(null)

  const uploadFiles = async (selected: File[]) => {
    for (const file of selected) {
      const problem = checkFile(file)

      if (problem) {
        enqueueSnackbar(problem === 'type' ? t.invalidType(file.name) : t.tooLarge(file.name), { variant: 'error' })
        continue
      }

      try {
        await upload.mutateAsync(file)
        enqueueSnackbar(t.uploaded(file.name), { variant: 'success' })
      } catch (error) {
        const apiError = toApiError(error)
        enqueueSnackbar(apiError.fieldErrors.file?.[0] ?? apiError.message, { variant: 'error' })
      }
    }
  }

  const onDrop = (event: DragEvent<HTMLElement>) => {
    event.preventDefault()
    setDragging(false)
    if (!upload.isPending) void uploadFiles(Array.from(event.dataTransfer.files))
  }

  const download = async (file: StoredFile) => {
    setDownloadingId(file.id)

    try {
      const url = await fileUrl.mutateAsync(file.id)

      // Tras un `await`, Safari o un bloqueador estricto pueden impedir la pestaña nueva: el aviso deja abrirla con un clic directo.
      openUrl(url)
      enqueueSnackbar(t.ready(file.original_name), {
        variant: 'info',
        action: () => (
          <Button color="inherit" size="small" component="a" href={url} target="_blank" rel="noopener noreferrer">
            {t.open}
          </Button>
        ),
      })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    } finally {
      setDownloadingId(null)
    }
  }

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

  // Un 403 en el listado significa que quien consulta no tiene acceso a estos documentos (p. ej. un gestor que abre la
  // ficha del Titular): la sección no se pinta, ni error con «Reintentar» ni zona de subida.
  if (files.isError && toApiError(files.error).status === 403) return null

  return (
    <Card>
      <CardContent>
        <Stack spacing={2}>
          <Typography variant="h3">{title}</Typography>
          {canUpload && (
            <Box
              role="region"
              aria-label={t.dropZone}
              onDragOver={event => {
                event.preventDefault()
                setDragging(true)
              }}
              onDragLeave={() => setDragging(false)}
              onDrop={onDrop}
              sx={{
                border: 2,
                borderStyle: 'dashed',
                borderColor: dragging ? 'primary.main' : 'divider',
                bgcolor: dragging ? 'action.hover' : undefined,
                borderRadius: 2,
                p: 3,
                textAlign: 'center',
              }}
            >
              <Stack spacing={1} alignItems="center">
                <CloudUploadOutlined color="action" />
                <Typography color="text.secondary">{t.dropHint}</Typography>
                <Button variant="outlined" disabled={upload.isPending} onClick={() => inputRef.current?.click()}>
                  {t.choose}
                </Button>
                <input
                  ref={inputRef}
                  hidden
                  type="file"
                  multiple
                  accept={ACCEPT_ATTRIBUTE}
                  aria-label={t.choose}
                  onChange={event => {
                    const selected = Array.from(event.target.files ?? [])
                    event.target.value = ''
                    void uploadFiles(selected)
                  }}
                />
                <Typography variant="body2" color="text.secondary">
                  {t.rules}
                </Typography>
              </Stack>
              {upload.isPending && <LinearProgress sx={{ mt: 2 }} aria-label={t.uploading} />}
            </Box>
          )}
          {files.isError ? (
            <LoadError error={files.error} onRetry={files.refetch} />
          ) : files.isPending ? (
            <CircularProgress size={24} />
          ) : files.data.length === 0 ? (
            <Typography color="text.secondary">{t.empty}</Typography>
          ) : (
            <List dense disablePadding>
              {files.data.map(file => (
                <ListItem
                  key={file.id}
                  divider
                  secondaryAction={
                    <Stack direction="row" spacing={0.5}>
                      <IconButton
                        aria-label={t.downloadAria(file.original_name)}
                        onClick={() => void download(file)}
                        disabled={downloadingId === file.id}
                      >
                        <DownloadOutlined />
                      </IconButton>
                      {canDelete && (
                        <IconButton aria-label={t.deleteAria(file.original_name)} onClick={() => setToDelete(file)}>
                          <DeleteOutline />
                        </IconButton>
                      )}
                    </Stack>
                  }
                >
                  <ListItemIcon>
                    <InsertDriveFileOutlined />
                  </ListItemIcon>
                  <ListItemText
                    primary={file.original_name}
                    secondary={t.meta(
                      formatBytes(file.size),
                      formatDateTime(file.created_at),
                      file.uploaded_by?.name ?? t.unknownUploader
                    )}
                  />
                </ListItem>
              ))}
            </List>
          )}
        </Stack>
      </CardContent>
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
    </Card>
  )
}
