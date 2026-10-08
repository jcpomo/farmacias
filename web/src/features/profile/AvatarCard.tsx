'use client'

import { Avatar, Button, Card, CardContent, Stack, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useEffect, useRef, useState } from 'react'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { TenantUser } from '@/lib/api/types'
import { fullName } from '@/lib/format'

import { useDeleteAvatar, useUploadAvatar } from './api'
import { AVATAR_TYPES, isValidAvatar } from './schemas'

const t = es.profile

/**
 * La foto no viaja en la sesión (SessionData no lleva avatar_url), así que aquí no se refresca la sesión:
 * las mutaciones actualizan la consulta `me`.
 */
export function AvatarCard({ user }: { user: TenantUser }) {
  const { enqueueSnackbar } = useSnackbar()
  const upload = useUploadAvatar()
  const remove = useDeleteAvatar()
  const [preview, setPreview] = useState<{ file: File; url: string } | null>(null)
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)

  // Libera la URL de la vista previa al cambiarla o al salir de la página.
  useEffect(() => {
    if (!preview) return

    const url = preview.url

    return () => URL.revokeObjectURL(url)
  }, [preview])

  const choose = (file: File | undefined) => {
    if (!file) return

    if (!isValidAvatar(file)) {
      enqueueSnackbar(t.avatarInvalid, { variant: 'error' })

      return
    }

    setPreview({ file, url: URL.createObjectURL(file) })
  }

  const save = async () => {
    if (!preview) return

    try {
      await upload.mutateAsync(preview.file)
      setPreview(null)
      enqueueSnackbar(t.avatarSaved, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.fieldErrors.avatar?.[0] ?? apiError.message, { variant: 'error' })
    }
  }

  const clear = async () => {
    try {
      await remove.mutateAsync()
      enqueueSnackbar(t.avatarRemoved, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const name = fullName(user)

  return (
    <Card>
      <CardContent>
        <Typography variant="h3" mb={2}>
          {t.avatar}
        </Typography>
        <Stack direction={{ xs: 'column', sm: 'row' }} spacing={3} alignItems="center">
          <Avatar
            src={preview?.url ?? user.avatar_url ?? undefined}
            alt={t.avatarAlt(name)}
            sx={{ width: 96, height: 96, fontSize: 36 }}
          >
            {user.name.charAt(0).toUpperCase()}
          </Avatar>
          <Stack spacing={1}>
            <Stack direction="row" spacing={1}>
              {preview ? (
                <>
                  <Button variant="contained" onClick={() => void save()} disabled={upload.isPending}>
                    {t.saveAvatar}
                  </Button>
                  <Button onClick={() => setPreview(null)} disabled={upload.isPending}>
                    {es.common.cancel}
                  </Button>
                </>
              ) : (
                <>
                  <Button variant="outlined" onClick={() => inputRef.current?.click()}>
                    {t.changeAvatar}
                  </Button>
                  <input
                    ref={inputRef}
                    hidden
                    type="file"
                    accept={AVATAR_TYPES.join(',')}
                    aria-label={t.changeAvatar}
                    onChange={event => {
                      choose(event.target.files?.[0])
                      event.target.value = ''
                    }}
                  />
                  {user.avatar_url && (
                    <Button color="error" onClick={() => void clear()} disabled={remove.isPending}>
                      {t.removeAvatar}
                    </Button>
                  )}
                </>
              )}
            </Stack>
            <Typography variant="body2" color="text.secondary">
              {t.avatarRules}
            </Typography>
          </Stack>
        </Stack>
      </CardContent>
    </Card>
  )
}
