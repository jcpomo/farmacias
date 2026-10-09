'use client'

import AddAPhotoOutlined from '@mui/icons-material/AddAPhotoOutlined'
import {
  Box,
  Button,
  Card,
  CardActionArea,
  CardContent,
  CircularProgress,
  Grid,
  LinearProgress,
  Stack,
  Typography,
} from '@mui/material'
import { useSnackbar } from 'notistack'
import { useRef } from 'react'

import { useSignedFileUrl } from '@/features/files/api'
import { openUrl } from '@/features/files/openUrl'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Shipment, ShipmentPhoto } from '@/lib/api/types'
import { formatDateTime } from '@/lib/format'

import { useUploadShipmentPhoto } from './api'
import { MAX_PHOTOS, PHOTO_ACCEPT, photoProblem } from './schemas/actions'

const p = es.shipments.photos

/** Miniatura con la URL firmada (se renueva antes de caducar); al pulsarla se abre esa misma URL. */
function PhotoThumb({ photo }: { photo: ShipmentPhoto }) {
  const url = useSignedFileUrl(photo.file_id)

  return (
    <Card variant="outlined">
      <CardActionArea
        aria-label={p.openAria(photo.original_name)}
        disabled={!url.data}
        onClick={() => {
          if (url.data) openUrl(url.data)
        }}
      >
        {url.data ? (
          <Box
            component="img"
            src={url.data}
            alt={photo.original_name}
            sx={{ width: '100%', height: 160, objectFit: 'cover', display: 'block' }}
          />
        ) : (
          <Box sx={{ height: 160, display: 'grid', placeItems: 'center' }}>
            {url.isError ? (
              <Typography variant="caption" color="error">
                {p.loadError}
              </Typography>
            ) : (
              <CircularProgress size={24} aria-label={es.common.loading} />
            )}
          </Box>
        )}
      </CardActionArea>
      <CardContent sx={{ py: 1 }}>
        <Typography variant="caption" color="text.secondary">
          {p.meta(formatDateTime(photo.created_at), photo.uploaded_by?.name ?? p.unknownUploader)}
        </Typography>
      </CardContent>
    </Card>
  )
}

/** Pestaña «Fotos». Las fotos no se borran: son prueba de la entrega (spec §2). */
export function ShipmentPhotos({ shipment }: { shipment: Shipment }) {
  const { enqueueSnackbar } = useSnackbar()
  const upload = useUploadShipmentPhoto(shipment.id)
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)
  const full = shipment.photos.length >= MAX_PHOTOS

  const onFile = async (file: File | undefined) => {
    if (!file) return

    const problem = photoProblem(file)

    if (problem) {
      enqueueSnackbar(problem, { variant: 'error' })
      return
    }

    try {
      await upload.mutateAsync(file)
      enqueueSnackbar(p.uploaded, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.fieldErrors.photo?.[0] ?? apiError.message, { variant: 'error' })
    }
  }

  return (
    <Stack spacing={2}>
      {shipment.abilities.add_photo && (
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'center' }}>
          <Box>
            <Button
              variant="outlined"
              startIcon={<AddAPhotoOutlined />}
              onClick={() => inputRef.current?.click()}
              disabled={full || upload.isPending}
            >
              {p.upload}
            </Button>
          </Box>
          {full && (
            <Typography variant="body2" color="text.secondary">
              {p.max}
            </Typography>
          )}
          <input
            ref={inputRef}
            hidden
            type="file"
            accept={PHOTO_ACCEPT}
            aria-label={p.upload}
            onChange={event => {
              const file = event.target.files?.[0]
              event.target.value = ''
              void onFile(file)
            }}
          />
        </Stack>
      )}
      {upload.isPending && <LinearProgress aria-label={p.uploading} />}
      {shipment.photos.length === 0 ? (
        <Typography color="text.secondary">{p.empty}</Typography>
      ) : (
        <Grid container spacing={2}>
          {shipment.photos.map(photo => (
            <Grid key={photo.id} size={{ xs: 6, sm: 4, md: 3 }}>
              <PhotoThumb photo={photo} />
            </Grid>
          ))}
        </Grid>
      )}
    </Stack>
  )
}
