import { z } from 'zod'

import { es } from '@/i18n/es'

export const EDITABLE_DEMO_STATUSES = ['new', 'contacted', 'discarded'] as const

export const demoRequestUpdateSchema = z.object({
  status: z.enum(EDITABLE_DEMO_STATUSES),
  internal_notes: z.string().max(5000, es.validation.max(5000)),
})
export type DemoRequestUpdateInput = z.infer<typeof demoRequestUpdateSchema>
