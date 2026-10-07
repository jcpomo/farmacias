import type { PlanQuantities, Pricing } from '@/lib/api/types'

export const PLAN_RESOURCES = ['pharmacies', 'centers', 'users'] as const satisfies readonly (keyof PlanQuantities)[]

export type QuoteLine = { resource: keyof PlanQuantities; quantity: number; unitAmount: number; amount: number }

/** Copia exacta de App\Support\Billing\PlanCalculator (API). Informativo: cobra Stripe. */
export function quote(plan: PlanQuantities, pricing: Pricing) {
  const lines: QuoteLine[] = PLAN_RESOURCES.map(resource => ({
    resource,
    quantity: plan[resource],
    unitAmount: pricing.unit_amounts[resource],
    amount: plan[resource] * pricing.unit_amounts[resource],
  }))
  const subtotal = lines.reduce((sum, line) => sum + line.amount, 0)
  const tax = Math.floor((subtotal * pricing.tax_percent + 50) / 100)

  return { lines, subtotal, tax, total: subtotal + tax }
}
