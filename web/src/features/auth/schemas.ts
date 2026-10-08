import { z } from 'zod'

import { es } from '@/i18n/es'

const email = z.string().trim().min(1, es.validation.required).email(es.validation.email)

export const loginSchema = z.object({ email, password: z.string().min(1, es.validation.required) })
export type LoginInput = z.infer<typeof loginSchema>

export const forgotSchema = z.object({ email })
export type ForgotInput = z.infer<typeof forgotSchema>

/** Política de contraseña de la API: 8 caracteres como mínimo, con letras y números. */
export const newPassword = z
  .string()
  .min(8, es.validation.passwordRules)
  .regex(/[A-Za-z]/, es.validation.passwordRules)
  .regex(/\d/, es.validation.passwordRules)

export const passwordSchema = z
  .object({
    password: newPassword,
    password_confirmation: z.string(),
  })
  .refine(values => values.password === values.password_confirmation, {
    path: ['password_confirmation'],
    message: es.validation.passwordMismatch,
  })
export type PasswordInput = z.infer<typeof passwordSchema>
