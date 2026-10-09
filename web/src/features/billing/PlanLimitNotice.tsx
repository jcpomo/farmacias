'use client'

import { Alert, Button } from '@mui/material'
import Link from 'next/link'

import { es } from '@/i18n/es'
import { usePermissions } from '@/lib/auth/usePermissions'

export type PlanLimitResource = 'pharmacies' | 'centers' | 'users'

const REACHED: Record<PlanLimitResource, string> = {
  pharmacies: es.plan.pharmaciesReached,
  centers: es.plan.centersReached,
  users: es.plan.usersReached,
}

/**
 * Aviso de límite del plan con el texto propio de la web (nunca el mensaje de la API, que manda a «Mi suscripción»).
 * Solo quien gestiona la suscripción recibe el enlace; al resto se le pide que avise al titular.
 */
export function PlanLimitNotice({ resource }: { resource: PlanLimitResource }) {
  const { can } = usePermissions()
  const owner = can('billing.manage')

  return (
    <Alert
      severity="warning"
      action={
        owner ? (
          <Button component={Link} href="/suscripcion" color="inherit" size="small">
            {es.plan.goToSubscription}
          </Button>
        ) : undefined
      }
    >
      {owner ? REACHED[resource] : `${REACHED[resource]} ${es.plan.askOwner}`}
    </Alert>
  )
}
