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

/**
 * Solo cuentan los centros activos (spec del hito 4, §2). La sesión trae el uso real del plan
 * (`billing.usage.centers`, de todo el cliente), así que no depende de qué centros ve quien pide. La sesión se
 * refresca cada 5 minutos: si el dato está desfasado, decide la API con un 422 `PLAN_LIMIT_REACHED`.
 */
export function centerLimitReached(account: SessionData | undefined): boolean {
  if (!account?.billing) return false

  return account.billing.usage.centers >= account.billing.limits.centers
}
