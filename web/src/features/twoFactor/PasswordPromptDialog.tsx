'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Dialog, DialogActions, DialogContent, DialogContentText, DialogTitle, TextField } from '@mui/material'
import { useForm } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import { toApiError, type ApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

const schema = z.object({ password: z.string().min(1, es.validation.required) })
type PasswordInput = z.infer<typeof schema>

type Props = {
  title: string
  message: string
  confirmLabel: string
  color?: 'primary' | 'error'
  /** Lanza el error de la API: un 422 en `password` se pinta en el campo y el diálogo sigue abierto. */
  onSubmit: (password: string) => Promise<void>
  /** Cualquier otro error: quien lo monta avisa y lo cierra. */
  onFailure: (error: ApiError) => void
  onClose: () => void
}

/** Pide la contraseña antes de regenerar los códigos o desactivar la verificación. Se monta al abrirse. */
export function PasswordPromptDialog({
  title,
  message,
  confirmLabel,
  color = 'primary',
  onSubmit,
  onFailure,
  onClose,
}: Props) {
  const { register, handleSubmit, setError, formState } = useForm<PasswordInput>({
    resolver: zodResolver(schema),
    defaultValues: { password: '' },
  })

  const submit = handleSubmit(async ({ password }) => {
    try {
      await onSubmit(password)
    } catch (error) {
      const apiError = toApiError(error)

      if (!applyFieldErrors(apiError, setError, ['password'])) onFailure(apiError)
    }
  })

  return (
    <Dialog open onClose={formState.isSubmitting ? undefined : onClose} maxWidth="xs" fullWidth>
      <form onSubmit={submit} noValidate>
        <DialogTitle>{title}</DialogTitle>
        <DialogContent>
          <DialogContentText mb={2}>{message}</DialogContentText>
          <TextField
            label={es.twoFactor.password}
            type="password"
            autoComplete="current-password"
            autoFocus
            fullWidth
            {...register('password')}
            error={!!formState.errors.password}
            helperText={formState.errors.password?.message}
          />
        </DialogContent>
        <DialogActions>
          <Button onClick={onClose} disabled={formState.isSubmitting}>
            {es.common.cancel}
          </Button>
          <Button type="submit" variant="contained" color={color} disabled={formState.isSubmitting}>
            {confirmLabel}
          </Button>
        </DialogActions>
      </form>
    </Dialog>
  )
}
