'use client'

import { useMutation } from '@tanstack/react-query'

import type { TwoFactorConfirmation, TwoFactorSetup } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

import { qrDataUrl } from './qr'

export type TwoFactorSetupWithQr = TwoFactorSetup & { qr: string }

/** `POST /me/two-factor`: secreto nuevo sin confirmar (el anterior deja de valer) y su QR ya dibujado. */
export function useStartTwoFactor() {
  const api = useApi()

  return useMutation({
    gcTime: 0,
    mutationFn: async (): Promise<TwoFactorSetupWithQr> => {
      const setup = (await api.post<{ data: TwoFactorSetup }>('/me/two-factor')).data.data

      return { ...setup, qr: await qrDataUrl(setup.otpauth_url) }
    },
  })
}

export function useConfirmTwoFactor() {
  const api = useApi()

  // `gcTime: 0`: los códigos de recuperación no se quedan en la caché de mutaciones.
  return useMutation({
    gcTime: 0,
    mutationFn: async (code: string) =>
      (await api.post<{ data: TwoFactorConfirmation }>('/me/two-factor/confirm', { code })).data.data,
  })
}

export function useRegenerateRecoveryCodes() {
  const api = useApi()

  return useMutation({
    gcTime: 0,
    mutationFn: async (password: string) =>
      (await api.post<{ data: { recovery_codes: string[] } }>('/me/two-factor/recovery-codes', { password })).data.data
        .recovery_codes,
  })
}

/** `DELETE /me/two-factor` con la contraseña en el cuerpo (204). */
export function useDisableTwoFactor() {
  const api = useApi()

  return useMutation({
    gcTime: 0,
    mutationFn: async (password: string) => {
      await api.delete('/me/two-factor', { data: { password } })
    },
  })
}
