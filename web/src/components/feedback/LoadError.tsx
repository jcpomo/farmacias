'use client'

import { Alert, Button } from '@mui/material'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'

export function LoadError({ error, onRetry }: { error: unknown; onRetry: () => unknown }) {
  return (
    <Alert
      severity="error"
      action={
        <Button color="inherit" size="small" onClick={() => void onRetry()}>
          {es.common.retry}
        </Button>
      }
    >
      {toApiError(error).message}
    </Alert>
  )
}
