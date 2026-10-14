'use client'

import ContentCopyOutlined from '@mui/icons-material/ContentCopyOutlined'
import DownloadOutlined from '@mui/icons-material/DownloadOutlined'
import { Alert, Box, Button, Stack, Typography } from '@mui/material'
import { useSnackbar } from 'notistack'

import { saveBlob } from '@/features/files/download'
import { es } from '@/i18n/es'
import { copyText } from '@/lib/clipboard'

const t = es.twoFactor

export function recoveryCodesText(codes: readonly string[]): string {
  return `${t.codesFileHeader}\n\n${codes.join('\n')}\n`
}

/** Los 10 códigos de recuperación, que la API solo enseña una vez: copiar o descargar en el momento. */
export function RecoveryCodes({ codes }: { codes: readonly string[] }) {
  const { enqueueSnackbar } = useSnackbar()

  const copy = async () => {
    if (await copyText(codes.join('\n'))) enqueueSnackbar(t.codesCopied, { variant: 'success' })
    else enqueueSnackbar(t.copyFailed, { variant: 'warning' })
  }

  const download = () =>
    saveBlob(new Blob([recoveryCodesText(codes)], { type: 'text/plain;charset=utf-8' }), t.codesFileName)

  return (
    <Stack spacing={2}>
      <Typography>{t.codesIntro}</Typography>
      <Alert severity="warning">{t.codesOnce}</Alert>
      <Box
        component="ol"
        aria-label={t.codesListLabel}
        sx={{
          m: 0,
          p: 2,
          listStyle: 'none',
          display: 'grid',
          gridTemplateColumns: 'repeat(2, 1fr)',
          gap: 1,
          bgcolor: 'action.hover',
          borderRadius: 1,
          fontFamily: 'monospace',
          fontSize: '1rem',
        }}
      >
        {codes.map(code => (
          <li key={code}>{code}</li>
        ))}
      </Box>
      <Stack direction="row" spacing={1}>
        <Button variant="outlined" startIcon={<ContentCopyOutlined />} onClick={() => void copy()}>
          {t.copyCodes}
        </Button>
        <Button variant="outlined" startIcon={<DownloadOutlined />} onClick={download}>
          {t.downloadCodes}
        </Button>
      </Stack>
    </Stack>
  )
}
