'use client'

import { Box, Button, Stack, Typography } from '@mui/material'
import Link from 'next/link'

import { es } from '@/i18n/es'

export function ErrorScreen({ title, body, onRetry }: { title: string; body: string; onRetry?: () => void }) {
  return (
    <Box component="main" sx={{ minHeight: '100vh', display: 'grid', placeItems: 'center', p: 3 }}>
      <Stack spacing={2} alignItems="center" textAlign="center" maxWidth={480}>
        <Typography variant="h1">{title}</Typography>
        <Typography color="text.secondary">{body}</Typography>
        <Stack direction="row" spacing={2}>
          {onRetry && (
            <Button variant="contained" onClick={onRetry}>
              {es.common.retry}
            </Button>
          )}
          <Button component={Link} href="/" variant={onRetry ? 'outlined' : 'contained'}>
            {es.common.backHome}
          </Button>
        </Stack>
      </Stack>
    </Box>
  )
}
