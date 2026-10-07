'use client'

import { useSession } from 'next-auth/react'
import { useCallback } from 'react'

import { hasAny } from './permissions'

const NO_PERMISSIONS: string[] = []

export function usePermissions() {
  const { data } = useSession()
  const permissions = data?.account?.permissions ?? NO_PERMISSIONS
  const can = useCallback((required?: string | readonly string[]) => hasAny(permissions, required), [permissions])

  return { permissions, can }
}
