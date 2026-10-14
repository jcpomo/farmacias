'use client'

import { useMutation, useQuery } from '@tanstack/react-query'

import { publicApi } from '@/lib/api/client'
import type { CenterStepPayload, PublicCenterInvitation } from '@/lib/api/types'

const TOKEN_PATTERN = /^[A-Za-z0-9]{64}$/

/** El mismo formato que exige la ruta de la API: con otro, ni se pregunta. */
export function isInvitationToken(token: string): boolean {
  return TOKEN_PATTERN.test(token)
}

export const publicInvitationKeys = {
  detail: (token: string) => ['public-center-invitation', token] as const,
}

export function usePublicCenterInvitation(token: string) {
  return useQuery({
    queryKey: publicInvitationKeys.detail(token),
    queryFn: async () =>
      (await publicApi.get<{ data: PublicCenterInvitation }>(`/public/center-invitations/${token}`)).data.data,
    enabled: isInvitationToken(token),
    // 404 y 410 son definitivos; el resto se reintenta a mano («Reintentar»).
    retry: false,
    staleTime: Infinity,
  })
}

/** `toCenterPayload(values, 'public')` de 4B (sin `status` ni `pharmacy_ids`, con `consentimiento`) y el token de Turnstile. */
export type PublicCenterPayload = CenterStepPayload & { captcha_token: string }

export function useSubmitPublicCenter(token: string) {
  return useMutation({
    mutationFn: async (payload: PublicCenterPayload) =>
      (await publicApi.post<{ data: { nombre_centro: string } }>(`/public/center-invitations/${token}`, payload)).data
        .data,
  })
}
