'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import RemoveOutlined from '@mui/icons-material/RemoveOutlined'
import { Alert, Divider, IconButton, Stack, TextField, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { PlanQuantities, Pricing } from '@/lib/api/types'
import { formatMoney } from '@/lib/format'

import { PLAN_RESOURCES, quote } from './calculator'

const FALLBACK_LIMITS = { pharmacies: { min: 1, max: 50 }, centers: { min: 0, max: 200 }, users: { min: 1, max: 500 } }

type Props = {
  value: PlanQuantities
  onChange: (plan: PlanQuantities) => void
  pricing?: Pricing
  pricingError?: string
  minimums?: Partial<PlanQuantities>
}

export function PlanSelector({ value, onChange, pricing, pricingError, minimums = {} }: Props) {
  const limits = pricing?.limits ?? FALLBACK_LIMITS
  const result = pricing ? quote(value, pricing) : null

  const bounds = (resource: keyof PlanQuantities) => ({
    min: Math.max(limits[resource].min, minimums[resource] ?? 0),
    max: limits[resource].max,
  })

  const set = (resource: keyof PlanQuantities, next: number) => {
    const { min, max } = bounds(resource)
    if (Number.isNaN(next)) return
    onChange({ ...value, [resource]: Math.min(max, Math.max(min, Math.trunc(next))) })
  }

  return (
    <Stack spacing={2}>
      {pricingError && <Alert severity="warning">{pricingError}</Alert>}
      {PLAN_RESOURCES.map(resource => {
        const label = es.billing.resources[resource]
        const { min, max } = bounds(resource)

        return (
          <Stack key={resource} direction="row" spacing={1} alignItems="center">
            <Stack sx={{ flexGrow: 1 }}>
              <Typography fontWeight={600}>{label}</Typography>
              <Typography variant="body2" color="text.secondary">
                {es.billing.resourceHelp[resource]}
                {pricing
                  ? ` · ${es.billing.perUnit(formatMoney(pricing.unit_amounts[resource], pricing.currency))}`
                  : ''}
              </Typography>
            </Stack>
            <IconButton
              aria-label={es.billing.decrease(label)}
              onClick={() => set(resource, value[resource] - 1)}
              disabled={value[resource] <= min}
            >
              <RemoveOutlined />
            </IconButton>
            <TextField
              id={`plan-${resource}`}
              label={label}
              type="number"
              value={value[resource]}
              onChange={event => set(resource, Number(event.target.value))}
              slotProps={{ htmlInput: { min, max, inputMode: 'numeric' } }}
              sx={{ width: 96 }}
            />
            <IconButton
              aria-label={es.billing.increase(label)}
              onClick={() => set(resource, value[resource] + 1)}
              disabled={value[resource] >= max}
            >
              <AddOutlined />
            </IconButton>
          </Stack>
        )
      })}
      {result && pricing && (
        <Stack spacing={0.5}>
          <Divider />
          <Stack direction="row" justifyContent="space-between">
            <Typography color="text.secondary">{es.billing.subtotal}</Typography>
            <Typography>{formatMoney(result.subtotal, pricing.currency)}</Typography>
          </Stack>
          <Stack direction="row" justifyContent="space-between">
            <Typography color="text.secondary">{es.billing.tax(pricing.tax_percent)}</Typography>
            <Typography>{formatMoney(result.tax, pricing.currency)}</Typography>
          </Stack>
          <Stack direction="row" justifyContent="space-between">
            <Typography fontWeight={700}>{es.billing.totalPerMonth}</Typography>
            <Typography fontWeight={700} data-testid="plan-total">
              {formatMoney(result.total, pricing.currency)}
            </Typography>
          </Stack>
        </Stack>
      )}
    </Stack>
  )
}
