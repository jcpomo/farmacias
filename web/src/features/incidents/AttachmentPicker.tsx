'use client'

import AttachFileOutlined from '@mui/icons-material/AttachFileOutlined'
import CloseOutlined from '@mui/icons-material/CloseOutlined'
import InsertDriveFileOutlined from '@mui/icons-material/InsertDriveFileOutlined'
import { Box, Button, FormHelperText, IconButton, Stack, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'
import { useId, useRef } from 'react'

import { ACCEPT_ATTRIBUTE, checkFile } from '@/features/files/rules'
import { es } from '@/i18n/es'
import { formatBytes } from '@/lib/format'

import { MAX_ATTACHMENTS } from './labels'

const t = es.incidents.attachments

type Props = {
  files: File[]
  onChange: (files: File[]) => void
  /** Huecos que quedan (10 en un alta o un comentario; 10 menos los que ya tiene al añadir a una incidencia). */
  max?: number
  error?: string
  disabled?: boolean
}

/**
 * Archivos elegidos para enviar en la misma petición (alta, comentario o «Añadir adjuntos»). Se comprueban el tipo y
 * el tamaño por la extensión antes de enviar (la API lo vuelve a comprobar por el contenido) y no se pasa del máximo.
 */
export function AttachmentPicker({ files, onChange, max = MAX_ATTACHMENTS, error, disabled = false }: Props) {
  const { enqueueSnackbar } = useSnackbar()
  // El selector se abre desde un botón normal (no un `label`) para que Enter y Espacio funcionen con el teclado.
  const inputRef = useRef<HTMLInputElement>(null)
  const helpId = useId()

  const add = (selected: File[]) => {
    const accepted: File[] = []

    for (const file of selected) {
      const problem = checkFile(file)

      if (problem) {
        enqueueSnackbar(problem === 'type' ? es.files.invalidType(file.name) : es.files.tooLarge(file.name), {
          variant: 'error',
        })
        continue
      }

      accepted.push(file)
    }

    const room = Math.max(max - files.length, 0)

    if (accepted.length > room) enqueueSnackbar(room === 0 ? t.tooMany(max) : t.room(room), { variant: 'warning' })
    if (room > 0 && accepted.length > 0) onChange([...files, ...accepted.slice(0, room)])
  }

  return (
    <Stack spacing={1}>
      <Box>
        <Button
          variant="outlined"
          startIcon={<AttachFileOutlined />}
          disabled={disabled || files.length >= max}
          aria-invalid={error !== undefined}
          aria-describedby={helpId}
          onClick={() => inputRef.current?.click()}
        >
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
            add(selected)
          }}
        />
      </Box>
      {files.length > 0 && (
        <Stack component="ul" spacing={0.5} sx={{ listStyle: 'none', p: 0, m: 0 }}>
          {files.map((file, index) => (
            <Stack component="li" key={`${file.name}-${index}`} direction="row" spacing={1} alignItems="center">
              <InsertDriveFileOutlined fontSize="small" color="action" />
              <Typography variant="body2" sx={{ wordBreak: 'break-all' }}>
                {`${file.name} · ${formatBytes(file.size)}`}
              </Typography>
              <IconButton
                size="small"
                aria-label={t.remove(file.name)}
                disabled={disabled}
                onClick={() => onChange(files.filter((_, other) => other !== index))}
              >
                <CloseOutlined fontSize="small" />
              </IconButton>
            </Stack>
          ))}
        </Stack>
      )}
      <FormHelperText id={helpId} error={error !== undefined} sx={{ mx: 0 }}>
        {error ?? t.rules(max)}
      </FormHelperText>
    </Stack>
  )
}
