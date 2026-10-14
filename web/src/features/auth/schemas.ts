import { z } from 'zod'

import { es } from '@/i18n/es'
import { requiredEmail } from '@/lib/forms/fields'

export const loginSchema = z.object({ email: requiredEmail, password: z.string().min(1, es.validation.required) })
export type LoginInput = z.infer<typeof loginSchema>

/** Código de la app (6 cifras; la API admite espacios). Lo usan el login y la configuración de la verificación. */
export const totpCode = z
  .string()
  .refine(value => /^\d{6}$/.test(value.replace(/\s/g, '')), es.auth.twoFactor.codeFormat)

/** Código de recuperación: 10 letras o números; la API admite minúsculas, espacios y guiones. */
export const recoveryCode = z
  .string()
  .refine(value => /^[A-Za-z0-9]{10}$/.test(value.replace(/[\s-]/g, '')), es.auth.twoFactor.recoveryFormat)

export const totpCodeSchema = z.object({ code: totpCode })
export const recoveryCodeSchema = z.object({ code: recoveryCode })
export type TwoFactorCodeInput = z.infer<typeof totpCodeSchema>

export const forgotSchema = z.object({ email: requiredEmail })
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
