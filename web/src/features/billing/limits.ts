import type { SessionData } from '@/lib/api/types'

/**
 * Solo quien ve todas las farmacias (`pharmacies.access_all`) tiene en la sesión el uso real de farmacias:
 * `account.pharmacies` son todas las de la cuenta. Para el resto no se adelanta nada y decide la API
 * con un 422 `PLAN_LIMIT_REACHED`.
 */
export function pharmacyLimitReached(account: SessionData | undefined): boolean {
  if (!account?.billing || !account.permissions.includes('pharmacies.access_all')) return false

  return account.pharmacies.length >= account.billing.limits.pharmacies
}
