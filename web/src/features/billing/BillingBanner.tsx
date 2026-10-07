'use client'

import { Alert, Button } from '@mui/material'
import Link from 'next/link'
import { useSession } from 'next-auth/react'

import { es } from '@/i18n/es'
import { usePermissions } from '@/lib/auth/usePermissions'

import { billingBanner } from './banner'

export function BillingBanner() {
  const { data } = useSession()
  const { can } = usePermissions()
  const banner = billingBanner(data?.account?.billing ?? null, new Date())

  if (!banner) return null

  return (
    <Alert
      severity={banner.severity}
      square
      sx={{ borderRadius: 0 }}
      action={
        can('billing.manage') ? (
          <Button component={Link} href="/suscripcion" color="inherit" size="small">
            {banner.action === 'activate' ? es.banner.activate : es.banner.updatePayment}
          </Button>
        ) : undefined
      }
    >
      {banner.message}
    </Alert>
  )
}
