import { Box, Card, CardContent, Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { PublicCenterInvitation } from '@/features/centerInvitations/PublicCenterInvitation'
import { es } from '@/i18n/es'

export const metadata: Metadata = {
  title: es.centerInvitations.public.title,
  robots: { index: false, follow: false },
  // El token va en la URL: que no viaje en el Referer a otros sitios.
  referrer: 'no-referrer',
}

/** Sin sesión: no redirige aunque haya un usuario conectado en el navegador (puede probar el enlace). */
export default async function CenterInvitationPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params

  return (
    <Box sx={{ minHeight: '100vh', display: 'grid', placeItems: 'center', p: 2, bgcolor: 'background.default' }}>
      <Card sx={{ width: '100%', maxWidth: 960 }}>
        <CardContent sx={{ p: { xs: 2, sm: 4 } }}>
          <Stack spacing={3}>
            <Typography variant="overline" color="primary" fontWeight={700}>
              {es.app.name}
            </Typography>
            <PublicCenterInvitation token={token} />
          </Stack>
        </CardContent>
      </Card>
    </Box>
  )
}
