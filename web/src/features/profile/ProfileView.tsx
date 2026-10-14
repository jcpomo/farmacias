'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { NotificationPreferencesCard } from '@/features/notifications/NotificationPreferencesCard'
import { TwoFactorCard } from '@/features/twoFactor/TwoFactorCard'

import { useProfile } from './api'
import { AvatarCard } from './AvatarCard'
import { PasswordChangeForm } from './PasswordChangeForm'
import { ProfileForm } from './ProfileForm'

export function ProfileView() {
  const profile = useProfile()

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.profile.title}</Typography>
      {profile.isError ? (
        <LoadError error={profile.error} onRetry={profile.refetch} />
      ) : profile.isPending ? (
        <CircularProgress />
      ) : (
        <>
          <AvatarCard user={profile.data} />
          <ProfileForm key={profile.data.id} user={profile.data} />
          <PasswordChangeForm />
          <TwoFactorCard />
          <NotificationPreferencesCard />
        </>
      )}
    </Stack>
  )
}
