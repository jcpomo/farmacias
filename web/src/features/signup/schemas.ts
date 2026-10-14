import type { Path } from 'react-hook-form'
import { z } from 'zod'

import { es } from '@/i18n/es'
import { optionalString as optional, requiredEmail, requiredString as required } from '@/lib/forms/fields'

const mustAccept = z.boolean().refine(v => v, { message: es.validation.required })

export const signupSchema = z.object({
  plan: z.object({ pharmacies: z.number().int(), centers: z.number().int(), users: z.number().int() }),
  tenant: z.object({ name: required(), cif: optional(20) }),
  pharmacy: z.object({ name: required(), province: optional(100), phone: optional(30) }),
  owner: z.object({
    name: required(),
    last_name: optional(),
    email: requiredEmail,
  }),
  accept_terms: mustAccept,
  accept_privacy: mustAccept,
  /** Campo trampa (spec §6.1): oculto a las personas; si llega relleno, la API responde 201 sin crear nada. */
  website: z.string().optional(),
  /** Token de Cloudflare Turnstile (hito 7): lo rellena `CaptchaField`, no la persona. */
  captcha_token: z.string().min(1, es.captcha.required),
})
export type SignupInput = z.infer<typeof signupSchema>

export const STEP_FIELDS: readonly (readonly Path<SignupInput>[])[] = [
  ['plan.pharmacies', 'plan.centers', 'plan.users'],
  ['tenant.name', 'tenant.cif', 'pharmacy.name', 'pharmacy.province', 'pharmacy.phone'],
  ['owner.name', 'owner.last_name', 'owner.email', 'accept_terms', 'accept_privacy', 'captcha_token'],
]
export const SIGNUP_FIELDS = STEP_FIELDS.flat()

export const emptySignup: SignupInput = {
  plan: { pharmacies: 1, centers: 0, users: 1 },
  tenant: { name: '', cif: '' },
  pharmacy: { name: '', province: '', phone: '' },
  owner: { name: '', last_name: '', email: '' },
  accept_terms: false,
  accept_privacy: false,
  website: '',
  captcha_token: '',
}
