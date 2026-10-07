'use client'

import { Box, Button, Stack, Typography } from '@mui/material'
import Link from 'next/link'

import { es } from '@/i18n/es'
import { formatDate } from '@/lib/format'

export function BlockedScreen({ isOwner, purgeAt }: { isOwner: boolean; purgeAt: string | null }) {
  const body = isOwner
    ? purgeAt
      ? es.blocked.ownerBody(formatDate(purgeAt))
      : es.blocked.ownerBodyNoDate
    : es.blocked.memberBody

  return (
    <Box sx={{ minHeight: '60vh', display: 'grid', placeItems: 'center', p: 3 }}>
      <Stack spacing={2} alignItems="center" textAlign="center" maxWidth={480}>
        <Typography variant="h1">{es.blocked.title}</Typography>
        <Typography color="text.secondary">{body}</Typography>
        {isOwner && (
          <Button component={Link} href="/suscripcion" variant="contained">
            {es.subscription.activate}
          </Button>
        )}
      </Stack>
    </Box>
  )
}
