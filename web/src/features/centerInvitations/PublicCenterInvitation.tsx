'use client'

import { Alert, AlertTitle, Box, CircularProgress, Stack, Typography } from '@mui/material'
import { useState } from 'react'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError, type ApiError } from '@/lib/api/errors'
import { formatDate } from '@/lib/format'

import { isInvitationToken, usePublicCenterInvitation } from './publicApi'
import { PublicCenterWizard } from './PublicCenterWizard'

const t = es.centerInvitations.public

type Problem = 'notFound' | 'expired'

function problemOf(error: ApiError | null): Problem | null {
  if (error?.status === 404) return 'notFound'
  if (error?.status === 410) return 'expired'

  return null
}

function InvitationProblem({ kind }: { kind: Problem }) {
  return (
    <Alert severity={kind === 'expired' ? 'warning' : 'error'}>
      <AlertTitle>{kind === 'expired' ? t.expiredTitle : t.notFoundTitle}</AlertTitle>
      {kind === 'expired' ? t.expiredBody : t.notFoundBody}
    </Alert>
  )
}

export function PublicCenterInvitation({ token }: { token: string }) {
  const query = usePublicCenterInvitation(token)
  const [done, setDone] = useState<string | null>(null)
  const [gone, setGone] = useState<ApiError | null>(null)

  if (done !== null) {
    return (
      <Alert severity="success">
        <AlertTitle>{t.doneTitle}</AlertTitle>
        {t.doneBody(done)}
      </Alert>
    )
  }

  const problem = isInvitationToken(token)
    ? problemOf(gone ?? (query.error ? toApiError(query.error) : null))
    : 'notFound'

  if (problem) return <InvitationProblem kind={problem} />
  if (query.error) return <LoadError error={query.error} onRetry={query.refetch} />
  if (!query.data) {
    return (
      <Box display="flex" justifyContent="center" py={6}>
        <CircularProgress aria-label={es.common.loading} />
      </Box>
    )
  }

  const invitation = query.data

  return (
    <Stack spacing={3}>
      <Stack spacing={1}>
        <Typography variant="h1">{t.title}</Typography>
        <Typography>{t.intro(invitation.tenant_name)}</Typography>
        <Typography variant="subtitle2">{t.pharmacies}</Typography>
        <Box component="ul" sx={{ m: 0, pl: 3 }}>
          {invitation.pharmacies.map(pharmacy => (
            <li key={`${pharmacy.name}-${pharmacy.city ?? ''}`}>
              {pharmacy.city ? `${pharmacy.name} (${pharmacy.city})` : pharmacy.name}
            </li>
          ))}
        </Box>
        <Typography variant="body2" color="text.secondary">
          {t.expiresAt(formatDate(invitation.expires_at))}
        </Typography>
      </Stack>
      <PublicCenterWizard token={token} invitation={invitation} onDone={setDone} onGone={setGone} />
    </Stack>
  )
}
