import type { Metadata } from 'next'

import { ProfileView } from '@/features/profile/ProfileView'
import { es } from '@/i18n/es'
import { requireTenantSession } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.profile.title }

export default async function ProfilePage() {
  await requireTenantSession()

  return <ProfileView />
}
