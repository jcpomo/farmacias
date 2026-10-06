import { Box, Card, CardContent, Stack, Typography } from '@mui/material'
import type { ReactNode } from 'react'

import { es } from '@/i18n/es'

export function AuthCard({ title, subtitle, children }: { title: string; subtitle?: string; children: ReactNode }) {
  return (
    <Box sx={{ minHeight: '100vh', display: 'grid', placeItems: 'center', p: 2, bgcolor: 'background.default' }}>
      <Card sx={{ width: '100%', maxWidth: 420 }}>
        <CardContent sx={{ p: 4 }}>
          <Stack spacing={3}>
            <Stack spacing={0.5}>
              <Typography variant="overline" color="primary" fontWeight={700}>
                {es.app.name}
              </Typography>
              <Typography variant="h1">{title}</Typography>
              {subtitle && <Typography color="text.secondary">{subtitle}</Typography>}
            </Stack>
            {children}
          </Stack>
        </CardContent>
      </Card>
    </Box>
  )
}
