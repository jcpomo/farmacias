import { Box, Container, Link as MuiLink, Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'
import Link from 'next/link'

import { privacySections } from '@/content/legal'
import { es } from '@/i18n/es'

export const metadata: Metadata = { title: es.legal.privacyTitle }

export default function PrivacyPage() {
  return (
    <Box sx={{ minHeight: '100vh', py: 6, bgcolor: 'background.default' }}>
      <Container maxWidth="md">
        <Stack spacing={3}>
          <MuiLink component={Link} href="/registro" variant="body2">
            {es.legal.back}
          </MuiLink>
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
