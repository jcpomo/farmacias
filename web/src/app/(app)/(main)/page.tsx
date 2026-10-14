import { Stack, Typography } from '@mui/material'

import { DashboardView } from '@/features/dashboard/DashboardView'
import { pharmacyFromQuery } from '@/features/dashboard/links'
import { es } from '@/i18n/es'
import { hasAny } from '@/lib/auth/permissions'
import { requireTenantSession } from '@/lib/auth/session'

/**
 * Portada (spec 6C §5.1). Sin `dashboard.view` no es un 404: se ve el saludo y el aviso. `?farmacia=` solo vale si es
 * una farmacia de la sesión (las visibles) y hay más de una; si no, se ignora y el panel es de todas.
 */
export default async function HomePage({ searchParams }: { searchParams: Promise<{ farmacia?: string | string[] }> }) {
  const { account } = await requireTenantSession()
  const greeting = es.home.greeting(account.user.name)

  if (!hasAny(account.permissions, 'dashboard.view')) {
    return (
      <Stack spacing={3}>
        <Typography variant="h1">{greeting}</Typography>
        <Typography color="text.secondary">{es.home.noAccess}</Typography>
      </Stack>
    )
  }

  const pharmacyId = pharmacyFromQuery((await searchParams).farmacia, account.pharmacies)

  return <DashboardView greeting={greeting} pharmacies={account.pharmacies} pharmacyId={pharmacyId} />
}
