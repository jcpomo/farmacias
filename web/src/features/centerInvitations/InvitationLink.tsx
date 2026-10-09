'use client'

import ContentCopyOutlined from '@mui/icons-material/ContentCopyOutlined'
import {
  Alert,
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Stack,
  TextField,
  Typography,
} from '@mui/material'
import { useSnackbar } from 'notistack'
import type { FocusEvent } from 'react'

import { es } from '@/i18n/es'
import type { CenterInvitationWithUrl } from '@/lib/api/types'

const t = es.centerInvitations

/** URL de la invitación: solo se ve al crearla o reenviarla, así que se ofrece copiarla en el momento. */
export function InvitationLink({ url, email }: { url: string; email: string | null }) {
  const { enqueueSnackbar } = useSnackbar()

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(url)
      enqueueSnackbar(t.copied, { variant: 'success' })
    } catch {
      // Sin permiso, sin contexto seguro (http) o sin API de portapapeles: el campo deja copiarlo a mano.
      enqueueSnackbar(t.copyFailed, { variant: 'warning' })
    }
  }

  return (
    <Stack spacing={2}>
      <Alert severity="warning">{t.linkOnce}</Alert>
      {email && <Typography variant="body2">{t.linkEmailed(email)}</Typography>}
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }}>
        <TextField
          label={t.linkLabel}
          value={url}
          fullWidth
          slotProps={{
            htmlInput: {
              readOnly: true,
              onFocus: (event: FocusEvent<HTMLInputElement>) => event.currentTarget.select(),
            },
          }}
        />
        <Button variant="contained" startIcon={<ContentCopyOutlined />} onClick={() => void copy()}>
          {t.copy}
        </Button>
      </Stack>
    </Stack>
  )
}

export function InvitationLinkDialog({
  invitation,
  onClose,
}: {
  invitation: CenterInvitationWithUrl | null
  onClose: () => void
}) {
  return (
    <Dialog open={invitation !== null} onClose={onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{t.linkTitle}</DialogTitle>
      <DialogContent>{invitation && <InvitationLink url={invitation.url} email={invitation.email} />}</DialogContent>
      <DialogActions>
        <Button onClick={onClose}>{t.close}</Button>
      </DialogActions>
    </Dialog>
  )
}
