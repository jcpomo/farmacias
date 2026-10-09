'use client'

import HomeWorkOutlined from '@mui/icons-material/HomeWorkOutlined'
import { Avatar, Button, Stack } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useRef } from 'react'

import { AVATAR_TYPES, isValidAvatar } from '@/features/profile/schemas'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { Center } from '@/lib/api/types'

import { useDeleteCenterAvatar, useUploadCenterAvatar } from './api'

const t = es.centers.photo

/** Foto del centro (un `File` de categoría `avatar`): misma validación que el avatar del perfil (JPG, PNG o WEBP, 2 MB). */
export function CenterPhoto({ center }: { center: Center }) {
  const { enqueueSnackbar } = useSnackbar()
  const upload = useUploadCenterAvatar(center.id)
  const remove = useDeleteCenterAvatar(center.id)
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)

  const choose = async (file: File | undefined) => {
    if (!file) return

    if (!isValidAvatar(file)) {
      enqueueSnackbar(t.invalid, { variant: 'error' })

      return
    }

    try {
      await upload.mutateAsync(file)
      enqueueSnackbar(t.saved, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.fieldErrors.avatar?.[0] ?? apiError.message, { variant: 'error' })
    }
  }

  const clear = async () => {
    try {
      await remove.mutateAsync()
      enqueueSnackbar(t.removed, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  return (
    <Stack direction="row" spacing={2} alignItems="center">
      <Avatar
        src={center.avatar_url ?? undefined}
        alt={t.alt(center.nombre_centro)}
        variant="rounded"
        sx={{ width: 72, height: 72 }}
      >
        <HomeWorkOutlined />
      </Avatar>
      {center.can.update && (
        <Stack spacing={0.5} alignItems="flex-start">
          <Button size="small" onClick={() => inputRef.current?.click()} disabled={upload.isPending}>
            {t.change}
          </Button>
          <input
            ref={inputRef}
            hidden
            type="file"
            accept={AVATAR_TYPES.join(',')}
            aria-label={t.change}
            onChange={event => {
              const file = event.target.files?.[0]
              event.target.value = ''
              void choose(file)
            }}
          />
          {center.avatar_url && (
            <Button size="small" color="error" onClick={() => void clear()} disabled={remove.isPending}>
              {t.remove}
            </Button>
          )}
        </Stack>
      )}
    </Stack>
  )
}
