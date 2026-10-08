'use client'

import {
  Button,
  Card,
  CardContent,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Link as MuiLink,
  Stack,
  TextField,
  Typography,
} from '@mui/material'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { usePricing } from '@/features/billing/api'
import { PlanSelector } from '@/features/billing/PlanSelector'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { PlanQuantities, Tenant } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { useTenantBillingAction } from './api'
import { availableBillingActions, type BillingAction } from './billingActions'
import { PurgeDialog } from './PurgeDialog'
import { BILLING_STATUS_COLOR } from './status'

const b = es.platform.billing

function DaysDialog({
  title,
  loading,
  onClose,
  onConfirm,
}: {
  title: string
  loading: boolean
  onClose: () => void
  onConfirm: (days: number) => void
}) {
  const [days, setDays] = useState('15')
  const value = Number(days)
  const valid = Number.isInteger(value) && value >= 1 && value <= 90

  return (
    <Dialog open onClose={loading ? undefined : onClose} maxWidth="xs" fullWidth>
      <DialogTitle>{title}</DialogTitle>
      <DialogContent>
        <TextField
          id="billing-days"
          label={b.days}
          type="number"
          value={days}
          onChange={e => setDays(e.target.value)}
          slotProps={{ htmlInput: { min: 1, max: 90 } }}
          sx={{ mt: 1 }}
        />
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button variant="contained" disabled={loading || !valid} onClick={() => onConfirm(value)}>
          {es.common.confirm}
        </Button>
      </DialogActions>
    </Dialog>
  )
}

function PlanDialog({
  title,
  initial,
  loading,
  onClose,
  onConfirm,
}: {
  title: string
  initial: PlanQuantities
  loading: boolean
  onClose: () => void
  onConfirm: (plan: PlanQuantities) => void
}) {
  const [plan, setPlan] = useState(initial)
  const pricing = usePricing()

  return (
    <Dialog open onClose={loading ? undefined : onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{title}</DialogTitle>
      <DialogContent>
        <PlanSelector
          value={plan}
          onChange={setPlan}
          pricing={pricing.data}
          pricingError={pricing.error ? toApiError(pricing.error).message : undefined}
        />
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button variant="contained" disabled={loading} onClick={() => onConfirm(plan)}>
          {es.common.confirm}
        </Button>
      </DialogActions>
    </Dialog>
  )
}

/** `onPurged` avisa a la ficha para que deje de pedir el cliente antes de navegar al listado. */
export function TenantBillingCard({ tenant, onPurged }: { tenant: Tenant; onPurged?: () => void }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const mutation = useTenantBillingAction(tenant.id)
  const [open, setOpen] = useState<BillingAction | null>(null)

  const run = async (action: BillingAction, body?: object) => {
    try {
      await mutation.mutateAsync({ action, body })
      setOpen(null)
      if (action === 'purge') {
        onPurged?.()
        router.push('/platform/tenants')
        enqueueSnackbar(b.purged, { variant: 'success' })
      } else {
        enqueueSnackbar(b.done, { variant: 'success' })
      }
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
      setOpen(null)
    }
  }

  const close = () => setOpen(null)
  const loading = mutation.isPending

  return (
    <Card>
      <CardContent>
        <Stack spacing={2}>
          <Stack direction="row" spacing={2} alignItems="center">
            <Typography variant="h3">{b.title}</Typography>
            <StatusChip
              label={es.billing.status[tenant.billing_status]}
              color={BILLING_STATUS_COLOR[tenant.billing_status]}
            />
          </Stack>
          <Stack spacing={0.5}>
            {tenant.trial_ends_at && (
              <Typography>
                {b.trialEnds}: {formatDate(tenant.trial_ends_at)}
              </Typography>
            )}
            {tenant.purge_scheduled_at && (
              <Typography>
                {b.purgeAt}: {formatDate(tenant.purge_scheduled_at)}
              </Typography>
            )}
            <Typography>
              {b.limits}: {es.billing.resources.pharmacies} {tenant.limits.pharmacies} · {es.billing.resources.centers}{' '}
              {tenant.limits.centers} · {es.billing.resources.users} {tenant.limits.users}
            </Typography>
            {tenant.stripe_customer_url && (
              <MuiLink href={tenant.stripe_customer_url} target="_blank" rel="noopener noreferrer">
                {b.openInStripe}
              </MuiLink>
            )}
          </Stack>
          <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
            {availableBillingActions(tenant).map(action => (
              <Button
                key={action}
                variant="outlined"
                color={action === 'purge' ? 'error' : 'primary'}
                onClick={() => setOpen(action)}
              >
                {b.actions[action]}
              </Button>
            ))}
          </Stack>
        </Stack>
      </CardContent>
      {(open === 'extendTrial' || open === 'postponePurge') && (
        <DaysDialog
          title={b.actions[open]}
          loading={loading}
          onClose={close}
          onConfirm={days => void run(open, { days })}
        />
      )}
      {(open === 'makeComplimentary' || open === 'editLimits') && (
        <PlanDialog
          title={b.actions[open]}
          initial={tenant.limits}
          loading={loading}
          onClose={close}
          onConfirm={plan => void run(open, plan)}
        />
      )}
      <ConfirmDialog
        open={open === 'restartTrial'}
        title={b.actions.restartTrial}
        message={b.restartTrialConfirm}
        confirmLabel={b.actions.restartTrial}
        loading={loading}
        onConfirm={() => void run('restartTrial')}
        onClose={close}
      />
      {open === 'purge' && (
        <PurgeDialog
          open
          tenantName={tenant.name}
          loading={loading}
          onClose={close}
          onConfirm={name => void run('purge', { confirm_name: name })}
        />
      )}
    </Card>
  )
}
