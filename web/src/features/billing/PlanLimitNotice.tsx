'use client'

import { Alert, Button } from '@mui/material'
import Link from 'next/link'

import { es } from '@/i18n/es'
import { usePermissions } from '@/lib/auth/usePermissions'

/** Aviso de límite del plan. Solo quien gestiona la suscripción recibe el enlace a «Mi suscripción». */
export function PlanLimitNotice({ message }: { message: string }) {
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
      {owner ? message : `${message} ${es.plan.askOwner}`}
    </Alert>
  )
}
