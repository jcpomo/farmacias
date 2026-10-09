import { CENTER_STEPS, emptyCenterForm, type CenterForm, type CenterStep } from './schemas/form'

export type CenterDraft = { step: CenterStep; values: CenterForm }

/** El borrador es de la pestaña (`sessionStorage`) y de cada usuario de cada cliente. */
export function draftKey(tenantId: number, userId: number): string {
  return `gesfar.center-draft.${tenantId}.${userId}`
}

/** Texto guardado, o `null`. Un almacenamiento que falla (modo privado, bloqueado) es «sin borrador». */
export function readDraftRaw(key: string): string | null {
  try {
    return window.sessionStorage.getItem(key)
  } catch {
    return null
  }
}

export function parseDraft(raw: string | null): CenterDraft | null {
  if (!raw) return null

  try {
    const data: unknown = JSON.parse(raw)

    if (typeof data !== 'object' || data === null) return null

    const { step, values } = data as { step?: unknown; values?: unknown }
    const validStep = CENTER_STEPS.find(candidate => candidate === step)

    if (validStep === undefined || typeof values !== 'object' || values === null) return null

    // Se completa con el formulario vacío por si el borrador es de una versión con menos campos.
    return { step: validStep, values: { ...emptyCenterForm(), ...(values as Partial<CenterForm>) } }
  } catch {
    return null
  }
}

export function saveDraft(key: string, draft: CenterDraft): void {
  try {
    window.sessionStorage.setItem(key, JSON.stringify(draft))
  } catch {
    // Sin almacenamiento disponible no hay borrador; el asistente sigue funcionando.
  }
}

export function clearDraft(key: string): void {
  try {
    window.sessionStorage.removeItem(key)
  } catch {
    // Igual que al guardar.
  }
}
