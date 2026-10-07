import { Box, Container, Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { privacySections } from '@/content/legal'
import { RouterLink } from '@/components/navigation/RouterLink'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.legal.privacyTitle }

export default function PrivacyPage() {
  return (
    <Box sx={{ minHeight: '100vh', py: 6, bgcolor: 'background.default' }}>
      <Container maxWidth="md">
        <Stack spacing={3}>
          <RouterLink href="/registro" variant="body2">
            {es.legal.back}
          </RouterLink>
          <Typography variant="h1">{es.legal.privacyTitle}</Typography>
          {privacySections.map(section => (
            <Stack key={section.heading} spacing={1}>
              <Typography variant="h2">{section.heading}</Typography>
              <Typography color="text.secondary">{section.body}</Typography>
            </Stack>
          ))}
        </Stack>
      </Container>
    </Box>
  )
}
