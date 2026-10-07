import { Box, Card, CardContent, Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { SignupWizard } from '@/features/signup/SignupWizard'
import { RouterLink } from '@/components/navigation/RouterLink'
import { es } from '@/i18n/es'
import { redirectIfAuthenticated } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.signup.title }

export default async function SignupPage() {
  await redirectIfAuthenticated()

  return (
    <Box sx={{ minHeight: '100vh', display: 'grid', placeItems: 'center', p: 2, bgcolor: 'background.default' }}>
      <Card sx={{ width: '100%', maxWidth: 720 }}>
        <CardContent sx={{ p: { xs: 2, sm: 4 } }}>
          <Stack spacing={3}>
            <Stack spacing={0.5}>
              <Typography variant="overline" color="primary" fontWeight={700}>
                {es.app.name}
              </Typography>
              <Typography variant="h1">{es.signup.title}</Typography>
              <Typography color="text.secondary">{es.signup.subtitle}</Typography>
            </Stack>
            <SignupWizard />
            <RouterLink href="/login" variant="body2" textAlign="center">
              {es.signup.haveAccount}
            </RouterLink>
          </Stack>
        </CardContent>
      </Card>
    </Box>
  )
}
