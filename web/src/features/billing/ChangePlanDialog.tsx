'use client'

import { Button, Dialog, DialogActions, DialogContent, DialogTitle } from '@mui/material'
import { useState } from 'react'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { PlanQuantities } from '@/lib/api/types'

import { usePricing } from './api'
import { PlanSelector } from './PlanSelector'

type Props = {
  open: boolean
  mode: 'checkout' | 'change'
  initial: PlanQuantities
  minimums: PlanQuantities
  onClose: () => void
  onConfirm: (plan: PlanQuantities) => Promise<void>
  loading: boolean
}

export function ChangePlanDialog({ open, mode, initial, minimums, onClose, onConfirm, loading }: Props) {
  const [plan, setPlan] = useState(initial)
  const pricing = usePricing()

  return (
    <Dialog open={open} onClose={loading ? undefined : onClose} fullWidth maxWidth="sm" data-mode={mode}>
      <DialogTitle>{es.subscription.choosePlan}</DialogTitle>
      <DialogContent>
        <PlanSelector
          value={plan}
          onChange={setPlan}
          pricing={pricing.data}
          pricingError={pricing.error ? toApiError(pricing.error).message : undefined}
          minimums={minimums}
        />
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={loading}>
          {es.common.cancel}
        </Button>
        <Button variant="contained" onClick={() => void onConfirm(plan)} disabled={loading}>
          {es.subscription.confirmPlan}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
