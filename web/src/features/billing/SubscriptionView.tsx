'use client'

import { Alert, Button, Card, CardContent, CircularProgress, LinearProgress, Stack, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useEffect, useRef, useState } from 'react'

import { StatusChip, type ChipColor } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { BillingStatus, PlanQuantities } from '@/lib/api/types'
import { formatDate, formatMoney } from '@/lib/format'

import { useBillingSummary, useChangePlan, useCheckout, usePortal } from './api'
import { ChangePlanDialog } from './ChangePlanDialog'
import { CONFIRMATION_TIMEOUT_MS, confirmationState } from './checkoutPolling'
import { PLAN_RESOURCES } from './calculator'

const STATUS_COLOR: Record<BillingStatus, ChipColor> = {
  trialing: 'info',
  active: 'success',
  past_due: 'warning',
  expired: 'error',
  complimentary: 'default',
}

export function NotOwnerNotice() {
  return <Alert severity="info">{es.subscription.ownerOnly}</Alert>
}

export function SubscriptionView({ checkoutResult }: { checkoutResult: 'success' | 'cancel' | null }) {
  const t = es.subscription
  const { update } = useSession()
  const { enqueueSnackbar } = useSnackbar()
  const [startedAt] = useState(() => Date.now())
  const [now, setNow] = useState(startedAt)
  const timedOut = now - startedAt >= CONFIRMATION_TIMEOUT_MS
  const summary = useBillingSummary({ pollWhilePending: checkoutResult === 'success' && !timedOut })
  const checkout = useCheckout()
  const changePlan = useChangePlan()
  const portal = usePortal()
  const [dialog, setDialog] = useState<'checkout' | 'change' | null>(null)
  const refreshed = useRef(false)

  const status = summary.data?.status
  const confirmation =
    checkoutResult === 'success' && status !== undefined ? confirmationState(status, startedAt, now) : null

  useEffect(() => {
    if (checkoutResult !== 'success' || confirmation === 'confirmed' || timedOut) return

    const timer = setInterval(() => setNow(Date.now()), 1000)

    return () => clearInterval(timer)
  }, [checkoutResult, confirmation, timedOut])

  useEffect(() => {
    if (confirmation === 'confirmed' && !refreshed.current) {
      refreshed.current = true
      void update()
    }
  }, [confirmation, update])

  if (summary.isPending) return <CircularProgress aria-label={es.common.loading} />

  if (summary.isError || !summary.data) {
    return (
      <Alert severity="error" action={<Button onClick={() => void summary.refetch()}>{es.common.retry}</Button>}>
        {summary.error ? toApiError(summary.error).message : es.errors.generic}
      </Alert>
    )
  }

  const data = summary.data
  const complimentary = data.status === 'complimentary'
  const canPortal = !complimentary && (data.has_subscription || data.card !== null)
  const needsPaymentUpdate = !complimentary && !data.can_checkout && !data.can_change_plan

  const fail = (error: unknown) => enqueueSnackbar(toApiError(error).message, { variant: 'error' })

  const startCheckout = async (plan: PlanQuantities) => {
    try {
      const url = await checkout.mutateAsync(plan)
      window.location.assign(url)
    } catch (error) {
      fail(error)
    }
  }

  const submitChange = async (plan: PlanQuantities) => {
    try {
      await changePlan.mutateAsync(plan)
      setDialog(null)
      enqueueSnackbar(t.planChanged, { variant: 'success' })
      void update()
    } catch (error) {
      fail(error)
    }
  }

  const openPortal = async () => {
    try {
      window.location.assign(await portal.mutateAsync())
    } catch (error) {
      fail(error)
    }
  }

  return (
    <Stack spacing={3}>
      {confirmation === 'confirmed' && <Alert severity="success">{t.confirmed}</Alert>}
      {confirmation === 'waiting' && <Alert severity="info">{t.confirming}</Alert>}
      {confirmation === 'slow' && <Alert severity="warning">{t.confirmingSlow}</Alert>}
      {checkoutResult === 'cancel' && <Alert severity="info">{t.cancelled}</Alert>}

      <Card>
        <CardContent>
          <Stack spacing={1}>
            <Typography variant="h6">{t.status}</Typography>
            <div>
              <StatusChip label={es.billing.status[data.status]} color={STATUS_COLOR[data.status]} />
            </div>
            {data.status === 'trialing' && data.trial_ends_at && (
              <Typography>{t.trialEnds(formatDate(data.trial_ends_at))}</Typography>
            )}
            {data.status === 'expired' && data.purge_scheduled_at && (
              <Typography>{t.purgeOn(formatDate(data.purge_scheduled_at))}</Typography>
            )}
            {data.card && <Typography>{t.card(data.card.brand, data.card.last4)}</Typography>}
            {data.upcoming_invoice && (
              <Typography>
                {t.nextInvoice(
                  formatMoney(data.upcoming_invoice.amount, data.upcoming_invoice.currency),
                  formatDate(data.upcoming_invoice.date)
                )}
              </Typography>
            )}
          </Stack>
        </CardContent>
      </Card>

      <Card>
        <CardContent>
          <Stack spacing={2}>
            <Typography variant="h6">{t.usage}</Typography>
            {PLAN_RESOURCES.map(resource => {
              const used = data.usage[resource]
              const limit = data.limits[resource]

              return (
                <Stack key={resource} spacing={0.5}>
                  <Stack direction="row" justifyContent="space-between">
                    <Typography>{es.billing.resources[resource]}</Typography>
                    <Typography>{`${used} / ${limit}`}</Typography>
                  </Stack>
                  <LinearProgress
                    variant="determinate"
                    value={limit > 0 ? Math.min(100, (used / limit) * 100) : 0}
                    aria-label={es.billing.resources[resource]}
                  />
                </Stack>
              )
            })}
          </Stack>
        </CardContent>
      </Card>

      {complimentary && <Alert severity="info">{t.complimentary}</Alert>}
      {needsPaymentUpdate && <Alert severity="warning">{t.updatePaymentMethod}</Alert>}

      <Stack direction="row" spacing={2} useFlexGap sx={{ flexWrap: 'wrap' }}>
        {data.can_checkout && (
          <Button variant="contained" onClick={() => setDialog('checkout')}>
            {t.activate}
          </Button>
        )}
        {data.can_change_plan && (
          <Button variant="contained" onClick={() => setDialog('change')}>
            {t.changePlan}
          </Button>
        )}
        {canPortal && (
          <Button variant="outlined" onClick={() => void openPortal()} disabled={portal.isPending}>
            {t.manageBilling}
          </Button>
        )}
      </Stack>

      {dialog && (
        <ChangePlanDialog
          open
          mode={dialog}
          initial={data.limits}
          minimums={data.usage}
          onClose={() => setDialog(null)}
          onConfirm={dialog === 'checkout' ? startCheckout : submitChange}
          loading={dialog === 'checkout' ? checkout.isPending : changePlan.isPending}
        />
      )}
    </Stack>
  )
}
